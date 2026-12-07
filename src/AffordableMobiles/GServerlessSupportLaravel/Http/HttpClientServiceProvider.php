<?php

declare(strict_types=1);

namespace AffordableMobiles\GServerlessSupportLaravel\Http;

use AffordableMobiles\GServerlessSupportLaravel\Http\Auth\Exceptions\OutboundAuthenticationException;
use AffordableMobiles\GServerlessSupportLaravel\Http\Auth\OutboundAuth;
use AffordableMobiles\GServerlessSupportLaravel\Http\Middleware\AuthTokenMiddleware;
use AffordableMobiles\GServerlessSupportLaravel\Http\Middleware\GuzzleRetryMiddleware;
use AffordableMobiles\GServerlessSupportLaravel\Http\Middleware\TlsCertificateMonitorMiddleware;
use AffordableMobiles\GServerlessSupportLaravel\Http\Soap\SoapClient;
use AffordableMobiles\GServerlessSupportLaravel\Http\Telemetry\Exceptions\UpstreamHttpException;
use AffordableMobiles\GServerlessSupportLaravel\Http\Telemetry\OutboundHttpTelemetryListener;
use AffordableMobiles\GServerlessSupportLaravel\Security\Certificates\CertificateMaterializer;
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

        // 0. Configure serverless WSDL cache directory once at boot (rather than mutating ini_set on every SoapClient instantiation)
        try {
            $wsdlDir = (string) $config->get(
                'gserverlesssupport.system_cache_path',
                CertificateMaterializer::DEFAULT_SYSTEM_CACHE_PATH
            ).'/wsdl';

            if (!is_dir($wsdlDir)) {
                @mkdir($wsdlDir, 0o700, true);
            }
            @ini_set('soap.wsdl_cache_dir', $wsdlDir);
        } catch (\Throwable) {
            // Ignore cache directory initialization failure
        }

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

        // 3. Global Auth token injection for outbound microservice and 3rd party calls
        if ($config->get('gserverlesssupport.http.auth.enabled', true)) {
            Http::globalMiddleware(static fn (callable $handler): callable => AuthTokenMiddleware::factory()($handler));
        }

        // 3b. Passive TLS certificate expiration monitoring on outbound HTTPS handshakes
        if ($config->get('gserverlesssupport.http.tls_monitor.enabled', true)) {
            $tlsMonitorOptions = (array) $config->get('gserverlesssupport.http.tls_monitor', []);
            Http::globalMiddleware(TlsCertificateMonitorMiddleware::factory($tlsMonitorOptions));
        }

        // 4. Automated Error Reporting telemetry for outbound HTTP calls & exception deduplication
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

                        if ($e instanceof OutboundAuthenticationException) {
                            $response = $e->getResponse();

                            return (null !== $response && OutboundHttpTelemetryListener::wasReported($response))
                                || OutboundHttpTelemetryListener::wasCauseReported($e);
                        }

                        if (($e instanceof RequestException || $e instanceof ConnectionException || $e instanceof \SoapFault) && OutboundHttpTelemetryListener::wasReported($e)) {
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

        // 5. Register PendingRequest::exponentialRetry() macro (also callable via Http::exponentialRetry())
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

        // 6. Register withOutboundAuth macro on PendingRequest and Http facade
        // Scope isolation is established per top-level send inside AuthTokenMiddleware so reused
        // PendingRequest instances targeting multiple origins never bleed redirect state.
        PendingRequest::macro('withOutboundAuth', function (#[\SensitiveParameter] mixed $auth) {
            // @var PendingRequest $this
            return $this->withOptions([
                'outbound_auth' => $auth,
            ]);
        });

        // 7. Register withClientCert macro for mTLS on PendingRequest and Http facade
        PendingRequest::macro('withClientCert', function (#[\SensitiveParameter] array|string $cert, #[\SensitiveParameter] array|string|null $key = null, #[\SensitiveParameter] ?string $certPassword = null, #[\SensitiveParameter] ?string $keyPassword = null, bool $inMemory = true) {
            /** @var PendingRequest $this */
            $options = [];

            CertificateMaterializer::bindToRequestOptions(
                $options,
                $cert,
                $key,
                $certPassword,
                $keyPassword,
                $inMemory,
            );

            return $this->withOptions($options);
        });

        // 8. Register Http::soap() and PendingRequest::soap() macros for native Http-backed SoapClient
        PendingRequest::macro('soap', function (?string $wsdl = null, #[\SensitiveParameter] array $options = []): SoapClient {
            // @var PendingRequest $this
            return new SoapClient($wsdl, $options, $this);
        });

        Http::macro('soap', function (?string $wsdl = null, #[\SensitiveParameter] array $options = []): SoapClient {
            // @var \Illuminate\Http\Client\Factory $this
            return $this->createPendingRequest()->soap($wsdl, $options);
        });

        // 9. Register Http::ping() macro for simple egress / healthcheck probes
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

        // 10. Register Response::xml() macro for XML payload parsing (mirrors Response::json()/object() returning null on empty or invalid XML)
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

        // 11. Register Response::sentHeader() macro for inspecting headers sent on the wire
        Response::macro('sentHeader', function (string $name): ?string {
            /** @var Response $this */
            $sentRequest = AuthTokenMiddleware::getSentRequest($this->toPsrResponse());
            if (null !== $sentRequest && $sentRequest->hasHeader($name)) {
                $value = $sentRequest->getHeaderLine($name);
                if ('' !== $value) {
                    return $value;
                }
            }

            $psrRequest = $this->transferStats?->getRequest() ?? $sentRequest;
            if (null === $psrRequest) {
                return null;
            }

            $value = $psrRequest->getHeaderLine($name);

            return '' !== $value ? $value : null;
        });

        // 12. Reset request-scoped runtime auth registry at the end of request lifecycle
        if (method_exists($this->app, 'terminating')) {
            $this->app->terminating(static function (): void {
                OutboundAuth::clearRequestMap();
            });
        }
    }
}
