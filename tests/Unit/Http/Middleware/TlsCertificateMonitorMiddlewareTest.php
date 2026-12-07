<?php

declare(strict_types=1);

namespace AffordableMobiles\GServerlessSupportLaravel\Tests\Unit\Http\Middleware;

use AffordableMobiles\GServerlessSupportLaravel\Http\Middleware\TlsCertificateMonitorMiddleware;
use GuzzleHttp\Promise\FulfilledPromise;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\TransferStats;
use Illuminate\Cache\CacheManager;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;

/**
 * @internal
 */
#[CoversClass(TlsCertificateMonitorMiddleware::class)]
final class TlsCertificateMonitorMiddlewareTest extends TestCase
{
    /**
     * @var array<int,array{channel: ?string, level: string, message: string, context: array<string,mixed>}>
     */
    private array $logs = [];

    private Container $app;

    protected function setUp(): void
    {
        parent::setUp();

        TlsCertificateMonitorMiddleware::resetThrottleCache();
        Facade::clearResolvedInstances();

        $this->logs = [];
        $this->app  = new Container();
        Container::setInstance($this->app);
        Facade::setFacadeApplication($this->app);

        $this->app->singleton('cache', fn () => new CacheManager($this->app));
        $this->app->singleton('config', static fn () => new Repository([
            'cache' => [
                'default' => 'array',
                'stores'  => [
                    'array'           => ['driver' => 'array'],
                    'instance-scoped' => ['driver' => 'array'],
                ],
            ],
        ]));

        $logs = &$this->logs;
        Log::swap(new class($logs) {
            /**
             * @param array<int,array{channel: ?string, level: string, message: string, context: array<string,mixed>}> $logs
             */
            public function __construct(private array &$logs) {}

            /**
             * @param array<string,mixed> $context
             */
            public function log(string $level, string $message, array $context = []): void
            {
                $this->logs[] = [
                    'channel' => null,
                    'level'   => $level,
                    'message' => $message,
                    'context' => $context,
                ];
            }

            public function channel(string $channel): object
            {
                $logs = &$this->logs;

                return new class($logs, $channel) {
                    /**
                     * @param array<int,array{channel: ?string, level: string, message: string, context: array<string,mixed>}> $logs
                     */
                    public function __construct(private array &$logs, private readonly string $channel) {}

                    /**
                     * @param array<string,mixed> $context
                     */
                    public function log(string $level, string $message, array $context = []): void
                    {
                        $this->logs[] = [
                            'channel' => $this->channel,
                            'level'   => $level,
                            'message' => $message,
                            'context' => $context,
                        ];
                    }
                };
            }
        });
    }

    protected function tearDown(): void
    {
        TlsCertificateMonitorMiddleware::resetThrottleCache();
        Facade::clearResolvedInstances();
        Container::setInstance(null);
        parent::tearDown();
    }

    public function testSkipsNonHttpsRequestsWithoutInjectingCertInfo(): void
    {
        $capturedOptions = null;

        $handler = static function (RequestInterface $request, array $options) use (&$capturedOptions) {
            $capturedOptions = $options;

            return new FulfilledPromise(new Response(200));
        };

        $middleware = TlsCertificateMonitorMiddleware::factory()($handler);
        $middleware(new Request('GET', 'http://api.example.com/status'), [])->wait();

        self::assertIsArray($capturedOptions);
        self::assertArrayNotHasKey('curl', $capturedOptions);
        self::assertArrayNotHasKey('on_stats', $capturedOptions);
        self::assertCount(0, $this->logs);
    }

