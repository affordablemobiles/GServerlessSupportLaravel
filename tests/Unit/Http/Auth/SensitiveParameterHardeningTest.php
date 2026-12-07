<?php

declare(strict_types=1);

namespace AffordableMobiles\GServerlessSupportLaravel\Tests\Unit\Http\Auth;

use AffordableMobiles\GServerlessSupportLaravel\Auth\Token\OAuth2;
use AffordableMobiles\GServerlessSupportLaravel\Http\Auth\Contracts\RequestAuthenticatorInterface;
use AffordableMobiles\GServerlessSupportLaravel\Http\Auth\Exceptions\ConfigurationException;
use AffordableMobiles\GServerlessSupportLaravel\Http\Auth\Exceptions\SigningException;
use AffordableMobiles\GServerlessSupportLaravel\Http\Auth\Exceptions\TokenExchangeException;
use AffordableMobiles\GServerlessSupportLaravel\Http\Auth\OutboundAuth;
use AffordableMobiles\GServerlessSupportLaravel\Http\Auth\Strategies\AbstractOAuth2Authenticator;
use AffordableMobiles\GServerlessSupportLaravel\Http\Auth\Strategies\ApiKeyAuthenticator;
use AffordableMobiles\GServerlessSupportLaravel\Http\Auth\Strategies\BasicAuthenticator;
use AffordableMobiles\GServerlessSupportLaravel\Http\Auth\Strategies\ChainAuthenticator;
use AffordableMobiles\GServerlessSupportLaravel\Http\Auth\Strategies\GoogleOAuth2Authenticator;
use AffordableMobiles\GServerlessSupportLaravel\Http\Auth\Strategies\GoogleOidcAuthenticator;
use AffordableMobiles\GServerlessSupportLaravel\Http\Auth\Strategies\MtlsAuthenticator;
use AffordableMobiles\GServerlessSupportLaravel\Http\Auth\Strategies\OAuth1TokenAuthenticator;
use AffordableMobiles\GServerlessSupportLaravel\Http\Auth\Strategies\OAuth2ClientCredentialsAuthenticator;
use AffordableMobiles\GServerlessSupportLaravel\Http\Auth\Strategies\OAuth2JwtBearerAuthenticator;
use AffordableMobiles\GServerlessSupportLaravel\Http\Auth\Strategies\OAuth2PasswordAuthenticator;
use AffordableMobiles\GServerlessSupportLaravel\Http\Auth\Strategies\OAuth2RefreshTokenAuthenticator;
use AffordableMobiles\GServerlessSupportLaravel\Http\Auth\Strategies\PayloadSignatureAuthenticator;
use AffordableMobiles\GServerlessSupportLaravel\Http\Auth\Strategies\WsseAuthenticator;
use AffordableMobiles\GServerlessSupportLaravel\Http\Auth\TokenCache;
use AffordableMobiles\GServerlessSupportLaravel\Http\HttpClientServiceProvider;
use AffordableMobiles\GServerlessSupportLaravel\Http\Middleware\AuthTokenMiddleware;
use AffordableMobiles\GServerlessSupportLaravel\Security\Certificates\CertificateMaterializer;
use AffordableMobiles\GServerlessSupportLaravel\Security\Signers\IAMSigner;
use AffordableMobiles\GServerlessSupportLaravel\Security\Signers\KmsSigner;
use AffordableMobiles\GServerlessSupportLaravel\Security\Signers\OpenSslSigner;
use Google\ApiCore\Call;
use Google\ApiCore\Transport\TransportInterface;
use Google\Auth\FetchAuthTokenInterface;
use Google\Cloud\Kms\V1\Client\KeyManagementServiceClient;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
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
use Psr\Http\Message\UriInterface;

/**
 * @internal
 */
