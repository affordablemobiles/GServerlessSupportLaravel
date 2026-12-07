<?php

declare(strict_types=1);

namespace AffordableMobiles\GServerlessSupportLaravel\Tests\Unit\Http\Telemetry;

use AffordableMobiles\GServerlessSupportLaravel\Http\HttpClientServiceProvider;
use AffordableMobiles\GServerlessSupportLaravel\Http\Support\UriMatcher;
use AffordableMobiles\GServerlessSupportLaravel\Http\Telemetry\Exceptions\UpstreamClientException;
use AffordableMobiles\GServerlessSupportLaravel\Http\Telemetry\Exceptions\UpstreamHttpException;
use AffordableMobiles\GServerlessSupportLaravel\Http\Telemetry\Exceptions\UpstreamServerException;
use AffordableMobiles\GServerlessSupportLaravel\Http\Telemetry\OutboundHttpTelemetryListener;
use AffordableMobiles\GServerlessSupportLaravel\Security\Redaction\UrlRedactor;
use GuzzleHttp\Exception\ConnectException as GuzzleConnectException;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Request as Psr7Request;
use GuzzleHttp\Psr7\Response as Psr7Response;
use GuzzleHttp\TransferStats;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Events\Dispatcher;
use Illuminate\Foundation\Exceptions\Handler;
use Illuminate\Foundation\Exceptions\ReportableHandler;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Events\ConnectionFailed;
use Illuminate\Http\Client\Events\ResponseReceived;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Request as LaravelRequest;
use Illuminate\Http\Client\Response as LaravelResponse;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[CoversClass(HttpClientServiceProvider::class)]
#[CoversClass(OutboundHttpTelemetryListener::class)]
#[CoversClass(UpstreamHttpException::class)]
#[CoversClass(UriMatcher::class)]
final class OutboundHttpTelemetryListenerTest extends TestCase
{
    protected function tearDown(): void
    {
        UrlRedactor::resetCustomSensitiveQueryKeys();
        Facade::clearResolvedInstances();
        Container::setInstance(null);
        parent::tearDown();
    }

    public function testReports5xxAnd4xxAndDeduplicatesWrappedExceptionsReliably(): void
    {
        $reported                 = [];
        [$app, $handler, $events] = $this->bootHttpClientProvider([
            'options'   => ['timeout' => 5],
            'retry'     => ['enabled' => false],
            'telemetry' => [
                'enabled'    => true,
                'report_5xx' => true,
                'report_4xx' => [401, 403, 429],
                'hosts'      => [
                    'silent.example.com' => ['enabled' => false],
                    'api.example.com'    => ['report_4xx' => [400, 401]],
                ],
            ],
        ], $reported);

        $psrReq  = new Psr7Request('GET', 'https://api.example.com/v1/orders?api_key=secret123&page=2');
        $psrResp = new Psr7Response(502, [], 'Bad Gateway from https://user:pass@backend.internal/api?token=abc');
        $req     = new LaravelRequest($psrReq);
        $resp    = new LaravelResponse($psrResp);

        // 1. ResponseReceived reports UpstreamServerException once with sanitized URLs and no synthetic $previous cause
        $events->dispatch(new ResponseReceived($req, $resp));
        self::assertCount(1, $reported);
        self::assertInstanceOf(UpstreamServerException::class, $reported[0]);
        self::assertNull($reported[0]->getPrevious());
        self::assertStringNotContainsString('secret123', $reported[0]->getMessage());
        self::assertStringNotContainsString('user:pass', $reported[0]->getMessage());
        self::assertStringContainsString('api_key=[REDACTED]', $reported[0]->getMessage());

        // 2. Subsequent throw() RequestException (and domain wrappers around it) are deduplicated
        $requestEx = $resp->toException();
        self::assertNotNull($requestEx);
        $handler->report($requestEx);
        $handler->report(new \RuntimeException('Order fetch failed', 0, $requestEx));
        $handler->report(new \LogicException('Outer wrapper', 0, new \RuntimeException('Middle', 0, $requestEx)));
        self::assertCount(1, $reported);

        // 3. Host override: 400 is reported on api.example.com, while silent.example.com 500 is suppressed
        $events->dispatch(new ResponseReceived(
            new LaravelRequest(new Psr7Request('POST', 'https://api.example.com/v1/orders')),
            new LaravelResponse(new Psr7Response(400, [], 'Bad Request'))
        ));
        self::assertCount(2, $reported);
        self::assertInstanceOf(UpstreamClientException::class, $reported[1]);

        $events->dispatch(new ResponseReceived(
            new LaravelRequest(new Psr7Request('GET', 'https://silent.example.com/health')),
            new LaravelResponse(new Psr7Response(500, [], 'Internal Error'))
        ));
        self::assertCount(2, $reported);

        // 4. Standalone non-reported exceptions remain reportable
        $standalone = new \RuntimeException('Standalone app error');
        $handler->report($standalone);
        self::assertCount(3, $reported);
        self::assertSame($standalone, $reported[2]);
    }