    public function testLogsWarningForExpiringCertAndThrottlesSubsequentRequests(): void
    {
        $now             = strtotime('2026-11-25 12:00:00 UTC');
        $capturedOptions = [];

        $handler = static function (RequestInterface $request, array $options) use (&$capturedOptions) {
            $capturedOptions[] = $options;
            $response          = new Response(200);

            if (isset($options['on_stats']) && \is_callable($options['on_stats'])) {
                $stats = new TransferStats($request, $response, 0.1, null, [
                    'certinfo' => [
                        [
                            'Subject'     => 'CN=api.example.com',
                            'Issuer'      => 'CN=Example Root CA',
                            'Start date'  => 'Aug 27 12:00:00 2026 GMT', // 90-day cert
                            'Expire date' => 'Nov 27 12:00:00 2026 GMT', // 2 days left (<= 3 days)
                        ],
                    ],
                ]);
                ($options['on_stats'])($stats);
            }

            return new FulfilledPromise($response);
        };

        $middleware = TlsCertificateMonitorMiddleware::factory([
            'warning_days'           => 3,
            'lifetime_fraction'      => 0.25,
            'check_interval_seconds' => 21600,
        ], static fn (): int => $now)($handler);

        // Request 1: cache miss -> injects CURLOPT_CERTINFO and logs warning
        $middleware(new Request('GET', 'https://api.example.com:4451/v1/resource'), [])->wait();

        // Request 2: cache hit -> zero CURLOPT_CERTINFO / on_stats overhead, no duplicate log
        $middleware(new Request('GET', 'https://api.example.com:4451/v1/other'), [])->wait();

        self::assertCount(2, $capturedOptions);
        if (\defined('CURLOPT_CERTINFO')) {
            self::assertTrue($capturedOptions[0]['curl'][CURLOPT_CERTINFO] ?? false);
        }
        self::assertArrayHasKey('on_stats', $capturedOptions[0]);
        self::assertArrayNotHasKey('curl', $capturedOptions[1]);
        self::assertArrayNotHasKey('on_stats', $capturedOptions[1]);

        self::assertCount(1, $this->logs);
        self::assertSame('warning', $this->logs[0]['level']);
        self::assertStringContainsString('[api.example.com:4451] TLS certificate expiring soon', $this->logs[0]['message']);
        self::assertSame('tls_certificate_expiring', $this->logs[0]['context']['event']);
        self::assertSame('api.example.com', $this->logs[0]['context']['tls_host']);
        self::assertSame(4451, $this->logs[0]['context']['tls_port']);
        self::assertSame(0, $this->logs[0]['context']['tls_chain_index']);
        self::assertSame(2.0, $this->logs[0]['context']['tls_days_remaining']);
        self::assertSame(3.0, $this->logs[0]['context']['tls_threshold_days']);
    }

    public function testHealthyCertLogsNothingAndStillThrottles(): void
    {
        $now             = strtotime('2026-11-25 12:00:00 UTC');
        $capturedOptions = [];

        $handler = static function (RequestInterface $request, array $options) use (&$capturedOptions) {
            $capturedOptions[] = $options;
            $response          = new Response(200);

            if (isset($options['on_stats']) && \is_callable($options['on_stats'])) {
                $stats = new TransferStats($request, $response, 0.1, null, [
                    'certinfo' => [
                        [
                            'Subject'     => 'CN=healthy.example.com',
                            'Issuer'      => 'CN=Example Root CA',
                            'Start date'  => 'Oct 01 12:00:00 2026 GMT',
                            'Expire date' => 'Jan 01 12:00:00 2027 GMT',
                        ],
                    ],
                ]);
                ($options['on_stats'])($stats);
            }

            return new FulfilledPromise($response);
        };

        $middleware = TlsCertificateMonitorMiddleware::factory([], static fn (): int => $now)($handler);
        $middleware(new Request('GET', 'https://healthy.example.com/ok'), [])->wait();
        $middleware(new Request('GET', 'https://healthy.example.com/ok2'), [])->wait();

        self::assertCount(0, $this->logs);
        self::assertArrayHasKey('on_stats', $capturedOptions[0]);
        self::assertArrayNotHasKey('on_stats', $capturedOptions[1]);
    }

