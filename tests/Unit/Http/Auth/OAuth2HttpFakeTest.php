<?php

declare(strict_types=1);

namespace AffordableMobiles\GServerlessSupportLaravel\Tests\Unit\Http\Auth;

use AffordableMobiles\GServerlessSupportLaravel\Http\Auth\Exceptions\InvalidClientCredentialsException;
use AffordableMobiles\GServerlessSupportLaravel\Http\Auth\Exceptions\SigningException;
use AffordableMobiles\GServerlessSupportLaravel\Http\Auth\Exceptions\TokenExchangeException;
use AffordableMobiles\GServerlessSupportLaravel\Http\Auth\Strategies\OAuth2ClientCredentialsAuthenticator;
use AffordableMobiles\GServerlessSupportLaravel\Http\Auth\Strategies\OAuth2JwtBearerAuthenticator;
use AffordableMobiles\GServerlessSupportLaravel\Http\HttpClientServiceProvider;
use AffordableMobiles\GServerlessSupportLaravel\Http\Telemetry\Exceptions\UpstreamClientException;
use AffordableMobiles\GServerlessSupportLaravel\Security\Signers\IAMSigner;
use GuzzleHttp\Psr7\Request;
use Illuminate\Cache\CacheManager;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Events\Dispatcher;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request as LaravelRequest;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 *
 * @covers \AffordableMobiles\GServerlessSupportLaravel\Http\Auth\Strategies\AbstractOAuth2Authenticator
 */
final class OAuth2HttpFakeTest extends TestCase
{
    private Container $app;
    private Factory $httpFactory;
    private Dispatcher $events;

    protected function setUp(): void
    {
        parent::setUp();

        Facade::clearResolvedInstances();

        $this->app = new Container();
        Container::setInstance($this->app);
        Facade::setFacadeApplication($this->app);

        $this->events = new Dispatcher($this->app);
        $this->app->singleton('events', fn () => $this->events);

        $this->httpFactory = new Factory($this->events);
        $this->app->singleton('http.client.factory', fn () => $this->httpFactory);
        $this->app->alias('http.client.factory', Factory::class);

        $this->app->singleton('cache', fn () => new CacheManager($this->app));
        $this->app->singleton('config', static fn () => new Repository([
            'cache' => [
                'default' => 'array',
                'stores'  => ['array' => ['driver' => 'array']],
            ],
            'gserverlesssupport' => [
                'http' => [
                    'retry'     => ['enabled' => false],
                    'auth'      => ['enabled' => true],
                    'telemetry' => ['enabled' => false],
                ],
            ],
        ]));
    }

    public function testHttpFakeInterceptsTokenRequestAutomaticallyAndSendsFormUrlEncodedContentType(): void
    {
        $capturedContentType = null;
        $capturedAuthHeader  = null;

        Http::fake([
            'https://auth.example.com/oauth/token' => static function (LaravelRequest $request) use (&$capturedContentType, &$capturedAuthHeader) {
                $capturedContentType = $request->header('Content-Type')[0]  ?? null;
                $capturedAuthHeader  = $request->header('Authorization')[0] ?? null;

                return Http::response([
                    'access_token' => 'faked_token_abc_123',
                    'expires_in'   => 3600,
                ], 200);
            },
        ]);

        $authenticator = new OAuth2ClientCredentialsAuthenticator(
            tokenUrl: 'https://auth.example.com/oauth/token',
            clientId: 'client:id+val',
            clientSecret: 'secret:val+1',
        );

        $request       = new Request('GET', 'https://api.example.com/orders');
        $authenticated = $authenticator->authenticate($request);

        self::assertSame('Bearer faked_token_abc_123', $authenticated->getHeaderLine('Authorization'));
        self::assertSame('application/x-www-form-urlencoded', $capturedContentType);
        self::assertSame('Basic '.base64_encode(urlencode('client:id+val').':'.urlencode('secret:val+1')), $capturedAuthHeader);
    }

    public function testHttpFake401ThrowsInvalidClientCredentialsException(): void
    {
        Http::fake([
            'https://auth.example.com/oauth/token' => Http::response([
                'error'             => 'invalid_client',
                'error_description' => 'Client authentication failed',
            ], 401),
        ]);

        $authenticator = new OAuth2ClientCredentialsAuthenticator(
            tokenUrl: 'https://auth.example.com/oauth/token',
            clientId: 'bad_client',
            clientSecret: 'bad_secret',
        );

        $this->expectException(InvalidClientCredentialsException::class);
        $this->expectExceptionMessage('Client authentication failed');

        $request = new Request('GET', 'https://api.example.com/orders');
        $authenticator->authenticate($request);
    }

