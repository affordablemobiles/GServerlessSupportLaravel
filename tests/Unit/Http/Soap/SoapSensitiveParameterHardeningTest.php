<?php

declare(strict_types=1);

namespace AffordableMobiles\GServerlessSupportLaravel\Tests\Unit\Http\Soap;

use AffordableMobiles\GServerlessSupportLaravel\Http\Auth\Exceptions\ConfigurationException;
use AffordableMobiles\GServerlessSupportLaravel\Http\Auth\Exceptions\TokenExchangeException;
use AffordableMobiles\GServerlessSupportLaravel\Http\Auth\OutboundAuth;
use AffordableMobiles\GServerlessSupportLaravel\Http\HttpClientServiceProvider;
use AffordableMobiles\GServerlessSupportLaravel\Http\Soap\SoapClient;
use AffordableMobiles\GServerlessSupportLaravel\Http\Soap\WsTrustAuthenticator;
use GuzzleHttp\Psr7\Request;
use Illuminate\Cache\CacheManager;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Events\Dispatcher;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[CoversClass(WsTrustAuthenticator::class)]
#[CoversClass(SoapClient::class)]
#[CoversClass(OutboundAuth::class)]
final class SoapSensitiveParameterHardeningTest extends TestCase
{
    private false|string $previousExceptionIgnoreArgs        = false;
    private false|string $previousExceptionStringParamMaxLen = false;

    protected function setUp(): void
    {
        parent::setUp();

        $this->previousExceptionIgnoreArgs        = ini_set('zend.exception_ignore_args', '0');
        $this->previousExceptionStringParamMaxLen = ini_set('zend.exception_string_param_max_len', '1024');
    }

    protected function tearDown(): void
    {
        if (false !== $this->previousExceptionIgnoreArgs) {
            ini_set('zend.exception_ignore_args', $this->previousExceptionIgnoreArgs);
        }

        if (false !== $this->previousExceptionStringParamMaxLen) {
            ini_set('zend.exception_string_param_max_len', $this->previousExceptionStringParamMaxLen);
        }

        Facade::clearResolvedInstances();
        Facade::setFacadeApplication(null);
        Container::setInstance(null);

        parent::tearDown();
    }

    /**
     * @param class-string      $class
     * @param array<int,string> $expectedSensitive
     * @param array<int,string> $expectedNonSensitive
     */
    #[DataProvider('provideSoapSensitiveParameterAttributePlacementCases')]
    public function testSoapSensitiveParameterAttributePlacement(
        string $class,
        string $method,
        array $expectedSensitive,
        array $expectedNonSensitive,
    ): void {
        $reflection   = new \ReflectionMethod($class, $method);
        $paramsByName = [];
        foreach ($reflection->getParameters() as $param) {
            $paramsByName[$param->getName()] = $param;
        }

        foreach ($expectedSensitive as $paramName) {
            self::assertArrayHasKey($paramName, $paramsByName, \sprintf('%s::%s() missing parameter $%s', $class, $method, $paramName));
            self::assertNotEmpty(
                $paramsByName[$paramName]->getAttributes(\SensitiveParameter::class),
                \sprintf('%s::%s() parameter $%s MUST have #[\SensitiveParameter]', $class, $method, $paramName),
            );
        }

        foreach ($expectedNonSensitive as $paramName) {
            self::assertArrayHasKey($paramName, $paramsByName, \sprintf('%s::%s() missing parameter $%s', $class, $method, $paramName));
            self::assertEmpty(
                $paramsByName[$paramName]->getAttributes(\SensitiveParameter::class),
                \sprintf('%s::%s() benign parameter $%s must NOT have #[\SensitiveParameter]', $class, $method, $paramName),
            );
        }
    }