    public function testLifetimeAwareThresholdPreventsAlertFatigueOnShortLivedCertificates(): void
    {
        // 6-day ACME certificate: 25% of 6 days = 1.5 days (36 hours)
        $handler = static function (RequestInterface $request, array $options) {
            $response = new Response(200);
            if (isset($options['on_stats']) && \is_callable($options['on_stats'])) {
                $stats = new TransferStats($request, $response, 0.1, null, [
                    'certinfo' => [
                        [
                            'Subject'     => 'CN=shortlived.example.com',
                            'Issuer'      => 'CN=Short-Lived ACME CA',
                            'Start date'  => 'Nov 21 12:00:00 2026 GMT',
                            'Expire date' => 'Nov 27 12:00:00 2026 GMT', // 6-day total lifetime
                        ],
                    ],
                ]);
                ($options['on_stats'])($stats);
            }

            return new FulfilledPromise($response);
        };

        // 1. At 2.0 days remaining (> 1.5 day effective threshold): NO warning!
        $twoDaysLeft = strtotime('2026-11-25 12:00:00 UTC');
        $mw1         = TlsCertificateMonitorMiddleware::factory([
            'warning_days'           => 3,
            'lifetime_fraction'      => 0.25,
            'check_interval_seconds' => 0,
        ], static fn (): int => $twoDaysLeft)($handler);
        $mw1(new Request('GET', 'https://shortlived.example.com/check1'), [])->wait();

        self::assertCount(0, $this->logs);

        // 2. At 1.0 day remaining (<= 1.5 day effective threshold): warning emitted!
        $oneDayLeft = strtotime('2026-11-26 12:00:00 UTC');
        $mw2        = TlsCertificateMonitorMiddleware::factory([
            'warning_days'           => 3,
            'lifetime_fraction'      => 0.25,
            'check_interval_seconds' => 0,
        ], static fn (): int => $oneDayLeft)($handler);
        $mw2(new Request('GET', 'https://shortlived.example.com/check2'), [])->wait();

        self::assertCount(1, $this->logs);
        self::assertSame(1.0, $this->logs[0]['context']['tls_days_remaining']);
        self::assertSame(6.0, $this->logs[0]['context']['tls_lifetime_days']);
        self::assertSame(1.5, $this->logs[0]['context']['tls_threshold_days']);
    }

    public function testInspectsIntermediateCertificatesWhenCheckChainIsEnabled(): void
    {
        $now = strtotime('2026-11-25 12:00:00 UTC');

        $handler = static function (RequestInterface $request, array $options) {
            $response = new Response(200);
            if (isset($options['on_stats']) && \is_callable($options['on_stats'])) {
                $stats = new TransferStats($request, $response, 0.1, null, [
                    'certinfo' => [
                        [
                            'Subject'     => 'CN=chain.example.com',
                            'Issuer'      => 'CN=Expiring Intermediate CA',
                            'Start date'  => 'Oct 01 12:00:00 2026 GMT',
                            'Expire date' => 'Jan 15 12:00:00 2027 GMT', // Healthy leaf
                        ],
                        [
                            'Subject'     => 'CN=Expiring Intermediate CA',
                            'Issuer'      => 'CN=Root CA',
                            'Start date'  => 'Nov 25 12:00:00 2024 GMT',
                            'Expire date' => 'Nov 27 00:00:00 2026 GMT', // 1.5 days left
                        ],
                    ],
                ]);
                ($options['on_stats'])($stats);
            }

            return new FulfilledPromise($response);
        };

        // With check_chain => false: only leaf inspected -> no warning
        $mwLeafOnly = TlsCertificateMonitorMiddleware::factory([
            'check_chain'            => false,
            'check_interval_seconds' => 0,
        ], static fn (): int => $now)($handler);
        $mwLeafOnly(new Request('GET', 'https://chain.example.com/a'), [])->wait();
        self::assertCount(0, $this->logs);

        // With check_chain => true: intermediate at index 1 triggers warning
        $mwFullChain = TlsCertificateMonitorMiddleware::factory([
            'check_chain'            => true,
            'check_interval_seconds' => 0,
        ], static fn (): int => $now)($handler);
        $mwFullChain(new Request('GET', 'https://chain.example.com/b'), [])->wait();

        self::assertCount(1, $this->logs);
        self::assertSame(1, $this->logs[0]['context']['tls_chain_index']);
        self::assertSame('CN=Expiring Intermediate CA', $this->logs[0]['context']['tls_cert_subject']);
    }