#[CoversClass(OutboundAuth::class)]
#[CoversClass(CertificateMaterializer::class)]
#[CoversClass(IAMSigner::class)]
#[CoversClass(KmsSigner::class)]
#[CoversClass(OpenSslSigner::class)]
final class SensitiveParameterHardeningTest extends TestCase
{
    private false|string $previousExceptionIgnoreArgs         = false;
    private false|string $previousExceptionStringParamMaxLen  = false;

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
    #[DataProvider('provideSensitiveParameterAttributePlacementCases')]
    public function testSensitiveParameterAttributePlacement(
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
    public static function provideSensitiveParameterAttributePlacementCases(): iterable
    {
        // Signers & Certificates
        yield 'OpenSslSigner::__construct' => [
            OpenSslSigner::class,
            '__construct',
            ['privateKey', 'passphrase'],
            ['kid', 'algorithm'],
        ];

        yield 'IAMSigner::__construct' => [
            IAMSigner::class,
            '__construct',
            ['accessTokenResolver'],
            ['serviceAccountEmail', 'kid'],
        ];

        yield 'CertificateMaterializer::normalize' => [
            CertificateMaterializer::class,
            'normalize',
            ['pem'],
            [],
        ];

        yield 'CertificateMaterializer::isPem' => [
            CertificateMaterializer::class,
            'isPem',
            ['value'],
            [],
        ];

        yield 'CertificateMaterializer::bindToRequestOptions' => [
            CertificateMaterializer::class,
            'bindToRequestOptions',
            ['options', 'cert', 'key', 'certPassword', 'keyPassword'],
            ['inMemory'],
        ];

        yield 'CertificateMaterializer::materialize' => [
            CertificateMaterializer::class,
            'materialize',
            ['cert', 'passphrase'],
            [],
        ];

        yield 'CertificateMaterializer::materializePem' => [
            CertificateMaterializer::class,
            'materializePem',
            ['certOrPath'],
            [],
        ];

        // Auth Strategies
        yield 'ApiKeyAuthenticator::__construct' => [
            ApiKeyAuthenticator::class,
            '__construct',
            ['key'],
            ['name', 'in', 'prefix', 'extraHeaders'],
        ];

        yield 'RequestAuthenticatorInterface::authenticate' => [
            RequestAuthenticatorInterface::class,
            'authenticate',
            ['options'],
            ['request'],
        ];

        yield 'BasicAuthenticator::__construct' => [
            BasicAuthenticator::class,
            '__construct',
            ['username', 'password'],
            ['headerName'],
        ];

        yield 'ChainAuthenticator::authenticate' => [
            ChainAuthenticator::class,
            'authenticate',
            ['options'],
            ['request'],
        ];

        yield 'GoogleOAuth2Authenticator::authenticate' => [
            GoogleOAuth2Authenticator::class,
            'authenticate',
            ['options'],
            ['request'],
        ];

        yield 'GoogleOidcAuthenticator::authenticate' => [
            GoogleOidcAuthenticator::class,
            'authenticate',
            ['options'],
            ['request'],
        ];

        yield 'WsseAuthenticator::__construct' => [
            WsseAuthenticator::class,
            '__construct',
            ['secret'],
            ['username', 'headerName', 'binaryDigest', 'nonceLength', 'hexNonce'],
        ];

        yield 'PayloadSignatureAuthenticator::__construct' => [
            PayloadSignatureAuthenticator::class,
            '__construct',
            ['key'],
            ['headerName', 'timestampHeader', 'bodySeparator', 'extraHeaders', 'algorithm', 'signatureFormat', 'signerType'],
        ];

        yield 'MtlsAuthenticator::__construct' => [
            MtlsAuthenticator::class,
            '__construct',
            ['cert', 'key', 'certPassword', 'keyPassword'],
            ['inMemory'],
        ];

        yield 'OAuth1TokenAuthenticator::__construct' => [
            OAuth1TokenAuthenticator::class,
            '__construct',
            ['consumerSecret', 'tokenId', 'tokenSecret'],
            ['consumerKey', 'realm', 'signatureMethod'],
        ];

        yield 'OAuth1TokenAuthenticator::calculateSignature' => [
            OAuth1TokenAuthenticator::class,
            'calculateSignature',
            ['key'],
            ['baseString'],
        ];

        yield 'OAuth2ClientCredentialsAuthenticator::__construct' => [
            OAuth2ClientCredentialsAuthenticator::class,
            '__construct',
            ['clientSecret', 'tokenClientOptions'],
            ['tokenUrl', 'clientId', 'scope', 'audience', 'authMethod', 'headerName', 'tokenType', 'fallbackTtl', 'bufferSeconds'],
        ];

        yield 'OAuth2ClientCredentialsAuthenticator::fetchToken' => [
            OAuth2ClientCredentialsAuthenticator::class,
            'fetchToken',
            ['options'],
            [],
        ];

        yield 'OAuth2PasswordAuthenticator::__construct' => [
            OAuth2PasswordAuthenticator::class,
            '__construct',
            ['clientSecret', 'password', 'tokenClientOptions'],
            ['tokenUrl', 'clientId', 'username', 'scope', 'authMethod', 'headerName', 'tokenType', 'fallbackTtl', 'bufferSeconds'],
        ];

        yield 'OAuth2PasswordAuthenticator::fetchToken' => [
            OAuth2PasswordAuthenticator::class,
            'fetchToken',
            ['options'],
            [],
        ];

        yield 'OAuth2RefreshTokenAuthenticator::__construct' => [
            OAuth2RefreshTokenAuthenticator::class,
            '__construct',
            ['clientSecret', 'refreshToken', 'tokenClientOptions'],
            ['tokenUrl', 'clientId', 'scope', 'authMethod', 'onTokenRefreshed', 'headerName', 'tokenType', 'fallbackTtl', 'bufferSeconds'],
        ];

        yield 'OAuth2RefreshTokenAuthenticator::authenticate' => [
            OAuth2RefreshTokenAuthenticator::class,
            'authenticate',
            ['options'],
            ['request'],
        ];

        yield 'OAuth2RefreshTokenAuthenticator::getFamilyLockKey' => [
            OAuth2RefreshTokenAuthenticator::class,
            'getFamilyLockKey',
            ['runtimeOptions'],
            [],
        ];

        yield 'OAuth2RefreshTokenAuthenticator::buildCacheKeyForRefreshToken' => [
            OAuth2RefreshTokenAuthenticator::class,
            'buildCacheKeyForRefreshToken',
            ['refreshTokenValue'],
            [],
        ];

        yield 'OAuth2RefreshTokenAuthenticator::fetchToken' => [
            OAuth2RefreshTokenAuthenticator::class,
            'fetchToken',
            ['options'],
            [],
        ];

        yield 'OAuth2RefreshTokenAuthenticator::resolveCallable' => [
            OAuth2RefreshTokenAuthenticator::class,
            'resolveCallable',
            ['target'],
            [],
        ];

        yield 'OAuth2JwtBearerAuthenticator::__construct' => [
            OAuth2JwtBearerAuthenticator::class,
            '__construct',
            ['signer', 'basicAuth', 'tokenClientOptions'],
            ['tokenUrl', 'claims', 'grantType', 'scope', 'includeJti', 'jwtTtl', 'fallbackTtl', 'bufferSeconds'],
        ];

        yield 'OAuth2JwtBearerAuthenticator::fetchToken' => [
            OAuth2JwtBearerAuthenticator::class,
            'fetchToken',
            ['options'],
            [],
        ];

        yield 'OAuth2JwtBearerAuthenticator::resolveSigner' => [
            OAuth2JwtBearerAuthenticator::class,
            'resolveSigner',
            ['signer'],
            [],
        ];

        yield 'OAuth2JwtBearerAuthenticator::computeSignerFingerprint' => [
            OAuth2JwtBearerAuthenticator::class,
            'computeSignerFingerprint',
            ['rawSignerConfig'],
            ['resolvedSigner'],
        ];

        yield 'AbstractOAuth2Authenticator::__construct' => [
            AbstractOAuth2Authenticator::class,
            '__construct',
            ['tokenClientOptions'],
            ['tokenUrl', 'headerName', 'tokenType', 'extraResourceHeaders', 'tokenResponseKey', 'fallbackTtl', 'bufferSeconds'],
        ];

        yield 'AbstractOAuth2Authenticator::authenticate' => [
            AbstractOAuth2Authenticator::class,
            'authenticate',
            ['options'],
            ['request'],
        ];

        yield 'AbstractOAuth2Authenticator::calculateLockLeaseSeconds' => [
            AbstractOAuth2Authenticator::class,
            'calculateLockLeaseSeconds',
            ['runtimeOptions'],
            [],
        ];

        yield 'AbstractOAuth2Authenticator::resolveEffectiveCacheKey' => [
            AbstractOAuth2Authenticator::class,
            'resolveEffectiveCacheKey',
            ['runtimeOptions'],
            [],
        ];

        yield 'AbstractOAuth2Authenticator::appendEffectiveAuthIdentity' => [
            AbstractOAuth2Authenticator::class,
            'appendEffectiveAuthIdentity',
            ['runtimeOptions'],
            ['baseKey'],
        ];

        yield 'AbstractOAuth2Authenticator::buildBasicAuthHeader' => [
            AbstractOAuth2Authenticator::class,
            'buildBasicAuthHeader',
            ['clientSecret'],
            ['clientId'],
        ];

        yield 'AbstractOAuth2Authenticator::buildClientAuthRequestOptions' => [
            AbstractOAuth2Authenticator::class,
            'buildClientAuthRequestOptions',
            ['params', 'clientSecret'],
            ['clientId', 'authMethod'],
        ];

        yield 'AbstractOAuth2Authenticator::executeTokenRequest' => [
            AbstractOAuth2Authenticator::class,
            'executeTokenRequest',
            ['requestOptions', 'runtimeOptions'],
            [],
        ];

        yield 'GoogleOidcAuthenticator::extractJwtExpiresIn' => [
            GoogleOidcAuthenticator::class,
            'extractJwtExpiresIn',
            ['jwt'],
            [],
        ];

        // OutboundAuth static factories
        yield 'OutboundAuth::registerForRequest' => [
            OutboundAuth::class,
            'registerForRequest',
            ['config'],
            ['pattern'],
        ];

        yield 'OutboundAuth::clientCredentials' => [
            OutboundAuth::class,
            'clientCredentials',
            ['clientSecret', 'tokenClientOptions'],
            ['tokenUrl', 'clientId', 'scope', 'audience', 'authMethod', 'headerName', 'tokenType', 'fallbackTtl', 'bufferSeconds'],
        ];

        yield 'OutboundAuth::password' => [
            OutboundAuth::class,
            'password',
            ['clientSecret', 'password', 'tokenClientOptions'],
            ['tokenUrl', 'clientId', 'username', 'scope', 'authMethod', 'headerName', 'tokenType', 'fallbackTtl', 'bufferSeconds'],
        ];

        yield 'OutboundAuth::refreshToken' => [
            OutboundAuth::class,
            'refreshToken',
            ['clientSecret', 'refreshToken', 'tokenClientOptions'],
            ['tokenUrl', 'clientId', 'scope', 'authMethod', 'onTokenRefreshed', 'headerName', 'tokenType', 'fallbackTtl', 'bufferSeconds'],
        ];

        yield 'OutboundAuth::jwtBearer' => [
            OutboundAuth::class,
            'jwtBearer',
            ['signer', 'basicAuth', 'tokenClientOptions'],
            ['tokenUrl', 'claims', 'grantType', 'scope', 'includeJti', 'jwtTtl', 'fallbackTtl', 'bufferSeconds'],
        ];

        yield 'OutboundAuth::oauth1Tba' => [
            OutboundAuth::class,
            'oauth1Tba',
            ['consumerSecret', 'tokenId', 'tokenSecret'],
            ['consumerKey', 'realm', 'signatureMethod'],
        ];

        yield 'OutboundAuth::apiKey' => [
            OutboundAuth::class,
            'apiKey',
            ['key'],
            ['name', 'in', 'prefix', 'extraHeaders'],
        ];

        yield 'OutboundAuth::basic' => [
            OutboundAuth::class,
            'basic',
            ['username', 'password'],
            ['headerName'],
        ];

        yield 'OutboundAuth::wsse' => [
            OutboundAuth::class,
            'wsse',
            ['secret', 'password'],
            ['username', 'headerName', 'binaryDigest', 'nonceLength', 'hexNonce'],
        ];

        yield 'OutboundAuth::payloadSignature' => [
            OutboundAuth::class,
            'payloadSignature',
            ['key'],
            ['headerName', 'timestampHeader', 'bodySeparator', 'extraHeaders', 'algorithm', 'signatureFormat', 'signerType'],
        ];

        yield 'OutboundAuth::mtls' => [
            OutboundAuth::class,
            'mtls',
            ['cert', 'key', 'certPassword', 'keyPassword'],
            ['inMemory'],
        ];

        yield 'OutboundAuth::fromConfig' => [
            OutboundAuth::class,
            'fromConfig',
            ['config'],
            [],
        ];

        yield 'OutboundAuth::resolveCustomOrClassDriver' => [
            OutboundAuth::class,
            'resolveCustomOrClassDriver',
            ['config'],
            ['driver'],
        ];

        // TokenCache, AuthTokenMiddleware & legacy OAuth2::validateToken
        yield 'TokenCache::key' => [
            TokenCache::class,
            'key',
            ['params'],
            [],
        ];

        yield 'TokenCache::normalizeForKey' => [
            TokenCache::class,
            'normalizeForKey',
            ['value'],
            ['depth', 'visitedObjects'],
        ];

        yield 'TokenCache::remember' => [
            TokenCache::class,
            'remember',
            ['callback'],
            ['key', 'fallbackTtl', 'bufferSeconds', 'lockLeaseSeconds', 'lockWaitSeconds'],
        ];

        yield 'TokenCache::synchronize' => [
            TokenCache::class,
            'synchronize',
            ['callback'],
            ['lockKey', 'leaseSeconds', 'waitSeconds'],
        ];

        yield 'AuthTokenMiddleware::__construct' => [
            AuthTokenMiddleware::class,
            '__construct',
            ['audienceMap'],
            ['audienceSource', 'tokenTypeSource'],
        ];

        yield 'AuthTokenMiddleware::factory' => [
            AuthTokenMiddleware::class,
            'factory',
            ['audienceMap'],
            [],
        ];

        yield 'AuthTokenMiddleware::dereferenceConfigPointer' => [
            AuthTokenMiddleware::class,
            'dereferenceConfigPointer',
            ['value'],
            [],
        ];

        yield 'AuthTokenMiddleware::resolveAuthenticator' => [
            AuthTokenMiddleware::class,
            'resolveAuthenticator',
            ['options'],
            ['request'],
        ];

        yield 'AuthTokenMiddleware::applyTransportOptions' => [
            AuthTokenMiddleware::class,
            'applyTransportOptions',
            ['config', 'options'],
            [],
        ];

        yield 'AuthTokenMiddleware::retryWithFreshToken' => [
            AuthTokenMiddleware::class,
            'retryWithFreshToken',
            ['options'],
            ['handler', 'request', 'authenticator', 'scopeToken'],
        ];

        yield 'AuthTokenMiddleware::stripCrossOriginAuth' => [
            AuthTokenMiddleware::class,
            'stripCrossOriginAuth',
            ['options'],
            ['request', 'scopeToken', 'currentOrigin'],
        ];

        yield 'OAuth2::validateToken' => [
            OAuth2::class,
            'validateToken',
            ['token'],
            [],
        ];
    }

    public function testRuntimeStackTraceRedactsSecretsInOAuth1AndOutboundAuthFactory(): void
    {
        $consumerSecret = 'SUPER_SECRET_CONSUMER_999';
        $tokenId        = 'ACCESS_TOKEN_ID_888';
        $tokenSecret    = 'SUPER_SECRET_TOKEN_777';

        try {
            OutboundAuth::oauth1Tba(
                consumerKey: 'public-consumer-key',
                consumerSecret: $consumerSecret,
                tokenId: $tokenId,
                tokenSecret: $tokenSecret,
                signatureMethod: 'MD5-UNSUPPORTED',
            );
            self::fail('Expected ConfigurationException to be thrown');
        } catch (ConfigurationException $e) {
            $this->assertTraceDoesNotContainSecret($e, $consumerSecret);
            $this->assertTraceDoesNotContainSecret($e, $tokenId);
            $this->assertTraceDoesNotContainSecret($e, $tokenSecret);

            $ctorFrame    = $this->findTraceFrame($e->getTrace(), OAuth1TokenAuthenticator::class, '__construct');
            $factoryFrame = $this->findTraceFrame($e->getTrace(), OutboundAuth::class, 'oauth1Tba');

            self::assertNotNull($ctorFrame);
            self::assertSame('public-consumer-key', $ctorFrame['args'][0]);
            self::assertInstanceOf(\SensitiveParameterValue::class, $ctorFrame['args'][1]);
            self::assertInstanceOf(\SensitiveParameterValue::class, $ctorFrame['args'][2]);
            self::assertInstanceOf(\SensitiveParameterValue::class, $ctorFrame['args'][3]);

            self::assertNotNull($factoryFrame);
            self::assertSame('public-consumer-key', $factoryFrame['args'][0]);
            self::assertInstanceOf(\SensitiveParameterValue::class, $factoryFrame['args'][1]);
            self::assertInstanceOf(\SensitiveParameterValue::class, $factoryFrame['args'][2]);
            self::assertInstanceOf(\SensitiveParameterValue::class, $factoryFrame['args'][3]);
        }
    }

    public function testRuntimeStackTraceRedactsPrivateKeyAndBasicAuthInJwtBearer(): void
    {
        $privateKeyPem = "-----BEGIN PRIVATE KEY-----\nSECRET_KEY_MATERIAL_ABC\n-----END PRIVATE KEY-----";
        $basicAuthPass = 'BASIC_AUTH_SECRET_XYZ';

        try {
            OutboundAuth::jwtBearer(
                tokenUrl: 'https://auth.example.com/oauth/token',
                signer: [
                    'type'        => 'unknown_signer_driver',
                    'private_key' => $privateKeyPem,
                ],
                claims: ['iss' => 'service-a'],
                basicAuth: ['client-user', $basicAuthPass],
            );
            self::fail('Expected ConfigurationException to be thrown');
        } catch (ConfigurationException $e) {
            $this->assertTraceDoesNotContainSecret($e, 'SECRET_KEY_MATERIAL_ABC');
            $this->assertTraceDoesNotContainSecret($e, $basicAuthPass);

            $resolveFrame = $this->findTraceFrame($e->getTrace(), OAuth2JwtBearerAuthenticator::class, 'resolveSigner');
            $ctorFrame    = $this->findTraceFrame($e->getTrace(), OAuth2JwtBearerAuthenticator::class, '__construct');
            $factoryFrame = $this->findTraceFrame($e->getTrace(), OutboundAuth::class, 'jwtBearer');

            self::assertNotNull($resolveFrame);
            self::assertInstanceOf(\SensitiveParameterValue::class, $resolveFrame['args'][0]);

            self::assertNotNull($ctorFrame);
            self::assertSame('https://auth.example.com/oauth/token', $ctorFrame['args'][0]);
            self::assertInstanceOf(\SensitiveParameterValue::class, $ctorFrame['args'][1]);
            self::assertInstanceOf(\SensitiveParameterValue::class, $ctorFrame['args'][4]);

            self::assertNotNull($factoryFrame);
            self::assertInstanceOf(\SensitiveParameterValue::class, $factoryFrame['args'][1]);
            self::assertInstanceOf(\SensitiveParameterValue::class, $factoryFrame['args'][4]);
        }
    }

    public function testRuntimeStackTraceRedactsPrivateKeyAndPassphraseInOpenSslSigner(): void
    {
        $privateKeyPem = "-----BEGIN PRIVATE KEY-----\nTOP_SECRET_PEM_BODY\n-----END PRIVATE KEY-----";
        $passphrase    = 'TOP_SECRET_PASSPHRASE_123';

        try {
            // @phpstan-ignore-next-line Intentionally pass invalid 4th arg type to capture constructor stack frame
            new OpenSslSigner($privateKeyPem, $passphrase, 'kid-1', ['invalid-algo-type']);
            self::fail('Expected TypeError to be thrown');
        } catch (\TypeError $e) {
            $this->assertTraceDoesNotContainSecret($e, 'TOP_SECRET_PEM_BODY');
            $this->assertTraceDoesNotContainSecret($e, $passphrase);

            $ctorFrame = $this->findTraceFrame($e->getTrace(), OpenSslSigner::class, '__construct');
            self::assertNotNull($ctorFrame);
            self::assertInstanceOf(\SensitiveParameterValue::class, $ctorFrame['args'][0]);
            self::assertInstanceOf(\SensitiveParameterValue::class, $ctorFrame['args'][1]);
            self::assertSame('kid-1', $ctorFrame['args'][2]);
        }
    }

    public function testRuntimeStackTraceRedactsCertAndKeyInCertificateMaterializer(): void
    {
        $certPem      = "-----BEGIN CERTIFICATE-----\nCERT_BUNDLE_SECRET\n-----END CERTIFICATE-----";
        $keyPem       = "-----BEGIN PRIVATE KEY-----\nPRIVATE_KEY_SECRET\n-----END PRIVATE KEY-----";
        $certPassword = 'CERT_PASSWORD_SECRET';
        $keyPassword  = 'KEY_PASSWORD_SECRET';
        $options      = [];

        try {
            // @phpstan-ignore-next-line Intentionally pass invalid 6th arg type to capture method stack frame
            CertificateMaterializer::bindToRequestOptions($options, $certPem, $keyPem, $certPassword, $keyPassword, 'not-a-bool');
            self::fail('Expected TypeError to be thrown');
        } catch (\TypeError $e) {
            $this->assertTraceDoesNotContainSecret($e, 'CERT_BUNDLE_SECRET');
            $this->assertTraceDoesNotContainSecret($e, 'PRIVATE_KEY_SECRET');
            $this->assertTraceDoesNotContainSecret($e, $certPassword);
            $this->assertTraceDoesNotContainSecret($e, $keyPassword);

            $frame = $this->findTraceFrame($e->getTrace(), CertificateMaterializer::class, 'bindToRequestOptions');
            self::assertNotNull($frame);
            self::assertInstanceOf(\SensitiveParameterValue::class, $frame['args'][1]);
            self::assertInstanceOf(\SensitiveParameterValue::class, $frame['args'][2]);
            self::assertInstanceOf(\SensitiveParameterValue::class, $frame['args'][3]);
            self::assertInstanceOf(\SensitiveParameterValue::class, $frame['args'][4]);
        }
    }

    public function testRuntimeStackTraceRedactsConfigInFromConfigAndTokenRequestOptions(): void
    {
        $secretValue = 'FROM_CONFIG_CLIENT_SECRET_42';

        try {
            OutboundAuth::fromConfig([
                'driver'        => 'unknown_driver_name',
                'client_secret' => $secretValue,
            ]);
            self::fail('Expected ConfigurationException to be thrown');
        } catch (ConfigurationException $e) {
            $this->assertTraceDoesNotContainSecret($e, $secretValue);

            $fromConfigFrame = $this->findTraceFrame($e->getTrace(), OutboundAuth::class, 'fromConfig');
            self::assertNotNull($fromConfigFrame);
            self::assertInstanceOf(\SensitiveParameterValue::class, $fromConfigFrame['args'][0]);
        }

        // Verify AbstractOAuth2Authenticator::executeTokenRequest masks $requestOptions on token failure
        $this->bootMinimalLaravelHttpContainer();
        Http::fake([
            'https://auth.example.com/oauth/token' => Http::response(['error' => 'server_error'], 500),
        ]);

        $clientSecret  = 'OAUTH2_RUNTIME_SECRET_987';
        $authenticator = OutboundAuth::clientCredentials(
            tokenUrl: 'https://auth.example.com/oauth/token',
            clientId: 'client-123',
            clientSecret: $clientSecret,
            authMethod: 'client_secret_post',
        );

        try {
            $authenticator->authenticate(new Request('GET', 'https://api.example.com/resource'));
            self::fail('Expected TokenExchangeException to be thrown');
        } catch (TokenExchangeException $e) {
            $this->assertTraceDoesNotContainSecret($e, $clientSecret);

            $execFrame = $this->findTraceFrame($e->getTrace(), AbstractOAuth2Authenticator::class, 'executeTokenRequest');
            self::assertNotNull($execFrame);
            self::assertInstanceOf(\SensitiveParameterValue::class, $execFrame['args'][0]);
        }
    }

    public function testRuntimeStackTraceRedactsSecretsInTokenCacheNormalizeForKey(): void
    {
        $deepSecret = 'TOKEN_CACHE_DEEP_SECRET_555';
        $nested     = ['secret' => $deepSecret];
        for ($i = 0; $i <= TokenCache::MAX_KEY_DEPTH + 1; ++$i) {
            $nested = ['level' => $nested];
        }

        try {
            TokenCache::key($nested);
            self::fail('Expected InvalidArgumentException to be thrown');
        } catch (\InvalidArgumentException $e) {
            $this->assertTraceDoesNotContainSecret($e, $deepSecret);

            $keyFrame       = $this->findTraceFrame($e->getTrace(), TokenCache::class, 'key');
            $normalizeFrame = $this->findTraceFrame($e->getTrace(), TokenCache::class, 'normalizeForKey');

            self::assertNotNull($keyFrame);
            self::assertInstanceOf(\SensitiveParameterValue::class, $keyFrame['args'][0]);

            self::assertNotNull($normalizeFrame);
            self::assertInstanceOf(\SensitiveParameterValue::class, $normalizeFrame['args'][0]);
        }
    }

    public function testIamSignerRedactsAndTruncatesFailedResponseBodyWithExceptionRedactor(): void
    {
        $this->bootMinimalLaravelHttpContainer();

        $longPadding = str_repeat('x', 300);
        Http::fake([
            'https://iamcredentials.googleapis.com/*' => Http::response(
                'Upstream error at https://admin:supersecret@iam.internal.example/v1/sign?access_token=LIVE_TOKEN_999&api_key=KEY_888 '.$longPadding,
                403,
            ),
        ]);

        $signer = new IAMSigner(
            serviceAccountEmail: 'signer@my-project.iam.gserviceaccount.com',
            accessTokenResolver: static fn (): string => 'fake-google-access-token',
        );

        try {
            $signer->sign('header.payload');
            self::fail('Expected SigningException to be thrown');
        } catch (SigningException $e) {
            self::assertStringContainsString('IAM signBlob returned HTTP 403:', $e->getMessage());
            self::assertStringNotContainsString('supersecret', $e->getMessage());
            self::assertStringNotContainsString('LIVE_TOKEN_999', $e->getMessage());
            self::assertStringNotContainsString('KEY_888', $e->getMessage());
            self::assertStringContainsString('REDACTED', $e->getMessage());
            self::assertStringEndsWith(' (truncated...)', $e->getMessage());
        }
    }

    public function testIamSignerUsesFallbackMessageWhenFailedResponseBodyIsEmpty(): void
    {
        $this->bootMinimalLaravelHttpContainer();

        Http::fake([
            'https://iamcredentials.googleapis.com/*' => Http::response('', 502),
        ]);

        $signer = new IAMSigner(
            serviceAccountEmail: 'signer@my-project.iam.gserviceaccount.com',
            accessTokenResolver: static fn (): string => 'fake-google-access-token',
        );

        $this->expectException(SigningException::class);
        $this->expectExceptionMessage('IAM signBlob returned HTTP 502: No response body');

        $signer->sign('header.payload');
    }

    public function testRuntimeStackTraceRedactsMtlsOptionsAcrossChainedOAuth2TokenFailure(): void
    {
        $this->bootMinimalLaravelHttpContainer();
        Http::fake([
            'https://auth.example.com/oauth/token' => Http::response(['error' => 'server_error'], 500),
        ]);

        $certPem      = "-----BEGIN CERTIFICATE-----\nCHAINED_MTLS_CERT_SECRET\n-----END CERTIFICATE-----";
        $keyPem       = "-----BEGIN PRIVATE KEY-----\nCHAINED_MTLS_KEY_SECRET\n-----END PRIVATE KEY-----";
        $certPassword = 'CHAINED_CERT_PASS_999';
        $clientSecret = 'CHAINED_CLIENT_SECRET_888';

        $chain = OutboundAuth::chain([
            OutboundAuth::mtls($certPem, $keyPem, $certPassword, $certPassword),
            OutboundAuth::clientCredentials(
                tokenUrl: 'https://auth.example.com/oauth/token',
                clientId: 'client-chain',
                clientSecret: $clientSecret,
            ),
        ]);

        $options = [];

        try {
            $chain->authenticate(new Request('GET', 'https://api.example.com/resource'), $options);
            self::fail('Expected TokenExchangeException to be thrown');
        } catch (TokenExchangeException $e) {
            $this->assertTraceDoesNotContainSecret($e, 'CHAINED_MTLS_CERT_SECRET');
            $this->assertTraceDoesNotContainSecret($e, 'CHAINED_MTLS_KEY_SECRET');
            $this->assertTraceDoesNotContainSecret($e, $certPassword);
            $this->assertTraceDoesNotContainSecret($e, $clientSecret);

            $execFrame = $this->findTraceFrame($e->getTrace(), AbstractOAuth2Authenticator::class, 'executeTokenRequest');
            self::assertNotNull($execFrame);
            self::assertInstanceOf(\SensitiveParameterValue::class, $execFrame['args'][0]);
            self::assertInstanceOf(\SensitiveParameterValue::class, $execFrame['args'][1]);

            $fetchFrame = $this->findTraceFrame($e->getTrace(), OAuth2ClientCredentialsAuthenticator::class, 'fetchToken');
            self::assertNotNull($fetchFrame);
            self::assertInstanceOf(\SensitiveParameterValue::class, $fetchFrame['args'][0]);

            $authFrame = $this->findTraceFrame($e->getTrace(), AbstractOAuth2Authenticator::class, 'authenticate');
            self::assertNotNull($authFrame);
            self::assertInstanceOf(\SensitiveParameterValue::class, $authFrame['args'][1]);

            $chainFrame = $this->findTraceFrame($e->getTrace(), ChainAuthenticator::class, 'authenticate');
            self::assertNotNull($chainFrame);
            self::assertInstanceOf(\SensitiveParameterValue::class, $chainFrame['args'][1]);
        }
    }

    public function testRuntimeStackTraceRedactsSecretsInAuthTokenMiddlewareOptions(): void
    {
        $this->bootMinimalLaravelHttpContainer();

        $secret     = 'MIDDLEWARE_OPTIONS_SECRET_777';
        $middleware = (new AuthTokenMiddleware())(static fn ($request, $options) => null);

        try {
            $middleware(
                new Request('GET', 'https://api.example.com/resource'),
                [
                    'outbound_auth' => [
                        'driver'        => 'nonexistent_auth_driver',
                        'client_secret' => $secret,
                    ],
                ],
            );
            self::fail('Expected ConfigurationException to be thrown');
        } catch (ConfigurationException $e) {
            $this->assertTraceDoesNotContainSecret($e, $secret);

            $resolveFrame = $this->findTraceFrame($e->getTrace(), AuthTokenMiddleware::class, 'resolveAuthenticator');
            self::assertNotNull($resolveFrame);
            self::assertInstanceOf(\SensitiveParameterValue::class, $resolveFrame['args'][1]);
        }
    }

    public function testRuntimeStackTraceRedactsPreEncodedBasicCredentialAndRefreshTokenResolveCallable(): void
    {
        $basicSecret = 'Basic dXNlcjpTVVBFUl9TRUNSRVRfUEFTUw==';

        try {
            // @phpstan-ignore-next-line Intentionally pass invalid 3rd arg type to inspect stack trace
            OutboundAuth::basic($basicSecret, null, ['invalid-header-name']);
            self::fail('Expected TypeError to be thrown');
        } catch (\TypeError $e) {
            $this->assertTraceDoesNotContainSecret($e, $basicSecret);

            $frame = $this->findTraceFrame($e->getTrace(), OutboundAuth::class, 'basic');
            self::assertNotNull($frame);
            self::assertInstanceOf(\SensitiveParameterValue::class, $frame['args'][0]);
            self::assertInstanceOf(\SensitiveParameterValue::class, $frame['args'][1]);
        }

        $rawRefreshToken = 'RAW_REFRESH_TOKEN_SECRET_XYZ';
        $autoloader      = static function (string $class) use ($rawRefreshToken): void {
            if ($class === $rawRefreshToken) {
                throw new \RuntimeException('Simulated autoload failure');
            }
        };
        spl_autoload_register($autoloader);

        try {
            $auth = new class('https://auth.example.com/token', 'cid', 'csec', $rawRefreshToken) extends OAuth2RefreshTokenAuthenticator {
                public function exposeResolveCallable(): ?callable
                {
                    return $this->resolveCallable($this->refreshToken);
                }
            };

            try {
                $auth->exposeResolveCallable();
                self::fail('Expected RuntimeException to be thrown');
            } catch (\RuntimeException $e) {
                $frame = $this->findTraceFrame($e->getTrace(), OAuth2RefreshTokenAuthenticator::class, 'resolveCallable');
                self::assertNotNull($frame);
                self::assertInstanceOf(\SensitiveParameterValue::class, $frame['args'][0]);
            }
        } finally {
            spl_autoload_unregister($autoloader);
        }
    }

    public function testHttpClientServiceProviderMacrosAndLegacyAnonymousAuthenticatorHaveSensitiveParameters(): void
    {
        $this->bootMinimalLaravelHttpContainer();
        $app      = Container::getInstance();
        $provider = new HttpClientServiceProvider($app);
        $provider->boot($app->make('events'));

        $macrosProp = new \ReflectionProperty(PendingRequest::class, 'macros');

        /** @var array<string,callable> $macros */
        $macros = $macrosProp->getValue();

        self::assertArrayHasKey('withOutboundAuth', $macros);
        self::assertArrayHasKey('withClientCert', $macros);

        $outboundAuthRef = new \ReflectionFunction($macros['withOutboundAuth']);
        self::assertNotEmpty($outboundAuthRef->getParameters()[0]->getAttributes(\SensitiveParameter::class));

        $clientCertRef    = new \ReflectionFunction($macros['withClientCert']);
        $clientCertParams = $clientCertRef->getParameters();
        self::assertNotEmpty($clientCertParams[0]->getAttributes(\SensitiveParameter::class));
        self::assertNotEmpty($clientCertParams[1]->getAttributes(\SensitiveParameter::class));
        self::assertNotEmpty($clientCertParams[2]->getAttributes(\SensitiveParameter::class));
        self::assertNotEmpty($clientCertParams[3]->getAttributes(\SensitiveParameter::class));
        self::assertEmpty($clientCertParams[4]->getAttributes(\SensitiveParameter::class));

        // Verify runtime redaction through PendingRequest::withClientCert macro
        $certPem = "-----BEGIN CERTIFICATE-----\nMACRO_CERT_SECRET\n-----END CERTIFICATE-----";
        $keyPem  = "-----BEGIN PRIVATE KEY-----\nMACRO_KEY_SECRET\n-----END PRIVATE KEY-----";

        try {
            // @phpstan-ignore-next-line Intentionally pass invalid 5th arg type (array cannot coerce to bool) to verify macro closure redaction
            Http::withClientCert($certPem, $keyPem, 'MACRO_CERT_PASS', 'MACRO_KEY_PASS', ['not-a-bool']);
            self::fail('Expected TypeError to be thrown');
        } catch (\TypeError $e) {
            // Frame 0 is our HttpClientServiceProvider macro closure (upstream Laravel Facade::__callStatic / Macroable::__call are outside our code)
            $macroFrame = $e->getTrace()[0] ?? null;
            self::assertNotNull($macroFrame);
            self::assertInstanceOf(\SensitiveParameterValue::class, $macroFrame['args'][0]);
            self::assertInstanceOf(\SensitiveParameterValue::class, $macroFrame['args'][1]);
            self::assertInstanceOf(\SensitiveParameterValue::class, $macroFrame['args'][2]);
            self::assertInstanceOf(\SensitiveParameterValue::class, $macroFrame['args'][3]);

            $macroArgsDump = print_r($macroFrame['args'], true);
            self::assertStringNotContainsString('MACRO_CERT_SECRET', $macroArgsDump);
            self::assertStringNotContainsString('MACRO_KEY_SECRET', $macroArgsDump);
            self::assertStringNotContainsString('MACRO_CERT_PASS', $macroArgsDump);
            self::assertStringNotContainsString('MACRO_KEY_PASS', $macroArgsDump);
        }

        // Verify legacy anonymous bearer-token authenticator inside AuthTokenMiddleware carries #[\SensitiveParameter]
        $legacyMiddleware = new class(static fn (): string => 'aud', static fn (): string => 'oauth2') extends AuthTokenMiddleware {
            public function exposeResolve(Request $request): ?RequestAuthenticatorInterface
            {
                $options = [];

                return $this->resolveAuthenticator($request, $options);
            }

            protected function fetchDynamicToken(UriInterface $request_uri): ?string
            {
                return 'LEGACY_DYNAMIC_BEARER_TOKEN';
            }
        };

        $anonAuthenticator = $legacyMiddleware->exposeResolve(new Request('GET', 'https://legacy.example.com/resource'));
        self::assertNotNull($anonAuthenticator);

        $anonCtor = new \ReflectionMethod($anonAuthenticator, '__construct');
        self::assertNotEmpty($anonCtor->getParameters()[0]->getAttributes(\SensitiveParameter::class));

        $anonAuth = new \ReflectionMethod($anonAuthenticator, 'authenticate');
        self::assertNotEmpty($anonAuth->getParameters()[1]->getAttributes(\SensitiveParameter::class));
    }

    public function testIamSignerAndKmsSignerRedactGenericThrowableErrorMessages(): void
    {
        // IAMSigner generic Throwable path (outside Laravel facade container)
        $iamSigner = new IAMSigner(
            serviceAccountEmail: 'signer@my-project.iam.gserviceaccount.com',
            accessTokenResolver: static function (): string {
                throw new \RuntimeException('Failed contacting https://user:IAM_PASS_SECRET@meta.internal/token?access_token=IAM_TOK_SECRET');
            },
        );

        try {
            $iamSigner->sign('header.payload');
            self::fail('Expected SigningException to be thrown');
        } catch (SigningException $e) {
            self::assertStringNotContainsString('IAM_PASS_SECRET', $e->getMessage());
            self::assertStringNotContainsString('IAM_TOK_SECRET', $e->getMessage());
            self::assertStringContainsString('[REDACTED]', $e->getMessage());
            self::assertNotNull($e->getPrevious());
            self::assertStringNotContainsString('IAM_PASS_SECRET', $e->getPrevious()->getMessage());
            self::assertStringNotContainsString('IAM_TOK_SECRET', $e->getPrevious()->getMessage());
        }

        // KmsSigner generic Throwable path
        if (class_exists(KeyManagementServiceClient::class)) {
            $transport = new class implements TransportInterface {
                public function startUnaryCall(Call $call, array $options): PromiseInterface
                {
                    return Create::rejectionFor(
                        new \RuntimeException('KMS failed via https://admin:KMS_PASS_SECRET@kms.internal/sign?api_key=KMS_KEY_SECRET')
                    );
                }

                public function startBidiStreamingCall(Call $call, array $options): void
                {
                    throw new \BadMethodCallException('Unused');
                }

                public function startClientStreamingCall(Call $call, array $options): void
                {
                    throw new \BadMethodCallException('Unused');
                }

                public function startServerStreamingCall(Call $call, array $options): void
                {
                    throw new \BadMethodCallException('Unused');
                }

                public function close(): void {}
            };

            $creds = new class implements FetchAuthTokenInterface {
                public function fetchAuthToken(?callable $httpHandler = null): array
                {
                    return ['access_token' => 'dummy'];
                }

                public function getCacheKey(): string
                {
                    return 'dummy';
                }

                public function getLastReceivedToken(): ?array
                {
                    return null;
                }
            };

            $kmsClient = new KeyManagementServiceClient([
                'transport'   => $transport,
                'credentials' => $creds,
            ]);

            $kmsSigner = new KmsSigner(
                keyVersionName: 'projects/p/locations/global/keyRings/r/cryptoKeys/k/cryptoKeyVersions/1',
                kmsClient: $kmsClient,
            );

            try {
                $kmsSigner->sign('header.payload');
                self::fail('Expected SigningException to be thrown');
            } catch (SigningException $e) {
                self::assertStringNotContainsString('KMS_PASS_SECRET', $e->getMessage());
                self::assertStringNotContainsString('KMS_KEY_SECRET', $e->getMessage());
                self::assertStringContainsString('[REDACTED]', $e->getMessage());
                self::assertNotNull($e->getPrevious());
                self::assertStringNotContainsString('KMS_PASS_SECRET', $e->getPrevious()->getMessage());
            }
        }
    }

    private function assertTraceDoesNotContainSecret(\Throwable $e, string $secret): void
    {
        self::assertStringNotContainsString($secret, $e->getTraceAsString());
        self::assertStringNotContainsString($secret, print_r($e->getTrace(), true));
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
}
