<?php

declare(strict_types=1);

namespace AffordableMobiles\GServerlessSupportLaravel\Tests\Unit\Http\Soap;

use AffordableMobiles\GServerlessSupportLaravel\Http\Auth\Exceptions\TokenExchangeException;
use AffordableMobiles\GServerlessSupportLaravel\Http\Auth\OutboundAuth;
use AffordableMobiles\GServerlessSupportLaravel\Http\HttpClientServiceProvider;
use AffordableMobiles\GServerlessSupportLaravel\Http\Soap\WsTrustAuthenticator;
use GuzzleHttp\Psr7\Request as Psr7Request;
use Illuminate\Cache\CacheManager;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Events\Dispatcher;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request as LaravelRequest;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 *
 * @covers \AffordableMobiles\GServerlessSupportLaravel\Http\Soap\WsTrustAuthenticator
 */
final class WsTrustAuthenticatorTest extends TestCase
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
                'http' => [
                    'retry'     => ['enabled' => false],
                    'auth'      => ['enabled' => true],
                    'telemetry' => ['enabled' => false],
                ],
            ],
        ]));

        $provider = new HttpClientServiceProvider($this->app);
        $provider->boot($this->events);
    }

    public function testWsdlLessStsTokenExchangeAndCachingAndSoapHeaderInjection(): void
    {
        $stsCallCount = 0;

        $stsResponseXml = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<soapenv:Envelope xmlns:soapenv="http://schemas.xmlsoap.org/soap/envelope/" xmlns:wst="http://docs.oasis-open.org/ws-sx/ws-trust/200512/">
    <soapenv:Body>
        <wst:RequestSecurityTokenResponse>
            <wsse:Security xmlns:wsse="http://docs.oasis-open.org/wss/2004/01/oasis-200401-wss-wssecurity-secext-1.0.xsd">
                <Assertion ID="SAML-TOKEN-999"/>
            </wsse:Security>
        </wst:RequestSecurityTokenResponse>
    </soapenv:Body>
</soapenv:Envelope>
XML;

        $serviceResponseXml = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<soapenv:Envelope xmlns:soapenv="http://schemas.xmlsoap.org/soap/envelope/">
    <soapenv:Body>
        <GetEligibilityResponse><Eligible>true</Eligible></GetEligibilityResponse>
    </soapenv:Body>
</soapenv:Envelope>
XML;

        Http::fake(static function (LaravelRequest $request) use (&$stsCallCount, $stsResponseXml, $serviceResponseXml) {
            if (str_contains($request->url(), 'SecurityTokenService')) {
                ++$stsCallCount;
                self::assertStringContainsString('RequestSecurityToken', $request->body());
                self::assertStringContainsString('VFRED', $request->body());
                self::assertStringNotContainsString('EmptyClaim', $request->body());

                return Http::response($stsResponseXml, 200, ['Content-Type' => 'text/xml']);
            }

            return Http::response($serviceResponseXml, 200, ['Content-Type' => 'text/xml']);
        });

        $auth = OutboundAuth::fromConfig([
            'driver'     => 'ws_trust',
            'sts_url'    => 'https://sts.partner.example.com/SecurityTokenService',
            'token_type' => 'http://xmlns.partner.example.com/token/type/organisation',
            'claims'     => [
                'PBID'       => 'VFRED',
                'BID'        => static fn (): string => 'VFRED',
                'EmptyClaim' => '',
            ],
            'cert' => "-----BEGIN CERTIFICATE-----\nMIIB\n-----END CERTIFICATE-----",
        ]);

        self::assertInstanceOf(WsTrustAuthenticator::class, $auth);

        $soapClient = Http::withOutboundAuth($auth)->soap(null, [
            'location'     => 'https://rig.partner.example.com/GetRetentionEligibility',
            'uri'          => 'http://xmlns.partner.example.com/Retention',
            'soap_version' => SOAP_1_1,
        ]);

        $envelope = '<SOAP-ENV:Envelope xmlns:SOAP-ENV="http://schemas.xmlsoap.org/soap/envelope/"><SOAP-ENV:Header><ns1:Header xmlns:ns1="http://example.com/header"><source>PARTNER</source></ns1:Header></SOAP-ENV:Header><SOAP-ENV:Body><GetEligibility/></SOAP-ENV:Body></SOAP-ENV:Envelope>';

        // Call 1: fetches STS token and injects <wsse:Security> into <SOAP-ENV:Header>
        $soapClient->__doRequest($envelope, 'https://rig.partner.example.com/GetRetentionEligibility', 'GetRetentionEligibility', SOAP_1_1, 0);

        // Call 2: reuses cached STS token from TokenCache without calling STS again
        $soapClient->__doRequest($envelope, 'https://rig.partner.example.com/GetRetentionEligibility', 'GetRetentionEligibility', SOAP_1_1, 0);

        self::assertSame(1, $stsCallCount);

        $lastSentXml = (string) $soapClient->__getLastRequest();
        self::assertStringContainsString('<Assertion ID="SAML-TOKEN-999"/>', $lastSentXml);
        self::assertStringContainsString('<source>PARTNER</source>', $lastSentXml);
    }

    public function testWsTrustErrorResponseRedactsSecretsStraddlingTruncationBoundaryBeforeTruncating(): void
    {
        $jwt  = 'eyJhbGciOiJIUzI1NiJ9.eyJzdWIiOiIxMjM0NTY3ODkwIn0.sig123456';
        $body = str_repeat('x', 210).' https://sts.partner.example.com/v1/'.$jwt;

        Http::fake([
            'https://sts.partner.example.com/issue' => Http::response($body, 502),
        ]);

        $auth = new WsTrustAuthenticator(
            stsUrl: 'https://sts.partner.example.com/issue',
            tokenType: 'urn:oasis:names:tc:SAML:1.0:assertion',
        );

        try {
            $auth->authenticate(new Psr7Request(
                'POST',
                'https://rig.partner.example.com/GetRetentionEligibility',
                [],
                '<SOAP-ENV:Envelope xmlns:SOAP-ENV="http://schemas.xmlsoap.org/soap/envelope/"><SOAP-ENV:Body><GetEligibility/></SOAP-ENV:Body></SOAP-ENV:Envelope>',
            ));
            self::fail('Expected TokenExchangeException to be thrown');
        } catch (TokenExchangeException $e) {
            self::assertStringNotContainsString('eyJ', $e->getMessage());
            self::assertStringContainsString('https://sts.partner.example.com/v1/[R', $e->getMessage());
            self::assertStringEndsWith(' (truncated...)', $e->getMessage());
        }
    }
}
