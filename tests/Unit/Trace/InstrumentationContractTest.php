<?php

declare(strict_types=1);

namespace AffordableMobiles\GServerlessSupportLaravel\Tests\Unit\Trace;

use AffordableMobiles\GServerlessSupportLaravel\Http\Auth\OutboundAuth;
use AffordableMobiles\GServerlessSupportLaravel\Http\Auth\Strategies\ApiKeyAuthenticator;
use AffordableMobiles\GServerlessSupportLaravel\Http\Middleware\AuthTokenMiddleware;
use AffordableMobiles\GServerlessSupportLaravel\Security\Redaction\UrlRedactor;
use AffordableMobiles\GServerlessSupportLaravel\Trace\Instrumentation\Guzzle\GuzzleInstrumentation;
use AffordableMobiles\GServerlessSupportLaravel\Trace\Instrumentation\InstrumentationInterface;
use AffordableMobiles\GServerlessSupportLaravel\Trace\Instrumentation\SimpleSpan;
use AffordableMobiles\GServerlessSupportLaravel\Trace\InstrumentationLoader;
use GuzzleHttp\Promise\FulfilledPromise;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Support\Facades\Facade;
use OpenTelemetry\API\Instrumentation\CachedInstrumentation;
use OpenTelemetry\API\Trace\SpanInterface;
use OpenTelemetry\API\Trace\StatusCode;
use OpenTelemetry\Context\Context;
use OpenTelemetry\Context\ContextInterface;
use OpenTelemetry\Context\ContextKeys;
use OpenTelemetry\SemConv\TraceAttributes;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;

/**
 * @internal
 */
#[CoversClass(GuzzleInstrumentation::class)]
#[CoversClass(SimpleSpan::class)]
final class InstrumentationContractTest extends TestCase
{
    protected function tearDown(): void
    {
        OutboundAuth::clearRequestMap();
        UrlRedactor::resetCustomSensitiveQueryKeys();
        Facade::clearResolvedInstances();
        Container::setInstance(null);
        parent::tearDown();
    }

    public function testAllRegisteredInstrumentationsImplementInterfaceContract(): void
    {
        $instrumentations = InstrumentationLoader::getInstrumentation();
        self::assertNotEmpty($instrumentations);

        foreach ($instrumentations as $class) {
            self::assertTrue(
                is_subclass_of($class, InstrumentationInterface::class),
                \sprintf('Class [%s] must implement InstrumentationInterface', $class)
            );

            $ref = new \ReflectionMethod($class, 'register');
            self::assertTrue($ref->isPublic() && $ref->isStatic());
            self::assertCount(1, $ref->getParameters());
            self::assertSame(
                CachedInstrumentation::class,
                (string) $ref->getParameters()[0]->getType(),
                \sprintf('%s::register() must accept CachedInstrumentation', $class)
            );
        }
    }

    public function testUnfollowedCrossOriginRedirectDoesNotLeakStateToSubsequentRequests(): void
    {
        $middleware       = new AuthTokenMiddleware();
        $capturedRequests = [];

        $handler = static function (RequestInterface $request, array $options) use (&$capturedRequests) {
            $capturedRequests[] = $request;

            if ('first.example.com' === $request->getUri()->getHost()) {
                return new FulfilledPromise(new Response(302, [
                    'Location' => 'https://second.example.com/target',
                ]));
            }

            return new FulfilledPromise(new Response(200));
        };

        $invocable = $middleware($handler);

        // 1. First request returns a 302 redirect to second.example.com, but redirect is NOT followed
        $req1  = new Request('GET', 'https://first.example.com/start');
        $opts1 = [
            'outbound_auth' => OutboundAuth::apiKey('secret-first', 'X-API-Key'),
        ];
        $resp1 = $invocable($req1, $opts1)->wait();
        self::assertSame(302, $resp1->getStatusCode());

        // 2. Second independent request directly to second.example.com MUST keep its own auth headers
        $req2  = new Request('GET', 'https://second.example.com/target');
        $opts2 = [
            'outbound_auth' => OutboundAuth::apiKey('secret-second', 'X-API-Key'),
        ];
        $resp2 = $invocable($req2, $opts2)->wait();
        self::assertSame(200, $resp2->getStatusCode());
        self::assertCount(2, $capturedRequests);
        self::assertSame('secret-second', $capturedRequests[1]->getHeaderLine('X-API-Key'));
    }