    public function testConnectionFailedSanitizesUrlAndPreservesIdentityForWrapperDeduplication(): void
    {
        $reported                 = [];
        [$app, $handler, $events] = $this->bootHttpClientProvider([
            'retry'     => ['enabled' => false],
            'telemetry' => ['enabled' => true],
        ], $reported);

        $innerRaw = new \RuntimeException('Raw Guzzle error with https://user:secret@auth.example.com/token?client_secret=xyz');
        $connEx   = new ConnectionException('Connection timed out to https://auth.example.com/token?client_secret=xyz', 0, $innerRaw);
        $req      = new LaravelRequest(new Psr7Request('POST', 'https://auth.example.com/token?client_secret=xyz'));

        $events->dispatch(new ConnectionFailed($req, $connEx));

        self::assertCount(1, $reported);
        self::assertSame($connEx, $reported[0]);
        self::assertStringNotContainsString('xyz', $connEx->getMessage());
        self::assertNull($connEx->getPrevious());
        self::assertTrue(OutboundHttpTelemetryListener::wasReported($connEx));

        // Rethrowing or wrapping the same ConnectionException instance must not double-report
        $handler->report($connEx);
        $handler->report(new \RuntimeException('Wrapped connection error', 0, $connEx));
        self::assertCount(1, $reported);
    }

    public function testMacrosPingXmlAndSentHeader(): void
    {
        $reported = [];
        $this->bootHttpClientProvider([
            'retry'     => ['enabled' => false],
            'telemetry' => ['enabled' => false],
        ], $reported);

        Http::fake([
            'https://health.example.com/ok'   => Http::response('OK', 200),
            'https://health.example.com/down' => Http::response('Unavailable', 503),
        ]);

        self::assertTrue(Http::ping('https://health.example.com/ok'));
        self::assertFalse(Http::ping('https://health.example.com/down'));

        // Verify Http::ping() disables global retry middleware so a 503 fails fast in one attempt
        // while a regular Http::get() still retries when retry_on_status is explicitly configured.
        $regularAttempts = 0;
        $pingAttempts    = 0;
        $this->bootHttpClientProvider([
            'retry'     => [
                'enabled' => true,
                'options' => [
                    'max_retry_attempts' => 2,
                    'retry_on_status'    => ['503'],
                    'retry_delay_ms'     => 1,
                    'on_retry_callback'  => static function (): void {},
                ],
            ],
            'telemetry' => ['enabled' => false],
        ], $reported);
        Http::fake([
            'https://health.example.com/regular' => static function () use (&$regularAttempts) {
                ++$regularAttempts;

                return Http::response('Unavailable', 503);
            },
            'https://health.example.com/flaky' => static function () use (&$pingAttempts) {
                ++$pingAttempts;

                return Http::response('Unavailable', 503);
            },
        ]);
        Http::get('https://health.example.com/regular');
        self::assertSame(3, $regularAttempts);
        self::assertFalse(Http::ping('https://health.example.com/flaky', 2));
        self::assertSame(1, $pingAttempts);

        $xmlResp = new LaravelResponse(new Psr7Response(200, [], '<root><item>hello</item></root>'));
        $xml     = $xmlResp->xml();
        self::assertInstanceOf(\SimpleXMLElement::class, $xml);
        self::assertSame('hello', (string) $xml->item);

        $emptyResp = new LaravelResponse(new Psr7Response(200, [], '   '));
        self::assertNull($emptyResp->xml());

        $malformedResp = new LaravelResponse(new Psr7Response(200, [], '<root><unclosed>'));
        self::assertNull($malformedResp->xml());
        self::assertSame([], libxml_get_errors());

        $psrReq              = new Psr7Request('GET', 'https://api.example.com/items', ['X-Trace-Check' => 'abc-123']);
        $psrResp             = new Psr7Response(200, [], 'ok');
        $resp                = new LaravelResponse($psrResp);
        $resp->transferStats = new TransferStats($psrReq, $psrResp);

        self::assertSame('abc-123', $resp->sentHeader('X-Trace-Check'));
        self::assertNull($resp->sentHeader('X-Missing-Header'));
    }

