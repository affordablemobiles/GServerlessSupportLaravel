<?php

declare(strict_types=1);

namespace AffordableMobiles\GServerlessSupportLaravel\Tests\Unit\Http\Auth;

use AffordableMobiles\GServerlessSupportLaravel\Auth\Token\Middleware\AuthTokenMiddleware as LegacyAuthTokenMiddleware;
use AffordableMobiles\GServerlessSupportLaravel\Http\Auth\Contracts\RequestAuthenticatorInterface;
use AffordableMobiles\GServerlessSupportLaravel\Http\Auth\Exceptions\SigningException;
use AffordableMobiles\GServerlessSupportLaravel\Http\Auth\Exceptions\TokenExchangeException;
use AffordableMobiles\GServerlessSupportLaravel\Http\Auth\OutboundAuth;
use AffordableMobiles\GServerlessSupportLaravel\Http\Auth\Strategies\GoogleOAuth2Authenticator;
use AffordableMobiles\GServerlessSupportLaravel\Http\Auth\Strategies\OAuth2RefreshTokenAuthenticator;
use AffordableMobiles\GServerlessSupportLaravel\Http\Auth\TokenCache;
use AffordableMobiles\GServerlessSupportLaravel\Http\HttpClientServiceProvider;
use AffordableMobiles\GServerlessSupportLaravel\Http\Middleware\AuthTokenMiddleware;
use AffordableMobiles\GServerlessSupportLaravel\Http\Telemetry\OutboundHttpTelemetryListener;
use AffordableMobiles\GServerlessSupportLaravel\Integration\JWT\Signer\IAMSigner as LegacyIAMSigner;
use AffordableMobiles\GServerlessSupportLaravel\Security\Signers\IAMSigner;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ClientException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\FulfilledPromise;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\FileStore;
use Illuminate\Cache\Repository as CacheRepository;
use Illuminate\Config\Repository as ConfigRepository;
use Illuminate\Container\Container;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Events\Dispatcher;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Exceptions\Handler;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;

/**
 * @internal
 */
#[CoversClass(TokenCache::class)]
#[CoversClass(AuthTokenMiddleware::class)]
#[CoversClass(GoogleOAuth2Authenticator::class)]
#[CoversClass(OAuth2RefreshTokenAuthenticator::class)]
#[CoversClass(HttpClientServiceProvider::class)]
final class CopilotFixesAndCompatibilityTest extends TestCase
{
    protected function tearDown(): void
    {
        OutboundAuth::clearRequestMap();
        Facade::clearResolvedInstances();
        Container::setInstance(null);
        parent::tearDown();
    }

    /**
     * r4787703103: Preserve nested credential data in cache key fingerprints, handle cycles, and reject excessive depth.
     */
    public function testTokenCachePreservesDeepNestedCredentialIdentityAndHandlesCycles(): void
    {
        $keyA = TokenCache::key([
            'driver'             => 'client_credentials',
            'extra_token_params' => ['a' => ['b' => ['c' => ['d' => ['e' => ['tenant' => 'tenant-alpha']]]]]],
        ]);
        $keyB = TokenCache::key([
            'driver'             => 'client_credentials',
            'extra_token_params' => ['a' => ['b' => ['c' => ['d' => ['e' => ['tenant' => 'tenant-beta']]]]]],
        ]);
        $keyASame = TokenCache::key([
            'extra_token_params' => ['a' => ['b' => ['c' => ['d' => ['e' => ['tenant' => 'tenant-alpha']]]]]],
            'driver'             => 'client_credentials',
        ]);

        self::assertNotSame($keyA, $keyB);
        self::assertSame($keyA, $keyASame);

        // Circular object references must not cause infinite recursion
        $objA     = new \stdClass();
        $objB     = new \stdClass();
        $objA->b  = $objB;
        $objB->a  = $objA;
        $cycleKey = TokenCache::key(['cyclic' => $objA]);
        self::assertStringStartsWith('outbound_token_', $cycleKey);

        // Exceeding MAX_KEY_DEPTH must throw instead of silently collapsing arrays (including inside objects)
        $deep = 'leaf';
        for ($i = 0; $i <= TokenCache::MAX_KEY_DEPTH + 2; ++$i) {
            $deep = ['nested' => $deep];
        }

        $wrapper       = new \stdClass();
        $wrapper->deep = $deep;

        $thrownForObject = false;

        try {
            TokenCache::key(['wrapper' => $wrapper]);
        } catch (\InvalidArgumentException) {
            $thrownForObject = true;
        }
        self::assertTrue($thrownForObject, 'Over-deep array inside an object must throw InvalidArgumentException.');

        $this->expectException(\InvalidArgumentException::class);
        TokenCache::key(['too_deep' => $deep]);
    }