    /**
     * Covers r4585540310 (dereference config pointers), r4585540274 (effective auth precedence),
     * and r4585540236 (explicit propagate_hosts denies override automatic allows).
     */
    public function testGuzzleTracePropagationRulesAcrossAllTiersPrecedenceConfigPointersAndExplicitDenies(): void
    {
        Facade::clearResolvedInstances();
        $app = new Container();
        Container::setInstance($app);
        Facade::setFacadeApplication($app);

        $app->singleton('config', static fn () => new Repository([
            'services' => [
                'partner_api_key' => ['driver' => 'api_key', 'key' => 'k123'],
                'internal_oidc'   => ['driver' => 'google_oidc', 'audience' => 'https://internal-ptr.example.com'],
            ],
            'gserverlesssupport' => [
                'http' => [
                    'auth' => [
                        'hosts' => [
                            'oidc.example.com'          => 'https://oidc.example.com',
                            'denied-oidc.example.com'   => 'https://denied-oidc.example.com',
                            'partner-ptr.example.com'   => 'config:services.partner_api_key',
                            'internal-ptr.example.com'  => 'config:services.internal_oidc',
                            'broken-ptr.example.com'    => 'config:services.does_not_exist',
                            'partner.example.com'       => ['driver' => 'api_key', 'key' => 'secret'],
                            'chain-drivers.example.com' => [
                                'driver'  => 'chain',
                                'drivers' => [
                                    ['driver' => 'api_key', 'key' => 'k'],
                                    'https://chain-drivers.example.com',
                                ],
                            ],
                        ],
                    ],
                ],
                'trace' => [
                    'propagate_hosts' => [
                        'denied-oidc.example.com'           => false,
                        'denied-service.run.app'            => false,
                        'whitelisted.internal.net'          => true,
                        '*.allowed-mesh.example.org'        => true,
                        'excluded.allowed-mesh.example.org' => false,
                    ],
                ],
            ],
        ]));

        $shouldPropagate = new \ReflectionMethod(GuzzleInstrumentation::class, 'shouldPropagateTraceHeaders');
        $shouldPropagate->setAccessible(true);

        // 1. Explicit propagate_hosts deny (false) overrides serverless domains AND OIDC mappings (r4585540236)
        self::assertFalse($shouldPropagate->invoke(null, new Request('GET', 'https://denied-service.run.app/v1'), []));
        self::assertFalse($shouldPropagate->invoke(null, new Request('GET', 'https://denied-oidc.example.com/v1'), []));
        self::assertFalse($shouldPropagate->invoke(null, new Request('GET', 'https://excluded.allowed-mesh.example.org/v1'), []));

        // 2. Explicit propagate_hosts allow (true) & default serverless domains
        self::assertTrue($shouldPropagate->invoke(null, new Request('GET', 'https://whitelisted.internal.net/v1'), []));
        self::assertTrue($shouldPropagate->invoke(null, new Request('GET', 'https://svc.allowed-mesh.example.org/v1'), []));
        self::assertTrue($shouldPropagate->invoke(null, new Request('GET', 'https://my-svc-xyz.run.app/v1'), []));
        self::assertFalse($shouldPropagate->invoke(null, new Request('GET', 'https://storage.googleapis.com/v1'), []));

        // 3. Config pointer dereferencing before OIDC classification (r4585540310)
        self::assertFalse(
            $shouldPropagate->invoke(null, new Request('GET', 'https://partner-ptr.example.com/v1'), []),
            'config: pointer referencing an API-key profile must NOT be classified as OIDC.'
        );
        self::assertTrue(
            $shouldPropagate->invoke(null, new Request('GET', 'https://internal-ptr.example.com/v1'), []),
            'config: pointer referencing a Google OIDC profile must enable trace propagation.'
        );
        self::assertFalse($shouldPropagate->invoke(null, new Request('GET', 'https://broken-ptr.example.com/v1'), []));

        // 4. Effective auth precedence: explicit API-key, auth => false, positional Basic tuple, or request-scoped non-OIDC
        //    must NOT fall through to global OIDC mapping (r4585540274)
        self::assertTrue($shouldPropagate->invoke(null, new Request('GET', 'https://oidc.example.com/v1'), []));
        self::assertFalse($shouldPropagate->invoke(null, new Request('GET', 'https://oidc.example.com/v1'), [
            'outbound_auth' => OutboundAuth::apiKey('override-key'),
        ]));
        self::assertFalse($shouldPropagate->invoke(null, new Request('GET', 'https://oidc.example.com/v1'), [
            'auth' => false,
        ]));
        self::assertFalse($shouldPropagate->invoke(null, new Request('GET', 'https://oidc.example.com/v1'), [
            'auth' => ['basic-user', 'basic-pass'],
        ]));
        self::assertFalse($shouldPropagate->invoke(null, new Request('GET', 'https://partner.example.com/v1'), [
            'outbound_auth' => 'none',
        ]));
        self::assertFalse($shouldPropagate->invoke(null, new Request('GET', 'https://partner.example.com/v1'), [
            'auth' => 'ntlm',
        ]));
        self::assertTrue($shouldPropagate->invoke(null, new Request('GET', 'https://chain-drivers.example.com/v1'), []));

        // Tier 2 missing config pointer falls through to Tier 1 OIDC (matching AuthTokenMiddleware)
        OutboundAuth::registerForRequest('oidc.example.com/*', 'config:services.does_not_exist');
        self::assertTrue($shouldPropagate->invoke(null, new Request('GET', 'https://oidc.example.com/v1'), []));
        OutboundAuth::clearRequestMap();

        OutboundAuth::registerForRequest('oidc.example.com/*', ['driver' => 'api_key', 'key' => 'req-scoped']);
        self::assertFalse(
            $shouldPropagate->invoke(null, new Request('GET', 'https://oidc.example.com/v1'), []),
            'Request-scoped non-OIDC mapping must override global OIDC mapping.'
        );
        OutboundAuth::clearRequestMap();

        // 5. Explicit Tier 4 OIDC authenticator on otherwise unmapped host enables propagation
        self::assertTrue($shouldPropagate->invoke(null, new Request('GET', 'https://partner.example.com/v1'), [
            'outbound_auth' => OutboundAuth::oidc('https://partner.example.com'),
        ]));
    }

