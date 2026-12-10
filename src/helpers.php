<?php

declare(strict_types=1);
use AffordableMobiles\GServerlessSupportLaravel\Integration\ErrorReporting\ClientSideJavaScript\Services\PreloadService;
use AffordableMobiles\GServerlessSupportLaravel\Trace\Propagator\CloudTraceFormatter;
use AffordableMobiles\GServerlessSupportLaravel\Trace\TraceContext;
use Google\Cloud\Core\Compute\Metadata;
use Illuminate\Http\Request;
use OpenTelemetry\API\Trace\Propagation\TraceContextPropagator;
use OpenTelemetry\API\Trace\Span;
use OpenTelemetry\API\Trace\SpanContext;
use OpenTelemetry\API\Trace\SpanContextInterface;
use OpenTelemetry\Context\Context;

if (!function_exists('is_cloud_run')) {
    function is_cloud_run()
    {
        return isset($_SERVER['K_SERVICE']);
    }
}

if (!function_exists('is_gae_std')) {
    function is_gae_std()
    {
        if (isset($_SERVER['GAE_ENV'])) {
            if ('standard' === $_SERVER['GAE_ENV']) {
                return true;
            }
        }

        return false;
    }
}

if (!function_exists('is_g_serverless')) {
    function is_g_serverless()
    {
        return is_cloud_run() || is_gae_std();
    }
}

if (!function_exists('g_project')) {
    function g_project()
    {
        if (is_g_serverless()) {
            if (isset($_SERVER['GOOGLE_CLOUD_PROJECT'])) {
                return $_SERVER['GOOGLE_CLOUD_PROJECT'];
            }

            return once(static fn () => (new Metadata())->getProjectId());
        }

        return false;
    }
}

if (!function_exists('g_service')) {
    function g_service()
    {
        if (is_cloud_run()) {
            return $_SERVER['K_SERVICE'];
        }
        if (is_gae_std()) {
            return $_SERVER['GAE_SERVICE'];
        }

        return false;
    }
}

if (!function_exists('g_version')) {
    function g_version()
    {
        if (is_cloud_run()) {
            return $_SERVER['K_REVISION'];
        }
        if (is_gae_std()) {
            return $_SERVER['GAE_VERSION'];
        }

        return false;
    }
}

if (!function_exists('g_instance')) {
    function g_instance()
    {
        if (is_gae_std()) {
            return $_SERVER['GAE_INSTANCE'];
        }
        if (is_cloud_run()) {
            return once(static fn () => (new Metadata())->get('instance/id'));
        }

        return false;
    }
}

if (!function_exists('is_g_serverless_development')) {
    function is_g_serverless_development()
    {
        return isset($_SERVER['G_SERVERLESS_DEVELOPMENT']);
    }
}

if (!function_exists('g_serverless_storage_path')) {
    function g_serverless_storage_path($path = '')
    {
        if (is_g_serverless()) {
            $ret = '/tmp/laravel/storage'.($path ? DIRECTORY_SEPARATOR.$path : $path);

            if (is_g_serverless_development()) {
                $ret = '/tmp/laravel/'.$_SERVER['HTTP_HOST'].'/storage'.($path ? DIRECTORY_SEPARATOR.$path : $path);
            }

            @mkdir($ret, 0o755, true);

            return $ret;
        }

        return storage_path($path);
    }
}

if (!function_exists('g_serverless_realpath')) {
    function g_serverless_realpath($path)
    {
        $result = realpath($path);
        if (false === $result) {
            if (file_exists($path)) {
                $result = $path;
            }
        }

        return $result;
    }
}

if (!function_exists('g_serverless_trace_context')) {
    function g_serverless_trace_context(): SpanContext
    {
        return once(static function (): SpanContext {
            $traceparent = $_SERVER['HTTP_TRACEPARENT'] ?? null;
            if (is_string($traceparent) && '' !== trim($traceparent) && class_exists(TraceContextPropagator::class)) {
                $carrier = ['traceparent' => trim($traceparent)];
                if (isset($_SERVER['HTTP_TRACESTATE']) && is_string($_SERVER['HTTP_TRACESTATE']) && '' !== trim($_SERVER['HTTP_TRACESTATE'])) {
                    $carrier['tracestate'] = trim($_SERVER['HTTP_TRACESTATE']);
                }

                $extractedContext = TraceContextPropagator::getInstance()->extract($carrier, null, Context::getRoot());
                $spanContext      = Span::fromContext($extractedContext)->getContext();

                if ($spanContext->isValid()) {
                    return $spanContext instanceof SpanContext
                        ? $spanContext
                        : SpanContext::createFromRemoteParent(
                            $spanContext->getTraceId(),
                            $spanContext->getSpanId(),
                            $spanContext->getTraceFlags(),
                            $spanContext->getTraceState(),
                        );
                }
            }

            return CloudTraceFormatter::deserialize(
                $_SERVER['HTTP_X_CLOUD_TRACE_CONTEXT'] ?? '',
            );
        });
    }
}

