<?php

declare(strict_types=1);

namespace AffordableMobiles\GServerlessSupportLaravel\Tests\Unit\Http\Auth;

use AffordableMobiles\GServerlessSupportLaravel\Http\Auth\Strategies\OAuth2ClientCredentialsAuthenticator;
use GuzzleHttp\Psr7\Request;
use Illuminate\Cache\CacheManager;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;

/**
 * @internal
 *
 * @covers \AffordableMobiles\GServerlessSupportLaravel\Http\Auth\Strategies\AbstractOAuth2Authenticator
 */
final class OAuth2ProxyNormalizationTest extends TestCase
{
    private Container $app;
    private Factory $httpFactory;

    protected function setUp(): void
    {
        parent::setUp();

        Facade::clearResolvedInstances();

        $this->app = new Container();
        Container::setInstance($this->app);
        Facade::setFacadeApplication($this->app);

        $this->httpFactory = new Factory();
        $this->app->singleton('http.client.factory', fn () => $this->httpFactory);
        $this->app->alias('http.client.factory', Factory::class);

        $this->app->singleton('cache', fn () => new CacheManager($this->app));
        $this->app->singleton('config', static fn () => new Repository([
            'cache' => [
                'default' => 'array',
                'stores'  => ['array' => ['driver' => 'array']],
            ],
        ]));
    }

    public function testExecuteTokenRequestNormalizesBareProxyInProductionPath(): void
    {
        $capturedProxyOptions = [];

        Http::globalMiddleware(static function (callable $handler) use (&$capturedProxyOptions): callable {
            return static function (RequestInterface $request, array $options) use ($handler, &$capturedProxyOptions) {
                $capturedProxyOptions[] = $options['proxy'] ?? null;

                return $handler($request, $options);
            };
        });

        Http::fake([
            'https://auth.example.com/oauth/token' => Http::response([
                'access_token' => 'proxied-token',
                'expires_in'   => 3600,
            ], 200),
        ]);

        // 1. Bare host:port in tokenClientOptions is normalized to http://host:port
        $auth1 = new OAuth2ClientCredentialsAuthenticator(
            tokenUrl: 'https://auth.example.com/oauth/token',
            clientId: 'client-1',
            clientSecret: 'secret-1',
            tokenClientOptions: [
                'proxy' => '172.20.250.10:3128',
            ],
        );
        $auth1->authenticate(new Request('GET', 'https://api.example.com/one'));

        // 2. Bare host:port inherited from runtimeOptions is normalized to http://host:port
        $auth2 = new OAuth2ClientCredentialsAuthenticator(
            tokenUrl: 'https://auth.example.com/oauth/token',
            clientId: 'client-2',
            clientSecret: 'secret-2',
        );
        $runtimeOpts = ['proxy' => '172.20.250.11:3128'];
        $auth2->authenticate(new Request('GET', 'https://api.example.com/two'), $runtimeOpts);

        // 3. Explicit socks5:// scheme is preserved
        $auth3 = new OAuth2ClientCredentialsAuthenticator(
            tokenUrl: 'https://auth.example.com/oauth/token',
            clientId: 'client-3',
            clientSecret: 'secret-3',
            tokenClientOptions: [
                'proxy' => 'socks5://172.20.250.12:1080',
            ],
        );
        $auth3->authenticate(new Request('GET', 'https://api.example.com/three'));

        self::assertSame([
            'http://172.20.250.10:3128',
            'http://172.20.250.11:3128',
            'socks5://172.20.250.12:1080',
        ], $capturedProxyOptions);
    }
}