    /**
     * r4787703222: Keep refresh-token lock for the full exchange budget on distributed LockProvider and use flock on FileStore.
     */
    public function testRefreshTokenLockCoversFullExchangeTimeoutBudgetAndFileStoreUsesFlock(): void
    {
        Facade::clearResolvedInstances();
        $app = new Container();
        Container::setInstance($app);
        Facade::setFacadeApplication($app);

        $acquiredLeases = [];

        $spyStore = new class($acquiredLeases) extends ArrayStore implements LockProvider {
            /** @var array<int,int> */
            private array $leases;

            /**
             * @param array<int,int> $leases
             */
            public function __construct(array &$leases)
            {
                parent::__construct();
                $this->leases = &$leases;
            }

            public function lock($name, $seconds = 0, $owner = null): Lock
            {
                $this->leases[] = (int) $seconds;

                return parent::lock($name, $seconds, $owner);
            }
        };

        $cacheRepo = new CacheRepository($spyStore);
        $app->instance('cache', new class($cacheRepo) {
            public function __construct(private readonly CacheRepository $repo) {}

            public function store(?string $name = null): CacheRepository
            {
                return $this->repo;
            }
        });

        $events  = new Dispatcher($app);
        $factory = new HttpFactory($events);
        $app->instance('events', $events);
        $app->instance(HttpFactory::class, $factory);
        $app->instance('config', new ConfigRepository([
            'gserverlesssupport' => [
                'system_cache_path' => sys_get_temp_dir().'/gss_lock_test_'.getmypid(),
                'http'              => [
                    'retry'     => ['enabled' => false],
                    'auth'      => ['enabled' => false],
                    'telemetry' => ['enabled' => false],
                ],
            ],
        ]));

        Http::fake([
            'https://auth.example.com/token' => Http::response([
                'access_token'  => 'fresh-access-token',
                'refresh_token' => 'rotated-refresh-token',
                'expires_in'    => 3600,
            ], 200),
        ]);

        // Configure a 45-second timeout (exceeding the old hardcoded 15-second lease)
        $auth = new OAuth2RefreshTokenAuthenticator(
            tokenUrl: 'https://auth.example.com/token',
            clientId: 'cid',
            clientSecret: 'csec',
            refreshToken: 'initial-refresh-token',
            tokenClientOptions: [
                'timeout'       => 45,
                'retry_enabled' => false,
            ],
        );

        $authed = $auth->authenticate(new Request('GET', 'https://api.example.com/resource'));
        self::assertSame('Bearer fresh-access-token', $authed->getHeaderLine('Authorization'));
        self::assertNotEmpty($acquiredLeases);
        // Must cover full 45s timeout + safety margin (>= 60s), never hardcoded 15s
        self::assertGreaterThanOrEqual(60, $acquiredLeases[0]);

        // Verify global http.options.timeout & http.retry.options.give_up_after_secs also expand distributed lock lease
        $app->instance('config', new ConfigRepository([
            'gserverlesssupport' => [
                'http' => [
                    'options' => ['timeout' => 50],
                    'retry'   => [
                        'enabled' => true,
                        'options' => ['give_up_after_secs' => 90],
                    ],
                ],
            ],
        ]));
        $acquiredLeases = [];
        Http::fake([
            'https://auth.example.com/token-global' => Http::response([
                'access_token' => 'global-budget-token',
                'expires_in'   => 3600,
            ], 200),
        ]);
        $globalAuth = new OAuth2RefreshTokenAuthenticator(
            tokenUrl: 'https://auth.example.com/token-global',
            clientId: 'cid-global',
            clientSecret: 'csec-global',
            refreshToken: 'rt-global',
        );
        $globalAuth->authenticate(new Request('GET', 'https://api.example.com/global'));
        self::assertNotEmpty($acquiredLeases);
        // 90s give_up_after_secs + 50s per-attempt timeout + 15s safety margin = 155s
        self::assertGreaterThanOrEqual(155, $acquiredLeases[0]);

        // Verify FileStore uses kernel flock rather than an expiring FileLock
        $tmpDir    = sys_get_temp_dir().'/gss_filestore_lock_'.uniqid('', true);
        $fileStore = new class(new Filesystem(), $tmpDir) extends FileStore {
            public bool $fileLockCalled = false;

            public function lock($name, $seconds = 0, $owner = null): Lock
            {
                $this->fileLockCalled = true;

                return parent::lock($name, $seconds, $owner);
            }
        };
        $fileRepo = new CacheRepository($fileStore);
        $app->instance('cache', new class($fileRepo) {
            public function __construct(private readonly CacheRepository $repo) {}

            public function store(?string $name = null): CacheRepository
            {
                return $this->repo;
            }
        });
        Cache::clearResolvedInstances();

        $result = TokenCache::synchronize('file-lock-key', static fn (): string => 'locked-ok');
        self::assertSame('locked-ok', $result);
        self::assertFalse($fileStore->fileLockCalled, 'FileStore must use kernel flock rather than expiring FileLock.');
    }

