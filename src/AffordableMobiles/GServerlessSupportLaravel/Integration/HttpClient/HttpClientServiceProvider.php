<?php

declare(strict_types=1);

namespace AffordableMobiles\GServerlessSupportLaravel\Integration\HttpClient;

use AffordableMobiles\GServerlessSupportLaravel\Auth\Exception\OutboundAuthenticationException;
use AffordableMobiles\GServerlessSupportLaravel\Auth\OutboundAuth;
use AffordableMobiles\GServerlessSupportLaravel\Auth\Token\Middleware\AuthTokenMiddleware;
use AffordableMobiles\GServerlessSupportLaravel\Integration\Guzzle\GuzzleRetryMiddleware;
use AffordableMobiles\GServerlessSupportLaravel\Integration\Guzzle\TlsCertificateMonitorMiddleware;
use AffordableMobiles\GServerlessSupportLaravel\Integration\HttpClient\Exceptions\UpstreamHttpException;
use AffordableMobiles\GServerlessSupportLaravel\Integration\HttpClient\Listeners\OutboundHttpTelemetryListener;
use AffordableMobiles\GServerlessSupportLaravel\Integration\HttpClient\Support\CertificateMaterializer;
use AffordableMobiles\GServerlessSupportLaravel\Integration\Soap\Exceptions\SoapTransportException;
use AffordableMobiles\GServerlessSupportLaravel\Integration\Soap\SoapClient;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Foundation\Exceptions\Handler;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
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
            __DIR__.'/../../../../config/gserverlesssupport.php',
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
        $globalOptions = (array) $config->get('gserverlesssupport.http-client.options', []);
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

        // 2. Global retry middleware for GCP serverless network / connect timeouts
        if ($config->get('gserverlesssupport.http-client.retry.enabled', true)) {
            $retryOptions = (array) $config->get('gserverlesssupport.http-client.retry.options', []);
            Http::globalMiddleware(GuzzleRetryMiddleware::factory($retryOptions));
        }

        // 3. Global Auth token injection for outbound microservice and 3rd party calls
        if ($config->get('gserverlesssupport.http-client.auth.enabled', true)) {
            Http::globalMiddleware(static fn (callable $handler): callable => AuthTokenMiddleware::factory()($handler));
        }

        // 3b. Passive TLS certificate expiration monitoring on outbound HTTPS handshakes
        if ($config->get('gserverlesssupport.http-client.tls_monitor.enabled', true)) {
            $tlsMonitorOptions = (array) $config->get('gserverlesssupport.http-client.tls_monitor', []);
            Http::globalMiddleware(TlsCertificateMonitorMiddleware::factory($tlsMonitorOptions));
        }

        // 4. Automated Error Reporting telemetry for outbound HTTP calls & exception deduplication
        if ($config->get('gserverlesssupport.http-client.telemetry.enabled', true)) {
            $events->subscribe(OutboundHttpTelemetryListener::class);

            if ($this->app->bound(ExceptionHandler::class)) {
                try {
                    $handler = $this->app->make(ExceptionHandler::class);
                    if ($handler instanceof Handler) {
                        $handler->dontReportDuplicates();
                        $handler->dontReportWhen(static function (\Throwable $e): bool {
                            if ($e instanceof UpstreamHttpException) {
                                return false;
                            }

                            if ($e instanceof OutboundAuthenticationException) {
                                $cause = $e->getPrevious();

                                return OutboundHttpTelemetryListener::wasReported($e)
                                    || (null !== $cause && OutboundHttpTelemetryListener::wasReported($cause));
                            }

                            if (($e instanceof RequestException || $e instanceof ConnectionException || $e instanceof \SoapFault) && OutboundHttpTelemetryListener::wasReported($e)) {
                                return true;
                            }

                            $prev = $e->getPrevious();
                            if (null === $prev) {
                                return false;
                            }

                            if (OutboundHttpTelemetryListener::wasReported($prev)) {
                                return true;
                            }

                            if ($prev instanceof SoapTransportException) {
                                $inner = $prev->getPrevious();

                                return null !== $inner && OutboundHttpTelemetryListener::wasReported($inner);
                            }

                            return false;
                        });
                    }
                } catch (\Throwable) {
                    // Ignore if custom ExceptionHandler does not support dontReportWhen
                }
            }
        }

        // 5. Register withOutboundAuth macro on PendingRequest and Http facade
        PendingRequest::macro('withOutboundAuth', function (mixed $auth) {
            // @var PendingRequest $this
            return $this->withOptions([
                'outbound_auth'              => $auth,
                '_outbound_auth_scope_token' => new \stdClass(),
            ]);
        });

        // 6. Register withClientCert macro for mTLS on PendingRequest and Http facade
        PendingRequest::macro('withClientCert', function (array|string $cert, array|string|null $key = null, ?string $certPassword = null, ?string $keyPassword = null, bool $inMemory = true) {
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

        // 7. Register Http::soap() and PendingRequest::soap() macros for native Http-backed SoapClient
        PendingRequest::macro('soap', function (?string $wsdl = null, array $options = []): SoapClient {
            // @var PendingRequest $this
            return new SoapClient($wsdl, $options, $this);
        });

        Http::macro('soap', function (?string $wsdl = null, array $options = []): SoapClient {
            // @var \Illuminate\Http\Client\Factory $this
            return $this->createPendingRequest()->soap($wsdl, $options);
        });

        // 8. Register Http::ping() macro for simple egress / healthcheck probes
        Http::macro('ping', function (string $url, int $timeout = 2): bool {
            // @var \Illuminate\Http\Client\Factory $this
            try {
                return $this->withoutRedirecting()
                    ->timeout($timeout)
                    ->connectTimeout($timeout)
                    ->get($url)
                    ->successful()
                ;
            } catch (\Throwable) {
                return false;
            }
        });

        // 9. Register Response::xml() macro for XML payload parsing
        Response::macro('xml', function (int $options = LIBXML_NOCDATA): false|\SimpleXMLElement {
            /** @var Response $this */
            $body = $this->body();
            if ('' === trim($body)) {
                return false;
            }

            try {
                return simplexml_load_string($body, 'SimpleXMLElement', $options);
            } catch (\Throwable) {
                return false;
            }
        });

        // 10. Register Response::sentHeader() macro for inspecting headers sent on the wire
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

        // 11. Reset request-scoped runtime auth registry at the end of request lifecycle
        if (method_exists($this->app, 'terminating')) {
            $this->app->terminating(static function (): void {
                OutboundAuth::clearRequestMap();
            });
        }
    }
}
