<?php

declare(strict_types=1);

namespace AffordableMobiles\GServerlessSupportLaravel\Trace\Instrumentation\Guzzle;

use AffordableMobiles\GServerlessSupportLaravel\Auth\Token\Middleware\AuthTokenMiddleware;
use AffordableMobiles\GServerlessSupportLaravel\Integration\Guzzle\GuzzleRetryMiddleware;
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

class GuzzleInstrumentation implements InstrumentationInterface
{
    /** @psalm-suppress ArgumentTypeCoercion */
    public const NAME = 'guzzle';

    private const MAX_BACKTRACE_FRAMES = 30;

    public static function register(CachedInstrumentation $instrumentation): void
    {
        hook(
            GuzzleClient::class,
            'transfer',
            pre: static function (GuzzleClient $client, array $params, string $class, string $function, ?string $filename, ?int $lineno) use ($instrumentation): array {
                $request = $params[0];
                $options = $params[1];
                \assert($request instanceof RequestInterface);

                $propagator    = Globals::propagator();
                $parentContext = Context::getCurrent();
                $host          = $request->getUri()->getHost();

                /** @psalm-suppress ArgumentTypeCoercion */
                $spanBuilder = $instrumentation
                    ->tracer()
                    ->spanBuilder('GuzzleHttp/request')
                    ->setParent($parentContext)
                    ->setSpanKind(SpanKind::KIND_CLIENT)
                    ->setAttribute(TraceAttributes::URL_FULL, (string) $request->getUri())
                    ->setAttribute(TraceAttributes::HTTP_REQUEST_METHOD, $request->getMethod())
                    ->setAttribute(TraceAttributes::NETWORK_PROTOCOL_VERSION, $request->getProtocolVersion())
                    ->setAttribute(TraceAttributes::USER_AGENT_ORIGINAL, $request->getHeaderLine('User-Agent'))
                    ->setAttribute(TraceAttributes::HTTP_REQUEST_BODY_SIZE, $request->getHeaderLine('Content-Length'))
                    ->setAttribute(TraceAttributes::SERVER_ADDRESS, $host)
                    ->setAttribute(TraceAttributes::SERVER_PORT, $request->getUri()->getPort())
                    ->setAttribute(TraceAttributes::URL_PATH, $request->getUri()->getPath())
                ;

                foreach ($propagator->fields() as $field) {
                    $request = $request->withoutHeader($field);
                }
                foreach (array_filter(explode('|', env('TRACE_GUZZLE_HTTP_REQUEST_HEADERS', ''))) as $header) {
                    if ($request->hasHeader($header)) {
                        $spanBuilder->setAttribute(
                            \sprintf('http.request.header.%s', strtolower($header)),
                            $request->getHeader($header)
                        );
                    }
                }

                $span = $spanBuilder->startSpan();
                if ($span->isRecording() && !self::isMetadataServerHost($host)) {
                    $span->setAttribute(
                        'stackTrace',
                        serialize(\array_slice(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, self::MAX_BACKTRACE_FRAMES), 1)),
                    );
                }

                $context = $span->storeInContext($parentContext);
                $propagator->inject($request, HeadersPropagator::instance(), $context);

                Context::storage()->attach($context);

                try {
                    if (!empty(env('INJECT_GUZZLE_MIDDLEWARE', null))) {
                        if ($options['handler'] instanceof HandlerStack) {
                            $options['handler']->remove('retry');
                            $options['handler']->push(GuzzleRetryMiddleware::factory(), 'retry');

                            $app = app();
                            if ($app instanceof ApplicationContract) {
                                if ($app->isBooted()) {
                                    $options['handler']->remove('auth_token');
                                    $options['handler']->push(AuthTokenMiddleware::factory(), 'auth_token');
                                }
                            }
                        }
                    }
                } catch (\Throwable $ex) {
                    file_put_contents('php://stderr', $ex->getMessage()."\n", FILE_APPEND);
                }

                return [
                    $request,
                    $options,
                ];
            },
            post: static function (GuzzleClient $client, array $params, ?PromiseInterface $promise, ?\Throwable $exception): void {
                $scope = Context::storage()->scope();
                $scope?->detach();

                if (!$scope || $scope->context() === Context::getCurrent()) {
                    return;
                }

                $span = Span::fromContext($scope->context());
                if (null !== $exception) {
                    $span->recordException($exception, [TraceAttributes::EXCEPTION_ESCAPED => true]);
                    $span->setStatus(StatusCode::STATUS_ERROR, $exception->getMessage());
                    $span->end();

                    return;
                }

                if (null === $promise) {
                    $span->end();

                    return;
                }

                $promise->then(
                    onFulfilled: static function (ResponseInterface $response) use ($span) {
                        $span->setAttribute(TraceAttributes::HTTP_RESPONSE_STATUS_CODE, $response->getStatusCode());
                        $span->setAttribute(TraceAttributes::NETWORK_PROTOCOL_VERSION, $response->getProtocolVersion());
                        $span->setAttribute(TraceAttributes::HTTP_RESPONSE_BODY_SIZE, $response->getHeaderLine('Content-Length'));

                        foreach (array_filter(explode('|', env('TRACE_GUZZLE_HTTP_RESPONSE_HEADERS', ''))) as $header) {
                            if ($response->hasHeader($header)) {
                                // @psalm-suppress ArgumentTypeCoercion
                                $span->setAttribute(\sprintf('http.response.header.%s', strtolower($header)), $response->getHeader($header));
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
                        $span->setStatus(StatusCode::STATUS_ERROR, $t->getMessage());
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
}