    /**
     * r4585540124: First report of SigningException / TokenExchangeException must reach Error Reporting
     * (never suppressed by pre-marking), while subsequent duplicate or wrapped reports are deduplicated.
     */
    public function testAuthExceptionFirstReportReachesHandlerAndDeduplicatesSubsequentAndWrappedReports(): void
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

        $reported = [];
        $handler  = new Handler($app);
        $handler->reportable(static function (\Throwable $e) use (&$reported): bool {
            $reported[] = $e;

            return false;
        });

        $events  = new Dispatcher($app);
        $factory = new HttpFactory($events);

        $app->instance('config', new ConfigRepository([
            'gserverlesssupport' => [
                'http' => [
                    'retry'       => ['enabled' => false],
                    'auth'        => ['enabled' => true],
                    'tls_monitor' => ['enabled' => false],
                    'telemetry'   => ['enabled' => true],
                ],
            ],
        ]));
        $app->instance('events', $events);
        $app->instance(HttpFactory::class, $factory);
        $app->instance(ExceptionHandler::class, $handler);

        $provider = new HttpClientServiceProvider($app);
        $provider->boot($events);

        $middleware = new AuthTokenMiddleware();
        $invocable  = $middleware(static fn (RequestInterface $req, array $opts) => new FulfilledPromise(new Response(200)));

        // 1. Standalone SigningException MUST be reported on first occurrence
        $signingAuth = new class implements RequestAuthenticatorInterface {
            public function authenticate(RequestInterface $request, array &$options = []): RequestInterface
            {
                throw new SigningException('KMS key unavailable');
            }
        };

        $caughtSigning = null;

        try {
            $invocable(new Request('GET', 'https://api.example.com/sign'), ['outbound_auth' => $signingAuth]);
            self::fail('Expected SigningException');
        } catch (SigningException $e) {
            $caughtSigning = $e;
        }

        self::assertCount(1, $reported, 'Standalone SigningException must reach Error Reporting on first report.');
        self::assertSame($caughtSigning, $reported[0]);

        // Re-reporting the same instance or wrapping it in a domain exception must be deduplicated
        $handler->report($caughtSigning);
        $handler->report(new \RuntimeException('Wrapped auth error', 0, $caughtSigning));
        self::assertCount(1, $reported);

