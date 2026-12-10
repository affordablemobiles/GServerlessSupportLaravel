<?php

declare(strict_types=1);

namespace AffordableMobiles\GServerlessSupportLaravel\Trace;

use AffordableMobiles\GServerlessSupportLaravel\Trace\Propagator\CloudTracePropagator;
use Illuminate\Container\Container;
use Illuminate\Http\Request;
use OpenTelemetry\API\Trace\Propagation\TraceContextPropagator;
use OpenTelemetry\API\Trace\Span;
use OpenTelemetry\API\Trace\SpanInterface;
use OpenTelemetry\Context\Propagation\MultiTextMapPropagator;
use OpenTelemetry\Context\Propagation\TextMapPropagatorInterface;

final class TraceContext
{
    /**
     * Build the composite propagator supporting both legacy Google `X-Cloud-Trace-Context`
     * and standard W3C `traceparent`/`tracestate` headers.
     *
     * `CloudTracePropagator` is registered first and `TraceContextPropagator` second so:
     * - Legacy callers sending only `X-Cloud-Trace-Context` extract cleanly.
     * - Modern callers sending W3C `traceparent` take precedence when both headers are present.
     * - Outbound `inject()` writes both headers for seamless cross-service interoperability.
     */
    public static function propagator(): TextMapPropagatorInterface
    {
        return new MultiTextMapPropagator([
            CloudTracePropagator::getInstance(),
            TraceContextPropagator::getInstance(),
        ]);
    }

    /**
     * Stamp domain correlation attributes (e.g. `app.order_id`, `app.session_id`, `app.brand`)
     * onto the active recording span and, when `$includeRootSpan` is true, the root HTTP server span.
     *
     * Safely no-ops when tracing is unsampled (`isRecording() === false`) or disabled, and skips
     * `null` or non-serializable values without throwing.
     *
     * @param array<string, mixed> $attributes
     */
    public static function setAttributes(array $attributes, ?Request $request = null, bool $includeRootSpan = true): void
    {
        if ([] === $attributes || !class_exists(Span::class)) {
            return;
        }

        $currentSpan   = Span::getCurrent();
        $targets       = [];
        if ($currentSpan->isRecording()) {
            $targets[] = $currentSpan;
        }

        if ($includeRootSpan) {
            $resolvedRequest = $request ?? self::resolveCurrentRequest();
            $rootSpan        = $resolvedRequest?->attributes->get(SpanInterface::class);

            if ($rootSpan instanceof SpanInterface && $rootSpan !== $currentSpan && $rootSpan->isRecording()) {
                $targets[] = $rootSpan;
            }
        }

        if ([] === $targets) {
            return;
        }

        $sanitized = self::sanitizeAttributes($attributes);
        if ([] === $sanitized) {
            return;
        }

        foreach ($targets as $targetSpan) {
            foreach ($sanitized as $key => $value) {
                $targetSpan->setAttribute($key, $value);
            }
        }
    }

    /**
     * Normalize attribute map into OpenTelemetry-compatible non-empty string keys and scalar/array values.
     *
     * @param array<string, mixed> $attributes
     *
     * @return array<string, array<int, bool|float|int|string>|bool|float|int|string>
     */
    private static function sanitizeAttributes(array $attributes): array
    {
        $clean = [];

        foreach ($attributes as $rawKey => $value) {
            if (!\is_string($rawKey)) {
                continue;
            }

            $key = trim($rawKey);
            if ('' === $key || null === $value) {
                continue;
            }

            if (\is_bool($value) || \is_int($value) || \is_float($value) || \is_string($value)) {
                $clean[$key] = $value;

                continue;
            }

            if ($value instanceof \Stringable) {
                try {
                    $clean[$key] = (string) $value;
                } catch (\Throwable) {
                }

                continue;
            }

            if (\is_array($value)) {
                $items = [];
                foreach ($value as $item) {
                    if (\is_bool($item) || \is_int($item) || \is_float($item) || \is_string($item)) {
                        $items[] = $item;
                    } elseif ($item instanceof \Stringable) {
                        try {
                            $items[] = (string) $item;
                        } catch (\Throwable) {
                        }
                    }
                }
                $clean[$key] = $items;
            }
        }

        return $clean;
    }

    private static function resolveCurrentRequest(): ?Request
    {
        if (!class_exists(Container::class)) {
            return null;
        }

        try {
            $container = Container::getInstance();
            if (null !== $container && $container->bound('request')) {
                $resolved = $container->make('request');

                return $resolved instanceof Request ? $resolved : null;
            }
        } catch (\Throwable) {
            return null;
        }

        return null;
    }
}
