<?php

declare(strict_types=1);

namespace AffordableMobiles\GServerlessSupportLaravel\Tests\Unit\Trace;

use AffordableMobiles\GServerlessSupportLaravel\Security\Redaction\UrlRedactor;
use AffordableMobiles\GServerlessSupportLaravel\Trace\Instrumentation\Guzzle\GuzzleInstrumentation;
use AffordableMobiles\GServerlessSupportLaravel\Trace\Instrumentation\InstrumentationInterface;
use AffordableMobiles\GServerlessSupportLaravel\Trace\Instrumentation\SimpleSpan;
use AffordableMobiles\GServerlessSupportLaravel\Trace\InstrumentationLoader;
use GuzzleHttp\Psr7\Request;
use OpenTelemetry\API\Instrumentation\CachedInstrumentation;
use OpenTelemetry\API\Trace\SpanInterface;
use OpenTelemetry\API\Trace\StatusCode;
use OpenTelemetry\Context\Context;
use OpenTelemetry\Context\ContextInterface;
use OpenTelemetry\Context\ContextKeys;
use OpenTelemetry\SemConv\TraceAttributes;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[CoversClass(GuzzleInstrumentation::class)]
#[CoversClass(SimpleSpan::class)]
final class InstrumentationContractTest extends TestCase
{
    protected function tearDown(): void
    {
        UrlRedactor::resetCustomSensitiveQueryKeys();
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

        // 4. Caps span names <= 125 bytes
        $longPathReq  = new Request('GET', 'https://api.example.com/'.str_repeat('segment-alpha/', 15));
        $longSpanName = $resolveSpanName->invoke(null, $longPathReq);
        self::assertLessThanOrEqual(125, \strlen($longSpanName));
        self::assertStringEndsWith('...', $longSpanName);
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
            'http.status' => 'error',
        ], $rawException);

        self::assertTrue($ended);
        self::assertSame('error', $recordedAttributes['http.status'] ?? null);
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