        // 2. TokenExchangeException wrapping an already-reported ConnectionException must NOT double-report
        $connEx = new ConnectionException('Token endpoint connection timed out');
        OutboundHttpTelemetryListener::markReported($connEx);

        $connFailAuth = new class($connEx) implements RequestAuthenticatorInterface {
            public function __construct(private readonly ConnectionException $cause) {}

            public function authenticate(RequestInterface $request, array &$options = []): RequestInterface
            {
                throw new TokenExchangeException('Token exchange failed', previous: $this->cause);
            }
        };

        $caughtConnAuth = null;

        try {
            $invocable(new Request('GET', 'https://api.example.com/conn'), ['outbound_auth' => $connFailAuth]);
            self::fail('Expected TokenExchangeException');
        } catch (TokenExchangeException $e) {
            $caughtConnAuth = $e;
        }

        $handler->report($caughtConnAuth);
        self::assertCount(1, $reported, 'TokenExchangeException with already-reported cause must not double-report.');

        // 3. If report() throws, exception must NOT be marked as reported
        $throwingHandler = new class($app) extends Handler {
            public function report(\Throwable $e): void
            {
                throw new \RuntimeException('Reporting transport down');
            }
        };
        $app->instance(ExceptionHandler::class, $throwingHandler);

        $unreportedSigning = new SigningException('Second signing failure');
        $failingAuth2      = new class($unreportedSigning) implements RequestAuthenticatorInterface {
            public function __construct(private readonly SigningException $ex) {}

            public function authenticate(RequestInterface $request, array &$options = []): RequestInterface
            {
                throw $this->ex;
            }
        };

        try {
            $invocable(new Request('GET', 'https://api.example.com/sign2'), ['outbound_auth' => $failingAuth2]);
            self::fail('Expected reporting failure');
        } catch (\RuntimeException) {
            // Expected from throwingHandler
        }