    /**
     * @return iterable<string,array{0: class-string, 1: string, 2: array<int,string>, 3: array<int,string>}>
     */
    public static function provideSoapSensitiveParameterAttributePlacementCases(): iterable
    {
        yield 'WsTrustAuthenticator::__construct' => [
            WsTrustAuthenticator::class,
            '__construct',
            ['cert', 'key', 'certPassword', 'stsClientOptions'],
            ['stsUrl', 'tokenType', 'claims', 'stsWsdl', 'stsOperation', 'requestType', 'soapAction', 'trustNamespace', 'wsseNamespace', 'inMemoryCert', 'fallbackTtl', 'bufferSeconds'],
        ];

        yield 'WsTrustAuthenticator::authenticate' => [
            WsTrustAuthenticator::class,
            'authenticate',
            ['options'],
            ['request'],
        ];

        yield 'WsTrustAuthenticator::getSecurityToken' => [
            WsTrustAuthenticator::class,
            'getSecurityToken',
            ['options'],
            ['request'],
        ];

        yield 'WsTrustAuthenticator::getCacheKey' => [
            WsTrustAuthenticator::class,
            'getCacheKey',
            ['runtimeOptions'],
            ['request', 'resolvedClaims'],
        ];

        yield 'WsTrustAuthenticator::fetchToken' => [
            WsTrustAuthenticator::class,
            'fetchToken',
            ['runtimeOptions'],
            ['request', 'resolvedClaims'],
        ];

        yield 'WsTrustAuthenticator::extractTokenExpiresIn' => [
            WsTrustAuthenticator::class,
            'extractTokenExpiresIn',
            ['rawXmlResponse'],
            [],
        ];

        yield 'WsTrustAuthenticator::extractSecurityTokenXml' => [
            WsTrustAuthenticator::class,
            'extractSecurityTokenXml',
            ['rawXmlResponse'],
            [],
        ];

        yield 'WsTrustAuthenticator::injectSecurityHeaderIntoSoapEnvelope' => [
            WsTrustAuthenticator::class,
            'injectSecurityHeaderIntoSoapEnvelope',
            ['securityTokenXml'],
            ['soapEnvelopeXml'],
        ];

        yield 'OutboundAuth::wsTrust' => [
            OutboundAuth::class,
            'wsTrust',
            ['cert', 'key', 'certPassword', 'stsClientOptions'],
            ['stsUrl', 'tokenType', 'claims', 'stsWsdl', 'stsOperation', 'requestType', 'soapAction', 'trustNamespace', 'wsseNamespace', 'inMemoryCert', 'fallbackTtl', 'bufferSeconds'],
        ];

        yield 'SoapClient::__construct' => [
            SoapClient::class,
            '__construct',
            ['options'],
            ['wsdl', 'pendingRequest'],
        ];

        yield 'SoapClient::withWsseUsernameToken' => [
            SoapClient::class,
            'withWsseUsernameToken',
            ['password'],
            ['username', 'digest'],
        ];

        yield 'SoapClient::withOutboundAuth' => [
            SoapClient::class,
            'withOutboundAuth',
            ['auth'],
            [],
        ];

        yield 'SoapClient::withClientCert' => [
            SoapClient::class,
            'withClientCert',
            ['cert', 'key', 'certPassword', 'keyPassword'],
            ['inMemory'],
        ];

        yield 'SoapClient::withHttpOptions' => [
            SoapClient::class,
            'withHttpOptions',
            ['options'],
            [],
        ];

        yield 'SoapClient::extractCustomOptions' => [
            SoapClient::class,
            'extractCustomOptions',
            ['options'],
            [],
        ];

        yield 'SoapClient::configureWsdlCache' => [
            SoapClient::class,
            'configureWsdlCache',
            ['options'],
            [],
        ];

        yield 'SoapClient::resolveRemoteWsdl' => [
            SoapClient::class,
            'resolveRemoteWsdl',
            ['options'],
            ['wsdlUrl', 'visited', 'depth'],
        ];
    }

