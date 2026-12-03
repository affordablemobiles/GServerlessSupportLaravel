<?php

declare(strict_types=1);

namespace AffordableMobiles\GServerlessSupportLaravel\Tests\Unit\Trace;

use AffordableMobiles\GServerlessSupportLaravel\Auth\OutboundAuth;
use AffordableMobiles\GServerlessSupportLaravel\Auth\Token\Middleware\AuthTokenMiddleware;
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
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;

/**
 * @internal
 *
 * @covers \AffordableMobiles\GServerlessSupportLaravel\Trace\Instrumentation\Guzzle\GuzzleInstrumentation
 * @covers \AffordableMobiles\GServerlessSupportLaravel\Trace\Instrumentation\Laravel\LaravelInstrumentation
 * @covers \AffordableMobiles\GServerlessSupportLaravel\Trace\Instrumentation\SimpleSpan
 */
final class InstrumentationContractTest extends TestCase
{
    protected function tearDown(): void
    {
        OutboundAuth::clearRequestMap();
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

    public function testGuzzleTracePropagationRulesAcrossAllTiersAndGoogleApis(): void
    {
        Facade::clearResolvedInstances();
        $app = new Container();
        Container::setInstance($app);
        Facade::setFacadeApplication($app);

        $app->singleton('config', static fn () => new Repository([
            'gserverlesssupport' => [
                'auth' => [
                    'middleware' => [
                        'audience_map_location' => 'auth.middleware.audience',
                    ],
                ],
                'trace' => [
                    'propagate_hosts' => [
                        '*.traced.internal.net'       => true,
                        'blocked.traced.internal.net' => false,
                    ],
                ],
            ],
            'auth' => [
                'middleware' => [
                    'audience' => [
                        'iap-service.example.com'  => '123456-iap.apps.googleusercontent.com',
                        'gcs-proxy.example.com'    => 'oauth2',
                        'oauth-vendor.example.com' => [
                            'driver'        => 'oauth2_client_credentials',
                            'token_url'     => 'https://auth.vendor.com/token',
                            'client_id'     => 'id',
                            'client_secret' => 'sec',
                        ],
                    ],
                ],
            ],
        ]));

        $method = new \ReflectionMethod(GuzzleInstrumentation::class, 'shouldPropagateTraceHeaders');
        $method->setAccessible(true);

        // 1. Google Serverless runtimes -> TRUE
        self::assertTrue($method->invoke(null, new Request('GET', 'https://checkout-xyz-ew.a.run.app/api'), []));
        self::assertTrue($method->invoke(null, new Request('GET', 'https://my-project.appspot.com/task'), []));
        self::assertTrue($method->invoke(null, new Request('GET', 'https://europe-west1-proj.cloudfunctions.net/fn'), []));

        // 2. Public Google APIs (*.googleapis.com) -> FALSE
        self::assertFalse($method->invoke(null, new Request('POST', 'https://iamcredentials.googleapis.com/v1/projects/-/serviceAccounts/sa:signBlob'), []));
        self::assertFalse($method->invoke(null, new Request('GET', 'https://storage.googleapis.com/bucket/obj'), []));

        // 3. Tier 1 Global Audience Map: OIDC -> TRUE, OAuth2/3rd-party -> FALSE
        self::assertTrue($method->invoke(null, new Request('GET', 'https://iap-service.example.com/v1/orders'), []));
        self::assertFalse($method->invoke(null, new Request('GET', 'https://gcs-proxy.example.com/v1/files'), []));
        self::assertFalse($method->invoke(null, new Request('GET', 'https://oauth-vendor.example.com/v1/items'), []));

        // 4. Tier 2 Request-Scoped Registry (OutboundAuth::registerForRequest) -> TRUE for OIDC
        OutboundAuth::registerForRequest('dynamic-oidc.partner.com/*', OutboundAuth::oidc('https://dynamic-oidc.partner.com'));
        self::assertTrue($method->invoke(null, new Request('GET', 'https://dynamic-oidc.partner.com/v1/ping'), []));

        // 5. Tier 4 Per-Request outbound_auth option -> TRUE for OIDC, FALSE for API Key
        self::assertTrue($method->invoke(null, new Request('GET', 'https://adhoc.example.com/test'), [
            'outbound_auth' => OutboundAuth::oidc('adhoc-aud'),
        ]));
        self::assertFalse($method->invoke(null, new Request('GET', 'https://adhoc.example.com/test'), [
            'outbound_auth' => OutboundAuth::apiKey('secret-key'),
        ]));

        // 6. Explicit propagate_hosts whitelist & false override
        self::assertTrue($method->invoke(null, new Request('GET', 'https://svc.traced.internal.net/health'), []));
        self::assertFalse($method->invoke(null, new Request('GET', 'https://blocked.traced.internal.net/health'), []));

        $isMetadata = new \ReflectionMethod(GuzzleInstrumentation::class, 'isMetadataServerHost');
        $isMetadata->setAccessible(true);
        self::assertTrue($isMetadata->invoke(null, '169.254.169.254'));
        self::assertTrue($isMetadata->invoke(null, 'metadata.google.internal'));
        self::assertFalse($isMetadata->invoke(null, 'api.example.com'));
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