    public function testUriMatcherSpecificityAndTransportInheritance(): void
    {
        $map = [
            '*.example.com' => [
                'proxy'      => 'http://proxy.internal:8080',
                'report_5xx' => true,
            ],
            '*.example.com/v1/*' => [
                'report_5xx' => true,
                'tag'        => 'broad-host-path',
            ],
            '*.internal.example.com' => [
                'enabled' => false,
                'tag'     => 'narrow-host',
            ],
            'api.example.com/v1/*' => [
                'report_5xx' => false,
            ],
        ];

        $matched = UriMatcher::match($map, 'https://api.example.com/v1/users');
        self::assertIsArray($matched);
        self::assertFalse($matched['report_5xx']);

        // Host-first specificity: narrower host (*.internal.example.com) must beat broader host+path (*.example.com/v1/*)
        $internalMatched = UriMatcher::match($map, 'https://api.internal.example.com/v1/users');
        self::assertIsArray($internalMatched);
        self::assertSame('narrow-host', $internalMatched['tag']);
        self::assertFalse($internalMatched['enabled']);
    }

    public function testProviderSetsDefaultConnectTimeoutWhenRetryEnabledAndPreservesExplicitOption(): void
    {
        $reported = [];
        $this->bootHttpClientProvider([
            'options'   => [],
            'retry'     => ['enabled' => true],
            'telemetry' => ['enabled' => false],
        ], $reported);

        $defaultPending = Http::getFacadeRoot()->createPendingRequest();
        self::assertSame(2, $defaultPending->getOptions()['connect_timeout'] ?? null);

        $this->bootHttpClientProvider([
            'options'   => ['connect_timeout' => 7],
            'retry'     => ['enabled' => true],
            'telemetry' => ['enabled' => false],
        ], $reported);

        $explicitPending = Http::getFacadeRoot()->createPendingRequest();
        self::assertSame(7, $explicitPending->getOptions()['connect_timeout'] ?? null);
    }