        self::assertFalse(
            OutboundHttpTelemetryListener::wasReported($unreportedSigning),
            'Exception must not be marked reported when report() fails.'
        );
    }

    /**
     * r4336892628 & r4787703358:
     * - Cross-origin redirects strip explicit outbound_auth, auth, mTLS options, and injected headers (even on bounce-back).
     * - Reusing a PendingRequest created with withOutboundAuth() across two independent origins resets scope per send.
     */
    public function testCrossOriginRedirectStripsExplicitAuthWhileReusedPendingRequestResetsScope(): void
    {
        Facade::clearResolvedInstances();
        $app = new Container();
        Container::setInstance($app);
        Facade::setFacadeApplication($app);

        $events  = new Dispatcher($app);
        $factory = new HttpFactory($events);
        $app->instance('events', $events);
        $app->instance(HttpFactory::class, $factory);
        $app->instance('config', new ConfigRepository([
            'gserverlesssupport' => [
                'http' => [
                    'retry'       => ['enabled' => false],
                    'auth'        => ['enabled' => true],
                    'tls_monitor' => ['enabled' => false],
                    'telemetry'   => ['enabled' => false],
                ],
            ],
        ]));

        $provider = new HttpClientServiceProvider($app);
        $provider->boot($events);

        // 1. Reusing a single PendingRequest created via Http::withOutboundAuth() across two distinct origins
        $recorded = [];
        Http::fake(static function (\Illuminate\Http\Client\Request $request) use (&$recorded) {
            $recorded[] = [
                'url'     => $request->url(),
                'api_key' => $request->header('X-API-Key')[0] ?? null,
            ];

            return Http::response('ok', 200);
        });

        $reusedClient = Http::withOutboundAuth(OutboundAuth::apiKey('shared-secret', 'X-API-Key'));
        $reusedClient->get('https://origin-a.example.com/first');
        $reusedClient->get('https://origin-b.example.com/second');

        self::assertCount(2, $recorded);
        self::assertSame('shared-secret', $recorded[0]['api_key']);
        self::assertSame('shared-secret', $recorded[1]['api_key'], 'Second independent origin on reused PendingRequest must retain auth.');

        // 2. Real Guzzle RedirectMiddleware cross-origin redirect + bounce-back must strip explicit auth & mTLS
        $capturedHops = [];
        $mock         = new MockHandler([
            new Response(302, ['Location' => 'https://untrusted.example.org/landing']),
            new Response(302, ['Location' => 'https://origin-a.example.com/bounced-back']),
            new Response(200, [], 'final'),
            new Response(200, [], 'fresh-top-level'),
        ]);

        $observerHandler = static function (RequestInterface $request, array $options) use ($mock, &$capturedHops) {
            $capturedHops[] = [
                'uri'           => (string) $request->getUri(),
                'api_key'       => $request->getHeaderLine('X-API-Key'),
                'outbound_auth' => $options['outbound_auth'] ?? null,
                'cert'          => $options['cert']          ?? null,
            ];

            return $mock($request, $options);
        };

        $stack = HandlerStack::create($observerHandler);
        $stack->push(AuthTokenMiddleware::factory(), 'auth_token');
        $guzzle = new Client(['handler' => $stack]);

        $auth = OutboundAuth::apiKey('top-secret', 'X-API-Key');
        $resp = $guzzle->get('https://origin-a.example.com/start', [
            'outbound_auth' => $auth,
            'cert'          => '/tmp/fake-cert.pem',
        ]);
        self::assertSame(200, $resp->getStatusCode());

        // Subsequent fresh top-level request with the same $auth object to untrusted.example.org MUST authenticate normally
        $resp2 = $guzzle->get('https://untrusted.example.org/direct', [
            'outbound_auth' => $auth,
        ]);
        self::assertSame(200, $resp2->getStatusCode());

        self::assertCount(4, $capturedHops);
        // Hop 1 (origin-a): authenticated with cert
        self::assertSame('top-secret', $capturedHops[0]['api_key']);
        self::assertSame('/tmp/fake-cert.pem', $capturedHops[0]['cert']);
        // Hop 2 (cross-origin redirect to untrusted.example.org): auth & cert stripped
        self::assertSame('', $capturedHops[1]['api_key']);
        self::assertNull($capturedHops[1]['outbound_auth']);
        self::assertNull($capturedHops[1]['cert']);
        // Hop 3 (bounce-back redirect to origin-a): remains tainted & stripped
        self::assertSame('', $capturedHops[2]['api_key']);
        self::assertNull($capturedHops[2]['outbound_auth']);
        // Call 4 (new top-level request): scope was reset cleanly so auth is injected again
        self::assertSame('top-secret', $capturedHops[3]['api_key']);
    }

    /**
     * r4585540199: GoogleOAuth2Authenticator must honour `expires_in` from GCECredentials::fetchAuthToken().
     */
    public function testGoogleOAuth2AuthenticatorHonoursMetadataExpiresInLifetime(): void
    {
        Facade::clearResolvedInstances();
        $app = new Container();
        Container::setInstance($app);
        Facade::setFacadeApplication($app);

        $recordedTtls = [];
        $spyStore     = new class($recordedTtls) extends ArrayStore {
            /** @var array<string,int> */
            private array $ttls;

            /**
             * @param array<string,int> $ttls
             */
            public function __construct(array &$ttls)
            {
                parent::__construct();
                $this->ttls = &$ttls;
            }

            public function put($key, $value, $seconds): bool
            {
                $this->ttls[$key] = (int) $seconds;

                return parent::put($key, $value, $seconds);
            }
        };

        $cacheRepo = new CacheRepository($spyStore);
        $app->instance('cache', new class($cacheRepo) {
            public function __construct(private readonly CacheRepository $repo) {}

            public function store(?string $name = null): CacheRepository
            {
                return $this->repo;
            }
        });

        // 1. Metadata returns token with 240s remaining -> cached for 240 - 120 = 120s (NOT 3,480s)
        $calls = 0;
        $auth  = new GoogleOAuth2Authenticator(static function () use (&$calls): array {
            ++$calls;

            return [
                'access_token' => 'meta-token-short-'.$calls,
                'expires_in'   => 240,
            ];
        });

        $req1 = $auth->authenticate(new Request('GET', 'https://storage.googleapis.com/bucket'));
        self::assertSame('Bearer meta-token-short-1', $req1->getHeaderLine('Authorization'));
        self::assertSame(120, $recordedTtls[GoogleOAuth2Authenticator::CACHE_KEY] ?? null);

        // 2. Metadata returns token with 90s remaining (<= 120s buffer) -> NOT cached, subsequent call re-fetches
        $auth->invalidateToken();
        $shortCalls = 0;
        $shortAuth  = new GoogleOAuth2Authenticator(static function () use (&$shortCalls): array {
            ++$shortCalls;

            return [
                'access_token' => 'expiring-token-'.$shortCalls,
                'expires_in'   => 90,
            ];
        });

        $r1 = $shortAuth->authenticate(new Request('GET', 'https://storage.googleapis.com/a'));
        $r2 = $shortAuth->authenticate(new Request('GET', 'https://storage.googleapis.com/b'));
        self::assertSame('Bearer expiring-token-1', $r1->getHeaderLine('Authorization'));
        self::assertSame('Bearer expiring-token-2', $r2->getHeaderLine('Authorization'));
        self::assertSame(2, $shortCalls);
    }

    public function testLegacyConfigMergedBehindHttpAuthHostsAndDeprecatedShimsWork(): void
    {
        Facade::clearResolvedInstances();
        $app = new Container();
        Container::setInstance($app);
        Facade::setFacadeApplication($app);

        $app->instance('config', new ConfigRepository([
            'auth' => [
                'middleware' => [
                    'audience' => [
                        'legacy-only.example.com' => ['driver' => 'api_key', 'key' => 'from-legacy', 'name' => 'X-API-Key'],
                        'shared.example.com'      => ['driver' => 'api_key', 'key' => 'legacy-loses', 'name' => 'X-API-Key'],
                    ],
                ],
            ],
            'gserverlesssupport' => [
                'auth' => [
                    'middleware' => ['audience_map_location' => 'auth.middleware.audience'],
                ],
                'http' => [
                    'auth' => [
                        'hosts' => [
                            'shared.example.com'   => ['driver' => 'api_key', 'key' => 'new-wins', 'name' => 'X-API-Key'],
                            'new-only.example.com' => ['driver' => 'api_key', 'key' => 'from-new', 'name' => 'X-API-Key'],
                        ],
                    ],
                ],
            ],
        ]));

        // Verify both canonical and legacy @deprecated shims resolve merged config identically
        $middleware = LegacyAuthTokenMiddleware::factory();
        self::assertInstanceOf(AuthTokenMiddleware::class, $middleware);
        self::assertInstanceOf(LegacyAuthTokenMiddleware::class, $middleware);

        $captured = [];
        $handler  = static function (RequestInterface $req, array $opts) use (&$captured) {
            $captured[$req->getUri()->getHost()] = $req->getHeaderLine('X-API-Key');

            return new FulfilledPromise(new Response(200));
        };
        $invocable = $middleware($handler);

        $invocable(new Request('GET', 'https://legacy-only.example.com/a'), [])->wait();
        $invocable(new Request('GET', 'https://shared.example.com/b'), [])->wait();
        $invocable(new Request('GET', 'https://new-only.example.com/c'), [])->wait();

        self::assertSame('from-legacy', $captured['legacy-only.example.com']);
        self::assertSame('new-wins', $captured['shared.example.com']);
        self::assertSame('from-new', $captured['new-only.example.com']);

        // Verify @deprecated IAMSigner shim extends Security\Signers\IAMSigner
        $legacySigner = new LegacyIAMSigner('sa@example.iam.gserviceaccount.com');
        self::assertInstanceOf(IAMSigner::class, $legacySigner);
        self::assertInstanceOf(LegacyIAMSigner::class, $legacySigner);
    }

    public function testBadResponse401RetryClearsRedirectScopeAndStripsMtlsPassphrasesOnCrossOriginRedirect(): void
    {
        Facade::clearResolvedInstances();
        $app = new Container();
        Container::setInstance($app);
        Facade::setFacadeApplication($app);
        $app->instance('config', new ConfigRepository([
            'gserverlesssupport' => ['http' => ['telemetry' => ['enabled' => false]]],
        ]));

        // 1. Cross-origin redirect must also strip CURLOPT_SSLCERTPASSWD / CURLOPT_KEYPASSWD
        $capturedCurl = [];
        $mock         = new MockHandler([
            new Response(302, ['Location' => 'https://other-origin.example.org/landing']),
            new Response(200, [], 'done'),
        ]);
        $observer = static function (RequestInterface $request, array $options) use ($mock, &$capturedCurl) {
            $capturedCurl[] = $options['curl'] ?? [];

            return $mock($request, $options);
        };
        $stack = HandlerStack::create($observer);
        $stack->push(AuthTokenMiddleware::factory(), 'auth_token');
        $guzzle = new Client(['handler' => $stack]);

        $curlOpts = [];
        if (\defined('CURLOPT_SSLCERT_BLOB')) {
            $curlOpts[CURLOPT_SSLCERT_BLOB] = 'cert-pem';
        }
        if (\defined('CURLOPT_SSLCERTPASSWD')) {
            $curlOpts[CURLOPT_SSLCERTPASSWD] = 'cert-secret';
        }
        if (\defined('CURLOPT_KEYPASSWD')) {
            $curlOpts[CURLOPT_KEYPASSWD] = 'key-secret';
        }

        $guzzle->get('https://origin-a.example.com/start', [
            'outbound_auth' => OutboundAuth::apiKey('secret-k', 'X-API-Key'),
            'curl'          => $curlOpts,
        ]);

        self::assertCount(2, $capturedCurl);
        if (\defined('CURLOPT_SSLCERTPASSWD')) {
            self::assertArrayNotHasKey(CURLOPT_SSLCERTPASSWD, $capturedCurl[1]);
        }
        if (\defined('CURLOPT_KEYPASSWD')) {
            self::assertArrayNotHasKey(CURLOPT_KEYPASSWD, $capturedCurl[1]);
        }

        // 2. BadResponseException (rejected 401 promise) retry must clear redirect scope so subsequent request to another origin keeps auth
        $calls           = 0;
        $seenAuthHeaders = [];
        $rejectingInner  = static function (RequestInterface $request, array $options) use (&$calls, &$seenAuthHeaders) {
            ++$calls;
            $seenAuthHeaders[] = $request->getHeaderLine('Authorization');

            if (1 === $calls) {
                return Create::rejectionFor(
                    new ClientException('Unauthorized', $request, new Response(401, [], 'expired'))
                );
            }

            return new FulfilledPromise(new Response(200, [], 'ok-'.$calls));
        };
        $retryStack = HandlerStack::create($rejectingInner);
        $retryStack->push(AuthTokenMiddleware::factory(), 'auth_token');
        $retryClient = new Client(['handler' => $retryStack]);

        $tokenSeq = 0;
        $oauth    = new GoogleOAuth2Authenticator(static function () use (&$tokenSeq): array {
            ++$tokenSeq;

            return ['access_token' => 'tok-'.$tokenSeq, 'expires_in' => 3600];
        });

        $r1 = $retryClient->get('https://origin-a.example.com/protected', ['outbound_auth' => $oauth]);
        self::assertSame(200, $r1->getStatusCode());

        // Independent top-level request with the same $oauth object to a different origin must still authenticate
        $r2 = $retryClient->get('https://origin-b.example.com/other', ['outbound_auth' => $oauth]);
        self::assertSame(200, $r2->getStatusCode());

        self::assertSame(['Bearer tok-1', 'Bearer tok-2', 'Bearer tok-3'], $seenAuthHeaders);
    }
}
