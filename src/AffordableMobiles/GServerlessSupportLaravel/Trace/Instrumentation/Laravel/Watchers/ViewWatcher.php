<?php

declare(strict_types=1);

namespace AffordableMobiles\GServerlessSupportLaravel\Trace\Instrumentation\Laravel\Watchers;

use AffordableMobiles\GServerlessSupportLaravel\Trace\Instrumentation\SimpleSpan;
use AffordableMobiles\GServerlessSupportLaravel\View\Engines\CompilerEngine as PrecompiledEngine;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\View\Engines\CompilerEngine;
use OpenTelemetry\API\Instrumentation\CachedInstrumentation;

use function OpenTelemetry\Instrumentation\hook;

class ViewWatcher extends Watcher
{
    private const MAX_SPAN_NAME_BYTES = 125;

    public function __construct(
        private CachedInstrumentation $instrumentation,
    ) {}

    public function register(Application $app): void
    {
        hook(
            CompilerEngine::class,
            'get',
            pre: function (CompilerEngine $engine, array $params, string $class, string $function, ?string $filename, ?int $lineno): void {
                $path = $params[0] ?? 'unknown';

                SimpleSpan::pre(
                    $this->instrumentation,
                    self::formatViewSpanName($path),
                    [
                        'path' => $path,
                    ],
                );
            },
            post: static function (CompilerEngine $engine, array $params, mixed $response, ?\Throwable $exception): void {
                SimpleSpan::post([], $exception);
            },
        );

        hook(
            PrecompiledEngine::class,
            'get',
            pre: function (PrecompiledEngine $engine, array $params, string $class, string $function, ?string $filename, ?int $lineno): void {
                $path = $params[0] ?? 'unknown';

                SimpleSpan::pre(
                    $this->instrumentation,
                    self::formatViewSpanName($path),
                    [
                        'path'         => $path,
                        'pre-compiled' => true,
                    ],
                );
            },
            post: static function (PrecompiledEngine $engine, array $params, mixed $response, ?\Throwable $exception): void {
                SimpleSpan::post([], $exception);
            },
        );
    }

    /**
     * Format a descriptive `laravel/view [template]` span name bounded to Cloud Trace's 128-byte limit.
     */
    public static function formatViewSpanName(mixed $rawPath): string
    {
        if (!\is_string($rawPath)) {
            return 'laravel/view';
        }

        $normalized = str_replace('\\', '/', trim($rawPath));
        if ('' === $normalized || 'unknown' === strtolower($normalized)) {
            return 'laravel/view';
        }

        $viewsMarker = '/resources/views/';
        $markerPos   = strrpos($normalized, $viewsMarker);
        if (false !== $markerPos) {
            $label = substr($normalized, $markerPos + \strlen($viewsMarker));
        } elseif (str_starts_with($normalized, '/') || 1 === preg_match('/^[A-Za-z]:\//', $normalized)) {
            $label = basename($normalized);
        } else {
            $label = $normalized;
        }

        if ('' === $label) {
            return 'laravel/view';
        }

        $spanName = \sprintf('laravel/view [%s]', $label);
        if (\strlen($spanName) <= self::MAX_SPAN_NAME_BYTES) {
            return $spanName;
        }

        return mb_strcut($spanName, 0, self::MAX_SPAN_NAME_BYTES - 4, 'UTF-8').'...]';
    }
}
