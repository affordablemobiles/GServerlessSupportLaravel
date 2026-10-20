<?php

declare(strict_types=1);

namespace AffordableMobiles\GServerlessSupportLaravel\Tests\Unit\Integration\Guzzle;

use AffordableMobiles\GServerlessSupportLaravel\Integration\Guzzle\GuzzleRetryMiddleware;
use GuzzleHttp\Promise\FulfilledPromise;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;

/**
 * @internal
 *
 * @covers \AffordableMobiles\GServerlessSupportLaravel\Integration\Guzzle\GuzzleRetryMiddleware
 */
final class GuzzleRetryMiddlewareTest extends TestCase
{
    public function testRetryMiddlewareIsIdempotentWhenNestedEvenOnRetries(): void
    {
        Facade::clearResolvedInstances();
        Log::swap(new class {
            public function info(string $message, array $context = []): void {}
        });

        $callCount = 0;

        $baseHandler = static function (RequestInterface $request, array $options) use (&$callCount) {
            ++$callCount;

            if ($callCount <= 2) {
                return new FulfilledPromise(new Response(503));
            }

            return new FulfilledPromise(new Response(200));
        };

        // Simulate nested invocation (e.g. Http::globalMiddleware + INJECT_GUZZLE_MIDDLEWARE)
        $factory = GuzzleRetryMiddleware::factory([
            'max_retry_attempts' => 2,
            'sleep_function'     => static function (int $us): void {},
        ]);
        $inner = $factory($baseHandler);
        $outer = $factory($inner);

        $request  = new Request('GET', 'https://api.example.com/status');
        $response = $outer($request, [])->wait();

        // 1 initial + 2 retries = 3 total calls (inner middleware must not multiply retries)
        self::assertSame(200, $response->getStatusCode());
        self::assertSame(3, $callCount);
    }
}