if (!function_exists('g_serverless_active_span_context')) {
    function g_serverless_active_span_context(): SpanContextInterface
    {
        if (class_exists(Span::class)) {
            $activeContext = Span::getCurrent()->getContext();
            if ($activeContext->isValid()) {
                return $activeContext;
            }
        }

        return g_serverless_trace_context();
    }
}

if (!function_exists('g_serverless_short_trace_id')) {
    function g_serverless_short_trace_id(): string
    {
        return g_serverless_active_span_context()->getTraceId();
    }
}

if (!function_exists('g_serverless_trace_id')) {
    function g_serverless_trace_id(): string
    {
        return 'projects/'.g_project().'/traces/'.g_serverless_short_trace_id();
    }
}

if (!function_exists('g_serverless_trace_set_attributes')) {
    /**
     * Stamp domain correlation attributes (e.g. order_id, session_id, brand) onto the active
     * recording span and (by default) the root HTTP server span.
     *
     * @param array<string, mixed> $attributes
     */
    function g_serverless_trace_set_attributes(array $attributes, ?Request $request = null, bool $includeRootSpan = true): void
    {
        TraceContext::setAttributes($attributes, $request, $includeRootSpan);
    }
}

if (!function_exists('g_serverless_basic_log')) {
    function g_serverless_basic_log($logName, $severity, $message, $context = []): void
    {
        $spanContext = g_serverless_active_span_context();

        $record = [
            'severity'                     => $severity,
            'message'                      => $message,
            'context'                      => $context,
            'customLogName'                => $logName,
            'logging.googleapis.com/trace' => 'projects/'.g_project().'/traces/'.$spanContext->getTraceId(),
            'time'                         => (new DateTimeImmutable())->format(DateTimeInterface::RFC3339_EXTENDED),
        ];

        if ($spanContext->isValid()) {
            $record['logging.googleapis.com/spanId']        = $spanContext->getSpanId();
            $record['logging.googleapis.com/trace_sampled'] = $spanContext->isSampled();
        }

        @file_put_contents('php://stderr', json_encode($record)."\n", FILE_APPEND);
    }
}

if (!function_exists('diefast')) {
    function diefast($data = null): void
    {
        register_shutdown_function(static function (): void {
            if (function_exists('fastcgi_finish_request')) {
                fastcgi_finish_request();
            }
        });

        exit($data);
    }
}

if (!function_exists('error_reporting_queue_preload_header')) {
    /**
     * Queues a resource to be preloaded via the Link HTTP header.
     */
    function error_reporting_queue_preload_header(string $url, string $as): void
    {
        app(PreloadService::class)->add($url, $as);
    }
}

// Deprecated functions

if (!function_exists('gae_project')) {
    function gae_project()
    {
        return g_project();
    }
}

if (!function_exists('gae_service')) {
    function gae_service()
    {
        return g_service();
    }
}

if (!function_exists('gae_version')) {
    function gae_version()
    {
        return g_version();
    }
}

if (!function_exists('gae_instance')) {
    function gae_instance()
    {
        return g_instance();
    }
}

if (!function_exists('is_gae')) {
    function is_gae()
    {
        return is_g_serverless();
    }
}

if (!function_exists('is_gae_std_legacy')) {
    function is_gae_std_legacy()
    {
        return false;
    }
}

if (!function_exists('is_gae_production')) {
    function is_gae_production()
    {
        return is_gae();
    }
}

if (!function_exists('is_gae_development')) {
    function is_gae_development()
    {
        return is_g_serverless_development();
    }
}

if (!function_exists('is_gae_flex')) {
    function is_gae_flex()
    {
        if (isset($_SERVER['GOOGLE_CLOUD_PROJECT'])) {
            if (!isset($_SERVER['GAE_ENV'])) {
                return true;
            }
        }

        return false;
    }
}
