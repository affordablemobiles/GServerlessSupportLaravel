<?php

declare(strict_types=1);

namespace AffordableMobiles\GServerlessSupportLaravel\Trace\Instrumentation\Laravel;

use AffordableMobiles\GServerlessSupportLaravel\Integration\ErrorReporting\Report;
use AffordableMobiles\GServerlessSupportLaravel\Trace\Instrumentation\InstrumentationInterface;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\ApplicationBuilder;
use OpenTelemetry\API\Instrumentation\CachedInstrumentation;
use OpenTelemetry\API\Trace\Span;
use OpenTelemetry\API\Trace\SpanInterface;
use OpenTelemetry\API\Trace\StatusCode;
use OpenTelemetry\Context\Context;
use OpenTelemetry\SDK\Common\Time\ClockInterface;
use OpenTelemetry\SemConv\TraceAttributes;

use function OpenTelemetry\Instrumentation\hook;

class LaravelBootInstrumentation implements InstrumentationInterface
{
    public const NAME = 'laravel-boot';

    private static ?SpanInterface $bootSpan = null;

    public static function recordBootstrapException(\Throwable $exception, int $statusCode = 500, ?SpanInterface $alreadyRecordedSpan = null): void
    {
        $span = self::$bootSpan;
        if (null === $span || $span === $alreadyRecordedSpan || !$span->isRecording()) {
            return;
        }

        $span->recordException($exception);
        if ($statusCode >= 500) {
            $span->setStatus(StatusCode::STATUS_ERROR, $exception->getMessage());
        }
    }

    /**
     * @param null|array{type: int, message: string, file: string, line: int} $capturedError
     */
    public static function finalizeBootstrapSpan(?array $capturedError = null): void
    {
        $span = self::$bootSpan;
        if (null === $span) {
            return;
        }

        self::$bootSpan = null;
        Report::attachFatalErrorIfPresent($span, $capturedError);
        $span->end();
    }

    public static function register(CachedInstrumentation $instrumentation): void
    {
        if (!\defined('LARAVEL_START')) {
            return;
        }

        $timestamp = LARAVEL_START;

        $parent = Context::getCurrent()->withContextValue(
            Span::wrap(
                g_serverless_trace_context(),
            ),
        );
        $parent->activate();

        $span = $instrumentation->tracer()
            ->spanBuilder('laravel/bootstrap')
            ->setParent($parent)
            ->setStartTimestamp((int) ($timestamp * ClockInterface::NANOS_PER_SECOND))
            ->startSpan()
        ;

        self::$bootSpan = $span;

        hook(
            ApplicationBuilder::class,
            'create',
            post: static function (ApplicationBuilder $application, array $params, ?Application $returnValue, ?\Throwable $exception) use ($span): void {
                if (null !== $exception) {
                    if (self::$bootSpan === $span) {
                        self::$bootSpan = null;
                        $span->recordException($exception, [TraceAttributes::EXCEPTION_ESCAPED => true]);
                        $span->setStatus(StatusCode::STATUS_ERROR, $exception->getMessage());
                        $span->end();
                    }

                    return;
                }

                $returnValue?->booted(static function () use ($span): void {
                    if (self::$bootSpan === $span) {
                        self::$bootSpan = null;
                        $span->end();
                    }
                });
            },
        );
    }
}