    public function testGlobalRetryDefaultsToConnectTimeoutsOnlyAndDoesNotMultiplyLaravelRetry(): void
    {
        $reported = [];
        $this->bootHttpClientProvider([
            'retry'     => [
                'enabled' => true,
                'options' => [
                    'retry_delay_ms'    => 1,
                    'on_retry_callback' => static function (): void {},
                ],
            ],
            'telemetry' => ['enabled' => false],
        ], $reported);

        $laravelRetryAttempts   = 0;
        $regular503Attempts     = 0;
        $connectTimeoutAttempts = 0;
        $pingTimeoutAttempts    = 0;

        Http::fake([
            'https://api.example.com/always-503' => static function () use (&$laravelRetryAttempts) {
                ++$laravelRetryAttempts;

                return Http::response('Unavailable', 503);
            },
            'https://api.example.com/single-503' => static function () use (&$regular503Attempts) {
                ++$regular503Attempts;

                return Http::response('Unavailable', 503);
            },
            'https://api.example.com/connect-timeout' => static function (LaravelRequest $request) use (&$connectTimeoutAttempts) {
                ++$connectTimeoutAttempts;
                if (1 === $connectTimeoutAttempts) {
                    return Create::rejectionFor(new GuzzleConnectException(
                        'cURL error 28: Connection timed out after 2001 milliseconds',
                        $request->toPsrRequest(),
                        null,
                        ['errno' => 28, 'pretransfer_time' => 0.0, 'total_time' => 2.001],
                    ));
                }

                return Http::response('Recovered', 200);
            },
            'https://api.example.com/ping-timeout' => static function (LaravelRequest $request) use (&$pingTimeoutAttempts) {
                ++$pingTimeoutAttempts;

                return Create::rejectionFor(new GuzzleConnectException(
                    'cURL error 28: Connection timed out after 2001 milliseconds',
                    $request->toPsrRequest(),
                    null,
                    ['errno' => 28, 'pretransfer_time' => 0.0, 'total_time' => 2.001],
                ));
            },
        ]);

        // 1. Laravel's Http::retry(3) against a 503 makes exactly 3 requests (not 12!)
        $retryResponse = Http::retry(3, 1, null, false)->get('https://api.example.com/always-503');
        self::assertSame(503, $retryResponse->status());
        self::assertSame(3, $laravelRetryAttempts);

        // 2. Regular Http::get() against a 503 does not retry by default
        $singleResponse = Http::get('https://api.example.com/single-503');
        self::assertSame(503, $singleResponse->status());
        self::assertSame(1, $regular503Attempts);

        // 3. Regular Http::get() still transparently retries a serverless connect timeout
        $recovered = Http::get('https://api.example.com/connect-timeout');
        self::assertSame(200, $recovered->status());
        self::assertSame('Recovered', $recovered->body());
        self::assertSame(2, $connectTimeoutAttempts);

        // 4. Http::ping() still disables connect-timeout retries (fails fast in 1 attempt)
        self::assertFalse(Http::ping('https://api.example.com/ping-timeout', 2));
        self::assertSame(1, $pingTimeoutAttempts);
    }