    public function testGuzzleSpanNameFormatRedactsPathSecretsAndCapsLength(): void
    {
        $resolveSpanName = new \ReflectionMethod(GuzzleInstrumentation::class, 'resolveSpanName');
        $resolveSpanName->setAccessible(true);

        // 1. Standard {VERB} {host}{path} stripping query string & userinfo
        $req = new Request('POST', 'https://user:pass@sapi.iap.amlsso.uk/emarsys/register-interest?api_key=secret123#frag');
        self::assertSame('POST sapi.iap.amlsso.uk/emarsys/register-interest', $resolveSpanName->invoke(null, $req));

        // 2. Redacts path-embedded secrets (prefix-based, JWT, bot token, high-entropy token)
        $secretPathReq = new Request(
            'GET',
            'https://api.partner.example.com/v1/tokens/my-secret-value/bot123456:ABC-DEF12345/eyJhbGciOiJIUzI1NiJ9.eyJzdWIiOiIxMjMifQ.sig'
        );
        self::assertSame(
            'GET api.partner.example.com/v1/tokens/[REDACTED]/bot[REDACTED]/[REDACTED]',
            $resolveSpanName->invoke(null, $secretPathReq)
        );

        // 3. Preserves IAM service account emails and metadata server paths
        $iamReq = new Request(
            'POST',
            'https://iamcredentials.googleapis.com/v1/projects/-/serviceAccounts/signer@example.iam.gserviceaccount.com:signBlob'
        );
        self::assertSame(
            'POST iamcredentials.googleapis.com/v1/projects/-/serviceAccounts/signer@example.iam.gserviceaccount.com:signBlob',
            $resolveSpanName->invoke(null, $iamReq)
        );

        $metadataReq = new Request(
            'GET',
            'http://169.254.169.254/computeMetadata/v1/instance/service-accounts/default/token?scopes=https://www.googleapis.com/auth/cloud-platform'
        );
        self::assertSame(
            'GET 169.254.169.254/computeMetadata/v1/instance/service-accounts/default/token',
            $resolveSpanName->invoke(null, $metadataReq)
        );

        // 4. Appends unprefixed SOAP action when X-Rpc-System=soap and caps span names <= 125 bytes
        $soapReq = new Request('POST', 'https://rig.partner.example.com/GetRetentionEligibility', [
            'X-Rpc-System'  => 'soap',
            'X-Soap-Action' => '"http://xmlns.partner.example.com/Retention#GetEligibility"',
        ]);
        self::assertSame('POST rig.partner.example.com/GetRetentionEligibility [GetEligibility]', $resolveSpanName->invoke(null, $soapReq));

        $longPathReq  = new Request('GET', 'https://api.example.com/'.str_repeat('segment-alpha/', 15));
        $longSpanName = $resolveSpanName->invoke(null, $longPathReq);
        self::assertLessThanOrEqual(125, \strlen($longSpanName));
        self::assertStringEndsWith('...', $longSpanName);

        // 5. Dynamically registers custom query API key parameter names from ApiKeyAuthenticator(in: 'query')
        $queryAuth     = new ApiKeyAuthenticator(key: 'ultra-secret-999', name: 'partner_custom_code', in: 'query');
        $authenticated = $queryAuth->authenticate(new Request('GET', 'https://api.partner.com/v1/lookup?sku=iphone'));
        self::assertSame(
            'https://api.partner.com/v1/lookup?sku=iphone&partner_custom_code=[REDACTED]',
            UrlRedactor::redact((string) $authenticated->getUri())
        );
    }

