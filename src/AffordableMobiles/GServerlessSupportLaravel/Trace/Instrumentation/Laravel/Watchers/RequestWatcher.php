<?php

declare(strict_types=1);

namespace AffordableMobiles\GServerlessSupportLaravel\Trace\Instrumentation\Laravel\Watchers;

use AffordableMobiles\GServerlessSupportLaravel\Trace\Instrumentation\SimpleSpan;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Http\Response;
use Illuminate\Pipeline\Pipeline;
use Illuminate\Routing\Events\RouteMatched;
use Illuminate\Routing\Route;
use Illuminate\Routing\Router;
use Illuminate\Support\Str;
use OpenTelemetry\API\Instrumentation\CachedInstrumentation;
use OpenTelemetry\API\Trace\SpanInterface;
use OpenTelemetry\SemConv\TraceAttributes;

use function OpenTelemetry\Instrumentation\hook;

class RequestWatcher extends Watcher
{
    private const MAX_SPAN_NAME_BYTES = 125;

    /**
     * Tracks middleware class names that already have an observer hook registered.
     *
     * @var array<string, bool>
     */
    private array $tracedMiddleware = [];

    public function __construct(
        private CachedInstrumentation $instrumentation,
    ) {}

    /** @psalm-suppress UndefinedInterfaceMethod */
    public function register(Application $app): void
    {
        // Grab middleware to trace & register required hooks dynamically at runtime.
        hook(
            Pipeline::class,
            'through',
            pre: function (Pipeline $pipeline, array $params, string $class, string $function, ?string $filename, ?int $lineno): void {
                foreach (($params[0] ?? []) as $p) {
                    if (\is_callable($p)) {
                        // Can't handle closures yet.
                    } elseif (!\is_object($p) && \is_string($p)) {
                        [$name] = $this->parsePipeString($p);
                        if ('' !== $name && !isset($this->tracedMiddleware[$name])) {
                            $this->tracedMiddleware[$name] = true;
                            $this->registerMiddleware($name);
                        }
                    }
                    // Can't handle already objects yet.
                }
            },
        );

        // Trace when routing begins,
        // making it possible to infer how long the routing took by looking at when
        // the middleware or the controller execution begin.
        hook(
            Router::class,
            'dispatch',
            pre: function (Router $router, array $params, string $class, string $function, ?string $filename, ?int $lineno): void {
                SimpleSpan::pre($this->instrumentation, 'laravel/router', []);
            },
            post: static function (Router $router, array $params, mixed $response, ?\Throwable $exception): void {
                SimpleSpan::post([], $exception);
            },
        );

        hook(
            Route::class,
            'run',
            pre: function (Route $route, array $params, string $class, string $function, ?string $filename, ?int $filenameLine = null): void {
                $attributes = [];
                $spanName   = 'laravel/controller';

                try {
                    [$callable, $spanName]  = self::resolveControllerTarget($route);
                    $attributes['callable'] = $callable;
                } catch (\Throwable $ex) {
                    report($ex);
                }

                SimpleSpan::pre(
                    $this->instrumentation,
                    $spanName,
                    $attributes,
                );
            },
            post: static function (Route $route, array $params, mixed $response, ?\Throwable $exception): void {
                SimpleSpan::post([], $exception);
            },
        );

        hook(
            Response::class,
            'send',
            pre: function (Response $resp, array $params, string $class, string $function, ?string $filename, ?int $lineno): void {
                SimpleSpan::pre($this->instrumentation, 'laravel/response/send', []);
            },
            post: static function (Response $resp, array $params, mixed $response, ?\Throwable $exception): void {
                SimpleSpan::post([], $exception);
            },
        );

        $app['events']->listen(RouteMatched::class, static function (RouteMatched $event): void {
            /** @var null|SpanInterface $span */
            $span = $event->request->attributes->get(SpanInterface::class);

            if ($span) {
                $span->updateName("{$event->request->getMethod()} /".ltrim($event->route->uri, '/'));
                $span->setAttribute(TraceAttributes::HTTP_ROUTE, $event->route->uri);
            }
        });
    }

    /**
     * Format a descriptive `laravel/middleware [ShortClass]` span name bounded to Cloud Trace's 128-byte limit.
     */
    public static function formatMiddlewareSpanName(string $middlewareClass): string
    {
        $trimmed = trim($middlewareClass);
        if ('' === $trimmed) {
            return 'laravel/middleware';
        }

        if (str_contains($trimmed, '@anonymous') || str_contains($trimmed, "\0")) {
            return 'laravel/middleware [Anonymous]';
        }

        $shortName = Str::afterLast($trimmed, '\\');
        if ('' === $shortName) {
            return 'laravel/middleware';
        }

        return self::capSpanName(\sprintf('laravel/middleware [%s]', $shortName));
    }

    /**
     * Resolve `[callableAttribute, spanName]` for a matched Laravel Route (supporting standard, invokable, and Closure routes).
     *
     * @return array{0: string, 1: string}
     */
    public static function resolveControllerTarget(Route $route): array
    {
        $class = $route->getControllerClass();
        if (!empty($class)) {
            $uses   = $route->action['uses'] ?? null;
            $method = null;

            if (\is_string($uses)) {
                $callback = Str::parseCallback($uses, '__invoke');
                $method   = $callback[1] ?? '__invoke';
            }

            if (null === $method || '' === $method) {
                $actionMethod = $route->getActionMethod();
                $method       = ('' !== $actionMethod && $actionMethod !== $class) ? $actionMethod : '__invoke';
            }

            $callable   = $class.'::'.$method;
            $shortClass = (str_contains($class, '@anonymous') || str_contains($class, "\0"))
                ? 'AnonymousController'
                : Str::afterLast($class, '\\');

            $spanName = self::capSpanName(\sprintf('laravel/controller [%s::%s]', $shortClass, $method));

            return [$callable, $spanName];
        }

        return ['Closure', 'laravel/controller [Closure]'];
    }

    /*
    | Taken from Illuminate\Pipeline\Pipeline
    | as the visibility was set to protected
    */
    protected function parsePipeString($pipe)
    {
        [$name, $parameters] = array_pad(explode(':', $pipe, 2), 2, []);

        if (\is_string($parameters)) {
            $parameters = explode(',', $parameters);
        }

        return [$name, $parameters];
    }

    protected function registerMiddleware($name): void
    {
        hook(
            $name,
            'handle',
            pre: function (mixed $middleware, array $params, string $class, string $function, ?string $filename, ?int $lineno) use ($name): void {
                $middlewareClass = \is_object($middleware)
                    ? $middleware::class
                    : (\is_string($middleware) && '' !== $middleware ? $middleware : (string) $name);

                SimpleSpan::pre(
                    $this->instrumentation,
                    self::formatMiddlewareSpanName($middlewareClass),
                    [
                        'name' => $middlewareClass,
                    ],
                );
            },
            post: static function (mixed $middleware, array $params, mixed $response, ?\Throwable $exception): void {
                SimpleSpan::post([], $exception);
            }
        );
    }

    private static function capSpanName(string $spanName): string
    {
        if (\strlen($spanName) <= self::MAX_SPAN_NAME_BYTES) {
            return $spanName;
        }

        if (str_ends_with($spanName, ']')) {
            return mb_strcut($spanName, 0, self::MAX_SPAN_NAME_BYTES - 4, 'UTF-8').'...]';
        }

        return mb_strcut($spanName, 0, self::MAX_SPAN_NAME_BYTES - 3, 'UTF-8').'...';
    }
}
