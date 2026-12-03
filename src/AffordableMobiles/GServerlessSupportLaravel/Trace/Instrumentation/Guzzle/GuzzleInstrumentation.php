<?php

declare(strict_types=1);

namespace AffordableMobiles\GServerlessSupportLaravel\Trace\Instrumentation\Guzzle;

use AffordableMobiles\GServerlessSupportLaravel\Auth\Outbound\GoogleOidcAuthenticator;
use AffordableMobiles\GServerlessSupportLaravel\Auth\OutboundAuth;
use AffordableMobiles\GServerlessSupportLaravel\Auth\Token\Middleware\AuthTokenMiddleware;
use AffordableMobiles\GServerlessSupportLaravel\Integration\Guzzle\GuzzleRetryMiddleware;
use AffordableMobiles\GServerlessSupportLaravel\Integration\Guzzle\TlsCertificateMonitorMiddleware;
use AffordableMobiles\GServerlessSupportLaravel\Integration\HttpClient\Exceptions\UpstreamHttpException;
use AffordableMobiles\GServerlessSupportLaravel\Integration\HttpClient\Support\UriMatcher;
use AffordableMobiles\GServerlessSupportLaravel\Trace\Instrumentation\InstrumentationInterface;
use GuzzleHttp\ClientInterface as GuzzleClient;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Contracts\Foundation\Application as ApplicationContract;
use OpenTelemetry\API\Globals;
use OpenTelemetry\API\Instrumentation\CachedInstrumentation;
use OpenTelemetry\API\Trace\Span;
use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\API\Trace\StatusCode;
use OpenTelemetry\Context\Context;
use OpenTelemetry\SemConv\TraceAttributes;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

use function OpenTelemetry\Instrumentation\hook;

/** @psalm-suppress UnusedClass */
class GuzzleInstrumentation implements InstrumentationInterface
{
    /** @psalm-suppress ArgumentTypeCoercion */
    public const NAME = 'guzzle';

    private const MAX_SPAN_NAME_BYTES = 125;

    /**
     * Sensitive request headers that should be redacted if captured via TRACE_GUZZLE_HTTP_REQUEST_HEADERS.
     *
     * @var array<int,string>
     */
    private const SENSITIVE_HEADERS = [
        'authorization',
        'proxy-authorization',
        'x-api-key',
        'api-key',
        'x-wsse',
        'x-signature',
        'cookie',
        'set-cookie',
    ];

    /**
     * Tracks HandlerStack instances that have already received INJECT_GUZZLE_MIDDLEWARE
     * (and whether auth_token / tls_monitor were also registered post-boot) so closures are not re-pushed on every request.
     *
     * @var null|\WeakMap<HandlerStack,array{retry: bool, auth: bool, tls_monitor: bool}>
     */
    private static ?\WeakMap $injectedStacks = null;