    public function testHttpFake500ThrowsTokenExchangeException(): void
    {
        Http::fake([
            'https://auth.example.com/oauth/token' => Http::response([
                'error' => 'server_error',
            ], 500),
        ]);

        $authenticator = new OAuth2ClientCredentialsAuthenticator(
            tokenUrl: 'https://auth.example.com/oauth/token',
            clientId: 'client_val',
            clientSecret: 'secret_val',
        );

        $this->expectException(TokenExchangeException::class);
        $this->expectExceptionMessage('[auth.example.com] POST -> 500');

        $request = new Request('GET', 'https://api.example.com/orders');
        $authenticator->authenticate($request);
    }

    public function testJwtBearerWithOpenSslPrivateKeySignsAssertionAndThrowsOnEmptyKey(): void
    {
        Http::fake([
            'https://auth.example.com/oauth/token' => Http::response([
                'access_token' => 'jwt_faked_token_999',
                'expires_in'   => 3600,
            ], 200),
        ]);

        $keyResource = openssl_pkey_new([
            'private_key_bits' => 2048,
            'private_key_type' => OPENSSL_KEYTYPE_RSA,
        ]);
        self::assertNotFalse($keyResource);
        $pem = '';
        openssl_pkey_export($keyResource, $pem);

        $authenticator = new OAuth2JwtBearerAuthenticator(
            tokenUrl: 'https://auth.example.com/oauth/token',
            signer: [
                'driver'      => 'openssl',
                'private_key' => $pem,
            ],
            claims: [
                'iss' => 'test-issuer',
                'sub' => 'test-subject',
                'aud' => 'https://auth.example.com/oauth/token',
            ],
        );

        $request       = new Request('GET', 'https://api.example.com/resource');
        $authenticated = $authenticator->authenticate($request);

        self::assertSame('Bearer jwt_faked_token_999', $authenticated->getHeaderLine('Authorization'));

        $emptyKeyAuthenticator = new OAuth2JwtBearerAuthenticator(
            tokenUrl: 'https://auth.example.com/oauth/token',
            signer: [
                'driver'      => 'openssl',
                'private_key' => '',
            ],
            claims: [
                'iss' => 'test-issuer',
            ],
        );

        $this->expectException(SigningException::class);
        $emptyKeyAuthenticator->authenticate(new Request('GET', 'https://api.example.com/resource'));
    }

    public function testIamSignerRoutesThroughHttpClientAndSupportsHttpFake(): void
    {
        Http::fake([
            'https://iamcredentials.googleapis.com/*' => Http::response([
                'keyId'      => 'discovered-kid-123',
                'signedBlob' => base64_encode('raw-iam-signature-bytes'),
            ], 200),
            'https://auth.example.com/oauth/token' => Http::response([
                'access_token' => 'iam_jwt_access_token',
                'expires_in'   => 3600,
            ], 200),
        ]);

        // 1. Auto-discovery when kid is omitted
        $signer = new IAMSigner(
            serviceAccountEmail: 'signer@example.iam.gserviceaccount.com',
            accessTokenResolver: static fn (): string => 'test-adc-access-token',
        );

        $authenticator = new OAuth2JwtBearerAuthenticator(
            tokenUrl: 'https://auth.example.com/oauth/token',
            signer: $signer,
            claims: [
                'iss' => 'signer@example.iam.gserviceaccount.com',
            ],
        );

        $request       = new Request('GET', 'https://api.example.com/orders');
        $authenticated = $authenticator->authenticate($request);

        self::assertSame('Bearer iam_jwt_access_token', $authenticated->getHeaderLine('Authorization'));
        self::assertSame('discovered-kid-123', $signer->getKid());

        // 2. Explicit kid takes precedence over discovered kid
        $explicitSigner = new IAMSigner(
            serviceAccountEmail: 'signer@example.iam.gserviceaccount.com',
            kid: 'preconfigured-kid',
            accessTokenResolver: 'test-adc-access-token',
        );
        self::assertSame('preconfigured-kid', $explicitSigner->getKid());
    }

