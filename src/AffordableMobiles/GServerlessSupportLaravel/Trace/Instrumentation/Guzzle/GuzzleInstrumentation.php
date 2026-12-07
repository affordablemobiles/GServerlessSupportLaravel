<?php

declare(strict_types=1);

namespace AffordableMobiles\GServerlessSupportLaravel\Trace\Instrumentation\Guzzle;

use AffordableMobiles\GServerlessSupportLaravel\Http\Auth\OutboundAuth;
use AffordableMobiles\GServerlessSupportLaravel\Http\Auth\Strategies\ChainAuthenticator;
use AffordableMobiles\GServerlessSupportLaravel\Http\Auth\Strategies\GoogleOidcAuthenticator;
use AffordableMobiles\GServerlessSupportLaravel\Http\Middleware\AuthTokenMiddleware;
use AffordableMobiles\GServerlessSupportLaravel\Http\Middleware\GuzzleRetryMiddleware;
use AffordableMobiles\GServerlessSupportLaravel\Http\Middleware\TlsCertificateMonitorMiddleware;
use AffordableMobiles\GServerlessSupportLaravel\Http\Support\UriMatcher;
use AffordableMobiles\GServerlessSupportLaravel\Security\Redaction\ExceptionRedactor;
use AffordableMobiles\GServerlessSupportLaravel\Security\Redaction\UrlRedactor;
use AffordableMobiles\GServerlessSupportLaravel\Trace\Instrumentation\InstrumentationInterface;
use AffordableMobiles\GServerlessSupportLaravel\Trace\Instrumentation\SimpleSpan;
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
     * @var null|\WeakMap<HandlerStack,array{retry: bool, auth: bool, tls_monitor: bool, tls_monitor_checked: bool}>
     */
    private static ?\WeakMap $injectedStacks = null;

    private static bool $registered = false;

    public static function isRegistered(): bool
    {
        return self::$registered;
    }

    public static function register(CachedInstrumentation $instrumentation): void
    {
        self::$registered = true;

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
                    ->setAttribute(TraceAttributes::URL_FULL, UrlRedactor::redact((string) $request->getUri()))
                    ->setAttribute(TraceAttributes::HTTP_REQUEST_METHOD, $request->getMethod())
                    ->setAttribute(TraceAttributes::NETWORK_PROTOCOL_VERSION, $request->getProtocolVersion())
                    ->setAttribute(TraceAttributes::USER_AGENT_ORIGINAL, $request->getHeaderLine('User-Agent'))
                    ->setAttribute(TraceAttributes::HTTP_REQUEST_BODY_SIZE, $request->getBody()->getSize() ?? $request->getHeaderLine('Content-Length'))
                    ->setAttribute(TraceAttributes::SERVER_ADDRESS, $host)
                    ->setAttribute(TraceAttributes::SERVER_PORT, $request->getUri()->getPort())
                    ->setAttribute(TraceAttributes::URL_SCHEME, $request->getUri()->getScheme())
                    ->setAttribute(TraceAttributes::URL_PATH, UrlRedactor::redactPath($request->getUri()->getPath()))
                ;

                if ('soap' === strtolower($request->getHeaderLine('X-Rpc-System'))) {
                    $spanBuilder->setAttribute('rpc.system', 'soap');
                    $soapAction = $request->getHeaderLine('X-Soap-Action');
                    if ('' !== $soapAction) {
                        $spanBuilder->setAttribute('rpc.method', UrlRedactor::redactInText($soapAction));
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
                // (requests from Laravel's Http client already have retry, auth, and tls_monitor registered via HttpClientServiceProvider).
                try {
                    if (empty($options['_gserverless_http_client']) && !empty(env('INJECT_GUZZLE_MIDDLEWARE', null))) {
                        if (isset($options['handler']) && $options['handler'] instanceof HandlerStack) {
                            self::$injectedStacks ??= new \WeakMap();
                            $state = self::$injectedStacks[$options['handler']] ?? [
                                'retry'               => false,
                                'auth'                => false,
                                'tls_monitor'         => false,
                                'tls_monitor_checked' => false,
                            ];

                            if (!$state['retry']) {
                                $options['handler']->remove('retry');
                                $options['handler']->push(GuzzleRetryMiddleware::factory(), 'retry');
                                $state['retry'] = true;
                            }
                            $spanBuilder->setAttribute('middleware_injected.retry', 'true');

                            if (!$state['auth'] || !$state['tls_monitor_checked']) {
                                $app = app();
                                if ($app instanceof ApplicationContract && $app->isBooted()) {
                                    if (!$state['auth']) {
                                        $options['handler']->remove('auth_token');
                                        $options['handler']->push(AuthTokenMiddleware::factory(), 'auth_token');
                                        $state['auth'] = true;
                                    }

                                    if (!$state['tls_monitor_checked']) {
                                        $tlsEnabled = true;

                                        try {
                                            $tlsEnabled = (bool) config('gserverlesssupport.http.tls_monitor.enabled', true);
                                        } catch (\Throwable) {
                                            $tlsEnabled = true;
                                        }

                                        if ($tlsEnabled) {
                                            $options['handler']->remove('tls_monitor');
                                            $options['handler']->push(TlsCertificateMonitorMiddleware::factory(), 'tls_monitor');
                                        }
                                        $state['tls_monitor']         = $tlsEnabled;
                                        $state['tls_monitor_checked'] = true;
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

                $span = $spanBuilder->startSpan();
                if (!self::isMetadataServerHost($host)) {
                    SimpleSpan::attachStackTrace($span);
                }
                $context = $span->storeInContext($parentContext);

                // Conditionally propagate trace headers (prevent metadata leaks to external 3rd party domains)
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
                        ExceptionRedactor::redactChain($exception, false);
                        $span->recordException($exception, [TraceAttributes::EXCEPTION_ESCAPED => true]);
                        $span->setStatus(StatusCode::STATUS_ERROR, UrlRedactor::redactInText($exception->getMessage()));
                    }
                    $span->end();

                    return;
                }

                $promise->then(
                    onFulfilled: static function (ResponseInterface $response) use ($request, $span) {
                        if ($request instanceof RequestInterface) {
                            $finalRequest = AuthTokenMiddleware::getSentRequest($response) ?? $request;
                            $span->setAttribute(TraceAttributes::URL_FULL, UrlRedactor::redact((string) $finalRequest->getUri()));
                            $span->setAttribute(TraceAttributes::URL_PATH, UrlRedactor::redactPath($finalRequest->getUri()->getPath()));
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
                        ExceptionRedactor::redactChain($t, false);
                        $span->recordException($t, [TraceAttributes::EXCEPTION_ESCAPED => true]);
                        $span->setStatus(StatusCode::STATUS_ERROR, UrlRedactor::redactInText($t->getMessage()));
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
        $path    = '' !== $rawPath ? UrlRedactor::redactPath($rawPath) : '';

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
                $sanitizedAction = UrlRedactor::redactInText($action);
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
     * Trace Propagation Rule Engine.
     *
     * Evaluation order:
     * 1. Explicit `gserverlesssupport.trace.propagate_hosts` rules (explicit `false` denies take precedence over all automatic allows).
     * 2. Internal Google Serverless compute domains & localhost (excludes public `*.googleapis.com` APIs).
     * 3. Effective outbound auth entry resolved via AuthTokenMiddleware's exact precedence (Tier 4 -> Tier 2 -> Tier 1),
     *    dereferencing any `config:...` pointers before classifying whether it is an internal OIDC target.
     *
     * @param array<string,mixed> $options
     */
    private static function shouldPropagateTraceHeaders(RequestInterface $request, array $options): bool
    {
        $uri  = $request->getUri();
        $host = strtolower($uri->getHost());
        $path = $uri->getPath() ?: '/';

        // 1. Evaluate explicit propagate_hosts rules first so explicit `false` denies override automatic allows
        $propagateHosts = [];

        try {
            $propagateHosts = (array) config('gserverlesssupport.trace.propagate_hosts', []);
        } catch (\Throwable) {
            $propagateHosts = [];
        }

        if (!empty($propagateHosts)) {
            $matched = UriMatcher::matchHostAndPath($propagateHosts, $host, $path);
            if (null !== $matched) {
                return false !== $matched;
            }
        }

        // 2. Always propagate to Google Serverless compute domains and internal loops (excludes public *.googleapis.com APIs)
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

        // 3. Resolve ONLY the single effective auth entry using AuthTokenMiddleware's precedence
        // (do not fall through from explicit non-OIDC / `auth => false` / request-scoped non-OIDC to global OIDC)
        [$effectiveAuth, $allowRawStringAudience] = self::resolveEffectiveAuthEntry($request, $options);

        return null !== $effectiveAuth && self::isOidcAuthConfig($effectiveAuth, $allowRawStringAudience);
    }

    /**
     * Select the single effective outbound auth configuration entry matching AuthTokenMiddleware's precedence.
     *
     * @param array<string,mixed> $options
     *
     * @return array{0: mixed, 1: bool} [dereferenced entry, whether plain non-empty strings represent OIDC audiences]
     */
    private static function resolveEffectiveAuthEntry(RequestInterface $request, array $options): array
    {
        // Tier 4: Explicit per-request `outbound_auth` or explicit `auth` (anything other than null / 'google_dynamic')
        if (\array_key_exists('outbound_auth', $options) && null !== $options['outbound_auth']) {
            return [AuthTokenMiddleware::dereferenceConfigPointer($options['outbound_auth']), false];
        }

        if (\array_key_exists('auth', $options) && null !== $options['auth'] && 'google_dynamic' !== $options['auth']) {
            return [AuthTokenMiddleware::dereferenceConfigPointer($options['auth']), false];
        }

        $uri = $request->getUri();

        // Tier 2: Request-scoped registry (OutboundAuth::getRequestMap())
        $requestMap = OutboundAuth::getRequestMap();
        if (!empty($requestMap)) {
            $matched = AuthTokenMiddleware::dereferenceConfigPointer(UriMatcher::match($requestMap, $uri));
            if (null !== $matched) {
                return [$matched, true];
            }
        }

        // Tier 1: Global configured hosts map (http.auth.hosts merged over legacy auth.middleware.audience)
        $hostsMap = AuthTokenMiddleware::resolveConfiguredHosts();
        if (!empty($hostsMap)) {
            $matched = AuthTokenMiddleware::dereferenceConfigPointer(UriMatcher::match($hostsMap, $uri));
            if (null !== $matched) {
                return [$matched, true];
            }
        }

        return [null, false];
    }

    /**
     * Determine whether a dereferenced auth configuration entry represents an internal OIDC service.
     */
    private static function isOidcAuthConfig(mixed $config, bool $allowRawStringAudience = true): bool
    {
        $config = AuthTokenMiddleware::dereferenceConfigPointer($config);

        if ($config instanceof GoogleOidcAuthenticator) {
            return true;
        }

        if ($config instanceof ChainAuthenticator) {
            return $config->hasOidcAuthenticator();
        }

        if (\is_string($config)) {
            if ('' === $config) {
                return false;
            }

            if ('google_oidc' === $config) {
                return true;
            }

            if (!$allowRawStringAudience) {
                return false;
            }

            return !\in_array($config, ['oauth2', 'google_oauth2', 'google_dynamic'], true);
        }

        if (\is_array($config)) {
            if (array_is_list($config)) {
                return false;
            }

            $explicitDriver = $config['driver'] ?? $config['type'] ?? null;

            if ('chain' === $explicitDriver) {
                $subConfigs = $config['authenticators'] ?? $config['drivers'] ?? [];
                if (\is_array($subConfigs)) {
                    foreach ($subConfigs as $subConfig) {
                        if (self::isOidcAuthConfig($subConfig, true)) {
                            return true;
                        }
                    }
                }

                return false;
            }

            if (null !== $explicitDriver && !\in_array($explicitDriver, ['google_oidc', 'oidc'], true)) {
                return false;
            }

            $audience = $config['audience'] ?? $config['target_audience'] ?? '';

            return \is_string($audience) && '' !== $audience && 'oauth2' !== $audience;
        }

        return false;
    }
}
