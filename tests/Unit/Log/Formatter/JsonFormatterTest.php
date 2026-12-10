<?php

declare(strict_types=1);

namespace AffordableMobiles\GServerlessSupportLaravel\Tests\Unit\Log\Formatter;

use AffordableMobiles\GServerlessSupportLaravel\Log\Formatter\JsonFormatter;
use Illuminate\Support\Once;
use Monolog\Level;
use Monolog\LogRecord;
use OpenTelemetry\API\Trace\Span;
use OpenTelemetry\API\Trace\SpanContext;
use OpenTelemetry\API\Trace\TraceFlags;
use OpenTelemetry\Context\Context;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 *
 * @covers \AffordableMobiles\GServerlessSupportLaravel\Log\Formatter\JsonFormatter
 */
final class JsonFormatterTest extends TestCase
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
            $_SERVER['K_SERVICE'],
            $_SERVER['GAE_ENV'],
            $_SERVER['GOOGLE_CLOUD_PROJECT'],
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

    public function testNormalizeRecordPinsToActiveSampledSubSpanAndTransitionsAcrossNestedSpans(): void
    {
        $_SERVER['K_SERVICE']            = 'checkout-service';
        $_SERVER['GOOGLE_CLOUD_PROJECT'] = 'universal-checkout';

        $formatter   = new JsonFormatter();
        $parentSpan  = Span::wrap(SpanContext::create('4bf92f3577b34da6a3ce929d0e0e4736', '1111111111111111', TraceFlags::SAMPLED));
        $parentScope = Context::storage()->attach($parentSpan->storeInContext(Context::getCurrent()));

        try {
            $childSpan  = Span::wrap(SpanContext::create('4bf92f3577b34da6a3ce929d0e0e4736', '00f067aa0ba902b7', TraceFlags::SAMPLED));
            $childScope = Context::storage()->attach($childSpan->storeInContext(Context::getCurrent()));

            try {
                $childDecoded = json_decode($formatter->format($this->makeRecord('Inside controller sub-span')), true);

                self::assertIsArray($childDecoded);
                self::assertSame('INFO', $childDecoded['severity']);
                self::assertSame('projects/universal-checkout/traces/4bf92f3577b34da6a3ce929d0e0e4736', $childDecoded['logging.googleapis.com/trace']);
                self::assertSame('00f067aa0ba902b7', $childDecoded['logging.googleapis.com/spanId']);
                self::assertTrue($childDecoded['logging.googleapis.com/trace_sampled']);
                self::assertArrayNotHasKey('level', $childDecoded);
                self::assertArrayNotHasKey('level_name', $childDecoded);
                self::assertArrayNotHasKey('datetime', $childDecoded);
            } finally {
                $childScope->detach();
            }

            $parentDecoded = json_decode($formatter->format($this->makeRecord('Back in parent span')), true);

            self::assertIsArray($parentDecoded);
            self::assertSame('1111111111111111', $parentDecoded['logging.googleapis.com/spanId']);
            self::assertTrue($parentDecoded['logging.googleapis.com/trace_sampled']);
        } finally {
            $parentScope->detach();
        }
    }

    public function testNormalizeRecordEmitsTraceSampledFalseWhenSpanIsUnsampled(): void
    {
        $_SERVER['K_SERVICE']            = 'checkout-service';
        $_SERVER['GOOGLE_CLOUD_PROJECT'] = 'universal-checkout';

        $formatter = new JsonFormatter();
        $span      = Span::wrap(SpanContext::create('4bf92f3577b34da6a3ce929d0e0e4736', 'b7ad6b7169203331', TraceFlags::DEFAULT));
        $scope     = Context::storage()->attach($span->storeInContext(Context::getCurrent()));

        try {
            $decoded = json_decode($formatter->format($this->makeRecord('Unsampled log')), true);

            self::assertIsArray($decoded);
            self::assertSame('b7ad6b7169203331', $decoded['logging.googleapis.com/spanId']);
            self::assertFalse($decoded['logging.googleapis.com/trace_sampled']);
        } finally {
            $scope->detach();
        }
    }

    public function testNormalizeRecordFallsBackToCloudTraceHeaderWhenNoActiveSpanInStorage(): void
    {
        $_SERVER['K_SERVICE']                  = 'checkout-service';
        $_SERVER['GOOGLE_CLOUD_PROJECT']       = 'universal-checkout';
        $_SERVER['HTTP_X_CLOUD_TRACE_CONTEXT'] = '105445aa7843bc8bf206b12000100000/1;o=1';

        $formatter = new JsonFormatter();
        $decoded   = json_decode($formatter->format($this->makeRecord('Pre-span log')), true);

        self::assertIsArray($decoded);
        self::assertSame('projects/universal-checkout/traces/105445aa7843bc8bf206b12000100000', $decoded['logging.googleapis.com/trace']);
        self::assertSame('0000000000000001', $decoded['logging.googleapis.com/spanId']);
        self::assertTrue($decoded['logging.googleapis.com/trace_sampled']);
    }

    public function testNormalizeRecordOmitsSpanIdAndTraceSampledWhenNoValidTraceContextExists(): void
    {
        $formatter = new JsonFormatter();
        $decoded   = json_decode($formatter->format($this->makeRecord('CLI or test log')), true);

        self::assertIsArray($decoded);
        self::assertArrayHasKey('logging.googleapis.com/trace', $decoded);
        self::assertArrayNotHasKey('logging.googleapis.com/spanId', $decoded);
        self::assertArrayNotHasKey('logging.googleapis.com/trace_sampled', $decoded);
    }

    private function makeRecord(string $message): LogRecord
    {
        return new LogRecord(
            datetime: new \DateTimeImmutable('2026-12-03T16:30:00.123456+00:00'),
            channel: 'production',
            level: Level::Info,
            message: $message,
            context: ['order_id' => 50862954],
            extra: [],
        );
    }
}
