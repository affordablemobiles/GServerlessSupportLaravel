<?php

declare(strict_types=1);

namespace AffordableMobiles\GServerlessSupportLaravel\Trace\Instrumentation;

use OpenTelemetry\API\Instrumentation\CachedInstrumentation;
use OpenTelemetry\API\Trace\Span;
use OpenTelemetry\API\Trace\SpanInterface;
use OpenTelemetry\API\Trace\StatusCode;
use OpenTelemetry\Context\Context;
use OpenTelemetry\Context\ContextInterface;
use OpenTelemetry\SemConv\TraceAttributes;

class SimpleSpan
{
    private const MAX_BACKTRACE_FRAMES = 30;

    public static function pre(
        CachedInstrumentation $instrumentation,
        string $name,
        array $attributes = [],
        ?ContextInterface $parentContext = null,
        bool $captureStackTrace = false,
    ): void {
        $parentContext ??= Context::getCurrent();

        $builder = $instrumentation->tracer()
            ->spanBuilder($name)
            ->setParent($parentContext)
        ;

        foreach ($attributes as $k => $v) {
            $builder->setAttribute($k, $v);
        }

        $span = $builder->startSpan();

        if ($captureStackTrace && $span->isRecording() && !isset($attributes['stackTrace'])) {
            self::attachStackTrace($span, $attributes);
        }

        $context = $span->storeInContext($parentContext);

        Context::storage()->attach($context);
    }

    public static function post(array $attributes = [], ?\Throwable $exception = null): void
    {
        $scope = Context::storage()->scope();
        $scope?->detach();

        if (!$scope || $scope->context() === Context::getCurrent()) {
            return;
        }

        $span = Span::fromContext($scope->context());

        foreach ($attributes as $k => $v) {
            $span->setAttribute($k, $v);
        }

        if (null !== $exception && $span->isRecording()) {
            $span->recordException($exception, [TraceAttributes::EXCEPTION_ESCAPED => true]);
            $span->setStatus(StatusCode::STATUS_ERROR, $exception->getMessage());
        }

        $span->end();
    }

    /**
     * @param array<string, mixed> $existingAttributes
     */
    private static function attachStackTrace(SpanInterface $span, array $existingAttributes): void
    {
        $frames = \array_slice(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, self::MAX_BACKTRACE_FRAMES), 1);
        if ([] === $frames) {
            return;
        }

        $callerIndex = null;
        foreach ($frames as $index => $frame) {
            $file = (string) ($frame['file'] ?? '');
            if ('' === $file) {
                continue;
            }

            if (!str_contains($file, '/Trace/Instrumentation/') && !str_contains($file, '/vendor/')) {
                $callerIndex = $index;

                break;
            }
        }

        if (null !== $callerIndex) {
            $callerFrame    = $frames[$callerIndex];
            $enclosingFrame = $frames[$callerIndex + 1] ?? $callerFrame;

            if (!isset($existingAttributes[TraceAttributes::CODE_FILEPATH])) {
                $span->setAttribute(TraceAttributes::CODE_FILEPATH, (string) $callerFrame['file']);
            }

            if (isset($callerFrame['line']) && !isset($existingAttributes[TraceAttributes::CODE_LINENO])) {
                $span->setAttribute(TraceAttributes::CODE_LINENO, (int) $callerFrame['line']);
            }

            if (!empty($enclosingFrame['function']) && !isset($existingAttributes[TraceAttributes::CODE_FUNCTION])) {
                $span->setAttribute(TraceAttributes::CODE_FUNCTION, (string) $enclosingFrame['function']);
            }

            if (!empty($enclosingFrame['class']) && !isset($existingAttributes[TraceAttributes::CODE_NAMESPACE])) {
                $span->setAttribute(TraceAttributes::CODE_NAMESPACE, (string) $enclosingFrame['class']);
            }
        }

        $span->setAttribute('stackTrace', serialize($frames));
    }
}