    public static function register(CachedInstrumentation $instrumentation): void
    {
        hook(
            GuzzleClient::class,
            'transfer',
            pre: static function (GuzzleClient $client, array $params, string $class, string $function, ?string $filename, ?int $lineno) use ($instrumentation): array {
                $request = $params[0];
                $options = $params[1] ?? [];
                \assert($request instanceof RequestInterface);

                $propagator    = Globals::propagator();
                $parentContext = Context::getCurrent();
                $host          = $request->getUri()->getHost();

                /** @psalm-suppress ArgumentTypeCoercion */
                $spanBuilder = $instrumentation
                    ->tracer()
                    ->spanBuilder(self::resolveSpanName($request))
                    ->setParent($parentContext)
                    ->setSpanKind(SpanKind::KIND_CLIENT)
                    ->setAttribute(TraceAttributes::URL_FULL, UpstreamHttpException::sanitizeUrl((string) $request->getUri()))
                    ->setAttribute(TraceAttributes::HTTP_REQUEST_METHOD, $request->getMethod())
                    ->setAttribute(TraceAttributes::NETWORK_PROTOCOL_VERSION, $request->getProtocolVersion())
                    ->setAttribute(TraceAttributes::USER_AGENT_ORIGINAL, $request->getHeaderLine('User-Agent'))
                    ->setAttribute(TraceAttributes::HTTP_REQUEST_BODY_SIZE, $request->getBody()->getSize() ?? $request->getHeaderLine('Content-Length'))
                    ->setAttribute(TraceAttributes::SERVER_ADDRESS, $host)
                    ->setAttribute(TraceAttributes::SERVER_PORT, $request->getUri()->getPort())
                    ->setAttribute(TraceAttributes::URL_SCHEME, $request->getUri()->getScheme())
                    ->setAttribute(TraceAttributes::URL_PATH, UpstreamHttpException::sanitizePath($request->getUri()->getPath()))
                    ->setAttribute(TraceAttributes::CODE_FUNCTION, $function)
                    ->setAttribute(TraceAttributes::CODE_NAMESPACE, $class)
                    ->setAttribute(TraceAttributes::CODE_FILEPATH, $filename)
                    ->setAttribute(TraceAttributes::CODE_LINENO, $lineno)
                ;

                if (!self::isMetadataServerHost($host)) {
                    $spanBuilder->setAttribute('stackTrace', serialize(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS)));
                }

                if ('soap' === strtolower($request->getHeaderLine('X-Rpc-System'))) {
                    $spanBuilder->setAttribute('rpc.system', 'soap');
                    $soapAction = $request->getHeaderLine('X-Soap-Action');
                    if ('' !== $soapAction) {
                        $spanBuilder->setAttribute('rpc.method', UpstreamHttpException::sanitizeTextUrls($soapAction));
                    }
                }

                foreach ($propagator->fields() as $field) {
                    $request = $request->withoutHeader($field);
                }

                foreach (array_filter(explode('|', (string) env('TRACE_GUZZLE_HTTP_REQUEST_HEADERS', ''))) as $header) {
                    if ($request->hasHeader($header)) {
                        $lowerHeader = strtolower($header);
                        $values      = \in_array($lowerHeader, self::SENSITIVE_HEADERS, true)
                            ? ['[REDACTED]']
                            : $request->getHeader($header);
                        $spanBuilder->setAttribute(
                            \sprintf('http.request.header.%s', $lowerHeader),
                            $values
                        );
                    }
                }

                // When INJECT_GUZZLE_MIDDLEWARE is enabled, only inject onto raw Guzzle clients
                // (requests from Laravel's Http client already have middlewares registered via HttpClientServiceProvider).
                try {
                    if (empty($options['_gserverless_http_client']) && !empty(env('INJECT_GUZZLE_MIDDLEWARE', null))) {
                        if (isset($options['handler']) && $options['handler'] instanceof HandlerStack) {
                            self::$injectedStacks ??= new \WeakMap();
                            $state = self::$injectedStacks[$options['handler']] ?? ['retry' => false, 'auth' => false, 'tls_monitor' => false];

                            if (!$state['retry']) {
                                $options['handler']->remove('retry');
                                $options['handler']->push(GuzzleRetryMiddleware::factory(), 'retry');
                                $state['retry'] = true;
                            }
                            $spanBuilder->setAttribute('middleware_injected.retry', 'true');

                            if (!$state['auth'] || !$state['tls_monitor']) {
                                $app = app();
                                if ($app instanceof ApplicationContract && $app->isBooted()) {
                                    if (!$state['auth']) {
                                        $options['handler']->remove('auth_token');
                                        $options['handler']->push(AuthTokenMiddleware::factory(), 'auth_token');
                                        $state['auth'] = true;
                                    }

                                    if (!$state['tls_monitor']) {
                                        $tlsEnabled = true;

                                        try {
                                            $tlsEnabled = (bool) config('gserverlesssupport.http-client.tls_monitor.enabled', true);
                                        } catch (\Throwable) {
                                            $tlsEnabled = true;
                                        }

                                        if ($tlsEnabled) {
                                            $options['handler']->remove('tls_monitor');
                                            $options['handler']->push(TlsCertificateMonitorMiddleware::factory(), 'tls_monitor');
                                        }
                                        $state['tls_monitor'] = true;
                                    }
                                }
                            }
                            if ($state['auth']) {
                                $spanBuilder->setAttribute('middleware_injected.auth_token', 'true');
                            }
                            if ($state['tls_monitor']) {
                                $spanBuilder->setAttribute('middleware_injected.tls_monitor', 'true');
                            }

                            self::$injectedStacks[$options['handler']] = $state;
                        }
                    }
                } catch (\Throwable $ex) {
                    file_put_contents('php://stderr', $ex->getMessage()."\n", FILE_APPEND);
                }

                $span    = $spanBuilder->startSpan();
                $context = $span->storeInContext($parentContext);

                // Phase 2: Conditionally propagate trace headers (prevent metadata leaks to external 3rd party domains)
                if (self::shouldPropagateTraceHeaders($request, $options)) {
                    $propagator->inject($request, HeadersPropagator::instance(), $context);
                    $span->setAttribute('trace_propagation.enabled', 'true');
                } else {
                    $span->setAttribute('trace_propagation.enabled', 'false');
                }

                Context::storage()->attach($context);

                return [
                    $request,
                    $options,
                ];
            },
            post: static function (GuzzleClient $client, array $params, ?PromiseInterface $promise = null, ?\Throwable $exception = null): void {
                $scope = Context::storage()->scope();
                $scope?->detach();

                if (!$scope || $scope->context() === Context::getCurrent()) {
                    return;
                }

                $span    = Span::fromContext($scope->context());
                $request = $params[0] ?? null;

                if (null !== $exception || null === $promise) {
                    if (null !== $exception) {
                        UpstreamHttpException::sanitizeExceptionChain($exception, false);
                        $span->recordException($exception, [TraceAttributes::EXCEPTION_ESCAPED => true]);
                        $span->setStatus(StatusCode::STATUS_ERROR, UpstreamHttpException::sanitizeTextUrls($exception->getMessage()));
                    }
                    $span->end();

                    return;
                }

                $promise->then(
                    onFulfilled: static function (ResponseInterface $response) use ($request, $span) {
                        if ($request instanceof RequestInterface) {
                            $finalRequest = AuthTokenMiddleware::getSentRequest($response) ?? $request;
                            $span->setAttribute(TraceAttributes::URL_FULL, UpstreamHttpException::sanitizeUrl((string) $finalRequest->getUri()));
                            $span->setAttribute(TraceAttributes::URL_PATH, UpstreamHttpException::sanitizePath($finalRequest->getUri()->getPath()));
                            $span->setAttribute(TraceAttributes::HTTP_REQUEST_BODY_SIZE, $finalRequest->getBody()->getSize() ?? $finalRequest->getHeaderLine('Content-Length'));
                        }

                        $span->setAttribute(TraceAttributes::HTTP_RESPONSE_STATUS_CODE, $response->getStatusCode());
                        $span->setAttribute(TraceAttributes::NETWORK_PROTOCOL_VERSION, $response->getProtocolVersion());
                        $span->setAttribute(TraceAttributes::HTTP_RESPONSE_BODY_SIZE, $response->getHeaderLine('Content-Length'));

                        foreach (array_filter(explode('|', (string) env('TRACE_GUZZLE_HTTP_RESPONSE_HEADERS', ''))) as $header) {
                            if ($response->hasHeader($header)) {
                                $lowerHeader = strtolower($header);
                                $values      = \in_array($lowerHeader, self::SENSITIVE_HEADERS, true)
                                    ? ['[REDACTED]']
                                    : $response->getHeader($header);
                                // @psalm-suppress ArgumentTypeCoercion
                                $span->setAttribute(\sprintf('http.response.header.%s', $lowerHeader), $values);
                            }
                        }
                        if ($response->getStatusCode() >= 400 && $response->getStatusCode() < 600) {
                            $span->setStatus(StatusCode::STATUS_ERROR);
                        }
                        $span->end();

                        return $response;
                    },
                    onRejected: static function (\Throwable $t) use ($span): void {
                        UpstreamHttpException::sanitizeExceptionChain($t, false);
                        $span->recordException($t, [TraceAttributes::EXCEPTION_ESCAPED => true]);
                        $span->setStatus(StatusCode::STATUS_ERROR, UpstreamHttpException::sanitizeTextUrls($t->getMessage()));
                        $span->end();

                        throw $t;
                    }
                );
            }
        );
    }

    private static function isMetadataServerHost(string $host): bool
    {
        $normalized = strtolower(trim($host));

        return '169.254.169.254' === $normalized || 'metadata.google.internal' === $normalized;
    }

    /**
     * Resolve `{VERB} {TARGET}` span name (e.g. `POST sapi.iap.amlsso.uk/emarsys/register-interest`)
     * while stripping userinfo, query strings, and fragments, redacting path-embedded secrets,
     * and capping length safely below Cloud Trace's 128-byte span name ceiling.
     */
    private static function resolveSpanName(RequestInterface $request): string
    {
        $method = strtoupper(trim($request->getMethod()));
        if ('' === $method) {
            $method = 'HTTP';
        }

        $uri     = $request->getUri();
        $host    = strtolower(trim($uri->getHost()));
        $rawPath = $uri->getPath();
        $path    = '' !== $rawPath ? UpstreamHttpException::sanitizePath($rawPath) : '';

        if ('' !== $path && !str_starts_with($path, '/')) {
            $path = '/'.$path;
        }

        if ('' !== $host) {
            $target = $host.$path;
        } elseif ('' !== $path) {
            $target = $path;
        } else {
            $target = '/';
        }

        $spanName = \sprintf('%s %s', $method, $target);

        if ('soap' === strtolower($request->getHeaderLine('X-Rpc-System'))) {
            $action = trim($request->getHeaderLine('X-Soap-Action'), '" ');
            if ('' !== $action) {
                $sanitizedAction = UpstreamHttpException::sanitizeTextUrls($action);
                $unprefixed      = str_contains($sanitizedAction, '#')
                    ? substr($sanitizedAction, (int) strrpos($sanitizedAction, '#') + 1)
                    : $sanitizedAction;
                $spanName = \sprintf('%s [%s]', $spanName, '' !== $unprefixed ? $unprefixed : $sanitizedAction);
            }
        }

        if (\strlen($spanName) > self::MAX_SPAN_NAME_BYTES) {
            $spanName = mb_strcut($spanName, 0, self::MAX_SPAN_NAME_BYTES - 3, 'UTF-8').'...';
        }

        return $spanName;
    }

    /**
     * Phase 2: Trace Propagation Rule Engine.
     * Only inject trace headers into requests pointing to internal/Google serverless workloads, OIDC targets, or whitelisted host patterns.
     *
     * @param array<string,mixed> $options
     */
    private static function shouldPropagateTraceHeaders(RequestInterface $request, array $options): bool
    {
        $uri  = $request->getUri();
        $host = strtolower($uri->getHost());

        // 1. Always propagate to Google Serverless compute domains and internal loops (excludes public *.googleapis.com APIs)
        if (
            str_ends_with($host, '.run.app')
            || str_ends_with($host, '.appspot.com')
            || str_ends_with($host, '.cloudfunctions.net')
            || str_ends_with($host, '.internal')
            || 'localhost' === $host
            || '127.0.0.1' === $host
        ) {
            return true;
        }

        // 2. Check Tier 4 explicit per-request outbound_auth / auth option for OIDC
        $explicitAuth = $options['outbound_auth'] ?? $options['auth'] ?? null;
        if ($explicitAuth instanceof GoogleOidcAuthenticator || 'google_oidc' === $explicitAuth) {
            return true;
        }
        if (\is_array($explicitAuth) && self::isOidcAuthConfig($explicitAuth)) {
            return true;
        }

        // 3. Check Tier 2 Request-Scoped Registry (OutboundAuth::getRequestMap())
        $requestMap = OutboundAuth::getRequestMap();
        if (!empty($requestMap)) {
            $matched = UriMatcher::match($requestMap, $uri);
            if (null !== $matched && self::isOidcAuthConfig($matched)) {
                return true;
            }
        }

        // 4. Check Tier 1 Global Audience Map (auth.middleware.audience)
        $audienceMap = [];

        try {
            $location    = config('gserverlesssupport.auth.middleware.audience_map_location', 'auth.middleware.audience');
            $audienceMap = (array) config($location, []);
        } catch (\Throwable) {
            // No-op if config() helper is unavailable
        }

        if (!empty($audienceMap)) {
            $matched = UriMatcher::match($audienceMap, $uri);
            if (null !== $matched && self::isOidcAuthConfig($matched)) {
                return true;
            }
        }

        // 5. Check explicit whitelisted propagate_hosts configuration patterns (supports exact hostnames and wildcards like '*.internal.net')
        $propagateHosts = [];

        try {
            $propagateHosts = (array) config('gserverlesssupport.trace.propagate_hosts', []);
        } catch (\Throwable) {
            // No-op
        }

        if (!empty($propagateHosts)) {
            $path    = $uri->getPath() ?: '/';
            $matched = UriMatcher::matchHostAndPath($propagateHosts, $host, $path);
            if (null !== $matched) {
                return false !== $matched;
            }
        }

        return false;
    }

    /**
     * Determine whether an auth configuration entry represents an internal OIDC service.
     */
    private static function isOidcAuthConfig(mixed $config): bool
    {
        if ($config instanceof GoogleOidcAuthenticator) {
            return true;
        }

        if (\is_string($config)) {
            return '' !== $config && 'oauth2' !== $config && 'google_oauth2' !== $config;
        }

        if (\is_array($config)) {
            $driver   = $config['driver']   ?? $config['type'] ?? 'google_oidc';
            $audience = $config['audience'] ?? $config['target_audience'] ?? '';

            return ('google_oidc' === $driver || 'oidc' === $driver) && '' !== $audience && 'oauth2' !== $audience;
        }

        return false;
    }
}