    public function testExponentialRetryMacroWorksWithGlobalRetryEnabledAndDisabled(): void
    {
        $reported = [];

        // 1. With http.retry.enabled = true (default connect-timeout-only global middleware)
        $this->bootHttpClientProvider([
            'retry'     => ['enabled' => true],
            'telemetry' => ['enabled' => false],
        ], $reported);

        $enabled503Attempts        = 0;
        $customStatus502Attempts   = 0;
        $customStatus503Attempts   = 0;
        $withoutGlobal503Attempts  = 0;

        Http::fake([
            'https://api.example.com/enabled-503' => static function () use (&$enabled503Attempts) {
                ++$enabled503Attempts;

                return Http::response('Unavailable', 503);
            },
            'https://api.example.com/custom-502' => static function () use (&$customStatus502Attempts) {
                ++$customStatus502Attempts;

                return Http::response('Bad Gateway', 502);
            },
            'https://api.example.com/custom-503' => static function () use (&$customStatus503Attempts) {
                ++$customStatus503Attempts;

                return Http::response('Unavailable', 503);
            },
            'https://api.example.com/without-global-503' => static function () use (&$withoutGlobal503Attempts) {
                ++$withoutGlobal503Attempts;

                return Http::response('Unavailable', 503);
            },
        ]);

        // 1 initial + 2 retries = 3 total attempts
        $res1 = Http::exponentialRetry(2, [
            'retry_delay_ms'    => 1,
            'on_retry_callback' => static fn () => null,
        ])->get('https://api.example.com/enabled-503');
        self::assertSame(503, $res1->status());
        self::assertSame(3, $enabled503Attempts);

        // Caller $options override defaults (e.g. retry_on_status => ['502'] retries 502, not 503)
        $res2 = Http::withHeaders(['X-Test' => '1'])
            ->exponentialRetry(2, [
                'retry_on_status'   => ['502'],
                'retry_delay_ms'    => 1,
                'on_retry_callback' => static fn () => null,
            ])
            ->get('https://api.example.com/custom-502')
        ;
        self::assertSame(502, $res2->status());
        self::assertSame(3, $customStatus502Attempts);

        $res3 = Http::exponentialRetry(2, [
            'retry_on_status'   => ['502'],
            'retry_delay_ms'    => 1,
            'on_retry_callback' => static fn () => null,
        ])->get('https://api.example.com/custom-503');
        self::assertSame(503, $res3->status());
        self::assertSame(1, $customStatus503Attempts);

        // Works even under Http::withoutGlobalConfiguration() (both empty middleware and with other middleware attached)
        $withoutGlobalWithMwAttempts = 0;
        Http::fake([
            'https://api.example.com/without-global-with-mw-503' => static function () use (&$withoutGlobalWithMwAttempts) {
                ++$withoutGlobalWithMwAttempts;

                return Http::response('Unavailable', 503);
            },
        ]);

        $res4 = Http::withoutGlobalConfiguration(static fn () => Http::exponentialRetry(2, [
            'retry_delay_ms'    => 1,
            'on_retry_callback' => static fn () => null,
        ])->get('https://api.example.com/without-global-503'));
        self::assertSame(503, $res4->status());
        self::assertSame(3, $withoutGlobal503Attempts);

        $res4b = Http::withoutGlobalConfiguration(static fn () => Http::withMiddleware(static fn (callable $handler): callable => $handler)
            ->exponentialRetry(2, [
                'retry_delay_ms'    => 1,
                'on_retry_callback' => static fn () => null,
            ])
            ->get('https://api.example.com/without-global-with-mw-503'));
        self::assertSame(503, $res4b->status());
        self::assertSame(3, $withoutGlobalWithMwAttempts);

        // 2. With http.retry.enabled = false (no global retry middleware registered)
        $this->bootHttpClientProvider([
            'retry'     => ['enabled' => false],
            'telemetry' => ['enabled' => false],
        ], $reported);

        $disabled503Attempts        = 0;
        $disabledRegular503Attempts = 0;
        $orderedAttempts            = 0;
        $chainedAttempts            = 0;
        $observedInnerValues        = [];

        // Register a global middleware (simulating AuthTokenMiddleware / TlsCertificateMonitorMiddleware)
        // that stamps a fresh counter header on every invocation to verify exponentialRetry() prepends
        // outer to existing middleware rather than appending inner to it.
        $signingCounter = 0;
        Http::globalMiddleware(static fn (callable $handler): callable => static function ($request, array $options) use ($handler, &$signingCounter) {
            ++$signingCounter;

            return $handler($request->withHeader('X-Attempt-Nonce', 'nonce-'.$signingCounter), $options);
        });

        Http::fake([
            'https://api.example.com/disabled-503' => static function () use (&$disabled503Attempts) {
                ++$disabled503Attempts;

                return Http::response('Unavailable', 503);
            },
            'https://api.example.com/disabled-regular-503' => static function () use (&$disabledRegular503Attempts) {
                ++$disabledRegular503Attempts;

                return Http::response('Unavailable', 503);
            },
            'https://api.example.com/disabled-ordered-503' => static function (LaravelRequest $request) use (&$orderedAttempts, &$observedInnerValues) {
                ++$orderedAttempts;
                $observedInnerValues[] = $request->header('X-Attempt-Nonce')[0] ?? '';

                return Http::response('Unavailable', 503);
            },
            'https://api.example.com/disabled-chained-503' => static function () use (&$chainedAttempts) {
                ++$chainedAttempts;

                return Http::response('Unavailable', 503);
            },
        ]);

        // 1 initial + 2 retries = 3 total attempts even when global retry is disabled
        $res5 = Http::exponentialRetry(2, [
            'retry_delay_ms'    => 1,
            'on_retry_callback' => static fn () => null,
        ])->get('https://api.example.com/disabled-503');
        self::assertSame(503, $res5->status());
        self::assertSame(3, $disabled503Attempts);

        // Retry runs OUTER to global middleware so each retry re-executes signing/monitoring middleware
        $resOrdered = Http::exponentialRetry(2, [
            'retry_delay_ms'    => 1,
            'on_retry_callback' => static fn () => null,
        ])->get('https://api.example.com/disabled-ordered-503');
        self::assertSame(503, $resOrdered->status());
        self::assertSame(3, $orderedAttempts);
        self::assertCount(3, array_unique($observedInnerValues));

        // Chained exponentialRetry() calls do not duplicate middleware and apply latest options cleanly
        $resChained = Http::exponentialRetry(3, [
            'retry_on_status'   => ['502', '503'],
            'retry_delay_ms'    => 1,
            'on_retry_callback' => static fn () => null,
        ])->exponentialRetry(1, [
            'retry_on_status'   => ['503'],
            'retry_delay_ms'    => 1,
            'on_retry_callback' => static fn () => null,
        ])->get('https://api.example.com/disabled-chained-503');
        self::assertSame(503, $resChained->status());
        self::assertSame(2, $chainedAttempts);

        // Regular Http::get() remains unretried
        $res6 = Http::get('https://api.example.com/disabled-regular-503');
        self::assertSame(503, $res6->status());
        self::assertSame(1, $disabledRegular503Attempts);
    }

