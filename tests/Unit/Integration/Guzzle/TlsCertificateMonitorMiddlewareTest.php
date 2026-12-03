<?php

declare(strict_types=1);

namespace AffordableMobiles\GServerlessSupportLaravel\Tests\Unit\Integration\Guzzle;

use AffordableMobiles\GServerlessSupportLaravel\Integration\Guzzle\TlsCertificateMonitorMiddleware;
use GuzzleHttp\Promise\FulfilledPromise;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\TransferStats;
use Illuminate\Cache\CacheManager;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;

/**
 * @internal
 *
 * @covers \AffordableMobiles\GServerlessSupportLaravel\Integration\Guzzle\TlsCertificateMonitorMiddleware
 */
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
}
