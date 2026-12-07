<?php

declare(strict_types=1);

namespace AffordableMobiles\GServerlessSupportLaravel\Http\Auth\Strategies;

use AffordableMobiles\GServerlessSupportLaravel\Http\Auth\TokenCache;

class OAuth2PasswordAuthenticator extends AbstractOAuth2Authenticator
{
    public function __construct(
        string $tokenUrl,
        protected readonly string $clientId,
        #[\SensitiveParameter]
        protected readonly string $clientSecret,
        protected readonly string $username,
        #[\SensitiveParameter]
        protected readonly string $password,
        protected readonly ?string $scope = null,
        protected readonly string $authMethod = 'client_secret_basic',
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

    protected function getCacheKey(): string
    {
        return TokenCache::key([
            'driver'             => 'password',
            'token_url'          => $this->tokenUrl,
            'client_id'          => $this->clientId,
            'secret_hash'        => hash('sha256', $this->clientSecret),
            'auth_method'        => $this->authMethod,
            'user_hash'          => hash('sha256', $this->username),
            'pass_hash'          => hash('sha256', $this->password),
            'scope'              => $this->scope ?? '',
            'extra_token_params' => $this->extraTokenParams,
        ]);
    }

    protected function fetchToken(#[\SensitiveParameter] array $options = []): array
    {
        $params = array_merge([
            'grant_type' => 'password',
            'username'   => $this->username,
            'password'   => $this->password,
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

        $token = data_get($data, $this->tokenResponseKey);

        return [
            'token'      => (string) $token,
            'expires_in' => (int) ($data['expires_in'] ?? $this->fallbackTtl),
            'raw'        => $data,
        ];
    }
}