    public function testEmptyCertInfoOnReusedSocketDoesNotThrottleSubsequentFreshHandshake(): void
    {
        $now  = strtotime('2026-11-25 12:00:00 UTC');
        $call = 0;

        $handler = static function (RequestInterface $request, array $options) use (&$call) {
            ++$call;
            $response = new Response(200);

            if (isset($options['on_stats']) && \is_callable($options['on_stats'])) {
                $handlerStats = 1 === $call
                    ? [] // Simulated keep-alive reuse or Http::fake()
                    : [
                        'certinfo' => [
                            [
                                'Subject'     => 'CN=keepalive.example.com',
                                'Issuer'      => 'CN=Example CA',
                                'Start date'  => 'Aug 27 12:00:00 2026 GMT',
                                'Expire date' => 'Nov 26 12:00:00 2026 GMT', // 1 day left
                            ],
                        ],
                    ];

                ($options['on_stats'])(new TransferStats($request, $response, 0.05, null, $handlerStats));
            }

            return new FulfilledPromise($response);
        };

        $middleware = TlsCertificateMonitorMiddleware::factory([
            'check_interval_seconds' => 21600,
        ], static fn (): int => $now)($handler);

        // Call 1 returns empty certinfo -> must not mark host as checked
        $middleware(new Request('GET', 'https://keepalive.example.com/1'), [])->wait();
        self::assertCount(0, $this->logs);

        // Call 2 has a fresh handshake with certinfo -> must inspect and log warning
        $middleware(new Request('GET', 'https://keepalive.example.com/2'), [])->wait();
        self::assertCount(1, $this->logs);
        self::assertSame('keepalive.example.com', $this->logs[0]['context']['tls_host']);
    }

    public function testPerHostOverridesPerRequestOptOutChainedOnStatsAndIdempotency(): void
    {
        $now               = strtotime('2026-11-25 12:00:00 UTC');
        $callerStatsCalled = 0;

        $handler = static function (RequestInterface $request, array $options) {
            $response = new Response(200);
            if (isset($options['on_stats']) && \is_callable($options['on_stats'])) {
                $stats = new TransferStats($request, $response, 0.1, null, [
                    'certinfo' => [
                        [
                            'Subject'     => 'CN='.$request->getUri()->getHost(),
                            'Issuer'      => 'CN=Example CA',
                            'Start date'  => 'Jan 01 12:00:00 2026 GMT',
                            'Expire date' => 'Dec 05 12:00:00 2026 GMT', // 10 days left
                        ],
                    ],
                ]);
                ($options['on_stats'])($stats);
            }

            return new FulfilledPromise($response);
        };

        $factory = TlsCertificateMonitorMiddleware::factory([
            'warning_days'           => 3,
            'check_interval_seconds' => 0,
            'hosts'                  => [
                'legacy.example.com' => [
                    'warning_days' => 14,
                    'log_level'    => 'notice',
                    'log_channel'  => 'security',
                ],
                'ignored.example.com' => [
                    'enabled' => false,
                ],
            ],
        ], static fn (): int => $now);

        // Nested stack to verify idempotency (should only log once)
        $middleware = $factory($factory($handler));

        // 1. Per-host override: 10 days left <= 14-day override -> logs once on 'security' channel at 'notice' level, and preserves caller on_stats
        $middleware(new Request('GET', 'https://legacy.example.com/v1'), [
            'on_stats' => static function (TransferStats $stats) use (&$callerStatsCalled): void {
                ++$callerStatsCalled;
            },
        ])->wait();

        self::assertSame(1, $callerStatsCalled);
        self::assertCount(1, $this->logs);
        self::assertSame('security', $this->logs[0]['channel']);
        self::assertSame('notice', $this->logs[0]['level']);

        // 2. Disabled host -> no log
        $middleware(new Request('GET', 'https://ignored.example.com/v1'), [])->wait();
        self::assertCount(1, $this->logs);

        // 3. Per-request opt-out -> no log
        $middleware(new Request('GET', 'https://legacy.example.com/v1'), [
            'tls_monitor_enabled' => false,
        ])->wait();
        self::assertCount(1, $this->logs);
    }

