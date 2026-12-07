<?php

declare(strict_types=1);

namespace AffordableMobiles\GServerlessSupportLaravel\Http\Auth\Strategies;

use AffordableMobiles\GServerlessSupportLaravel\Http\Auth\TokenCache;
use AffordableMobiles\GServerlessSupportLaravel\Http\Support\HeaderValueResolver;
use Psr\Http\Message\RequestInterface;

class OAuth2RefreshTokenAuthenticator extends AbstractOAuth2Authenticator
{
    protected ?string $lastResolvedRefreshToken = null;
    protected ?string $rotatedRefreshToken      = null;
    protected ?string $rotatedFromProviderToken = null;

    /**
     * @var array<int,string>
     */
    protected array $recentCacheKeys = [];

    /**
     * @param mixed               $refreshToken         Refresh token string, invokable class string, or callable
     * @param null|string         $scope                Optional scope
     * @param string              $authMethod           Authentication method: 'client_secret_basic', 'client_secret_post', 'client_secret_json', or 'client_secret_query'
     * @param mixed               $onTokenRefreshed     Callback, invokable class string, or [Class, method]
     * @param array<string,mixed> $extraTokenParams     Additional parameters for token request
     * @param array<string,mixed> $extraResourceHeaders Additional headers for resource request
     * @param array<string,mixed> $tokenClientOptions   Custom Guzzle options for token endpoint (proxy, verify, etc.)
     * @param string              $tokenResponseKey     JSON key or dot-notation path to extract token from (default 'access_token')
     */
    public function __construct(
        string $tokenUrl,
        protected readonly string $clientId,
        #[\SensitiveParameter]
        protected readonly string $clientSecret,
        #[\SensitiveParameter]
        protected readonly mixed $refreshToken,
        protected readonly ?string $scope = null,
        protected readonly string $authMethod = 'client_secret_basic',
        protected readonly mixed $onTokenRefreshed = null,
        protected readonly array $extraTokenParams = [],
        array $extraResourceHeaders = [],
        #[\SensitiveParameter]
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

    public function authenticate(RequestInterface $request, #[\SensitiveParameter] array &$options = []): RequestInterface
    {
        $familyLockKey    = $this->getFamilyLockKey($options);
        $lockLeaseSeconds = $this->calculateLockLeaseSeconds($options);

        $token = TokenCache::synchronize($familyLockKey, function () use ($options, $lockLeaseSeconds): string {
            $cacheKey           = $this->resolveEffectiveCacheKey($options);
            $this->lastCacheKey = $cacheKey;

            return TokenCache::remember(
                $cacheKey,
                fn (): array => $this->fetchToken($options),
                $this->fallbackTtl,
                $this->bufferSeconds,
                $lockLeaseSeconds,
                $lockLeaseSeconds,
            );
        }, $lockLeaseSeconds, $lockLeaseSeconds);

        $authValue = '' !== $this->tokenType ? $this->tokenType.' '.$token : $token;
        $request   = $request->withHeader($this->headerName, $authValue);

        foreach ($this->extraResourceHeaders as $name => $value) {
            if (!$request->hasHeader($name)) {
                $request = $request->withHeader($name, HeaderValueResolver::resolve($value, $request));
            }
        }

        return $request;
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

    /**
     * Build a lock key representing the credential family (independent of rotating refresh token value).
     *
     * @param array<string,mixed> $runtimeOptions
     */
    protected function getFamilyLockKey(#[\SensitiveParameter] array $runtimeOptions = []): string
    {
        $baseFamilyKey = TokenCache::key([
            'driver'             => 'refresh_token_family',
            'token_url'          => $this->tokenUrl,
            'client_id'          => $this->clientId,
            'secret_hash'        => hash('sha256', $this->clientSecret),
            'auth_method'        => $this->authMethod,
            'refresh_provider'   => \is_string($this->refreshToken) ? 'static' : $this->refreshToken,
            'scope'              => $this->scope ?? '',
            'extra_token_params' => $this->extraTokenParams,
        ]);

        return $this->appendEffectiveAuthIdentity($baseFamilyKey, $runtimeOptions);
    }

    protected function buildCacheKeyForRefreshToken(#[\SensitiveParameter] string $refreshTokenValue): string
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

    protected function fetchToken(#[\SensitiveParameter] array $options = []): array
    {
        $refreshTokenCallable = $this->resolveCallable($this->refreshToken);
        $rawProviderToken     = null !== $refreshTokenCallable ? (string) ($refreshTokenCallable)() : (string) $this->refreshToken;

        $refreshTokenValue              = $this->lastResolvedRefreshToken ?? $this->resolveCurrentRefreshToken();
        $this->lastResolvedRefreshToken = null;

        $params = array_merge([
            'grant_type'    => 'refresh_token',
            'refresh_token' => $refreshTokenValue,
        ], $this->extraTokenParams);

        if (null !== $this->scope && '' !== $this->scope) {
            $params['scope'] = $this->scope;
        }

        $requestOptions = $this->buildClientAuthRequestOptions(
            $params,
            $this->clientId,
            $this->clientSecret,
            $this->authMethod,
        );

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
        // retain the rotated token and warm the cache under the rotated refresh token's key.
        $rotatedToken = isset($data['refresh_token']) && \is_string($data['refresh_token']) && '' !== $data['refresh_token']
            ? $data['refresh_token']
            : (null !== $onRefreshed ? $this->resolveCurrentRefreshToken() : $refreshTokenValue);

        if ('' !== $rotatedToken && $rotatedToken !== $refreshTokenValue) {
            $this->rotatedFromProviderToken = $rawProviderToken;
            $this->rotatedRefreshToken      = $rotatedToken;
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
     * Resolve the current refresh token string from static value, rotated token, or callable provider.
     */
    protected function resolveCurrentRefreshToken(): string
    {
        $refreshTokenCallable = $this->resolveCallable($this->refreshToken);

        if (null !== $refreshTokenCallable) {
            $providerValue = (string) ($refreshTokenCallable)();

            // If the provider still returns the stale pre-rotation token, use the retained rotated token;
            // if the provider returns a genuinely updated token, adopt the provider's new value.
            if (null !== $this->rotatedRefreshToken) {
                if ($providerValue === $this->rotatedFromProviderToken) {
                    return $this->rotatedRefreshToken;
                }

                $this->rotatedRefreshToken      = null;
                $this->rotatedFromProviderToken = null;
            }

            return $providerValue;
        }

        return $this->rotatedRefreshToken ?? (string) $this->refreshToken;
    }

    /**
     * Resolve a callable or invokable class string.
     */
    protected function resolveCallable(#[\SensitiveParameter] mixed $target): ?callable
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