    public function testRuntimeStackTraceRedactsCertAndKeyInOutboundAuthWsTrustAndConstructor(): void
    {
        $certPem      = "-----BEGIN CERTIFICATE-----\nWSTRUST_CERT_SECRET\n-----END CERTIFICATE-----";
        $keyPem       = "-----BEGIN PRIVATE KEY-----\nWSTRUST_KEY_SECRET\n-----END PRIVATE KEY-----";
        $certPassword = 'WSTRUST_CERT_PASSWORD_123';

        try {
            // @phpstan-ignore-next-line Intentionally pass invalid inMemoryCert type to verify SensitiveParameterValue wrapping
            OutboundAuth::wsTrust(
                stsUrl: 'https://sts.example.com/issue',
                tokenType: 'urn:oasis:names:tc:SAML:2.0:assertion',
                cert: $certPem,
                key: $keyPem,
                certPassword: $certPassword,
                inMemoryCert: 'not-a-bool',
            );
            self::fail('Expected TypeError to be thrown');
        } catch (\TypeError $e) {
            $this->assertTraceDoesNotContainSecret($e, 'WSTRUST_CERT_SECRET');
            $this->assertTraceDoesNotContainSecret($e, 'WSTRUST_KEY_SECRET');
            $this->assertTraceDoesNotContainSecret($e, $certPassword);

            $frame = $this->findTraceFrame($e->getTrace(), OutboundAuth::class, 'wsTrust');
            self::assertNotNull($frame);
            self::assertSame('https://sts.example.com/issue', $frame['args'][0]);
            self::assertInstanceOf(\SensitiveParameterValue::class, $frame['args'][9]);
            self::assertInstanceOf(\SensitiveParameterValue::class, $frame['args'][10]);
            self::assertInstanceOf(\SensitiveParameterValue::class, $frame['args'][11]);
        }

        try {
            // @phpstan-ignore-next-line Intentionally pass invalid inMemoryCert type to verify constructor SensitiveParameterValue wrapping
            new WsTrustAuthenticator(
                stsUrl: 'https://sts.example.com/issue',
                tokenType: 'urn:oasis:names:tc:SAML:2.0:assertion',
                cert: $certPem,
                key: $keyPem,
                certPassword: $certPassword,
                inMemoryCert: 'not-a-bool',
            );
            self::fail('Expected TypeError to be thrown');
        } catch (\TypeError $e) {
            $this->assertTraceDoesNotContainSecret($e, 'WSTRUST_CERT_SECRET');
            $this->assertTraceDoesNotContainSecret($e, 'WSTRUST_KEY_SECRET');
            $this->assertTraceDoesNotContainSecret($e, $certPassword);

            $frame = $this->findTraceFrame($e->getTrace(), WsTrustAuthenticator::class, '__construct');
            self::assertNotNull($frame);
            self::assertInstanceOf(\SensitiveParameterValue::class, $frame['args'][9]);
            self::assertInstanceOf(\SensitiveParameterValue::class, $frame['args'][10]);
            self::assertInstanceOf(\SensitiveParameterValue::class, $frame['args'][11]);
        }
    }

    public function testRuntimeStackTraceRedactsRawStsTokenXmlOnMalformedXmlFailure(): void
    {
        $secretTokenFragment = '<SecretToken>SAML_PRIVATE_ASSERTION_SECRET_999</SecretToken><unclosed';

        $auth = new class('https://sts.example.com/issue', 'urn:oasis:names:tc:SAML:2.0:assertion') extends WsTrustAuthenticator {
            public function exposeExtractSecurityTokenXml(string $rawXml): string
            {
                return $this->extractSecurityTokenXml($rawXml);
            }
        };

        try {
            $auth->exposeExtractSecurityTokenXml($secretTokenFragment);
            self::fail('Expected TokenExchangeException to be thrown');
        } catch (TokenExchangeException $e) {
            $frame = $this->findTraceFrame($e->getTrace(), WsTrustAuthenticator::class, 'extractSecurityTokenXml');
            self::assertNotNull($frame);
            self::assertInstanceOf(\SensitiveParameterValue::class, $frame['args'][0]);
        }
    }

