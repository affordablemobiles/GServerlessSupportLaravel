<?php

declare(strict_types=1);

namespace AffordableMobiles\GServerlessSupportLaravel\Trace\Instrumentation;

use AffordableMobiles\GServerlessSupportLaravel\Security\Redaction\ExceptionRedactor;
use AffordableMobiles\GServerlessSupportLaravel\Security\Redaction\UrlRedactor;
use OpenTelemetry\API\Instrumentation\CachedInstrumentation;
use OpenTelemetry\API\Trace\Span;
use OpenTelemetry\API\Trace\SpanInterface;
use OpenTelemetry\API\Trace\StatusCode;
use OpenTelemetry\Context\Context;
use OpenTelemetry\Context\ContextInterface;
use OpenTelemetry\SemConv\TraceAttributes;

class SimpleSpan
{
    private const MAX_BACKTRACE_FRAMES      = 30;
    private const BACKTRACE_FILTER_HEADROOM = 10;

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

        if ($captureStackTrace) {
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

        if (null !== $exception) {
            ExceptionRedactor::redactChain($exception, false);

            if ($span->isRecording()) {
                $sanitizedMsg = UrlRedactor::redactInText($exception->getMessage());
                $span->recordException($exception, [TraceAttributes::EXCEPTION_ESCAPED => true]);
                $span->setStatus(StatusCode::STATUS_ERROR, $sanitizedMsg);
            }
        }

        $span->end();
    }

    /**
     * Capture a bounded, instrumentation-filtered stack trace and standard `code.*` caller
     * attributes on a recording span. No-ops when the span is not recording.
     *
     * @param array<string, mixed> $existingAttributes
     */
    public static function attachStackTrace(SpanInterface $span, array $existingAttributes = []): void
    {
        if (!$span->isRecording() || isset($existingAttributes['stackTrace'])) {
            return;
        }

        $rawFrames = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, self::MAX_BACKTRACE_FRAMES + self::BACKTRACE_FILTER_HEADROOM);
        $frames    = self::filterInstrumentationFrames($rawFrames);
        if ([] === $frames) {
            return;
        }

        $callerIndex         = null;
        $fallbackCallerIndex = null;
        foreach ($frames as $index => $frame) {
            $file = (string) ($frame['file'] ?? '');
            if ('' === $file) {
                continue;
            }

            $fallbackCallerIndex ??= $index;

            if (!str_contains($file, '/vendor/') && !str_contains($file, '\vendor\\')) {
                $callerIndex = $index;

                break;
            }
        }

        $resolvedCallerIndex = $callerIndex ?? $fallbackCallerIndex;
        if (null !== $resolvedCallerIndex) {
            $callerFrame    = $frames[$resolvedCallerIndex];
            $enclosingFrame = $frames[$resolvedCallerIndex + 1] ?? $callerFrame;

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

    /**
     * Strip internal `\Trace\Instrumentation\` wrapper frames so the actual caller sits at
     * the top of the captured stack trace, bounded to `MAX_BACKTRACE_FRAMES`.
     *
     * @param list<array<string, mixed>> $rawFrames
     *
     * @return list<array<string, mixed>>
     */
    private static function filterInstrumentationFrames(array $rawFrames): array
    {
        $filtered = [];

        foreach ($rawFrames as $frame) {
            $class = (string) ($frame['class'] ?? '');
            $file  = (string) ($frame['file'] ?? '');

            $isInstrumentationFile  = str_contains($file, '/Trace/Instrumentation/') || str_contains($file, '\Trace\Instrumentation\\');
            $isInstrumentationClass = str_contains($class, '\Trace\Instrumentation\\');

            if ($isInstrumentationFile || ('' === $file && $isInstrumentationClass)) {
                continue;
            }

            $filtered[] = $frame;
            if (\count($filtered) >= self::MAX_BACKTRACE_FRAMES) {
                break;
            }
        }

        if ([] === $filtered) {
            return \array_slice($rawFrames, 1, self::MAX_BACKTRACE_FRAMES);
        }

        return $filtered;
    }
}
