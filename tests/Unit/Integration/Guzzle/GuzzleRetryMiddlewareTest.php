<?php

declare(strict_types=1);

namespace AffordableMobiles\GServerlessSupportLaravel\Tests\Unit\Integration\Guzzle;

use AffordableMobiles\GServerlessSupportLaravel\Integration\Guzzle\GuzzleRetryMiddleware;
use AffordableMobiles\GServerlessSupportLaravel\Integration\Guzzle\Tools;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\FulfilledPromise;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * @internal
 *
 * @covers \AffordableMobiles\GServerlessSupportLaravel\Integration\Guzzle\GuzzleRetryMiddleware
 * @covers \AffordableMobiles\GServerlessSupportLaravel\Integration\Guzzle\Tools
 */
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

            return $calls === 1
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
            if ($attemptCounter === 1) {
                return new FulfilledPromise(new Response(503));
            }
            if ($attemptCounter === 2) {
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
}
