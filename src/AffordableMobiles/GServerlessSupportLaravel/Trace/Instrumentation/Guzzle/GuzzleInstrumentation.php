<?php

declare(strict_types=1);

namespace AffordableMobiles\GServerlessSupportLaravel\Trace\Instrumentation\Guzzle;

use AffordableMobiles\GServerlessSupportLaravel\Auth\Token\Middleware\AuthTokenMiddleware;
use AffordableMobiles\GServerlessSupportLaravel\Integration\ErrorReporting\Report as ErrorReport;
use AffordableMobiles\GServerlessSupportLaravel\Integration\Guzzle\GuzzleRetryMiddleware;
use AffordableMobiles\GServerlessSupportLaravel\Integration\HttpClient\Exceptions\UpstreamHttpException;
use AffordableMobiles\GServerlessSupportLaravel\Trace\Instrumentation\InstrumentationInterface;
use GuzzleHttp\Client;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\PromiseInterface;
use OpenTelemetry\API\Globals;
use OpenTelemetry\API\Instrumentation\CachedInstrumentation;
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
                $propagator->inject($request, HeadersPropagator::instance(), $context);

                Context::storage()->attach($context);

                return [$request, $options];
            },
            post: static function (Client $client, array $params, PromiseInterface $promise, ?\Throwable $exception): void {
                $scope = Context::storage()->scope();
                $span  = $scope?->span();

                if (null === $span) {
                    return;
                }

                $request = $params[0] ?? null;

                if (null !== $exception) {
                    $scope->detach();
                    $span->recordException($exception, [TraceAttributes::EXCEPTION_ESCAPED => true]);
                    $span->setStatus(StatusCode::STATUS_ERROR, $exception->getMessage());
                    $span->end();

                    return;
                }

                $promise->then(
                    onFulfilled: static function (ResponseInterface $response) use ($request, $span, $scope) {
                        $scope->detach();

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
                    onRejected: static function (\Throwable $t) use ($span, $scope): void {
                        $scope->detach();
                        $span->recordException($t, [TraceAttributes::EXCEPTION_ESCAPED => true]);
                        $span->setStatus(StatusCode::STATUS_ERROR, $t->getMessage());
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
}
