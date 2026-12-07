<?php

declare(strict_types=1);

namespace AffordableMobiles\GServerlessSupportLaravel\Tests\Integration\Http\Soap;

use AffordableMobiles\GServerlessSupportLaravel\Http\HttpClientServiceProvider;
use AffordableMobiles\GServerlessSupportLaravel\Http\Soap\Exceptions\SoapTransportException;
use AffordableMobiles\GServerlessSupportLaravel\Http\Soap\SoapClient;
use AffordableMobiles\GServerlessSupportLaravel\Http\Telemetry\OutboundHttpTelemetryListener;
use GuzzleHttp\Psr7\Response as PsrResponse;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Events\Dispatcher;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 *
 * @coversNothing
 */
final class SoapClientTest extends TestCase
{
    protected Container $app;
    protected Factory $httpFactory;
    protected Dispatcher $events;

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

        $this->app->singleton('config', static fn () => new Repository([
            'gserverlesssupport' => [
                'http' => [
                    'retry'     => ['enabled' => false],
                    'auth'      => ['enabled' => false],
                    'telemetry' => ['enabled' => false],
                ],
            ],
        ]));

        $provider = new HttpClientServiceProvider($this->app);
        $provider->boot($this->events);
    }

    public function testSoap11HeadersAndDoRequest(): void
    {
        $this->httpFactory->fake([
            'http://ws.example.com/soap' => $this->httpFactory->response('<soap:Envelope><soap:Body><result>OK</result></soap:Body></soap:Envelope>', 200, ['Content-Type' => 'text/xml']),
        ]);

        $client = Http::soap(null, [
            'location'     => 'http://ws.example.com/soap',
            'uri'          => 'urn:test',
            'soap_version' => SOAP_1_1,
        ]);

        $xmlResponse = $client->__doRequest('<soap:Envelope/>', 'http://ws.example.com/soap', 'urn:test#DoAction', SOAP_1_1, 0);

        self::assertStringContainsString('<result>OK</result>', (string) $xmlResponse);

        $reqHeaders = (string) $client->__getLastRequestHeaders();
        self::assertStringContainsString('Content-Type: text/xml; charset=utf-8', $reqHeaders);
        self::assertStringContainsString('SOAPAction: "urn:test#DoAction"', $reqHeaders);
    }

    public function testSoap12HeadersAndDoRequest(): void
    {
        $this->httpFactory->fake([
            'http://ws.example.com/soap12' => $this->httpFactory->response('<soap:Envelope><soap:Body><result>OK12</result></soap:Body></soap:Envelope>', 200, ['Content-Type' => 'application/soap+xml']),
        ]);

        $client = Http::soap(null, [
            'location'     => 'http://ws.example.com/soap12',
            'uri'          => 'urn:test',
            'soap_version' => SOAP_1_2,
        ]);

        $xmlResponse = $client->__doRequest('<soap:Envelope/>', 'http://ws.example.com/soap12', 'urn:test#DoAction12', SOAP_1_2, false);

        self::assertStringContainsString('<result>OK12</result>', (string) $xmlResponse);

        $reqHeaders = (string) $client->__getLastRequestHeaders();
        self::assertStringContainsString('Content-Type: application/soap+xml; charset=utf-8; action="urn:test#DoAction12"', $reqHeaders);
        self::assertStringNotContainsString('SOAPAction:', $reqHeaders);
    }

    public function testSoapFaultReturnsBodyForExtSoapParsing(): void
    {
        $faultXml = '<soap:Envelope><soap:Body><soap:Fault><faultcode>soap:Client</faultcode><faultstring>Invalid PAC</faultstring></soap:Fault></soap:Body></soap:Envelope>';

        $this->httpFactory->fake([
            'http://ws.example.com/fault' => $this->httpFactory->response($faultXml, 500, ['Content-Type' => 'text/xml']),
        ]);

        $client = Http::soap(null, [
            'location'     => 'http://ws.example.com/fault',
            'uri'          => 'urn:test',
            'soap_version' => SOAP_1_1,
        ]);

        $body = $client->__doRequest('<soap:Envelope/>', 'http://ws.example.com/fault', 'urn:test#Fault', SOAP_1_1, 0);

        self::assertSame($faultXml, $body);
    }

    public function testNonSoap500ThrowsSoapTransportException(): void
    {
        $html502 = '<html><head><title>502 Bad Gateway</title></head><body>Crash</body></html>';

        $this->httpFactory->fake([
            'http://ws.example.com/crash' => $this->httpFactory->response($html502, 502, ['Content-Type' => 'text/html']),
        ]);

        $client = Http::soap(null, [
            'location'     => 'http://ws.example.com/crash',
            'uri'          => 'urn:test',
            'soap_version' => SOAP_1_1,
        ]);

        $this->expectException(SoapTransportException::class);
        $this->expectExceptionMessage('[ws.example.com] SOAP request failed with HTTP 502');

        try {
            $client->__doRequest('<soap:Envelope/>', 'http://ws.example.com/crash', 'urn:test#Crash', SOAP_1_1, 0);
        } catch (SoapTransportException $e) {
            self::assertInstanceOf(RequestException::class, $e->getPrevious());

            throw $e;
        }
    }

    public function testPendingRequestSoapMacroChaining(): void
    {
        $this->httpFactory->fake([
            'http://ws.example.com/chained' => $this->httpFactory->response('<soap:Envelope><soap:Body><status>OK</status></soap:Body></soap:Envelope>', 200, ['Content-Type' => 'text/xml']),
        ]);

        $client = Http::withHeaders(['X-Custom-Trace' => 'trace-123'])
            ->timeout(25)
            ->soap(null, [
                'location' => 'http://ws.example.com/chained',
                'uri'      => 'urn:test',
            ])
        ;

        $client->__doRequest('<soap:Envelope/>', 'http://ws.example.com/chained', 'urn:test#Action', SOAP_1_1, 0);

        $headers = (string) $client->__getLastRequestHeaders();
        self::assertStringContainsString('X-Custom-Trace: trace-123', $headers);
        self::assertSame('trace-123', $client->getLastRequestHeader('x-custom-trace'));
    }

    public function testWithSoapHeaderAndWithSoapHeadersAndWithWsseUsernameToken(): void
    {
        $client = Http::soap(null, [
            'location'     => 'http://ws.example.com/soap',
            'uri'          => 'urn:test',
            'soap_version' => SOAP_1_1,
        ]);

        $client
            ->withSoapHeader('http://example.com/ns/header', 'Header', [
                'source'          => 'PARTNER',
                'transactionId'   => '{uuid}',
                'sourceTimestamp' => '{iso8601}',
            ])
            ->withSoapHeaders([
                new \SoapHeader('http://example.com/ns/routing', 'Route', 'UK'),
            ])
            ->withWsseUsernameToken('soap-user', 'soap-secret', true)
        ;

        $headers = $client->getSoapHeaders();
        self::assertCount(3, $headers);

        self::assertSame('http://example.com/ns/header', $headers[0]->namespace);
        self::assertSame('Header', $headers[0]->name);
        self::assertIsArray($headers[0]->data);
        self::assertInstanceOf(\SoapVar::class, $headers[0]->data['source']);
        self::assertSame('PARTNER', $headers[0]->data['source']->enc_value);
        self::assertMatchesRegularExpression('/^[0-9a-f-]{36}$/i', (string) $headers[0]->data['transactionId']->enc_value);
        self::assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', (string) $headers[0]->data['sourceTimestamp']->enc_value);

        self::assertSame('Route', $headers[1]->name);
        self::assertSame('Security', $headers[2]->name);
        self::assertInstanceOf(\SoapVar::class, $headers[2]->data);
        self::assertStringContainsString('wsse:UsernameToken', (string) $headers[2]->data->enc_value);
        self::assertStringContainsString('PasswordDigest', (string) $headers[2]->data->enc_value);
    }

    public function testTelemetryListenerFiltersSoapClientFaults(): void
    {
        $listener = new class($this->app->make('config')) extends OutboundHttpTelemetryListener {
            public function testIsSoapClientFault(Response $response): bool
            {
                return $this->isSoapClientFault($response);
            }
        };

        $resp1 = new Response(new PsrResponse(500, [], '<soap:Fault><faultcode>soap:Client</faultcode></soap:Fault>'));
        self::assertTrue($listener->testIsSoapClientFault($resp1));

        $resp2 = new Response(new PsrResponse(500, [], '<soapenv:Fault><soapenv:faultcode>soapenv:Client.Authentication</soapenv:faultcode></soapenv:Fault>'));
        self::assertTrue($listener->testIsSoapClientFault($resp2));

        $resp3 = new Response(new PsrResponse(500, [], '<Fault><faultcode>wsse:FailedAuthentication</faultcode></Fault>'));
        self::assertTrue($listener->testIsSoapClientFault($resp3));

        $resp4 = new Response(new PsrResponse(500, [], '<soap:Fault><soap:Code><soap:Value>soap:Sender</soap:Value></soap:Code></soap:Fault>'));
        self::assertTrue($listener->testIsSoapClientFault($resp4));

        $resp5 = new Response(new PsrResponse(500, [], '<soap:Fault><faultcode>soap:Server</faultcode></soap:Fault>'));
        self::assertFalse($listener->testIsSoapClientFault($resp5));

        $resp6 = new Response(new PsrResponse(500, [], '<html>Internal Crash</html>'));
        self::assertFalse($listener->testIsSoapClientFault($resp6));
    }

    public function testRemoteWsdlRelativeSchemaLocationRewriting(): void
    {
        $wsdlWithRelativeImports = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<definitions xmlns="http://schemas.xmlsoap.org/wsdl/" xmlns:xsd="http://www.w3.org/2001/XMLSchema">
    <types>
        <xsd:schema>
            <xsd:import schemaLocation="types/subtypes.xsd" namespace="http://example.com/types"/>
            <xsd:include schemaLocation="../common/common.xsd"/>
            <xsd:import schemaLocation="https://other.com/external.xsd" namespace="http://other.com"/>
        </xsd:schema>
    </types>
</definitions>
XML;

        $this->httpFactory->fake([
            'https://ws.example.com/services/v1/service.wsdl?wsdl' => $this->httpFactory->response($wsdlWithRelativeImports, 200),
        ]);

        $client = new class('https://ws.example.com/services/v1/service.wsdl?wsdl', ['cache_wsdl' => 0]) extends SoapClient {
            public function __construct(string $wsdl, array $options)
            {
                $this->extractCustomOptions($options);
                $this->resolveRemoteWsdl($wsdl, $options);
            }

            public function getResolvedWsdl(string $wsdl, array $options): string
            {
                $cachedFile = $this->resolveRemoteWsdl($wsdl, $options);

                return (string) file_get_contents($cachedFile);
            }
        };

        $rewrittenXml = $client->getResolvedWsdl('https://ws.example.com/services/v1/service.wsdl?wsdl', []);

        self::assertStringContainsString('schemaLocation="https://ws.example.com/services/v1/types/subtypes.xsd"', $rewrittenXml);
        self::assertStringContainsString('schemaLocation="https://ws.example.com/services/common/common.xsd"', $rewrittenXml);
        self::assertStringContainsString('schemaLocation="https://other.com/external.xsd"', $rewrittenXml);
    }

    public function testRemoteWsdlRecursiveMaterializeImportsRewritesToLocalFilesAndRejectsMalformedXml(): void
    {
        $rootWsdl = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<definitions xmlns="http://schemas.xmlsoap.org/wsdl/" xmlns:xsd="http://www.w3.org/2001/XMLSchema">
    <types>
        <xsd:schema>
            <xsd:import schemaLocation="types/subtypes.xsd" namespace="http://example.com/types"/>
        </xsd:schema>
    </types>
</definitions>
XML;

        $subtypesXsd = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<xsd:schema xmlns:xsd="http://www.w3.org/2001/XMLSchema" targetNamespace="http://example.com/types">
    <xsd:element name="OrderRequest" type="xsd:string"/>
</xsd:schema>
XML;

        $this->httpFactory->fake([
            'https://ws.example.com/services/v1/recursive.wsdl'        => $this->httpFactory->response($rootWsdl, 200),
            'https://ws.example.com/services/v1/types/subtypes.xsd'    => $this->httpFactory->response($subtypesXsd, 200),
            'https://ws.example.com/services/v1/maintenance-page.wsdl' => $this->httpFactory->response('<html><body>503 Maintenance<br>Not valid XML</body></html>', 200),
        ]);

        $resolver = new class extends SoapClient {
            public function __construct() {}

            public function resolve(string $wsdl, array $options): string
            {
                return $this->resolveRemoteWsdl($wsdl, $options);
            }
        };

        $localWsdlPath = $resolver->resolve('https://ws.example.com/services/v1/recursive.wsdl', [
            'cache_wsdl'          => 0,
            'materialize_imports' => true,
        ]);

        $rewrittenContent = (string) file_get_contents($localWsdlPath);
        self::assertMatchesRegularExpression('#schemaLocation="/tmp/cache/GServerlessSupportLaravel/wsdl/xsd_[0-9a-f]{64}\.xsd"#', $rewrittenContent);

        $this->expectException(\SoapFault::class);
        $this->expectExceptionMessage('malformed XML payload');
        $resolver->resolve('https://ws.example.com/services/v1/maintenance-page.wsdl', [
            'cache_wsdl' => 0,
        ]);
    }

    public function testSoapCallMarksSoapFaultAsReportedWhenEvaluatedByTelemetryListener(): void
    {
        $clientFaultXml = '<soap:Envelope xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/"><soap:Body><soap:Fault><faultcode>soap:Client</faultcode><faultstring>Invalid PAC</faultstring></soap:Fault></soap:Body></soap:Envelope>';
        $malformed200   = 'not valid xml';

        $this->httpFactory->fake([
            'http://ws.example.com/client-fault'  => $this->httpFactory->response($clientFaultXml, 500, ['Content-Type' => 'text/xml']),
            'http://ws.example.com/malformed-200' => $this->httpFactory->response($malformed200, 200, ['Content-Type' => 'text/xml']),
        ]);

        $this->events->subscribe(OutboundHttpTelemetryListener::class);

        $client1 = Http::soap(null, [
            'location'     => 'http://ws.example.com/client-fault',
            'uri'          => 'urn:test',
            'soap_version' => SOAP_1_1,
        ]);

        try {
            $client1->validatePac('PAC123');
            self::fail('Expected SoapFault was not thrown');
        } catch (\SoapFault $fault) {
            self::assertTrue(OutboundHttpTelemetryListener::wasReported($fault));
        }

        $client2 = Http::soap(null, [
            'location'     => 'http://ws.example.com/malformed-200',
            'uri'          => 'urn:test',
            'soap_version' => SOAP_1_1,
        ]);

        try {
            $client2->validatePac('PAC123');
            self::fail('Expected SoapFault was not thrown');
        } catch (\SoapFault $fault) {
            self::assertFalse(OutboundHttpTelemetryListener::wasReported($fault));
        }
    }

    public function testNonSoapHttpErrorRedactsSecretsBeforeTruncationAndRedactsPreviousRequestException(): void
    {
        $jwt  = 'eyJhbGciOiJIUzI1NiJ9.eyJzdWIiOiIxMjM0NTY3ODkwIn0.sig123456';
        $body = str_repeat('a', 96).' https://admin:SuperSecret99@gateway.internal/v1/'.$jwt.'?api_key=TopSecret';

        $this->httpFactory->fake([
            'http://ws.example.com/gateway-error' => $this->httpFactory->response($body, 502, ['Content-Type' => 'text/plain']),
        ]);

        $client = Http::soap(null, [
            'location'     => 'http://ws.example.com/gateway-error',
            'uri'          => 'urn:test',
            'soap_version' => SOAP_1_1,
        ]);

        try {
            $client->__doRequest('<soap/>', 'http://ws.example.com/gateway-error', 'TestAction', SOAP_1_1, 0);
            self::fail('Expected SoapTransportException to be thrown');
        } catch (SoapTransportException $e) {
            self::assertStringNotContainsString('SuperSecret99', $e->getMessage());
            self::assertStringNotContainsString('eyJ', $e->getMessage());
            self::assertStringNotContainsString('TopSecret', $e->getMessage());
            self::assertStringContainsString('https://[REDACTED]@gateway.internal/v1/[REDACTED]?api_key=[REDACTED]', $e->getMessage());

            $prev = $e->getPrevious();
            self::assertInstanceOf(RequestException::class, $prev);
            self::assertStringNotContainsString('SuperSecret99', $prev->getMessage());
            self::assertStringContainsString('https://[REDACTED]', $prev->getMessage());
        }
    }
}