    public function testHttpPoolSupportsDefaultConnectTimeoutRecoveryAndExponentialRetryMacro(): void
    {
        $reported = [];
        $this->bootHttpClientProvider([
            'retry'     => [
                'enabled' => true,
                'options' => [
                    'retry_delay_ms'    => 1,
                    'on_retry_callback' => static function (): void {},
                ],
            ],
            'telemetry' => ['enabled' => false],
        ], $reported);

        $pool503Attempts     = 0;
        $poolTimeoutAttempts = 0;

        Http::fake([
            'https://api.example.com/pool-503' => static function () use (&$pool503Attempts) {
                ++$pool503Attempts;

                return $pool503Attempts < 3
                    ? Http::response('Unavailable', 503)
                    : Http::response('Recovered-503', 200);
            },
            'https://api.example.com/pool-timeout' => static function (LaravelRequest $request) use (&$poolTimeoutAttempts) {
                ++$poolTimeoutAttempts;
                if (1 === $poolTimeoutAttempts) {
                    return Create::rejectionFor(new GuzzleConnectException(
                        'cURL error 28: Connection timed out after 2001 milliseconds',
                        $request->toPsrRequest(),
                        null,
                        ['errno' => 28, 'pretransfer_time' => 0.0, 'total_time' => 2.001],
                    ));
                }

                return Http::response('Recovered-Timeout', 200);
            },
        ]);

        $responses = Http::pool(static fn (Pool $pool): array => [
            $pool->as('status')->exponentialRetry(2, [
                'retry_delay_ms'    => 1,
                'on_retry_callback' => static fn () => null,
            ])->get('https://api.example.com/pool-503'),
            $pool->as('timeout')->get('https://api.example.com/pool-timeout'),
        ]);

        self::assertSame(200, $responses['status']->status());
        self::assertSame('Recovered-503', $responses['status']->body());
        self::assertSame(3, $pool503Attempts);

        self::assertSame(200, $responses['timeout']->status());
        self::assertSame('Recovered-Timeout', $responses['timeout']->body());
        self::assertSame(2, $poolTimeoutAttempts);
    }