    public function testConcurrentRequestsEmitSingleWarningPerInterval(): void
    {
        $now            = 1_700_000_000;
        $deferredStats  = [];
        $expiringCert   = [
            'Subject'     => 'CN=concurrent.example.com',
            'Issuer'      => 'CN=Partner CA',
            'Start date'  => gmdate('M j H:i:s Y', $now - (80 * 86400)).' GMT',
            'Expire date' => gmdate('M j H:i:s Y', $now + (2 * 86400)).' GMT',
        ];

        $handler = static function (RequestInterface $request, array $options) use (&$deferredStats, $expiringCert) {
            $response = new Response(200);
            if (isset($options['on_stats']) && \is_callable($options['on_stats'])) {
                $deferredStats[] = static function () use ($options, $request, $response, $expiringCert): void {
                    $stats = new TransferStats($request, $response, 0.05, null, [
                        'certinfo' => [$expiringCert],
                    ]);
                    ($options['on_stats'])($stats);
                };
            }

            return new FulfilledPromise($response);
        };

        $middleware = TlsCertificateMonitorMiddleware::factory([
            'warning_days'           => 6,
            'check_interval_seconds' => 21600,
        ], static fn (): int => $now)($handler);

        // Dispatch 3 concurrent requests before any finishes
        $middleware(new Request('GET', 'https://concurrent.example.com/a'), [])->wait();
        $middleware(new Request('GET', 'https://concurrent.example.com/b'), [])->wait();
        $middleware(new Request('GET', 'https://concurrent.example.com/c'), [])->wait();

        self::assertCount(3, $deferredStats);

        // Complete all 3 transfers -> throttle recheck suppresses duplicates
        foreach ($deferredStats as $fire) {
            $fire();
        }

        self::assertCount(1, $this->logs);
    }

    public function testExplicitNullLifetimeFractionRestoresFixedWarningDaysThreshold(): void
    {
        // 6-day certificate with 2.0 days remaining:
        // - With default lifetime_fraction (0.25): effective threshold = min(6, 6 * 0.25) = 1.5 days -> no warning
        // - With explicit lifetime_fraction => null: effective threshold = fixed 6.0 days -> warning emitted
        $now     = strtotime('2026-11-25 12:00:00 UTC');
        $handler = static function (RequestInterface $request, array $options) {
            $response = new Response(200);
            if (isset($options['on_stats']) && \is_callable($options['on_stats'])) {
                $stats = new TransferStats($request, $response, 0.1, null, [
                    'certinfo' => [
                        [
                            'Subject'     => 'CN='.$request->getUri()->getHost(),
                            'Issuer'      => 'CN=Short-Lived ACME CA',
                            'Start date'  => 'Nov 21 12:00:00 2026 GMT',
                            'Expire date' => 'Nov 27 12:00:00 2026 GMT', // 6-day lifetime, 2 days left
                        ],
                    ],
                ]);
                ($options['on_stats'])($stats);
            }

            return new FulfilledPromise($response);
        };

        // 1. Global explicit lifetime_fraction => null
        $mwGlobalNull = TlsCertificateMonitorMiddleware::factory([
            'warning_days'           => 6,
            'lifetime_fraction'      => null,
            'check_interval_seconds' => 0,
        ], static fn (): int => $now)($handler);

        $mwGlobalNull(new Request('GET', 'https://fixed-global.example.com/check'), [])->wait();

        self::assertCount(1, $this->logs);
        self::assertSame('fixed-global.example.com', $this->logs[0]['context']['tls_host']);
        self::assertSame(2.0, $this->logs[0]['context']['tls_days_remaining']);
        self::assertSame(6.0, $this->logs[0]['context']['tls_lifetime_days']);
        self::assertSame(6.0, $this->logs[0]['context']['tls_threshold_days']);

        // 2. Per-host override lifetime_fraction => null overrides global 0.25
        $mwPerHostNull = TlsCertificateMonitorMiddleware::factory([
            'warning_days'           => 6,
            'lifetime_fraction'      => 0.25,
            'check_interval_seconds' => 0,
            'hosts'                  => [
                'fixed-host.example.com' => [
                    'lifetime_fraction' => null,
                ],
            ],
        ], static fn (): int => $now)($handler);

        // Default host uses 0.25 * 6 = 1.5 days -> no warning at 2 days remaining
        $mwPerHostNull(new Request('GET', 'https://fractional-default.example.com/check'), [])->wait();
        self::assertCount(1, $this->logs);

        // Overridden host uses fixed 6.0 days -> warns at 2 days remaining
        $mwPerHostNull(new Request('GET', 'https://fixed-host.example.com/check'), [])->wait();
        self::assertCount(2, $this->logs);
        self::assertSame('fixed-host.example.com', $this->logs[1]['context']['tls_host']);
        self::assertSame(6.0, $this->logs[1]['context']['tls_threshold_days']);
    }

