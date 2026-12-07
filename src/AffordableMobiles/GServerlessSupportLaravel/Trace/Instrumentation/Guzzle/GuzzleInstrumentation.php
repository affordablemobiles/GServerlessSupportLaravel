<?php

declare(strict_types=1);

namespace AffordableMobiles\GServerlessSupportLaravel\Trace\Instrumentation\Guzzle;

use AffordableMobiles\GServerlessSupportLaravel\Auth\Token\Middleware\AuthTokenMiddleware;
use AffordableMobiles\GServerlessSupportLaravel\Http\Middleware\GuzzleRetryMiddleware;
use AffordableMobiles\GServerlessSupportLaravel\Http\Middleware\TlsCertificateMonitorMiddleware;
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

                // When INJECT_GUZZLE_MIDDLEWARE is enabled, skip duplicate retry & tls_monitor injection on Laravel's
                // Http client (already registered by HttpClientServiceProvider), while still injecting
                // AuthTokenMiddleware so legacy audience maps continue working.
                try {
                    if (!empty(env('INJECT_GUZZLE_MIDDLEWARE', null))) {
                        if (isset($options['handler']) && $options['handler'] instanceof HandlerStack) {
                            self::$injectedStacks ??= new \WeakMap();
                            $state = self::$injectedStacks[$options['handler']] ?? [
                                'retry'               => false,
                                'auth'                => false,
                                'tls_monitor'         => false,
                                'tls_monitor_checked' => false,
                            ];

                            $isLaravelHttp = !empty($options['_gserverless_http_client']);

                            if (!$isLaravelHttp) {
                                if (!$state['retry']) {
                                    $options['handler']->remove('retry');
                                    $options['handler']->push(GuzzleRetryMiddleware::factory(), 'retry');
                                    $state['retry'] = true;
                                }
                                $spanBuilder->setAttribute('middleware_injected.retry', 'true');
                            }

                            $needsAuth = !$state['auth'];
                            $needsTls  = !$isLaravelHttp && !$state['tls_monitor_checked'];

                            if ($needsAuth || $needsTls) {
                                $app = app();
                                if ($app instanceof ApplicationContract && $app->isBooted()) {
                                    if ($needsAuth) {
                                        $options['handler']->remove('auth_token');
                                        $options['handler']->push(AuthTokenMiddleware::factory(), 'auth_token');
                                        $state['auth'] = true;
                                    }

                                    if ($needsTls) {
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
                $propagator->inject($request, HeadersPropagator::instance(), $context);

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
                            $span->setAttribute(TraceAttributes::URL_FULL, UrlRedactor::redact((string) $request->getUri()));
                            $span->setAttribute(TraceAttributes::URL_PATH, UrlRedactor::redactPath($request->getUri()->getPath()));
                            $span->setAttribute(TraceAttributes::HTTP_REQUEST_BODY_SIZE, $request->getBody()->getSize() ?? $request->getHeaderLine('Content-Length'));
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

        if (\strlen($spanName) > self::MAX_SPAN_NAME_BYTES) {
            $spanName = mb_strcut($spanName, 0, self::MAX_SPAN_NAME_BYTES - 3, 'UTF-8').'...';
        }

        return $spanName;
    }
}