    public function testProviderFallsBackToReportableWhenHandlerLacksDontReportWhen(): void
    {
        Facade::clearResolvedInstances();

        $app = new class extends Container {
            public function runningInConsole(): bool
            {
                return true;
            }
        };
        Container::setInstance($app);
        Facade::setFacadeApplication($app);

        $config = new Repository([
            'gserverlesssupport' => [
                'http' => [
                    'retry'     => ['enabled' => false],
                    'telemetry' => ['enabled' => true],
                ],
            ],
        ]);
        $events  = new Dispatcher($app);
        $factory = new HttpFactory($events);

        $reported = [];
        $handler  = new class($reported) implements ExceptionHandler {
            /** @var array<int,ReportableHandler> */
            private array $reportCallbacks = [];

            /** @var array<int,\Throwable> */
            private array $captured;

            /** @var \WeakMap<\Throwable,bool> */
            private \WeakMap $reportedMap;

            private bool $withoutDuplicates = false;

            /**
             * @param array<int,\Throwable> $captured
             */
            public function __construct(array &$captured)
            {
                $this->captured    = &$captured;
                $this->reportedMap = new \WeakMap();
            }

            public function dontReportDuplicates(): self
            {
                $this->withoutDuplicates = true;

                return $this;
            }

            public function reportable(callable $reportUsing): ReportableHandler
            {
                $callback                = new ReportableHandler($reportUsing instanceof \Closure ? $reportUsing : \Closure::fromCallable($reportUsing));
                $this->reportCallbacks[] = $callback;

                return $callback;
            }

            public function report(\Throwable $e): void
            {
                if ($this->withoutDuplicates && isset($this->reportedMap[$e])) {
                    return;
                }
                $this->reportedMap[$e] = true;

                foreach ($this->reportCallbacks as $callback) {
                    if ($callback->handles($e) && false === $callback($e)) {
                        return;
                    }
                }

                $this->captured[] = $e;
            }

            public function shouldReport(\Throwable $e): bool
            {
                return true;
            }

            public function render($request, \Throwable $e): void
            {
                throw $e;
            }

            public function renderForConsole($output, \Throwable $e): void {}
        };

        self::assertFalse(method_exists($handler, 'dontReportWhen'));

        $app->instance('config', $config);
        $app->instance('events', $events);
        $app->instance(HttpFactory::class, $factory);
        $app->instance(ExceptionHandler::class, $handler);

        $provider = new HttpClientServiceProvider($app);
        $provider->boot($events);

        // 1. ResponseReceived reports UpstreamServerException once, and follow-up RequestException/wrappers are deduplicated
        $req  = new LaravelRequest(new Psr7Request('GET', 'https://api.example.com/v1/items'));
        $resp = new LaravelResponse(new Psr7Response(503, [], 'Service Unavailable'));
        $events->dispatch(new ResponseReceived($req, $resp));
        self::assertCount(1, $reported);
        self::assertInstanceOf(UpstreamServerException::class, $reported[0]);

        $requestEx = $resp->toException();
        self::assertNotNull($requestEx);
        $handler->report($requestEx);
        $handler->report(new \RuntimeException('Wrapped request error', 0, $requestEx));
        self::assertCount(1, $reported);

        // 2. ConnectionFailed reports ConnectionException once, and wrapped re-reports are deduplicated
        $connEx = new ConnectionException('Connection reset');
        $events->dispatch(new ConnectionFailed($req, $connEx));
        self::assertCount(2, $reported);
        self::assertSame($connEx, $reported[1]);

        $handler->report($connEx);
        $handler->report(new \RuntimeException('Wrapped connection error', 0, $connEx));
        self::assertCount(2, $reported);

        // 3. Unrelated exceptions are still reported
        $unrelated = new \RuntimeException('Unrelated failure');
        $handler->report($unrelated);
        self::assertCount(3, $reported);
        self::assertSame($unrelated, $reported[2]);
    }

    /**
     * @param array<string,mixed>   $httpConfig
     * @param array<int,\Throwable> $reported
     *
     * @return array{0: Container, 1: Handler, 2: Dispatcher}
     */
    private function bootHttpClientProvider(array $httpConfig, array &$reported): array
    {
        Facade::clearResolvedInstances();

        $app = new class extends Container {
            public function runningInConsole(): bool
            {
                return true;
            }
        };
        Container::setInstance($app);
        Facade::setFacadeApplication($app);

        $config = new Repository([
            'gserverlesssupport' => [
                'http' => $httpConfig,
            ],
        ]);
        $events  = new Dispatcher($app);
        $factory = new HttpFactory($events);

        $handler = new class($app, $reported) extends Handler {
            /** @var array<int,\Throwable> */
            private array $captured;

            /**
             * @param array<int,\Throwable> $captured
             */
            public function __construct(Container $container, array &$captured)
            {
                parent::__construct($container);
                $this->captured = &$captured;
            }

            public function report(\Throwable $e): void
            {
                if ($this->shouldntReport($e)) {
                    return;
                }

                $this->captured[] = $e;
            }
        };

        $app->instance('config', $config);
        $app->instance('events', $events);
        $app->instance(HttpFactory::class, $factory);
        $app->instance(ExceptionHandler::class, $handler);

        $provider = new HttpClientServiceProvider($app);
        $provider->boot($events);

        return [$app, $handler, $events];
    }
}
