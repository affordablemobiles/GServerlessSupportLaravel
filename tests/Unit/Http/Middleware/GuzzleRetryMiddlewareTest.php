<?php

declare(strict_types=1);

namespace AffordableMobiles\GServerlessSupportLaravel\Tests\Unit\Http\Middleware;

use AffordableMobiles\GServerlessSupportLaravel\Http\Middleware\GuzzleRetryMiddleware;
use AffordableMobiles\GServerlessSupportLaravel\Integration\Guzzle\GuzzleRetryMiddleware as LegacyGuzzleRetryMiddleware;
use AffordableMobiles\GServerlessSupportLaravel\Integration\Guzzle\Tools;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\FulfilledPromise;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Log;
use OpenTelemetry\Context\Context;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * @internal
 */
#[CoversClass(GuzzleRetryMiddleware::class)]
#[CoversClass(LegacyGuzzleRetryMiddleware::class)]
#[CoversClass(Tools::class)]
final class GuzzleRetryMiddlewareTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Facade::clearResolvedInstances();
        Log::swap(new class {
            public function info(string $message, array $context = []): void {}
        });
    }

    public function testLegacyShimExtendsNewMiddlewareAndWorksIdentically(): void
    {
        $factory  = LegacyGuzzleRetryMiddleware::factory(['max_retry_attempts' => 1, 'sleep_function' => static function (int $us): void {}]);
        $instance = $factory(static fn (RequestInterface $req, array $opts) => new FulfilledPromise(new Response(200)));

        self::assertInstanceOf(GuzzleRetryMiddleware::class, $instance);
        self::assertInstanceOf(LegacyGuzzleRetryMiddleware::class, $instance);
    }

    public function testRetryMiddlewareIsIdempotentWhenNestedEvenOnRetries(): void
    {
        $callCount = 0;

        $baseHandler = static function (RequestInterface $request, array $options) use (&$callCount) {
            ++$callCount;

            if ($callCount <= 2) {
                return new FulfilledPromise(new Response(503));
            }

            return new FulfilledPromise(new Response(200));
        };

        // Simulate nested invocation (e.g. Http::globalMiddleware + INJECT_GUZZLE_MIDDLEWARE)
        $factory = GuzzleRetryMiddleware::factory([
            'max_retry_attempts' => 2,
            'sleep_function'     => static function (int $us): void {},
        ]);
        $inner = $factory($baseHandler);
        $outer = $factory($inner);

        $request  = new Request('GET', 'https://api.example.com/status');
        $response = $outer($request, [])->wait();

        // 1 initial + 2 retries = 3 total calls (inner middleware must not multiply retries)
        self::assertSame(200, $response->getStatusCode());
        self::assertSame(3, $callCount);
    }

    public function testFirstRetryUsesZeroIndexedExponentialBackoffOneToTwoSeconds(): void
    {
        $callCount = 0;
        $delays    = [];

        $baseHandler = static function (RequestInterface $request, array $options) use (&$callCount) {
            ++$callCount;

            if ($callCount <= 2) {
                return new FulfilledPromise(new Response(503));
            }

            return new FulfilledPromise(new Response(200));
        };

        $middleware = GuzzleRetryMiddleware::factory([
            'max_retry_attempts' => 2,
            'give_up_after_secs' => 30,
            'sleep_function'     => static function (int $us) use (&$delays): void {
                $delays[] = $us;
            },
        ])($baseHandler);

        $request  = new Request('GET', 'https://api.example.com/items');
        $response = $middleware($request, [])->wait();

        self::assertSame(200, $response->getStatusCode());
        self::assertCount(2, $delays);
        // Attempt 0: 2^0s (1_000_000us) + [0..1_000_000us] jitter = [1_000_000, 2_000_000]
        self::assertGreaterThanOrEqual(1_000_000, $delays[0]);
        self::assertLessThanOrEqual(2_000_000, $delays[0]);
        // Attempt 1: 2^1s (2_000_000us) + [0..1_000_000us] jitter = [2_000_000, 3_000_000]
        self::assertGreaterThanOrEqual(2_000_000, $delays[1]);
        self::assertLessThanOrEqual(3_000_000, $delays[1]);
    }

    public function testRetryDelayMsAndMaxRetryDelayCapOptions(): void
    {
        $delays = [];

        $baseHandler = static function (RequestInterface $request, array $options) {
            static $calls = 0;
            ++$calls;

            return 1 === $calls
                ? Create::rejectionFor(new ConnectException('cURL error 28: Connection timed out after 1502 milliseconds', $request))
                : new FulfilledPromise(new Response(200));
        };

        $middleware = GuzzleRetryMiddleware::factory([
            'sleep_function' => static function (int $us) use (&$delays): void {
                $delays[] = $us;
            },
        ])($baseHandler);

        // 1. Fixed sub-second retry_delay_ms (e.g. 150ms fast retry with 1.5s fractional connect_timeout)
        $postRequest = new Request('POST', 'https://api.example.com/lookup');
        $response    = $middleware($postRequest, [
            'connect_timeout'    => 1.5,
            'timeout'            => 2.0,
            'max_retry_attempts' => 1,
            'retry_delay_ms'     => 150,
        ])->wait();

        self::assertSame(200, $response->getStatusCode());
        self::assertSame([150_000], $delays);

        // 2. Callable retry_delay_ms with max_retry_delay_ms cap, while Retry-After still wins
        $callableDelays = [];
        $attemptCounter = 0;
        $handler2       = static function (RequestInterface $request, array $options) use (&$attemptCounter) {
            ++$attemptCounter;
            if (1 === $attemptCounter) {
                return new FulfilledPromise(new Response(503));
            }
            if (2 === $attemptCounter) {
                return new FulfilledPromise(new Response(429, ['Retry-After' => '1']));
            }

            return new FulfilledPromise(new Response(200));
        };

        $middleware2 = GuzzleRetryMiddleware::factory([
            'max_retry_attempts' => 3,
            'retry_delay_ms'     => static fn (int $count, ?ResponseInterface $res): int => $count * 600,
            'max_retry_delay_ms' => 400,
            'sleep_function'     => static function (int $us) use (&$callableDelays): void {
                $callableDelays[] = $us;
            },
        ])($handler2);

        $response2 = $middleware2(new Request('GET', 'https://api.example.com/resource'), [])->wait();
        self::assertSame(200, $response2->getStatusCode());
        // Retry 1: 600ms capped to 400ms (400_000us); Retry 2: Retry-After: 1s = 1_000_000us
        self::assertSame([400_000, 1_000_000], $callableDelays);
    }

    public function testToolsIsConnectionErrorSupportsFractionalAndSubSecondConnectTimeouts(): void
    {
        $request = new Request('GET', 'https://api.example.com/lookup');

        // Fractional connect_timeout = 1.5s (1500ms) with total timeout = 2.0s (2000ms)
        self::assertTrue(Tools::isConnectionError(
            new ConnectException('cURL error 28: Connection timed out after 1501 milliseconds', $request),
            1.5,
            2.0,
        ));
        self::assertTrue(Tools::isConnectionError(
            new ConnectException('cURL error 28: Resolving timed out after 1498 milliseconds', $request),
            1.5,
            2.0,
        ));
        self::assertTrue(Tools::isConnectionError(
            new ConnectException('cURL error 28: Operation timed out after 1520 milliseconds with 0 bytes received', $request),
            1.5,
            2.0,
        ));

        // 2.0s read/total Operation timed out must NOT be misclassified as a 1.5s connect_timeout
        self::assertFalse(Tools::isConnectionError(
            new ConnectException('cURL error 28: Operation timed out after 2004 milliseconds with 0 bytes received', $request),
            1.5,
            2.0,
        ));

        // Sub-second connect_timeout (0.5s and 0.05s) and unrestricted (0.0)
        self::assertTrue(Tools::isConnectionError(
            new ConnectException('cURL error 28: Connection timed out after 502 milliseconds', $request),
            0.5,
        ));
        self::assertTrue(Tools::isConnectionError(
            new ConnectException('cURL error 28: Connection timed out after 52 ms', $request),
            0.05,
        ));
        self::assertTrue(Tools::isConnectionError(
            new ConnectException('cURL error 28: Operation timed out after 3500 milliseconds', $request),
            0.0,
        ));
    }

    public function testToolsIsConnectionErrorUsesCurlHandlerContextDeterministically(): void
    {
        $request = new Request('GET', 'https://api.example.com/lookup');

        // 1. errno=28 with pretransfer_time=0.0 => deterministic connect/DNS/TLS timeout,
        // even when timeout === connect_timeout and message says "Operation timed out".
        self::assertTrue(Tools::isConnectionError(
            new ConnectException(
                'cURL error 28: Operation timed out after 2001 milliseconds with 0 bytes received',
                $request,
                null,
                [
                    'errno'            => 28,
                    'pretransfer_time' => 0.0,
                    'total_time'       => 2.001,
                ],
            ),
            2.0,
            2.0,
        ));

        // Integer zero pretransfer_time is also treated as pre-transmission connect timeout.
        self::assertTrue(Tools::isConnectionError(
            new ConnectException(
                'cURL error 28: Operation timed out after 2001 milliseconds with 0 bytes received',
                $request,
                null,
                [
                    'errno'            => 28,
                    'pretransfer_time' => 0,
                    'total_time'       => 2.001,
                ],
            ),
            2.0,
            2.0,
        ));

        // 2. errno=28 with pretransfer_time > 0.0 => request was already transmitted and timed out
        // waiting for the server response (must NOT be classified as a connect error).
        self::assertFalse(Tools::isConnectionError(
            new ConnectException(
                'cURL error 28: Operation timed out after 2001 milliseconds with 0 bytes received',
                $request,
                null,
                [
                    'errno'            => 28,
                    'pretransfer_time' => 0.045,
                    'total_time'       => 2.001,
                ],
            ),
            2.0,
            2.0,
        ));

        // 3. Other cURL connect error codes (CURLE_COULDNT_CONNECT=7, CURLE_SSL_CONNECT_ERROR=35,
        // CURLE_RECV_ERROR=56 proxy CONNECT timeout) fall back to message pattern matching.
        self::assertTrue(Tools::isConnectionError(
            new ConnectException(
                'cURL error 7: Failed to connect to api.example.com port 443: Connection timed out',
                $request,
                null,
                ['errno' => 7, 'pretransfer_time' => 0.0],
            ),
            2.0,
            10.0,
        ));
        self::assertTrue(Tools::isConnectionError(
            new ConnectException(
                'cURL error 35: SSL connection timeout',
                $request,
                null,
                ['errno' => 35, 'pretransfer_time' => 0.0],
            ),
            2.0,
            10.0,
        ));
        self::assertTrue(Tools::isConnectionError(
            new ConnectException(
                'cURL error 56: Proxy CONNECT aborted due to timeout',
                $request,
                null,
                ['errno' => 56, 'pretransfer_time' => 0.0],
            ),
            2.0,
            10.0,
        ));

        // 4. Empty handlerContext or non-numeric pretransfer_time falls back to message regex.
        self::assertTrue(Tools::isConnectionError(
            new ConnectException('cURL error 28: Connection timed out after 2002 milliseconds', $request),
            2.0,
            10.0,
        ));
        self::assertFalse(Tools::isConnectionError(
            new ConnectException(
                'cURL error 28: Operation timed out after 5002 milliseconds with 0 bytes received',
                $request,
                null,
                ['errno' => 28, 'pretransfer_time' => null],
            ),
            2.0,
            5.0,
        ));
    }

    public function testOnRetryCallbackReceivesIntegerDelayAndLegacySubclassOverrideIsCompatible(): void
    {
        $callbackDelays = [];
        $calls          = 0;

        $handler = static function (RequestInterface $request, array $options) use (&$calls) {
            ++$calls;
            if (1 === $calls) {
                return new FulfilledPromise(new Response(503));
            }

            return new FulfilledPromise(new Response(200));
        };

        // Strict int-typed on_retry_callback must not throw TypeError even with fractional retry_delay_ms
        $middleware = GuzzleRetryMiddleware::factory([
            'retry_delay_ms'    => 12.6,
            'sleep_function'    => static function (int $micros): void {},
            'on_retry_callback' => static function (int $retryCount, int $delayMicros, RequestInterface $request, array $options, ?ResponseInterface $response = null) use (&$callbackDelays): void {
                $callbackDelays[] = [$retryCount, $delayMicros];
            },
        ])($handler);

        $response = $middleware(new Request('GET', 'https://api.example.com/resource'), [])->wait();
        self::assertSame(200, $response->getStatusCode());
        self::assertSame([[1, 12_600]], $callbackDelays);

        // Legacy subclass overriding protected onRetry(..., int $delay, ...) must load and execute cleanly
        $calls2   = 0;
        $handler2 = static function (RequestInterface $request, array $options) use (&$calls2) {
            ++$calls2;
            if (1 === $calls2) {
                return new FulfilledPromise(new Response(503));
            }

            return new FulfilledPromise(new Response(200));
        };

        $subclass = new class($handler2, ['retry_delay_ms' => 25, 'sleep_function' => static function (int $micros): void {}]) extends LegacyGuzzleRetryMiddleware {
            /** @var array<int,int> */
            public array $captured = [];

            protected function onRetry(int $retryCount, int $delay, RequestInterface $request, array $options, ?ResponseInterface $response = null): void
            {
                $this->captured[] = $delay;
            }
        };

        $response2 = $subclass(new Request('GET', 'https://api.example.com/resource'), [])->wait();
        self::assertSame(200, $response2->getStatusCode());
        self::assertSame([25_000], $subclass->captured);
    }

    public function testBackoffSpanScopeIsClosedWhenOnRetryCallbackOrSleepThrows(): void
    {
        $parentScope   = Context::getCurrent()->activate();
        $parentContext = Context::getCurrent();

        try {
            $handler = static fn (RequestInterface $request, array $options) => new FulfilledPromise(new Response(503));

            // 1. on_retry_callback throws -> backoff scope must be detached and restored
            $middlewareCallbackThrows = GuzzleRetryMiddleware::factory([
                'max_retry_attempts' => 2,
                'retry_delay_ms'     => 10,
                'sleep_function'     => static function (int $micros): void {},
                'on_retry_callback'  => static function (): void {
                    throw new \RuntimeException('retry callback exploded');
                },
            ])($handler);

            try {
                $middlewareCallbackThrows(new Request('GET', 'https://api.example.com/resource'), [])->wait();
                self::fail('Expected RuntimeException from on_retry_callback');
            } catch (\RuntimeException $e) {
                self::assertSame('retry callback exploded', $e->getMessage());
            }

            self::assertSame($parentScope, Context::storage()->scope());
            self::assertSame($parentContext, Context::getCurrent());

            // 2. sleep_function throws -> backoff scope must also be detached and restored
            $middlewareSleepThrows = GuzzleRetryMiddleware::factory([
                'max_retry_attempts' => 2,
                'retry_delay_ms'     => 10,
                'sleep_function'     => static function (int $micros): void {
                    throw new \RuntimeException('sleep interrupted');
                },
                'on_retry_callback' => static function (): void {},
            ])($handler);

            try {
                $middlewareSleepThrows(new Request('GET', 'https://api.example.com/resource'), [])->wait();
                self::fail('Expected RuntimeException from sleep_function');
            } catch (\RuntimeException $e) {
                self::assertSame('sleep interrupted', $e->getMessage());
            }

            self::assertSame($parentScope, Context::storage()->scope());
            self::assertSame($parentContext, Context::getCurrent());
        } finally {
            $parentScope->detach();
        }
    }

    public function testDisabledRetriesPreserveExplicitConnectTimeout(): void
    {
        $capturedOptions = null;
        $handler         = static function (RequestInterface $request, array $options) use (&$capturedOptions) {
            $capturedOptions = $options;

            return Create::promiseFor(new Response(200, [], 'ok'));
        };

        $middleware = GuzzleRetryMiddleware::factory()($handler);
        $middleware(new Request('GET', 'https://health.example.com/ping'), [
            'retry_enabled'   => false,
            'timeout'         => 2,
            'connect_timeout' => 2,
        ])->wait();

        self::assertIsArray($capturedOptions);
        self::assertSame(2, $capturedOptions['timeout']);
        self::assertSame(2, $capturedOptions['connect_timeout']);
    }

    public function testEnabledRetriesPreserveExplicitEqualTimeoutAndConnectTimeout(): void
    {
        $capturedOptions = [];
        $handler         = static function (RequestInterface $request, array $options) use (&$capturedOptions) {
            $capturedOptions[] = $options;

            return Create::promiseFor(new Response(200, [], 'ok'));
        };

        $middleware = GuzzleRetryMiddleware::factory()($handler);

        $middleware(new Request('GET', 'https://api.example.com/short'), [
            'retry_enabled'   => true,
            'timeout'         => 2,
            'connect_timeout' => 2,
        ])->wait();

        $middleware(new Request('GET', 'https://api.example.com/longer'), [
            'retry_enabled'   => true,
            'timeout'         => 5,
            'connect_timeout' => 5,
        ])->wait();

        self::assertCount(2, $capturedOptions);
        self::assertSame(2, $capturedOptions[0]['timeout']);
        self::assertSame(2, $capturedOptions[0]['connect_timeout']);
        self::assertSame(5, $capturedOptions[1]['timeout']);
        self::assertSame(5, $capturedOptions[1]['connect_timeout']);
    }

    public function testNonIdempotentPostRetriesOperationTimedOutOnlyWhenPretransferTimeIsZero(): void
    {
        // 1. POST with deterministic pretransfer_time = 0.0 (no HTTP bytes sent) => retries and succeeds
        $attemptsDeterministic = 0;
        $handlerDeterministic  = static function (RequestInterface $request, array $options) use (&$attemptsDeterministic) {
            ++$attemptsDeterministic;
            if (1 === $attemptsDeterministic) {
                return Create::rejectionFor(new ConnectException(
                    'cURL error 28: Operation timed out after 2001 milliseconds with 0 bytes received',
                    $request,
                    null,
                    ['errno' => 28, 'pretransfer_time' => 0.0, 'total_time' => 2.001],
                ));
            }

            return new FulfilledPromise(new Response(201));
        };

        $mw1  = GuzzleRetryMiddleware::factory(['max_retry_attempts' => 2, 'retry_delay_ms' => 1, 'sleep_function' => static function (int $us): void {}])($handlerDeterministic);
        $res1 = $mw1(new Request('POST', 'https://api.example.com/orders', [], '{"a":1}'), ['connect_timeout' => 2, 'timeout' => 2])->wait();
        self::assertSame(201, $res1->getStatusCode());
        self::assertSame(2, $attemptsDeterministic);

        // 2. POST with pretransfer_time > 0.0 (request already transmitted) => must NOT retry
        $attemptsSent = 0;
        $handlerSent  = static function (RequestInterface $request, array $options) use (&$attemptsSent) {
            ++$attemptsSent;

            return Create::rejectionFor(new ConnectException(
                'cURL error 28: Operation timed out after 2001 milliseconds with 0 bytes received',
                $request,
                null,
                ['errno' => 28, 'pretransfer_time' => 0.045, 'total_time' => 2.001],
            ));
        };

        $mw2 = GuzzleRetryMiddleware::factory(['max_retry_attempts' => 2, 'retry_delay_ms' => 1, 'sleep_function' => static function (int $us): void {}])($handlerSent);

        try {
            $mw2(new Request('POST', 'https://api.example.com/orders', [], '{"a":1}'), ['connect_timeout' => 2, 'timeout' => 2])->wait();
            self::fail('Expected ConnectException');
        } catch (ConnectException) {
            self::assertSame(1, $attemptsSent);
        }

        // 3. POST with empty handlerContext and ambiguous "Operation timed out" => still conservatively refuses retry
        $attemptsAmbiguous = 0;
        $handlerAmbiguous  = static function (RequestInterface $request, array $options) use (&$attemptsAmbiguous) {
            ++$attemptsAmbiguous;

            return Create::rejectionFor(new ConnectException(
                'cURL error 28: Operation timed out after 1520 milliseconds with 0 bytes received',
                $request,
            ));
        };

        $mw3 = GuzzleRetryMiddleware::factory(['max_retry_attempts' => 2, 'retry_delay_ms' => 1, 'sleep_function' => static function (int $us): void {}])($handlerAmbiguous);

        try {
            $mw3(new Request('POST', 'https://api.example.com/orders', [], '{"a":1}'), ['connect_timeout' => 1.5, 'timeout' => 2.0])->wait();
            self::fail('Expected ConnectException');
        } catch (ConnectException) {
            self::assertSame(1, $attemptsAmbiguous);
        }
    }
}
