<?php

declare(strict_types=1);

namespace AffordableMobiles\GServerlessSupportLaravel\Tests\Unit\Trace;

use AffordableMobiles\GServerlessSupportLaravel\Auth\OutboundAuth;
use AffordableMobiles\GServerlessSupportLaravel\Auth\Token\Middleware\AuthTokenMiddleware;
use AffordableMobiles\GServerlessSupportLaravel\Trace\Instrumentation\Guzzle\GuzzleInstrumentation;
use AffordableMobiles\GServerlessSupportLaravel\Trace\Instrumentation\InstrumentationInterface;
use AffordableMobiles\GServerlessSupportLaravel\Trace\Instrumentation\Laravel\LaravelInstrumentation;
use GuzzleHttp\Promise\FulfilledPromise;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use OpenTelemetry\API\Instrumentation\CachedInstrumentation;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;

/**
 * @internal
 *
 * @covers \AffordableMobiles\GServerlessSupportLaravel\Trace\Instrumentation\Guzzle\GuzzleInstrumentation
 * @covers \AffordableMobiles\GServerlessSupportLaravel\Trace\Instrumentation\Laravel\LaravelInstrumentation
 */
final class InstrumentationContractTest extends TestCase
{
    public function testGuzzleAndLaravelInstrumentationImplementInterfaceContract(): void
    {
        self::assertTrue(is_subclass_of(GuzzleInstrumentation::class, InstrumentationInterface::class));
        self::assertTrue(is_subclass_of(LaravelInstrumentation::class, InstrumentationInterface::class));

        $guzzleRef  = new \ReflectionMethod(GuzzleInstrumentation::class, 'register');
        $laravelRef = new \ReflectionMethod(LaravelInstrumentation::class, 'register');

        self::assertCount(1, $guzzleRef->getParameters());
        self::assertCount(1, $laravelRef->getParameters());
        self::assertSame(CachedInstrumentation::class, (string) $guzzleRef->getParameters()[0]->getType());
        self::assertSame(CachedInstrumentation::class, (string) $laravelRef->getParameters()[0]->getType());
    }

    public function testUnfollowedCrossOriginRedirectDoesNotLeakStateToSubsequentRequests(): void
    {
        $middleware       = new AuthTokenMiddleware();
        $capturedRequests = [];

        $handler = static function (RequestInterface $request, array $options) use (&$capturedRequests) {
            $capturedRequests[] = $request;

            if ('first.example.com' === $request->getUri()->getHost()) {
                return new FulfilledPromise(new Response(302, [
                    'Location' => 'https://second.example.com/target',
                ]));
            }

            return new FulfilledPromise(new Response(200));
        };

        $invocable = $middleware($handler);

        // 1. First request returns a 302 redirect to second.example.com, but redirect is NOT followed
        $req1  = new Request('GET', 'https://first.example.com/start');
        $opts1 = [
            'outbound_auth' => OutboundAuth::apiKey('secret-first', 'X-API-Key'),
        ];
        $resp1 = $invocable($req1, $opts1)->wait();
        self::assertSame(302, $resp1->getStatusCode());

        // 2. Second independent request directly to second.example.com MUST keep its own auth headers
        $req2  = new Request('GET', 'https://second.example.com/target');
        $opts2 = [
            'outbound_auth' => OutboundAuth::apiKey('secret-second', 'X-API-Key'),
        ];
        $resp2 = $invocable($req2, $opts2)->wait();
        self::assertSame(200, $resp2->getStatusCode());
        self::assertCount(2, $capturedRequests);
        self::assertSame('secret-second', $capturedRequests[1]->getHeaderLine('X-API-Key'));
    }
}
