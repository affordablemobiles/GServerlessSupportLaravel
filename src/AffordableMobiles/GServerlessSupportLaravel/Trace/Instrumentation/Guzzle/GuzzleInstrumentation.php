<?php

declare(strict_types=1);

namespace AffordableMobiles\GServerlessSupportLaravel\Trace\Instrumentation\Guzzle;

use AffordableMobiles\GServerlessSupportLaravel\Auth\Outbound\GoogleOidcAuthenticator;
use AffordableMobiles\GServerlessSupportLaravel\Auth\OutboundAuth;
use AffordableMobiles\GServerlessSupportLaravel\Auth\Token\Middleware\AuthTokenMiddleware;
use AffordableMobiles\GServerlessSupportLaravel\Integration\ErrorReporting\Report as ErrorReport;
use AffordableMobiles\GServerlessSupportLaravel\Integration\Guzzle\GuzzleRetryMiddleware;
use AffordableMobiles\GServerlessSupportLaravel\Integration\HttpClient\Exceptions\UpstreamHttpException;
use AffordableMobiles\GServerlessSupportLaravel\Integration\HttpClient\Support\UriMatcher;
use AffordableMobiles\GServerlessSupportLaravel\Trace\Instrumentation\InstrumentationInterface;
use GuzzleHttp\Client;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\PromiseInterface;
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
    public const NAME = 'guzzle';

    /**
     * Tracks HandlerStack instances that have already received INJECT_GUZZLE_MIDDLEWARE
     * so closures are not re-pushed on every single request.
     *
     * @var null|\WeakMap<HandlerStack,bool>
     */
    private static ?\WeakMap $injectedStacks = null;

    public static function register(): void
    {
        $instrumentation = new CachedInstrumentation(
            'io.opentelemetry.contrib.php.guzzle',
            null,
            'https://opentelemetry.io/schemas/1.24.0',
        );

        hook(
            Client::class,
            'transfer',
            pre: static function (Client $client, array $params, string $class, string $function, ?string $filename, ?int $lineno) use ($instrumentation): array {
                $request = $params[0];
                \assert($request instanceof RequestInterface);

                $options = $params[1] ?? [];

                $propagator = Globals::propagator();
                $parent     = Context::getCurrent();

                /**
                 * @psalm-suppress ArgumentTypeCoercion
                 */
                $spanBuilder = $instrumentation
                    ->tracer()
                    ->spanBuilder(self::resolveSpanName($request))
                    ->setParent($parent)
                    ->setSpanKind(SpanKind::KIND_CLIENT)
                    ->setAttribute(TraceAttributes::CODE_FUNCTION, $function)
                    ->setAttribute(TraceAttributes::CODE_NAMESPACE, $class)
                    ->setAttribute(TraceAttributes::CODE_FILEPATH, $filename)
                    ->setAttribute(TraceAttributes::CODE_LINENO, $lineno)
                    ->setAttribute(TraceAttributes::HTTP_REQUEST_METHOD, $request->getMethod())
                    ->setAttribute(TraceAttributes::URL_FULL, UpstreamHttpException::sanitizeUrl((string) $request->getUri()))
                    ->setAttribute(TraceAttributes::HTTP_REQUEST_BODY_SIZE, $request->getBody()->getSize())
                    ->setAttribute(TraceAttributes::USER_AGENT_ORIGINAL, $request->getHeaderLine('User-Agent'))
                    ->setAttribute(TraceAttributes::SERVER_ADDRESS, $request->getUri()->getHost())
                    ->setAttribute(TraceAttributes::SERVER_PORT, $request->getUri()->getPort())
                    ->setAttribute(TraceAttributes::URL_SCHEME, $request->getUri()->getScheme())
                    ->setAttribute(TraceAttributes::URL_PATH, $request->getUri()->getPath())
                    ->setAttribute('stackTrace', json_encode(
                        ErrorReport::formatBacktrace(
                            debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS),
                        ),
                        JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT,
                    ))
                ;

                if ('soap' === strtolower($request->getHeaderLine('X-Rpc-System'))) {
                    $spanBuilder->setAttribute('rpc.system', 'soap');
                    $soapAction = $request->getHeaderLine('X-Soap-Action');
                    if ('' !== $soapAction) {
                        $spanBuilder->setAttribute('rpc.method', $soapAction);
                    }
                }

                // When INJECT_GUZZLE_MIDDLEWARE is enabled, only inject onto raw Guzzle clients
                // (requests from Laravel's Http client already have middlewares registered via HttpClientServiceProvider).
                if (empty($options['_gserverless_http_client']) && !empty(env('INJECT_GUZZLE_MIDDLEWARE', null))) {
                    if (isset($options['handler']) && $options['handler'] instanceof HandlerStack) {
                        self::$injectedStacks ??= new \WeakMap();
                        if (!isset(self::$injectedStacks[$options['handler']])) {
                            $options['handler']->remove('retry');
                            $options['handler']->push(GuzzleRetryMiddleware::factory(), 'retry');
                            $spanBuilder->setAttribute('middleware_injected.retry', 'true');

                            $options['handler']->remove('auth_token');
                            $options['handler']->push(AuthTokenMiddleware::factory(), 'auth_token');
                            $spanBuilder->setAttribute('middleware_injected.auth_token', 'true');

                            self::$injectedStacks[$options['handler']] = true;
                        } else {
                            $spanBuilder->setAttribute('middleware_injected.retry', 'true');
                            $spanBuilder->setAttribute('middleware_injected.auth_token', 'true');
                        }
                    }
                }

                foreach ($propagator->fields() as $field) {
                    $request = $request->withoutHeader($field);
                }

                $span    = $spanBuilder->startSpan();
                $context = $span->storeInContext($parent);

                // Phase 2: Conditionally propagate trace headers (prevent metadata leaks to external 3rd party domains)
                if (self::shouldPropagateTraceHeaders($request, $options)) {
                    $propagator->inject($request, HeadersPropagator::instance(), $context);
                    $span->setAttribute('trace_propagation.enabled', 'true');
                } else {
                    $span->setAttribute('trace_propagation.enabled', 'false');
                }

                Context::storage()->attach($context);

                return [$request, $options];
            },
            post: static function (Client $client, array $params, ?PromiseInterface $promise = null, ?\Throwable $exception = null): void {
                $scope = Context::storage()->scope();
                $scope?->detach();

                if (!$scope || $scope->context() === Context::getCurrent()) {
                    return;
                }

                $span    = Span::fromContext($scope->context());
                $request = $params[0] ?? null;

                if (null !== $exception || null === $promise) {
                    if (null !== $exception) {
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
                            $span->setAttribute(TraceAttributes::HTTP_REQUEST_BODY_SIZE, $finalRequest->getBody()->getSize());
                        }

                        $span->setAttribute(TraceAttributes::HTTP_RESPONSE_STATUS_CODE, $response->getStatusCode());
                        $span->setAttribute(TraceAttributes::NETWORK_PROTOCOL_VERSION, $response->getProtocolVersion());
                        $span->setAttribute(TraceAttributes::HTTP_RESPONSE_BODY_SIZE, $response->getHeaderLine('Content-Length'));

                        foreach ((array) (getenv('OTEL_PHP_TRACES_CAPTURED_HEADERS_SANITIZED') ?: []) as $header) {
                            if ($response->hasHeader($header)) {
                                $span->setAttribute(
                                    \sprintf('http.response.header.%s', strtolower($header)),
                                    $response->getHeader($header)
                                );
                            }
                        }
                        if ($response->getStatusCode() >= 400 && $response->getStatusCode() < 600) {
                            $span->setStatus(StatusCode::STATUS_ERROR);
                        }
                        $span->end();

                        return $response;
                    },
                    onRejected: static function (\Throwable $t) use ($span): void {
                        $span->recordException($t, [TraceAttributes::EXCEPTION_ESCAPED => true]);
                        $span->setStatus(StatusCode::STATUS_ERROR, UpstreamHttpException::sanitizeTextUrls($t->getMessage()));
                        $span->end();

                        throw $t;
                    }
                );
            }
        );
    }

    /**
     * Resolve descriptive span name preserving GuzzleHttp/request for raw Guzzle
     * and adding SOAP RPC action visibility when present.
     */
    private static function resolveSpanName(RequestInterface $request): string
    {
        if ('soap' === strtolower($request->getHeaderLine('X-Rpc-System'))) {
            $action = trim($request->getHeaderLine('X-Soap-Action'), '" ');
            if ('' !== $action) {
                return \sprintf('GuzzleHttp/request [%s]', $action);
            }
        }

        return 'GuzzleHttp/request';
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
