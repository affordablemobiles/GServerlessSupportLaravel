<?php

declare(strict_types=1);

namespace AffordableMobiles\GServerlessSupportLaravel\Http;

use AffordableMobiles\GServerlessSupportLaravel\Http\Middleware\GuzzleRetryMiddleware;
use AffordableMobiles\GServerlessSupportLaravel\Http\Middleware\TlsCertificateMonitorMiddleware;
use AffordableMobiles\GServerlessSupportLaravel\Http\Telemetry\Exceptions\UpstreamHttpException;
use AffordableMobiles\GServerlessSupportLaravel\Http\Telemetry\OutboundHttpTelemetryListener;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\ServiceProvider;

class HttpClientServiceProvider extends ServiceProvider
{
    /**
     * Register bindings in the container.
     */
    public function register(): void
    {
        $this->mergeConfigFrom(
            __DIR__.'/../../../config/gserverlesssupport.php',
            'gserverlesssupport'
        );
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(Dispatcher $events): void
    {
        $config = $this->app->make('config');

        // 1. Global default request options (timeouts, verify, CURLOPT_RESOLVE, and Http client marker)
        $retryEnabled = (bool) $config->get('gserverlesssupport.http.retry.enabled', true);
        $retryOptions = $retryEnabled ? array_replace([
            'retry_on_status'  => [],
            'retry_on_timeout' => true,
        ], (array) $config->get('gserverlesssupport.http.retry.options', [])) : [];
        $globalOptions = (array) $config->get('gserverlesssupport.http.options', []);
        if ($retryEnabled && !\array_key_exists('connect_timeout', $globalOptions)) {
            $globalOptions['connect_timeout'] = $retryOptions['connect_timeout'] ?? GuzzleRetryMiddleware::DEFAULT_CONNECT_TIMEOUT;
        }
        if (!empty($globalOptions['resolve'])) {
            $curlResolve = \defined('CURLOPT_RESOLVE') ? CURLOPT_RESOLVE : 10203;
            $globalOptions['curl'] ??= [];
            $globalOptions['curl'][$curlResolve] = array_values(array_unique(array_merge(
                (array) ($globalOptions['curl'][$curlResolve] ?? []),
                (array) $globalOptions['resolve']
            )));
            unset($globalOptions['resolve']);
        }
        $globalOptions['_gserverless_http_client'] = true;
        Http::globalOptions($globalOptions);

        // 2. Global retry middleware for GCP serverless TCP/TLS connect timeouts only by default
        // (HTTP status retries are opt-in via Http::exponentialRetry() or explicit http.retry.options)
        $globalRetryMiddleware = null;
        if ($retryEnabled) {
            $globalRetryMiddleware = GuzzleRetryMiddleware::factory($retryOptions);
            Http::globalMiddleware($globalRetryMiddleware);
        }
        $optInRetryMiddleware = GuzzleRetryMiddleware::factory();

        // 2b. Passive TLS certificate expiration monitoring on outbound HTTPS handshakes
        if ($config->get('gserverlesssupport.http.tls_monitor.enabled', true)) {
            $tlsMonitorOptions = (array) $config->get('gserverlesssupport.http.tls_monitor', []);
            Http::globalMiddleware(TlsCertificateMonitorMiddleware::factory($tlsMonitorOptions));
        }

        // 3. Automated Error Reporting telemetry for outbound HTTP calls & exception deduplication
        if ($config->get('gserverlesssupport.http.telemetry.enabled', true)) {
            $events->subscribe(OutboundHttpTelemetryListener::class);

            if ($this->app->bound(ExceptionHandler::class)) {
                try {
                    $handler = $this->app->make(ExceptionHandler::class);
                    if (method_exists($handler, 'dontReportDuplicates')) {
                        $handler->dontReportDuplicates();
                    }

                    $shouldSkip = static function (\Throwable $e): bool {
                        if ($e instanceof UpstreamHttpException) {
                            return false;
                        }

                        if (($e instanceof RequestException || $e instanceof ConnectionException) && OutboundHttpTelemetryListener::wasReported($e)) {
                            return true;
                        }

                        return OutboundHttpTelemetryListener::wasCauseReported($e);
                    };

                    if (method_exists($handler, 'dontReportWhen')) {
                        $handler->dontReportWhen($shouldSkip);
                    } elseif (method_exists($handler, 'reportable')) {
                        $handler->reportable(static fn (\Throwable $e): ?bool => $shouldSkip($e) ? false : null);
                    }
                } catch (\Throwable) {
                    // Ignore if custom ExceptionHandler does not support reporting filters
                }
            }
        }

        // 4. Register PendingRequest::exponentialRetry() macro (also callable via Http::exponentialRetry())
        PendingRequest::macro('exponentialRetry', function (int $maxAttempts = 4, array $options = []) use ($globalRetryMiddleware, $optInRetryMiddleware): PendingRequest {
            /** @var PendingRequest $this */
            $effectiveOptions = array_replace([
                'retry_enabled'      => true,
                'max_retry_attempts' => max(0, $maxAttempts),
                'retry_on_status'    => ['503', '429'],
                'retry_on_timeout'   => true,
            ], $options);

            $existingMiddleware = $this->middleware instanceof Collection ? $this->middleware->all() : [];
            $hasRetryMiddleware = (null !== $globalRetryMiddleware && \in_array($globalRetryMiddleware, $existingMiddleware, true))
                || \in_array($optInRetryMiddleware, $existingMiddleware, true);

            if (!$hasRetryMiddleware) {
                if ($this->middleware instanceof Collection) {
                    // Prepend so retry runs outer to any other global or per-request middleware
                    // (matching the global stack order so signing/monitoring middleware re-runs on each retry).
                    $this->middleware->prepend($optInRetryMiddleware);
                } else {
                    $this->withMiddleware($optInRetryMiddleware);
                }
            }

            $this->withOptions($effectiveOptions);
            $this->options['retry_on_status'] = $effectiveOptions['retry_on_status'];

            return $this;
        });

        // 5. Register Http::ping() macro for simple egress / healthcheck probes
        Http::macro('ping', function (string $url, int $timeout = 2): bool {
            // @var \Illuminate\Http\Client\Factory $this
            try {
                return $this->withoutRedirecting()
                    ->withOptions(['retry_enabled' => false])
                    ->timeout($timeout)
                    ->connectTimeout($timeout)
                    ->get($url)
                    ->successful()
                ;
            } catch (\Throwable) {
                return false;
            }
        });

        // 6. Register Response::xml() macro for XML payload parsing (mirrors Response::json()/object() returning null on empty or invalid XML)
        Response::macro('xml', function (int $options = LIBXML_NOCDATA | LIBXML_NONET): ?\SimpleXMLElement {
            /** @var Response $this */
            $body = $this->body();
            if ('' === trim($body)) {
                return null;
            }

            $previousUseInternalErrors = libxml_use_internal_errors(true);

            try {
                $xml = simplexml_load_string($body, \SimpleXMLElement::class, $options);

                return false !== $xml ? $xml : null;
            } catch (\Throwable) {
                return null;
            } finally {
                libxml_clear_errors();
                libxml_use_internal_errors($previousUseInternalErrors);
            }
        });

        // 7. Register Response::sentHeader() macro for inspecting headers sent on the wire
        Response::macro('sentHeader', function (string $name): ?string {
            /** @var Response $this */
            $psrRequest = $this->transferStats?->getRequest();
            if (null === $psrRequest) {
                return null;
            }

            $value = $psrRequest->getHeaderLine($name);

            return '' !== $value ? $value : null;
        });
    }
}