    public function testAtomicCrossInstanceClaimViaSharedFileCachePreventsDuplicateWarnings(): void
    {
        $cacheDir = sys_get_temp_dir().'/tls-monitor-atomic-test-'.bin2hex(random_bytes(6));
        mkdir($cacheDir, 0o777, true);

        try {
            $this->app->singleton('files', static fn () => new Filesystem());
            $this->app->singleton('config', static fn () => new Repository([
                'cache' => [
                    'default' => 'instance-scoped',
                    'stores'  => [
                        'instance-scoped' => [
                            'driver' => 'file',
                            'path'   => $cacheDir,
                        ],
                    ],
                ],
            ]));
            $this->app->singleton('cache', fn () => new CacheManager($this->app));
            Facade::clearResolvedInstance('cache');

            $now           = time();
            $deferredStats = [];
            $capturedOpts  = [];
            $expiringCert  = [
                'Subject'     => 'CN=shared-worker.example.com',
                'Issuer'      => 'CN=Partner CA',
                'Start date'  => gmdate('M j H:i:s Y', $now - (80 * 86400)).' GMT',
                'Expire date' => gmdate('M j H:i:s Y', $now + (2 * 86400)).' GMT',
            ];

            $handler = static function (RequestInterface $request, array $options) use (&$deferredStats, &$capturedOpts, $expiringCert) {
                $capturedOpts[] = $options;
                $response       = new Response(200);
                if (isset($options['on_stats']) && \is_callable($options['on_stats'])) {
                    $deferredStats[] = static function () use ($options, $request, $response, $expiringCert): void {
                        ($options['on_stats'])(new TransferStats($request, $response, 0.05, null, [
                            'certinfo' => [$expiringCert],
                        ]));
                    };
                }

                return new FulfilledPromise($response);
            };

            $worker1 = TlsCertificateMonitorMiddleware::factory([
                'warning_days'           => 6,
                'check_interval_seconds' => 21600,
            ], static fn (): int => $now)($handler);

            $worker2 = TlsCertificateMonitorMiddleware::factory([
                'warning_days'           => 6,
                'check_interval_seconds' => 21600,
            ], static fn (): int => $now)($handler);

            // Worker 1 starts before any cache entry exists
            $worker1(new Request('GET', 'https://shared-worker.example.com/a'), [])->wait();

            // Simulate a separate PHP worker process (empty in-process map) starting concurrently
            TlsCertificateMonitorMiddleware::resetThrottleCache();
            $worker2(new Request('GET', 'https://shared-worker.example.com/b'), [])->wait();

            self::assertCount(2, $deferredStats);

            // Worker 1 finishes first and wins the atomic FileStore::add() claim
            $deferredStats[0]();
            self::assertCount(1, $this->logs);

            // Simulate Worker 2's separate process finishing after Worker 1 without sharing in-process state
            TlsCertificateMonitorMiddleware::resetThrottleCache();
            $deferredStats[1]();
            self::assertCount(1, $this->logs);

            // Worker 2's next request must now hit its mirrored in-process throttle (no on_stats injected)
            $worker2(new Request('GET', 'https://shared-worker.example.com/c'), [])->wait();
            self::assertCount(3, $capturedOpts);
            self::assertArrayNotHasKey('on_stats', $capturedOpts[2]);
            self::assertCount(1, $this->logs);
        } finally {
            (new Filesystem())->deleteDirectory($cacheDir);
        }
    }