    public function testAutomatic401TokenRefreshRetryProducesZeroTelemetryExceptionsWhenRetrySucceedsAndReportsTerminal401(): void
    {
        $this->app->singleton('config', static fn () => new Repository([
            'cache' => [
                'default' => 'array',
                'stores'  => ['array' => ['driver' => 'array']],
            ],
            'gserverlesssupport' => [
                'http' => [
                    'retry'     => ['enabled' => false],
                    'auth'      => ['enabled' => true],
                    'telemetry' => [
                        'enabled'    => true,
                        'report_5xx' => true,
                        'report_4xx' => [401, 403, 429],
                    ],
                ],
            ],
        ]));

        $reportedExceptions = [];
        $this->app->singleton(ExceptionHandler::class, static function () use (&$reportedExceptions) {
            return new class($reportedExceptions) implements ExceptionHandler {
                public function __construct(private array &$reported) {}

                public function report(\Throwable $e): void
                {
                    $this->reported[] = $e;
                }

                public function shouldReport(\Throwable $e): bool
                {
                    return true;
                }

                public function render($request, \Throwable $e)
                {
                    return null;
                }

                public function renderForConsole($output, \Throwable $e): void {}
            };
        });

        $provider = new HttpClientServiceProvider($this->app);
        $provider->boot($this->events);

        $tokenAttempt          = 0;
        $resourceAttempt       = 0;
        $leakedInternalHeaders = [];

        Http::fake(static function (LaravelRequest $request) use (&$tokenAttempt, &$resourceAttempt, &$leakedInternalHeaders) {
            if ($request->hasHeader('X-GServerless-Retryable-Auth')) {
                $leakedInternalHeaders[] = $request->url();
            }

            if (str_contains($request->url(), 'oauth/token')) {
                ++$tokenAttempt;

                return Http::response([
                    'access_token' => 'token-attempt-'.$tokenAttempt,
                    'expires_in'   => 3600,
                ], 200);
            }

            if (str_contains($request->url(), '/always-unauthorized')) {
                return Http::response(['error' => 'still_revoked'], 401);
            }

            ++$resourceAttempt;
            if (1 === $resourceAttempt) {
                return Http::response(['error' => 'token_revoked'], 401);
            }

            return Http::response(['status' => 'ok'], 200);
        });

        $auth = new OAuth2ClientCredentialsAuthenticator(
            tokenUrl: 'https://auth.example.com/oauth/token',
            clientId: 'client-1',
            clientSecret: 'secret-1',
        );

        // 1. 401 on attempt 1 -> 200 on retry produces ZERO telemetry reports and leaks no internal headers
        $response = Http::withOutboundAuth($auth)->get('https://api.example.com/resource');

        self::assertSame(200, $response->status());
        self::assertSame(2, $tokenAttempt);
        self::assertSame(2, $resourceAttempt);
        self::assertCount(0, $leakedInternalHeaders);

        $upstream401s = array_values(array_filter(
            $reportedExceptions,
            static fn (\Throwable $e): bool => $e instanceof UpstreamClientException
        ));
        self::assertCount(0, $upstream401s);

        // 2. Control check: terminal 401 (both attempt 1 and retry return 401) DOES report UpstreamClientException
        $failedResponse = Http::withOutboundAuth($auth)->get('https://api.example.com/always-unauthorized');
        self::assertSame(401, $failedResponse->status());

        $terminal401s = array_values(array_filter(
            $reportedExceptions,
            static fn (\Throwable $e): bool => $e instanceof UpstreamClientException
        ));
        self::assertCount(1, $terminal401s);
        self::assertSame(401, $terminal401s[0]->getStatus());
    }

    public function testTokenErrorResponseRedactsSecretsStraddlingTruncationBoundaryBeforeTruncating(): void
    {
        $jwt  = 'eyJhbGciOiJIUzI1NiJ9.eyJzdWIiOiIxMjM0NTY3ODkwIn0.sig123456';
        $body = str_repeat('x', 220).' https://api.example.com/v1/'.$jwt;

        Http::fake([
            'https://auth.example.com/oauth/token' => Http::response($body, 502),
        ]);

        $auth = new OAuth2ClientCredentialsAuthenticator(
            tokenUrl: 'https://auth.example.com/oauth/token',
            clientId: 'client-1',
            clientSecret: 'secret-1',
        );

        try {
            $auth->authenticate(new Request('GET', 'https://api.example.com/resource'));
            self::fail('Expected TokenExchangeException to be thrown');
        } catch (TokenExchangeException $e) {
            self::assertStringNotContainsString('eyJ', $e->getMessage());
            self::assertStringContainsString('https://api.example.com/v1/[R', $e->getMessage());
            self::assertStringEndsWith(' (truncated...)', $e->getMessage());
        }
    }
}