    public function testRuntimeStackTraceRedactsSecretsInSoapClientConstructorAndWssePassword(): void
    {
        $secretInOptions = 'SOAP_CLIENT_SECRET_OPTION_777';

        try {
            new SoapClient(null, [
                'location'      => 'https://soap.example.com/service',
                'uri'           => 'urn:example:service',
                'outbound_auth' => [
                    'driver'        => 'unknown_soap_auth_driver',
                    'client_secret' => $secretInOptions,
                ],
            ]);
            self::fail('Expected ConfigurationException to be thrown');
        } catch (ConfigurationException $e) {
            $this->assertTraceDoesNotContainSecret($e, $secretInOptions);

            $ctorFrame    = $this->findTraceFrame($e->getTrace(), SoapClient::class, '__construct');
            $extractFrame = $this->findTraceFrame($e->getTrace(), SoapClient::class, 'extractCustomOptions');
            $authFrame    = $this->findTraceFrame($e->getTrace(), SoapClient::class, 'withOutboundAuth');

            self::assertNotNull($ctorFrame);
            self::assertInstanceOf(\SensitiveParameterValue::class, $ctorFrame['args'][1]);

            self::assertNotNull($extractFrame);
            self::assertInstanceOf(\SensitiveParameterValue::class, $extractFrame['args'][0]);

            self::assertNotNull($authFrame);
            self::assertInstanceOf(\SensitiveParameterValue::class, $authFrame['args'][0]);
        }

        $client       = new SoapClient(null, ['location' => 'https://soap.example.com/service', 'uri' => 'urn:example:service']);
        $wssePassword = 'SOAP_WSSE_PASSWORD_888';

        try {
            // @phpstan-ignore-next-line Intentionally pass invalid digest type to verify SensitiveParameterValue wrapping
            $client->withWsseUsernameToken('soap-user', $wssePassword, 'not-a-bool');
            self::fail('Expected TypeError to be thrown');
        } catch (\TypeError $e) {
            $this->assertTraceDoesNotContainSecret($e, $wssePassword);

            $wsseFrame = $this->findTraceFrame($e->getTrace(), SoapClient::class, 'withWsseUsernameToken');
            self::assertNotNull($wsseFrame);
            self::assertSame('soap-user', $wsseFrame['args'][0]);
            self::assertInstanceOf(\SensitiveParameterValue::class, $wsseFrame['args'][1]);
        }
    }

    public function testRuntimeStackTraceRedactsMtlsCertAndKeyOnWsTrustStsFailure(): void
    {
        $this->bootMinimalLaravelHttpContainer();
        Http::fake([
            'https://sts.example.com/*' => Http::response('STS Internal Error', 500),
        ]);

        $certPem      = "-----BEGIN CERTIFICATE-----\nWSTRUST_RUNTIME_CERT_SECRET\n-----END CERTIFICATE-----";
        $keyPem       = "-----BEGIN PRIVATE KEY-----\nWSTRUST_RUNTIME_KEY_SECRET\n-----END PRIVATE KEY-----";
        $certPassword = 'WSTRUST_RUNTIME_CERT_PASS';

        $authenticator = OutboundAuth::wsTrust(
            stsUrl: 'https://sts.example.com/issue',
            tokenType: 'urn:oasis:names:tc:SAML:2.0:assertion',
            cert: $certPem,
            key: $keyPem,
            certPassword: $certPassword,
        );

        $options = [];

        try {
            $authenticator->authenticate(
                new Request('POST', 'https://soap.example.com/service', [], '<soap:Envelope><soap:Body/></soap:Envelope>'),
                $options,
            );
            self::fail('Expected TokenExchangeException to be thrown');
        } catch (TokenExchangeException $e) {
            $this->assertTraceDoesNotContainSecret($e, 'WSTRUST_RUNTIME_CERT_SECRET');
            $this->assertTraceDoesNotContainSecret($e, 'WSTRUST_RUNTIME_KEY_SECRET');
            $this->assertTraceDoesNotContainSecret($e, $certPassword);

            $fetchFrame = $this->findTraceFrame($e->getTrace(), WsTrustAuthenticator::class, 'fetchToken');
            self::assertNotNull($fetchFrame);
            self::assertInstanceOf(\SensitiveParameterValue::class, $fetchFrame['args'][0]);

            $tokenFrame = $this->findTraceFrame($e->getTrace(), WsTrustAuthenticator::class, 'getSecurityToken');
            self::assertNotNull($tokenFrame);
            self::assertInstanceOf(\SensitiveParameterValue::class, $tokenFrame['args'][0]);

            $authFrame = $this->findTraceFrame($e->getTrace(), WsTrustAuthenticator::class, 'authenticate');
            self::assertNotNull($authFrame);
            self::assertInstanceOf(\SensitiveParameterValue::class, $authFrame['args'][1]);
        }
    }