    public function testInProcessFallbackThrottlesWhenCacheIsUnavailableOrThrows(): void
    {
        $now          = strtotime('2026-11-25 12:00:00 UTC');
        $expiringCert = [
            'Subject'     => 'CN=fallback.example.com',
            'Issuer'      => 'CN=Partner CA',
            'Start date'  => 'Aug 27 12:00:00 2026 GMT',
            'Expire date' => 'Nov 27 12:00:00 2026 GMT',
        ];

        $handler = static function (RequestInterface $request, array $options) use ($expiringCert) {
            $response = new Response(200);
            if (isset($options['on_stats']) && \is_callable($options['on_stats'])) {
                ($options['on_stats'])(new TransferStats($request, $response, 0.05, null, [
                    'certinfo' => [$expiringCert],
                ]));
            }

            return new FulfilledPromise($response);
        };

        // 1. No cache service bound in container
        $bareApp = new Container();
        Container::setInstance($bareApp);
        Facade::setFacadeApplication($bareApp);
        Facade::clearResolvedInstance('cache');

        $mwNoCache = TlsCertificateMonitorMiddleware::factory([
            'warning_days'           => 6,
            'check_interval_seconds' => 21600,
        ], static fn (): int => $now)($handler);

        $mwNoCache(new Request('GET', 'https://fallback.example.com/1'), [])->wait();
        $mwNoCache(new Request('GET', 'https://fallback.example.com/2'), [])->wait();
        self::assertCount(1, $this->logs);

        // 2. Cache store throws on every operation -> still warns once and throttles in-process
        TlsCertificateMonitorMiddleware::resetThrottleCache();
        $brokenApp = new Container();
        $brokenApp->singleton('cache', static fn () => new class {
            public function store(?string $name = null): object
            {
                return new class {
                    public function get(string $key): mixed
                    {
                        throw new \RuntimeException('cache backend unavailable');
                    }

                    public function add(string $key, mixed $value, int $ttl): bool
                    {
                        throw new \RuntimeException('cache backend unavailable');
                    }
                };
            }
        });
        Container::setInstance($brokenApp);
        Facade::setFacadeApplication($brokenApp);
        Facade::clearResolvedInstance('cache');

        $mwBrokenCache = TlsCertificateMonitorMiddleware::factory([
            'warning_days'           => 6,
            'check_interval_seconds' => 21600,
        ], static fn (): int => $now)($handler);

        $mwBrokenCache(new Request('GET', 'https://fallback.example.com/3'), [])->wait();
        $mwBrokenCache(new Request('GET', 'https://fallback.example.com/4'), [])->wait();
        self::assertCount(2, $this->logs);

        // 3. Laravel null cache driver (NullStore::add() returns false without storing) -> must not suppress warnings
        TlsCertificateMonitorMiddleware::resetThrottleCache();
        $nullCacheApp = new Container();
        $nullCacheApp->singleton('config', static fn () => new Repository([
            'cache' => [
                'default' => 'null',
                'stores'  => [
                    'null' => ['driver' => 'null'],
                ],
            ],
        ]));
        $nullCacheApp->singleton('cache', static fn () => new CacheManager($nullCacheApp));
        Container::setInstance($nullCacheApp);
        Facade::setFacadeApplication($nullCacheApp);
        Facade::clearResolvedInstance('cache');

        $mwNullCache = TlsCertificateMonitorMiddleware::factory([
            'warning_days'           => 6,
            'check_interval_seconds' => 21600,
        ], static fn (): int => $now)($handler);

        $mwNullCache(new Request('GET', 'https://fallback.example.com/5'), [])->wait();
        $mwNullCache(new Request('GET', 'https://fallback.example.com/6'), [])->wait();
        self::assertCount(3, $this->logs);

        // 4. Custom non-persisting store whose add() returns false without throwing -> falls back to in-process throttle
        TlsCertificateMonitorMiddleware::resetThrottleCache();
        $nonPersistingApp = new Container();
        $nonPersistingApp->singleton('cache', static fn () => new class {
            public function store(?string $name = null): object
            {
                return new class {
                    public function get(string $key): mixed
                    {
                        return null;
                    }

                    public function add(string $key, mixed $value, int $ttl): bool
                    {
                        return false;
                    }
                };
            }
        });
        Container::setInstance($nonPersistingApp);
        Facade::setFacadeApplication($nonPersistingApp);
        Facade::clearResolvedInstance('cache');

        $mwNonPersisting = TlsCertificateMonitorMiddleware::factory([
            'warning_days'           => 6,
            'check_interval_seconds' => 21600,
        ], static fn (): int => $now)($handler);

        $mwNonPersisting(new Request('GET', 'https://fallback.example.com/7'), [])->wait();
        $mwNonPersisting(new Request('GET', 'https://fallback.example.com/8'), [])->wait();
        self::assertCount(4, $this->logs);
    }

