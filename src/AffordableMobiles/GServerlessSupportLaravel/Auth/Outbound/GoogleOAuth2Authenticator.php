<?php

declare(strict_types=1);

namespace AffordableMobiles\GServerlessSupportLaravel\Auth\Outbound;

use AffordableMobiles\GServerlessSupportLaravel\Auth\Contracts\RequestAuthenticatorInterface;
use AffordableMobiles\GServerlessSupportLaravel\Auth\Exception\OutboundAuthenticationException;
use AffordableMobiles\GServerlessSupportLaravel\Auth\Exception\TokenExchangeException;
use AffordableMobiles\GServerlessSupportLaravel\Auth\Token\OAuth2;
use AffordableMobiles\GServerlessSupportLaravel\Auth\Token\TokenCache;
use AffordableMobiles\GServerlessSupportLaravel\Integration\HttpClient\Exceptions\UpstreamHttpException;
use Illuminate\Support\Facades\Facade;
use Psr\Http\Message\RequestInterface;

class GoogleOAuth2Authenticator implements RequestAuthenticatorInterface
{
    public const CACHE_KEY = 'outbound_token_google_oauth2_default';

    public function authenticate(RequestInterface $request, array &$options = []): RequestInterface
    {
        try {
            $app      = Facade::getFacadeApplication();
            $hasCache = null !== $app && $app->bound('cache');

            if ($hasCache) {
                $token = TokenCache::remember(
                    self::CACHE_KEY,
                    static fn (): string => OAuth2::fetchToken(),
                );
            } else {
                $token = OAuth2::fetchToken();
            }
        } catch (OutboundAuthenticationException $e) {
            throw $e;
        } catch (\Throwable $e) {
            UpstreamHttpException::sanitizeExceptionChain($e, true);

            throw new TokenExchangeException(
                message: \sprintf('Failed to fetch Google OAuth2 access token: %s', UpstreamHttpException::sanitizeTextUrls($e->getMessage())),
                code: (int) $e->getCode(),
                previous: $e,
                driver: 'oauth2',
                targetUri: $request->getUri(),
            );
        }

        return $request->withHeader('Authorization', 'Bearer '.$token);
    }

    public function invalidateToken(): bool
    {
        $app = Facade::getFacadeApplication();
        if (null === $app || !$app->bound('cache')) {
            return false;
        }

        return TokenCache::forget(self::CACHE_KEY);
    }
}
