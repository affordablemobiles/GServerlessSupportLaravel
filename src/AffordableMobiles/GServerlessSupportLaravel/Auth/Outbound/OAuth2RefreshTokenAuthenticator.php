<?php

declare(strict_types=1);

namespace AffordableMobiles\GServerlessSupportLaravel\Auth\Outbound;

use AffordableMobiles\GServerlessSupportLaravel\Auth\Token\TokenCache;

class OAuth2RefreshTokenAuthenticator extends AbstractOAuth2Authenticator
{
    protected ?string $lastResolvedRefreshToken = null;

    /**
     * @var array<int,string>
     */
    protected array $recentCacheKeys = [];

    /**
     * @param mixed               $refreshToken         Refresh token string, invokable class string, or callable
     * @param null|string         $scope                Optional scope
     * @param string              $authMethod           Authentication method: 'client_secret_basic' or 'client_secret_post'
     * @param mixed               $onTokenRefreshed     Callback, invokable class string, or [Class, method]
     * @param array<string,mixed> $extraTokenParams     Additional parameters for token request
     * @param array<string,mixed> $extraResourceHeaders Additional headers for resource request
     * @param array<string,mixed> $tokenClientOptions   Custom Guzzle options for token endpoint (proxy, verify, etc.)
     * @param string              $tokenResponseKey     JSON key or dot-notation path to extract token from (default 'access_token')
     */
    public function __construct(
        string $tokenUrl,
        protected readonly string $clientId,
        protected readonly string $clientSecret,
        protected readonly mixed $refreshToken,
        protected readonly ?string $scope = null,
        protected readonly string $authMethod = 'client_secret_basic',
        protected readonly mixed $onTokenRefreshed = null,
        protected readonly array $extraTokenParams = [],
        array $extraResourceHeaders = [],
        array $tokenClientOptions = [],
        string $tokenResponseKey = 'access_token',
        string $headerName = 'Authorization',
        string $tokenType = 'Bearer',
        int $fallbackTtl = self::DEFAULT_FALLBACK_TTL,
        int $bufferSeconds = self::DEFAULT_BUFFER_SECONDS,
    ) {
        parent::__construct(
            tokenUrl: $tokenUrl,
            headerName: $headerName,
            tokenType: $tokenType,
            extraResourceHeaders: $extraResourceHeaders,
            tokenClientOptions: $tokenClientOptions,
            tokenResponseKey: $tokenResponseKey,
            fallbackTtl: $fallbackTtl,
            bufferSeconds: $bufferSeconds,
        );
    }

    public function invalidateToken(): bool
    {
        $invalidated = parent::invalidateToken();

        foreach ($this->recentCacheKeys as $key) {
            if (TokenCache::forget($key)) {
                $invalidated = true;
            }
        }
        $this->recentCacheKeys = [];

        return $invalidated;
    }

    protected function getCacheKey(): string
    {
        $resolved                       = $this->resolveCurrentRefreshToken();
        $this->lastResolvedRefreshToken = $resolved;

        return $this->buildCacheKeyForRefreshToken($resolved);
    }

    protected function buildCacheKeyForRefreshToken(string $refreshTokenValue): string
    {
        return TokenCache::key([
            'driver'             => 'refresh_token',
            'token_url'          => $this->tokenUrl,
            'client_id'          => $this->clientId,
            'secret_hash'        => hash('sha256', $this->clientSecret),
            'auth_method'        => $this->authMethod,
            'refresh_token_hash' => hash('sha256', $refreshTokenValue),
            'scope'              => $this->scope ?? '',
            'extra_token_params' => $this->extraTokenParams,
        ]);
    }

    protected function fetchToken(array $options = []): array
    {
        $refreshTokenValue = $this->lastResolvedRefreshToken ?? $this->resolveCurrentRefreshToken();

        $params = array_merge([
            'grant_type'    => 'refresh_token',
            'refresh_token' => $refreshTokenValue,
        ], $this->extraTokenParams);

        if (null !== $this->scope && '' !== $this->scope) {
            $params['scope'] = $this->scope;
        }

        $requestOptions = [];

        if ('client_secret_basic' === $this->authMethod) {
            $requestOptions['headers'] = [
                'Authorization' => $this->buildBasicAuthHeader($this->clientId, $this->clientSecret),
            ];
            $requestOptions['form_params'] = $params;
        } else {
            $params['client_id']           = $this->clientId;
            $params['client_secret']       = $this->clientSecret;
            $requestOptions['form_params'] = $params;
        }

        $data = $this->executeTokenRequest($requestOptions, $options);

        $onRefreshed = $this->resolveCallable($this->onTokenRefreshed);
        if (null !== $onRefreshed) {
            ($onRefreshed)($data);
        }

        $token     = (string) data_get($data, $this->tokenResponseKey);
        $expiresIn = (int) ($data['expires_in'] ?? $this->fallbackTtl);

        if (null !== $this->lastCacheKey) {
            $this->recentCacheKeys[] = $this->lastCacheKey;
        }

        // If the token endpoint returned a rotated refresh_token (or $onTokenRefreshed updated the provider),
        // also warm the cache under the rotated refresh token's key so subsequent calls hit the cache seamlessly.
        $rotatedToken = isset($data['refresh_token']) && \is_string($data['refresh_token']) && '' !== $data['refresh_token']
            ? $data['refresh_token']
            : (null !== $onRefreshed ? $this->resolveCurrentRefreshToken() : $refreshTokenValue);

        if ('' !== $rotatedToken && $rotatedToken !== $refreshTokenValue) {
            $this->lastResolvedRefreshToken = $rotatedToken;
            $rotatedKey                     = $this->appendEffectiveAuthIdentity($this->buildCacheKeyForRefreshToken($rotatedToken), $options);
            $this->lastCacheKey             = $rotatedKey;
            $this->recentCacheKeys[]        = $rotatedKey;

            TokenCache::remember(
                $rotatedKey,
                static fn (): array => [
                    'token'      => $token,
                    'expires_in' => $expiresIn,
                ],
                $this->fallbackTtl,
                $this->bufferSeconds,
            );
        }

        return [
            'token'      => $token,
            'expires_in' => $expiresIn,
            'raw'        => $data,
        ];
    }

    /**
     * Resolve the current refresh token string from static value or callable provider.
     */
    protected function resolveCurrentRefreshToken(): string
    {
        $refreshTokenCallable = $this->resolveCallable($this->refreshToken);

        return null !== $refreshTokenCallable
            ? (string) ($refreshTokenCallable)()
            : (string) $this->refreshToken;
    }

    /**
     * Resolve a callable or invokable class string.
     */
    protected function resolveCallable(mixed $target): ?callable
    {
        if (null === $target) {
            return null;
        }

        if (\is_callable($target)) {
            return $target;
        }

        if (\is_string($target) && class_exists($target)) {
            try {
                $instance = app($target);
                if (\is_callable($instance)) {
                    return $instance;
                }
            } catch (\Throwable) {
                return null;
            }
        }

        return null;
    }
}
