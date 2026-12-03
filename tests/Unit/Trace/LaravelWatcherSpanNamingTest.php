<?php

declare(strict_types=1);

namespace AffordableMobiles\GServerlessSupportLaravel\Tests\Unit\Trace;

use AffordableMobiles\GServerlessSupportLaravel\Tests\Fixtures\Http\Controllers\ShowPaymentPageController;
use AffordableMobiles\GServerlessSupportLaravel\Trace\Instrumentation\Laravel\Watchers\RequestWatcher;
use AffordableMobiles\GServerlessSupportLaravel\Trace\Instrumentation\Laravel\Watchers\ViewWatcher;
use Illuminate\Routing\Route;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 *
 * @covers \AffordableMobiles\GServerlessSupportLaravel\Trace\Instrumentation\Laravel\Watchers\RequestWatcher
 * @covers \AffordableMobiles\GServerlessSupportLaravel\Trace\Instrumentation\Laravel\Watchers\ViewWatcher
 */
final class LaravelWatcherSpanNamingTest extends TestCase
{
    public function testFormatMiddlewareSpanNameExtractsShortClassAndGuardsAnonymousAndLength(): void
    {
        self::assertSame(
            'laravel/middleware [EncryptCookies]',
            RequestWatcher::formatMiddlewareSpanName('Illuminate\\Cookie\\Middleware\\EncryptCookies'),
        );
        self::assertSame(
            'laravel/middleware [CheckOrderIsValidMiddleware]',
            RequestWatcher::formatMiddlewareSpanName('App\\Http\\Middleware\\CheckOrderIsValidMiddleware'),
        );
        self::assertSame(
            'laravel/middleware [Anonymous]',
            RequestWatcher::formatMiddlewareSpanName("class@anonymous\0".'/workspace/routes/web.php:42$1'),
        );
        self::assertSame(
            'laravel/middleware',
            RequestWatcher::formatMiddlewareSpanName(''),
        );

        $overlong = RequestWatcher::formatMiddlewareSpanName('App\\Http\\Middleware\\'.str_repeat('VeryLongMiddlewareName', 8));
        self::assertLessThanOrEqual(125, \strlen($overlong));
        self::assertStringEndsWith('...]', $overlong);
    }

    public function testResolveControllerTargetHandlesStandardInvokableAndClosureRoutes(): void
    {
        $standardRoute = new Route('POST', '/', [
            'uses'       => 'App\\Http\\Controllers\\CheckoutController@store',
            'controller' => 'App\\Http\\Controllers\\CheckoutController@store',
        ]);
        self::assertSame(
            [
                'App\\Http\\Controllers\\CheckoutController::store',
                'laravel/controller [CheckoutController::store]',
            ],
            RequestWatcher::resolveControllerTarget($standardRoute),
        );

        $invokableRoute = new Route('GET', '/pay', ShowPaymentPageController::class);
        self::assertSame(
            [
                ShowPaymentPageController::class.'::__invoke',
                'laravel/controller [ShowPaymentPageController::__invoke]',
            ],
            RequestWatcher::resolveControllerTarget($invokableRoute),
        );

        // Also exercise bare class string in action['uses'] without '@__invoke' suffix
        $bareInvokableRoute                   = new Route('GET', '/pay-bare', ShowPaymentPageController::class);
        $bareInvokableRoute->action['uses']   = ShowPaymentPageController::class;
        self::assertSame(
            [
                ShowPaymentPageController::class.'::__invoke',
                'laravel/controller [ShowPaymentPageController::__invoke]',
            ],
            RequestWatcher::resolveControllerTarget($bareInvokableRoute),
        );

        $closureRoute = new Route('GET', '/health', static fn (): string => 'ok');
        self::assertSame(
            [
                'Closure',
                'laravel/controller [Closure]',
            ],
            RequestWatcher::resolveControllerTarget($closureRoute),
        );

        $longMethodRoute = new Route('POST', '/long', [
            'uses'       => 'App\\Http\\Controllers\\CheckoutController@'.str_repeat('veryLongActionMethodName', 6),
            'controller' => 'App\\Http\\Controllers\\CheckoutController@'.str_repeat('veryLongActionMethodName', 6),
        ]);
        [, $longSpanName] = RequestWatcher::resolveControllerTarget($longMethodRoute);
        self::assertLessThanOrEqual(125, \strlen($longSpanName));
        self::assertStringEndsWith('...]', $longSpanName);
    }

    public function testFormatViewSpanNameNormalizesPrecompiledPackageAndFilesystemPaths(): void
    {
        self::assertSame(
            'laravel/view [mpd.bouncer.blade.php]',
            ViewWatcher::formatViewSpanName('mpd.bouncer.blade.php'),
        );
        self::assertSame(
            'laravel/view [gss-js-error-reporting::partials.error-reporter-init.blade.php]',
            ViewWatcher::formatViewSpanName('gss-js-error-reporting::partials.error-reporter-init.blade.php'),
        );
        self::assertSame(
            'laravel/view [checkout/address-details.blade.php]',
            ViewWatcher::formatViewSpanName('/workspace/resources/views/checkout/address-details.blade.php'),
        );
        self::assertSame(
            'laravel/view [partials/banner.blade.php]',
            ViewWatcher::formatViewSpanName('C:\\app\\resources\\views\\partials\\banner.blade.php'),
        );
        self::assertSame(
            'laravel/view [9f8e7d6c5b4a.php]',
            ViewWatcher::formatViewSpanName('/tmp/laravel/storage/framework/views/9f8e7d6c5b4a.php'),
        );
        self::assertSame(
            'laravel/view',
            ViewWatcher::formatViewSpanName('unknown'),
        );
        self::assertSame(
            'laravel/view',
            ViewWatcher::formatViewSpanName(null),
        );

        $overlong = ViewWatcher::formatViewSpanName('partials/'.str_repeat('deeply-nested-component/', 8).'card.blade.php');
        self::assertLessThanOrEqual(125, \strlen($overlong));
        self::assertStringEndsWith('...]', $overlong);
    }
}
