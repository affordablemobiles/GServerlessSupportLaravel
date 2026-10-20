<?php

declare(strict_types=1);

namespace AffordableMobiles\GServerlessSupportLaravel\Tests\Unit\Integration\HttpClient\Support;

use AffordableMobiles\GServerlessSupportLaravel\Auth\Outbound\ApiKeyAuthenticator;
use AffordableMobiles\GServerlessSupportLaravel\Auth\Outbound\OAuth2ClientCredentialsAuthenticator;
use AffordableMobiles\GServerlessSupportLaravel\Auth\Outbound\PayloadSignatureAuthenticator;
use AffordableMobiles\GServerlessSupportLaravel\Auth\OutboundAuth;
use AffordableMobiles\GServerlessSupportLaravel\Integration\HttpClient\HttpClientServiceProvider;
use AffordableMobiles\GServerlessSupportLaravel\Integration\HttpClient\Support\HeaderValueResolver;
use GuzzleHttp\Psr7\Request;
use Illuminate\Cache\CacheManager;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Events\Dispatcher;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request as LaravelRequest;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;

/**
 * @internal
 *
 * @covers \AffordableMobiles\GServerlessSupportLaravel\Integration\HttpClient\Support\HeaderValueResolver
 */
final class HeaderValueResolverTest extends TestCase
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

        $this->httpFactory = new Factory();
        $this->app->singleton('http.client.factory', fn () => $this->httpFactory);
        $this->app->alias('http.client.factory', Factory::class);

        $this->events = new Dispatcher($this->app);
        $this->app->singleton('events', fn () => $this->events);

        $this->app->singleton('cache', fn () => new CacheManager($this->app));
        $this->app->singleton('config', static fn () => new Repository([
            'cache' => [
                'default' => 'array',
                'stores'  => ['array' => ['driver' => 'array']],
            ],
            'gserverlesssupport' => [
                'http-client' => [
                    'retry'     => ['enabled' => false],
                    'auth'      => ['enabled' => true],
                    'telemetry' => ['enabled' => false],
                ],
            ],
        ]));

        $provider = new HttpClientServiceProvider($this->app);
        $provider->boot($this->events);
    }

    public function testPlaceholdersAndClosureGenerateFreshValuesPerCall(): void
    {
        $uuid1 = HeaderValueResolver::resolve('{uuid}');
        $uuid2 = HeaderValueResolver::resolve('{uuid}');
        self::assertNotEmpty($uuid1);
        self::assertNotSame($uuid1, $uuid2);
        self::assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $uuid1);

        $ulid1 = HeaderValueResolver::resolve('{ulid}');
        $ulid2 = HeaderValueResolver::resolve('{ulid}');
        self::assertNotEmpty($ulid1);
        self::assertNotSame($ulid1, $ulid2);

        $ts = HeaderValueResolver::resolve('{timestamp}');
        self::assertMatchesRegularExpression('/^\d{10,}$/', $ts);

        $iso = HeaderValueResolver::resolve('{iso8601}');
        self::assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', $iso);

        $counter = 0;
        $closure = static function (?RequestInterface $req) use (&$counter): string {
            ++$counter;

            return 'req-'.$counter.'-'.($req?->getMethod() ?? 'NONE');
        };

        $req = new Request('POST', 'https://api.example.com/orders');
        self::assertSame('req-1-POST', HeaderValueResolver::resolve($closure, $req));
        self::assertSame('req-2-POST', HeaderValueResolver::resolve($closure, $req));
    }

    public function testOAuth2ExtraResourceHeadersAndTokenHeadersResolveDynamicallyAndPreserveCallerHeader(): void
    {
        $capturedTokenTxId = null;

        Http::fake([
            'https://auth.example.com/oauth/token' => static function (LaravelRequest $req) use (&$capturedTokenTxId) {
                $capturedTokenTxId = $req->header('x-client-transaction-id')[0] ?? null;

                return Http::response([
                    'access_token' => 'tok-123',
                    'expires_in'   => 3600,
                ], 200);
            },
            'https://api.example.com/*' => Http::response(['status' => 'ok'], 200),
        ]);

        $auth = new OAuth2ClientCredentialsAuthenticator(
            tokenUrl: 'https://auth.example.com/oauth/token',
            clientId: 'client-1',
            clientSecret: 'secret-1',
            extraResourceHeaders: [
                'x-client-transaction-id' => '{uuid}',
            ],
            tokenClientOptions: [
                'headers' => [
                    'x-client-transaction-id' => '{uuid}',
                ],
            ],
        );

        // 1. Auto-generated UUID when caller does not supply header
        $resp1   = Http::withOutboundAuth($auth)->get('https://api.example.com/first');
        $sentTx1 = $resp1->sentHeader('x-client-transaction-id');
        self::assertNotNull($capturedTokenTxId);
        self::assertNotNull($sentTx1);
        self::assertMatchesRegularExpression('/^[0-9a-f-]{36}$/i', $capturedTokenTxId);
        self::assertMatchesRegularExpression('/^[0-9a-f-]{36}$/i', $sentTx1);

        // 2. Second request gets a fresh UUID
        $resp2   = Http::withOutboundAuth($auth)->get('https://api.example.com/second');
        $sentTx2 = $resp2->sentHeader('x-client-transaction-id');
        self::assertNotNull($sentTx2);
        self::assertNotSame($sentTx1, $sentTx2);

        // 3. Caller-supplied header is NOT overwritten
        $customUuid = 'custom-caller-uuid-9999';
        $resp3      = Http::withOutboundAuth($auth)
            ->withHeaders(['x-client-transaction-id' => $customUuid])
            ->get('https://api.example.com/third')
        ;
        self::assertSame($customUuid, $resp3->sentHeader('x-client-transaction-id'));
    }

    public function testApiKeyAndPayloadSignatureRespectExistingHeadersAndResolvePlaceholders(): void
    {
        $apiKeyAuth = new ApiKeyAuthenticator(
            key: 'k-1',
            name: 'X-Api-Key',
            extraHeaders: [
                'X-Correlation-Id' => '{uuid}',
            ],
        );

        $req1 = $apiKeyAuth->authenticate(new Request('GET', 'https://api.example.com/a'));
        $req2 = $apiKeyAuth->authenticate(new Request('GET', 'https://api.example.com/b'));
        self::assertNotEmpty($req1->getHeaderLine('X-Correlation-Id'));
        self::assertNotSame($req1->getHeaderLine('X-Correlation-Id'), $req2->getHeaderLine('X-Correlation-Id'));

        $reqPreSet = $apiKeyAuth->authenticate(new Request('GET', 'https://api.example.com/c', ['X-Correlation-Id' => 'preset-123']));
        self::assertSame('preset-123', $reqPreSet->getHeaderLine('X-Correlation-Id'));

        $sigAuth = new PayloadSignatureAuthenticator(
            key: 'hmac-secret',
            extraHeaders: [
                'X-Req-Time' => '{iso8601}',
            ],
        );
        $sigReq = $sigAuth->authenticate(new Request('POST', 'https://api.example.com/d', [], '{"a":1}'));
        self::assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', $sigReq->getHeaderLine('X-Req-Time'));
    }

    public function testSoapClientGetLastRequestHeaderWorksUnderHttpFake(): void
    {
        Http::fake([
            'http://ws.example.com/soap' => Http::response(
                '<soap:Envelope xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/"><soap:Body><ok>1</ok></soap:Body></soap:Envelope>',
                200,
                ['Content-Type' => 'text/xml']
            ),
        ]);

        $soap = Http::withOutboundAuth(OutboundAuth::apiKey(
            key: 'soap-key',
            name: 'X-Soap-Key',
            extraHeaders: ['X-Transaction-Id' => '{uuid}'],
        ))->soap(null, [
            'location'     => 'http://ws.example.com/soap',
            'uri'          => 'urn:test',
            'soap_version' => SOAP_1_1,
        ]);

        $soap->__doRequest('<soap:Envelope xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/"><soap:Body><ping/></soap:Body></soap:Envelope>', 'http://ws.example.com/soap', 'urn:test#Ping', SOAP_1_1, 0);

        $txId = $soap->getLastRequestHeader('X-Transaction-Id');
        self::assertNotNull($txId);
        self::assertMatchesRegularExpression('/^[0-9a-f-]{36}$/i', $txId);
        self::assertSame('soap-key', $soap->getLastRequestHeader('x-soap-key'));
    }
}