    public function testSoapMacrosInHttpClientServiceProviderHaveSensitiveParameterOnOptions(): void
    {
        $this->bootMinimalLaravelHttpContainer();
        $app      = Container::getInstance();
        $provider = new HttpClientServiceProvider($app);
        $provider->boot($app->make('events'));

        $pendingMacrosProp = new \ReflectionProperty(PendingRequest::class, 'macros');

        /** @var array<string,callable> $pendingMacros */
        $pendingMacros = $pendingMacrosProp->getValue();
        self::assertArrayHasKey('soap', $pendingMacros);

        $pendingSoapParams = (new \ReflectionFunction($pendingMacros['soap']))->getParameters();
        self::assertEmpty($pendingSoapParams[0]->getAttributes(\SensitiveParameter::class));
        self::assertNotEmpty($pendingSoapParams[1]->getAttributes(\SensitiveParameter::class));

        $factoryMacrosProp = new \ReflectionProperty(Factory::class, 'macros');

        /** @var array<string,callable> $factoryMacros */
        $factoryMacros = $factoryMacrosProp->getValue();
        self::assertArrayHasKey('soap', $factoryMacros);

        $factorySoapParams = (new \ReflectionFunction($factoryMacros['soap']))->getParameters();
        self::assertEmpty($factorySoapParams[0]->getAttributes(\SensitiveParameter::class));
        self::assertNotEmpty($factorySoapParams[1]->getAttributes(\SensitiveParameter::class));
    }

    private function assertTraceDoesNotContainSecret(\Throwable $e, string $secret): void
    {
        self::assertStringNotContainsString($secret, $e->getTraceAsString());
        self::assertStringNotContainsString($secret, print_r($e->getTrace(), true));
    }

    private function bootMinimalLaravelHttpContainer(): void
    {
        Facade::clearResolvedInstances();

        $app = new Container();
        Container::setInstance($app);
        Facade::setFacadeApplication($app);

        $events = new Dispatcher($app);
        $app->singleton('events', static fn () => $events);

        $httpFactory = new Factory($events);
        $app->singleton('http.client.factory', static fn () => $httpFactory);
        $app->alias('http.client.factory', Factory::class);

        $app->singleton('cache', static fn () => new CacheManager($app));
        $app->singleton('config', static fn () => new Repository([
            'cache' => [
                'default' => 'array',
                'stores'  => ['array' => ['driver' => 'array']],
            ],
            'gserverlesssupport' => [
                'http' => [
                    'retry'     => ['enabled' => false],
                    'auth'      => ['enabled' => false],
                    'telemetry' => ['enabled' => false],
                ],
            ],
        ]));
    }

    /**
     * @param array<int,array<string,mixed>> $trace
     *
     * @return null|array<string,mixed>
     */
    private function findTraceFrame(array $trace, string $class, string $function): ?array
    {
        foreach ($trace as $frame) {
            if (($frame['class'] ?? null) === $class && ($frame['function'] ?? null) === $function) {
                return $frame;
            }
        }

        return null;
    }
}
