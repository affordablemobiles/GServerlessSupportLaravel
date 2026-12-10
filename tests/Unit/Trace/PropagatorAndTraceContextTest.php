<?php

declare(strict_types=1);

namespace AffordableMobiles\GServerlessSupportLaravel\Tests\Unit\Trace;

use AffordableMobiles\GServerlessSupportLaravel\Trace\TraceContext;
use Illuminate\Http\Request;
use Illuminate\Support\Once;
use OpenTelemetry\API\Trace\Span;
use OpenTelemetry\API\Trace\SpanContext;
use OpenTelemetry\API\Trace\SpanInterface;
use OpenTelemetry\Context\Context;
use OpenTelemetry\Context\ContextInterface;
use OpenTelemetry\Context\ContextKeys;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 *
 * @covers \AffordableMobiles\GServerlessSupportLaravel\Trace\TraceContext
 */
final class PropagatorAndTraceContextTest extends TestCase
{
    /**
     * @var array<string, mixed>
     */
    private array $originalServer = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->originalServer = $_SERVER;
        unset(
            $_SERVER['HTTP_TRACEPARENT'],
            $_SERVER['HTTP_TRACESTATE'],
            $_SERVER['HTTP_X_CLOUD_TRACE_CONTEXT'],
        );

        if (class_exists(Once::class)) {
            Once::flush();
        }
    }

    protected function tearDown(): void
    {
        $_SERVER = $this->originalServer;

        if (class_exists(Once::class)) {
            Once::flush();
        }

        parent::tearDown();
    }

    public function testCompositePropagatorExtractsBothFormatsPreferringW3cAndInjectsBothHeaders(): void
    {
        $propagator = TraceContext::propagator();

        // 1. Legacy X-Cloud-Trace-Context only
        $ctxCloudOnly  = $propagator->extract(['x-cloud-trace-context' => '105445aa7843bc8bf206b12000100000/1;o=1']);
        $spanCloudOnly = Span::fromContext($ctxCloudOnly)->getContext();
        self::assertTrue($spanCloudOnly->isValid());
        self::assertSame('105445aa7843bc8bf206b12000100000', $spanCloudOnly->getTraceId());
        self::assertSame('0000000000000001', $spanCloudOnly->getSpanId());
        self::assertTrue($spanCloudOnly->isSampled());

        // 2. W3C traceparent + tracestate only
        $ctxW3cOnly = $propagator->extract([
            'traceparent' => '00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01',
            'tracestate'  => 'aml=checkout',
        ]);
        $spanW3cOnly = Span::fromContext($ctxW3cOnly)->getContext();
        self::assertTrue($spanW3cOnly->isValid());
        self::assertSame('4bf92f3577b34da6a3ce929d0e0e4736', $spanW3cOnly->getTraceId());
        self::assertSame('00f067aa0ba902b7', $spanW3cOnly->getSpanId());
        self::assertTrue($spanW3cOnly->isSampled());
        self::assertSame('checkout', $spanW3cOnly->getTraceState()?->get('aml'));

        // 3. Both headers present -> W3C traceparent wins
        $ctxBoth = $propagator->extract([
            'x-cloud-trace-context' => '105445aa7843bc8bf206b12000100000/1;o=0',
            'traceparent'           => '00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01',
        ]);
        $spanBoth = Span::fromContext($ctxBoth)->getContext();
        self::assertSame('4bf92f3577b34da6a3ce929d0e0e4736', $spanBoth->getTraceId());
        self::assertSame('00f067aa0ba902b7', $spanBoth->getSpanId());
        self::assertTrue($spanBoth->isSampled());

        // 4. Outbound inject writes both traceparent and x-cloud-trace-context
        $outbound = [];
        $propagator->inject($outbound, null, $ctxW3cOnly);
        self::assertSame('00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01', $outbound['traceparent'] ?? null);
        self::assertArrayHasKey('x-cloud-trace-context', $outbound);
        self::assertStringStartsWith('4bf92f3577b34da6a3ce929d0e0e4736/', $outbound['x-cloud-trace-context']);
    }

    public function testServerlessTraceContextHelperSupportsW3cWithFallbackToCloudTraceHeader(): void
    {
        // 1. Valid HTTP_TRACEPARENT takes precedence
        $_SERVER['HTTP_TRACEPARENT']           = '00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01';
        $_SERVER['HTTP_TRACESTATE']            = 'brand=mpd';
        $_SERVER['HTTP_X_CLOUD_TRACE_CONTEXT'] = '105445aa7843bc8bf206b12000100000/1;o=0';

        $w3cCtx = g_serverless_trace_context();
        self::assertTrue($w3cCtx->isValid());
        self::assertSame('4bf92f3577b34da6a3ce929d0e0e4736', $w3cCtx->getTraceId());
        self::assertSame('00f067aa0ba902b7', $w3cCtx->getSpanId());
        self::assertTrue($w3cCtx->isSampled());
        self::assertSame('mpd', $w3cCtx->getTraceState()?->get('brand'));

        if (class_exists(Once::class)) {
            Once::flush();
        }

        // 2. Malformed HTTP_TRACEPARENT falls back cleanly to HTTP_X_CLOUD_TRACE_CONTEXT
        $_SERVER['HTTP_TRACEPARENT']           = 'malformed-header';
        $_SERVER['HTTP_X_CLOUD_TRACE_CONTEXT'] = '105445aa7843bc8bf206b12000100000/1;o=1';
        unset($_SERVER['HTTP_TRACESTATE']);

        $fallbackCtx = g_serverless_trace_context();
        self::assertTrue($fallbackCtx->isValid());
        self::assertSame('105445aa7843bc8bf206b12000100000', $fallbackCtx->getTraceId());
        self::assertSame('0000000000000001', $fallbackCtx->getSpanId());
    }

    public function testSetAttributesStampsActiveAndRootRecordingSpansAndIgnoresNullsAndNonRecording(): void
    {
        $activeAttrs = [];
        $rootAttrs   = [];

        $activeSpan = $this->createRecordingSpanMock(true, $activeAttrs);
        $rootSpan   = $this->createRecordingSpanMock(true, $rootAttrs);

        $request = Request::create('https://checkout.mobilephonesdirect.co.uk/', 'POST');
        $request->attributes->set(SpanInterface::class, $rootSpan);

        $scope = Context::storage()->attach($activeSpan->storeInContext(Context::getCurrent()));

        try {
            g_serverless_trace_set_attributes([
                'app.order_id'   => '50862954',
                'app.session_id' => 'sess-abc-123',
                'app.null_field' => null,
                'app.tags'       => ['mpd', 'upgrade'],
                'app.invalid'    => new \stdClass(),
            ], $request);
        } finally {
            $scope->detach();
        }

        $expected = [
            'app.order_id'   => '50862954',
            'app.session_id' => 'sess-abc-123',
            'app.tags'       => ['mpd', 'upgrade'],
        ];

        self::assertSame($expected, $activeAttrs);
        self::assertSame($expected, $rootAttrs);

        // Non-recording spans must be a true no-op (never invoking Stringable::__toString())
        $nonRecordingAttrs = [];
        $nonRecordingSpan  = $this->createRecordingSpanMock(false, $nonRecordingAttrs);
        $nonRecRequest     = Request::create('https://checkout.mobilephonesdirect.co.uk/', 'GET');
        $nonRecRequest->attributes->set(SpanInterface::class, $nonRecordingSpan);

        $throwingStringable = new class implements \Stringable {
            public function __toString(): string
            {
                throw new \RuntimeException('__toString() must not be invoked for non-recording spans');
            }
        };

        $nonRecScope = Context::storage()->attach($nonRecordingSpan->storeInContext(Context::getCurrent()));

        try {
            TraceContext::setAttributes(['app.order_id' => $throwingStringable], $nonRecRequest);
        } finally {
            $nonRecScope->detach();
        }

        self::assertSame([], $nonRecordingAttrs);
    }

    public function testMalformedTraceparentFallsBackToCloudTraceEvenWhenActiveSpanExists(): void
    {
        $activeContext = SpanContext::create(
            'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa',
            'bbbbbbbbbbbbbbbb',
            1,
        );
        $activeSpan = $this->createMock(SpanInterface::class);
        $activeSpan->method('getContext')->willReturn($activeContext);

        $scope = Context::storage()->attach(
            Context::getCurrent()->with(ContextKeys::span(), $activeSpan),
        );

        $_SERVER['HTTP_TRACEPARENT']           = 'not-a-valid-traceparent';
        $_SERVER['HTTP_X_CLOUD_TRACE_CONTEXT'] = '11112222333344445555666677778888/42;o=1';

        try {
            $resolved = g_serverless_trace_context();
        } finally {
            $scope->detach();
        }

        self::assertTrue($resolved->isValid());
        self::assertSame('11112222333344445555666677778888', $resolved->getTraceId());
    }

    /**
     * @param array<string, mixed> $recorded
     */
    private function createRecordingSpanMock(bool $isRecording, array &$recorded): SpanInterface
    {
        $span = $this->createMock(SpanInterface::class);
        $span->method('isRecording')->willReturn($isRecording);
        $span->method('getContext')->willReturn(SpanContext::getInvalid());
        $span->method('storeInContext')->willReturnCallback(
            static fn (ContextInterface $ctx): ContextInterface => $ctx->with(ContextKeys::span(), $span),
        );
        $span->method('setAttribute')->willReturnCallback(
            static function (string $key, mixed $value) use (&$recorded, $span): SpanInterface {
                $recorded[$key] = $value;

                return $span;
            },
        );

        return $span;
    }
}
