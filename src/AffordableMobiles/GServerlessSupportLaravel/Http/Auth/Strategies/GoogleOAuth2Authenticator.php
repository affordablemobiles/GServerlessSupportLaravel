<?php

declare(strict_types=1);

namespace AffordableMobiles\GServerlessSupportLaravel\Http\Auth\Strategies;

use AffordableMobiles\GServerlessSupportLaravel\Auth\Token\OAuth2;
use AffordableMobiles\GServerlessSupportLaravel\Http\Auth\Contracts\RequestAuthenticatorInterface;
use AffordableMobiles\GServerlessSupportLaravel\Http\Auth\Exceptions\OutboundAuthenticationException;
use AffordableMobiles\GServerlessSupportLaravel\Http\Auth\Exceptions\TokenExchangeException;
use AffordableMobiles\GServerlessSupportLaravel\Http\Auth\TokenCache;
use AffordableMobiles\GServerlessSupportLaravel\Security\Redaction\ExceptionRedactor;
use AffordableMobiles\GServerlessSupportLaravel\Security\Redaction\UrlRedactor;
use Illuminate\Support\Facades\Facade;
use Psr\Http\Message\RequestInterface;

class GoogleOAuth2Authenticator implements RequestAuthenticatorInterface
{
    public const CACHE_KEY = 'outbound_token_google_oauth2_default';

    /**
     * @var null|callable(): array<string,mixed>
     */
    protected $tokenFetcher;

    /**
     * @param null|callable(): array<string,mixed> $tokenFetcher Optional override returning GCECredentials::fetchAuthToken() payload
     */
    public function __construct(?callable $tokenFetcher = null)
    {
        $this->tokenFetcher = $tokenFetcher;
    }

    public function authenticate(RequestInterface $request, #[\SensitiveParameter] array &$options = []): RequestInterface
    {
        try {
            $app      = Facade::getFacadeApplication();
            $hasCache = null !== $app && $app->bound('cache');

            if ($hasCache) {
                $token = TokenCache::remember(
                    self::CACHE_KEY,
                    fn (): array => $this->resolveTokenWithExpiry(),
                );
            } else {
                $token = $this->resolveTokenWithExpiry()['token'];
            }
        } catch (OutboundAuthenticationException $e) {
            throw $e;
        } catch (\Throwable $e) {
            ExceptionRedactor::redactChain($e, true);

            throw new TokenExchangeException(
                message: \sprintf('Failed to fetch Google OAuth2 access token: %s', UrlRedactor::redactInText($e->getMessage())),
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

    /**
     * Fetch the metadata access token alongside its true remaining `expires_in` lifetime
     * so TokenCache never caches an expiring metadata token for a hardcoded 3,600 seconds.
     *
     * @return array{token: string, expires_in: int}
     */
    protected function resolveTokenWithExpiry(): array
    {
        $payload = null !== $this->tokenFetcher
            ? ($this->tokenFetcher)()
            : OAuth2::fetchTokenWithExpiry();

        $accessToken = (string) ($payload['access_token'] ?? $payload['token'] ?? '');

        if (isset($payload['expires_in']) && is_numeric($payload['expires_in'])) {
            $expiresIn = max(0, (int) $payload['expires_in']);
        } elseif (isset($payload['expires_at']) && is_numeric($payload['expires_at'])) {
            $expiresIn = max(0, (int) $payload['expires_at'] - time());
        } else {
            $expiresIn = TokenCache::DEFAULT_FALLBACK_TTL;
        }

        return [
            'token'      => $accessToken,
            'expires_in' => $expiresIn,
        ];
    }
}