    public function testSimpleSpanPostRecordsSanitizedExceptionAndErrorStatus(): void
    {
        $recordedExceptions = [];
        $recordedStatuses   = [];
        $recordedAttributes = [];
        $ended              = false;

        $mockSpan = $this->createMock(SpanInterface::class);
        $mockSpan->method('isRecording')->willReturn(true);
        $mockSpan->method('storeInContext')->willReturnCallback(
            static fn (ContextInterface $ctx): ContextInterface => $ctx->with(ContextKeys::span(), $mockSpan)
        );
        $mockSpan->method('setAttribute')->willReturnCallback(static function (string $k, mixed $v) use (&$recordedAttributes, $mockSpan) {
            $recordedAttributes[$k] = $v;

            return $mockSpan;
        });
        $mockSpan->method('recordException')->willReturnCallback(static function (\Throwable $e, iterable $attrs = []) use (&$recordedExceptions, $mockSpan) {
            $recordedExceptions[] = [$e, $attrs];

            return $mockSpan;
        });
        $mockSpan->method('setStatus')->willReturnCallback(static function (string $code, ?string $desc = null) use (&$recordedStatuses, $mockSpan) {
            $recordedStatuses[] = [$code, $desc];

            return $mockSpan;
        });
        $mockSpan->method('end')->willReturnCallback(static function () use (&$ended): void {
            $ended = true;
        });

        $parent = Context::getCurrent();
        $child  = $parent->withContextValue($mockSpan);
        Context::storage()->attach($child);

        $rawException = new \RuntimeException('Connection failed to https://user:pass@api.example.com/token?client_secret=topsecret123&ok=1');
        SimpleSpan::post([
            'auth.status' => 'error',
        ], $rawException);

        self::assertTrue($ended);
        self::assertSame('error', $recordedAttributes['auth.status'] ?? null);
        self::assertCount(1, $recordedExceptions);
        self::assertSame($rawException, $recordedExceptions[0][0]);
        self::assertStringContainsString('https://[REDACTED]@api.example.com/token?client_secret=[REDACTED]&ok=1', $rawException->getMessage());
        self::assertStringNotContainsString('topsecret123', $rawException->getMessage());
        self::assertSame([TraceAttributes::EXCEPTION_ESCAPED => true], $recordedExceptions[0][1]);
        self::assertCount(1, $recordedStatuses);
        self::assertSame(StatusCode::STATUS_ERROR, $recordedStatuses[0][0]);
        self::assertStringContainsString('https://[REDACTED]@api.example.com/token?client_secret=[REDACTED]&ok=1', (string) $recordedStatuses[0][1]);
        self::assertStringNotContainsString('topsecret123', (string) $recordedStatuses[0][1]);
    }
}