    public function testAddReturnsFalseAndGetThrowsAllowsInspectionAndThrottlesInProcess(): void
    {
        $now          = strtotime('2026-11-25 12:00:00 UTC');
        $expiringCert = [
            'Subject'     => 'CN=outage.example.com',
            'Issuer'      => 'CN=Partner CA',
            'Start date'  => 'Aug 27 12:00:00 2026 GMT',
            'Expire date' => 'Nov 27 12:00:00 2026 GMT',
        ];

        $handler = static function (RequestInterface $request, array $options) use ($expiringCert) {
            $response = new Response(200);
            if (isset($options['on_stats']) && \is_callable($options['on_stats'])) {
                ($options['on_stats'])(new TransferStats($request, $response, 0.05, null, [
                    'certinfo' => [$expiringCert],
                ]));
            }

            return new FulfilledPromise($response);
        };

        $degradedApp = new Container();
        $degradedApp->singleton('cache', static fn () => new class {
            public function store(?string $name = null): object
            {
                return new class {
                    public function add(string $key, mixed $value, int $ttl): bool
                    {
                        return false;
                    }

                    public function get(string $key): mixed
                    {
                        throw new \RuntimeException('cache read timeout during outage');
                    }
                };
            }
        });
        Container::setInstance($degradedApp);
        Facade::setFacadeApplication($degradedApp);
        Facade::clearResolvedInstance('cache');

        $mw = TlsCertificateMonitorMiddleware::factory([
            'warning_days'           => 6,
            'check_interval_seconds' => 21600,
        ], static function () use (&$now): int {
            return $now;
        })($handler);

        // First request: add() returns false and get() throws -> must allow inspection & warn
        $mw(new Request('GET', 'https://outage.example.com/1'), [])->wait();
        self::assertCount(1, $this->logs);

        // Second request within the interval: throttled in-process
        $mw(new Request('GET', 'https://outage.example.com/2'), [])->wait();
        self::assertCount(1, $this->logs);

        // After the interval elapses: allows inspection again
        $now += 21601;
        $mw(new Request('GET', 'https://outage.example.com/3'), [])->wait();
        self::assertCount(2, $this->logs);
    }
}
