<?php

declare(strict_types=1);

namespace AffordableMobiles\GServerlessSupportLaravel\Trace\Instrumentation\Laravel;

use AffordableMobiles\GServerlessSupportLaravel\Trace\Instrumentation\InstrumentationInterface;
use AffordableMobiles\GServerlessSupportLaravel\Trace\Instrumentation\Laravel\Watchers\CacheWatcher;
use AffordableMobiles\GServerlessSupportLaravel\Trace\Instrumentation\Laravel\Watchers\ClientRequestWatcher;
use AffordableMobiles\GServerlessSupportLaravel\Trace\Instrumentation\Laravel\Watchers\QueryWatcher;
use AffordableMobiles\GServerlessSupportLaravel\Trace\Instrumentation\Laravel\Watchers\RequestWatcher;
use AffordableMobiles\GServerlessSupportLaravel\Trace\Instrumentation\Laravel\Watchers\Watcher;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Foundation\Console\ServeCommand;
use OpenTelemetry\API\Instrumentation\CachedInstrumentation;

use function OpenTelemetry\Instrumentation\hook;

class LaravelInstrumentation implements InstrumentationInterface
{
    public const NAME = 'laravel';

    public static function registerWatchers(Application $app, Watcher $watcher): void
    {
        $watcher->register($app);
    }

    public static function register(): void
    {
        $instrumentation = new CachedInstrumentation('io.opentelemetry.contrib.php.laravel');

        hook(
            Application::class,
            '__construct',
            post: static function (Application $application) use ($instrumentation): void {
                self::registerWatchers($application, new CacheWatcher());
                // Note: ClientRequestWatcher is intentionally omitted here because GuzzleInstrumentation
                // already hooks GuzzleHttp\Client::transfer(), which underpins both raw Guzzle and
                // Laravel's Http client (PendingRequest). Registering both created duplicate KIND_CLIENT spans.
                self::registerWatchers($application, new QueryWatcher($instrumentation));
                self::registerWatchers($application, new RequestWatcher($instrumentation));
            },
        );

        hook(
            ServeCommand::class,
            'handle',
            pre: static function (ServeCommand $serveCommand): void {
                if (empty( ServeCommand::$passthroughVariables ) || !\in_array('OTEL_PHP_AUTOLOAD_ENABLED', ServeCommand::$passthroughVariables, true)) {
                    ServeCommand::$passthroughVariables[] = 'OTEL_PHP_AUTOLOAD_ENABLED';
                }
            },
        );

        LaravelBootInstrumentation::register($instrumentation);
        LaravelExtendedInstrumentation::register($instrumentation);
        HttpInstrumentation::register($instrumentation);
    }
}
