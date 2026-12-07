<?php

declare(strict_types=1);

namespace AffordableMobiles\GServerlessSupportLaravel\Http\Auth\Strategies;

use AffordableMobiles\GServerlessSupportLaravel\Http\Auth\Exceptions\ConfigurationException;
use AffordableMobiles\GServerlessSupportLaravel\Http\Auth\OutboundAuth;
use AffordableMobiles\GServerlessSupportLaravel\Http\Auth\TokenCache;
use AffordableMobiles\GServerlessSupportLaravel\Http\Support\HeaderValueResolver;
use AffordableMobiles\GServerlessSupportLaravel\Security\Signers\IAMSigner;
use AffordableMobiles\GServerlessSupportLaravel\Security\Signers\JwtSignerInterface;
use AffordableMobiles\GServerlessSupportLaravel\Security\Signers\KmsSigner;
use AffordableMobiles\GServerlessSupportLaravel\Security\Signers\OpenSslSigner;

class OAuth2JwtBearerAuthenticator extends AbstractOAuth2Authenticator
{
    public const DEFAULT_JWT_TTL = 300;

    protected readonly JwtSignerInterface $signer;
    protected readonly string $signerFingerprint;

    /**
     * @var null|array<string,mixed>
     */
    protected ?array $lastResolvedClaims = null;

    /**
     * @param string                         $tokenUrl             OAuth token endpoint URL
     * @param array|JwtSignerInterface|mixed $signer               Signer instance or configuration array
     * @param array<string,mixed>            $claims               JWT claims (iss, sub, aud, etc.)
     * @param string                         $grantType            Grant type ('client_credentials' or 'urn:ietf:params:oauth:grant-type:jwt-bearer')
     * @param null|array|string              $basicAuth            Optional Basic Auth credentials [user, pass] or string for token endpoint
     * @param null|string                    $scope                Optional scope
     * @param bool                           $includeJti           Whether to automatically generate and include jti claim
     * @param array<string,mixed>            $extraTokenParams     Additional token request parameters
     * @param array<string,mixed>            $extraResourceHeaders Additional headers for resource request
     * @param array<string,mixed>            $tokenClientOptions   Custom Guzzle options for token endpoint (proxy, verify, etc.)
     * @param string                         $tokenResponseKey     JSON key to extract token from (default 'access_token')
     */
    public function __construct(
        string $tokenUrl,
        #[\SensitiveParameter]
        mixed $signer,
        protected readonly array $claims,
        protected readonly string $grantType = 'client_credentials',
        #[\SensitiveParameter]
        protected readonly array|string|null $basicAuth = null,
        protected readonly ?string $scope = null,
        protected readonly bool $includeJti = true,
        protected readonly array $extraTokenParams = [],
        array $extraResourceHeaders = [],
        #[\SensitiveParameter]
        array $tokenClientOptions = [],
        string $tokenResponseKey = 'access_token',
        string $headerName = 'Authorization',
        string $tokenType = 'Bearer',
        protected readonly int $jwtTtl = self::DEFAULT_JWT_TTL,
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

        $this->signer            = $this->resolveSigner($signer);
        $this->signerFingerprint = $this->computeSignerFingerprint($signer, $this->signer);
    }

    protected function getCacheKey(): string
    {
        $resolvedClaims           = $this->resolveClaims();
        $this->lastResolvedClaims = $resolvedClaims;

        $cacheClaims = $resolvedClaims;
        unset($cacheClaims['jti'], $cacheClaims['iat'], $cacheClaims['exp'], $cacheClaims['nbf']);

        $basicAuthHash = null !== $this->basicAuth
            ? hash('sha256', serialize(TokenCache::normalizeForKey($this->basicAuth)))
            : '';

        return TokenCache::key([
            'driver'             => 'jwt_bearer',
            'token_url'          => $this->tokenUrl,
            'grant_type'         => $this->grantType,
            'iss'                => $cacheClaims['iss'] ?? '',
            'sub'                => $cacheClaims['sub'] ?? '',
            'aud'                => $cacheClaims['aud'] ?? '',
            'claims'             => $cacheClaims,
            'scope'              => $this->scope         ?? '',
            'signer_fingerprint' => $this->signerFingerprint,
            'basic_auth_hash'    => $basicAuthHash,
            'extra_token_params' => $this->extraTokenParams,
        ]);
    }

    protected function fetchToken(#[\SensitiveParameter] array $options = []): array
    {
        $resolvedClaims           = $this->lastResolvedClaims ?? $this->resolveClaims();
        $this->lastResolvedClaims = null;

        $assertion = $this->generateJwtAssertion($resolvedClaims);

        $formParams = array_merge([
            'grant_type' => $this->grantType,
        ], $this->extraTokenParams);

        if ('client_credentials' === $this->grantType) {
            $formParams['client_assertion_type'] = 'urn:ietf:params:oauth:client-assertion-type:jwt-bearer';
            $formParams['client_assertion']      = $assertion;
        } else {
            $formParams['assertion'] = $assertion;
        }

        if (null !== $this->scope && '' !== $this->scope) {
            $formParams['scope'] = $this->scope;
        }

        $requestOptions = [
            'form_params' => $formParams,
        ];

        if (null !== $this->basicAuth) {
            $requestOptions['headers'] ??= [];
            if (\is_array($this->basicAuth)) {
                $requestOptions['headers']['Authorization'] = $this->buildBasicAuthHeader(
                    (string) ($this->basicAuth[0] ?? ''),
                    (string) ($this->basicAuth[1] ?? ''),
                );
            } elseif (str_contains((string) $this->basicAuth, ':')) {
                [$u, $p]                                    = explode(':', (string) $this->basicAuth, 2);
                $requestOptions['headers']['Authorization'] = $this->buildBasicAuthHeader($u, $p);
            } else {
                $requestOptions['headers']['Authorization'] = str_starts_with((string) $this->basicAuth, 'Basic ')
                    ? (string) $this->basicAuth
                    : 'Basic '.trim((string) $this->basicAuth);
            }
        }

        $data = $this->executeTokenRequest($requestOptions, $options);

        $token = data_get($data, $this->tokenResponseKey);

        return [
            'token'      => (string) $token,
            'expires_in' => (int) ($data['expires_in'] ?? $this->fallbackTtl),
            'raw'        => $data,
        ];
    }

    /**
     * Resolve configured JWT claims, preserving native return types for callables and numeric timestamps.
     *
     * @return array<string,mixed>
     */
    protected function resolveClaims(): array
    {
        $resolvedClaims = [];
        foreach ($this->claims as $claimKey => $claimVal) {
            if (\is_callable($claimVal) && !\is_string($claimVal)) {
                $resolvedVal = $claimVal();
                if (\is_string($resolvedVal)) {
                    $resolvedVal = '{timestamp}' === $resolvedVal ? time() : HeaderValueResolver::resolve($resolvedVal);
                }
            } elseif ('{timestamp}' === $claimVal) {
                $resolvedVal = time();
            } elseif (\is_string($claimVal)) {
                $resolvedVal = HeaderValueResolver::resolve($claimVal);
            } else {
                $resolvedVal = $claimVal;
            }

            if (\in_array($claimKey, ['iat', 'nbf', 'exp'], true) && \is_string($resolvedVal) && is_numeric($resolvedVal)) {
                $resolvedVal = (int) $resolvedVal;
            }

            $resolvedClaims[$claimKey] = $resolvedVal;
        }

        return $resolvedClaims;
    }

    /**
     * Build and sign an RFC 7519 / RFC 7523 JWT assertion.
     *
     * @param null|array<string,mixed> $resolvedClaims
     */
    protected function generateJwtAssertion(?array $resolvedClaims = null): string
    {
        $header = [
            'alg' => $this->signer->getAlgorithm(),
            'typ' => 'JWT',
        ];

        $kidBefore = $this->signer->getKid();
        if (null !== $kidBefore && '' !== $kidBefore) {
            $header['kid'] = $kidBefore;
        }

        $resolvedClaims ??= $this->resolveClaims();

        $now           = time();
        $defaultClaims = [
            'iss' => $resolvedClaims['iss'] ?? '',
            'sub' => $resolvedClaims['sub'] ?? $resolvedClaims['iss'] ?? '',
            'aud' => $resolvedClaims['aud'] ?? $this->tokenUrl,
            'iat' => $now,
            'exp' => $now + $this->jwtTtl,
        ];

        if ($this->includeJti && !isset($resolvedClaims['jti'])) {
            $defaultClaims['jti'] = bin2hex(random_bytes(16));
        }

        $payload = array_merge($defaultClaims, $resolvedClaims);

        $signingInput = self::base64UrlEncode((string) json_encode($header, JSON_UNESCAPED_SLASHES))
            .'.'
            .self::base64UrlEncode((string) json_encode($payload, JSON_UNESCAPED_SLASHES));

        $signature = $this->signer->sign($signingInput);

        // If the signer auto-discovered or rotated its keyId during sign() (e.g. IAMSigner on cold start or key rotation)
        $kidAfter = $this->signer->getKid();
        if ($kidAfter !== $kidBefore) {
            if (null !== $kidAfter && '' !== $kidAfter) {
                $header['kid'] = $kidAfter;
            } else {
                unset($header['kid']);
            }
            $signingInput = self::base64UrlEncode((string) json_encode($header, JSON_UNESCAPED_SLASHES))
                .'.'
                .self::base64UrlEncode((string) json_encode($payload, JSON_UNESCAPED_SLASHES));
            $signature    = $this->signer->sign($signingInput);
        }

        return $signingInput.'.'.self::base64UrlEncode($signature);
    }

    protected static function base64UrlEncode(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }

    /**
     * Compute a stable fingerprint of the configured JWT signer and its underlying key/account identity.
     */
    protected function computeSignerFingerprint(#[\SensitiveParameter] mixed $rawSignerConfig, JwtSignerInterface $resolvedSigner): string
    {
        if (\is_array($rawSignerConfig)) {
            return hash('sha256', serialize(TokenCache::normalizeForKey($rawSignerConfig)));
        }

        return hash('sha256', serialize(TokenCache::normalizeForKey($resolvedSigner)));
    }

    protected function resolveSigner(#[\SensitiveParameter] mixed $signer): JwtSignerInterface
    {
        if ($signer instanceof JwtSignerInterface) {
            return $signer;
        }

        if (\is_array($signer)) {
            $type      = (string) ($signer['driver'] ?? $signer['type'] ?? 'openssl');
            $typeLower = strtolower($type);

            $customSigners = OutboundAuth::getCustomSigners();
            if (isset($customSigners[$typeLower])) {
                return ($customSigners[$typeLower])($signer);
            }

            if (class_exists($type) && is_subclass_of($type, JwtSignerInterface::class)) {
                return method_exists($type, 'fromConfig')
                    ? $type::fromConfig($signer)
                    : app()->make($type, ['config' => $signer]);
            }

            return match ($typeLower) {
                'iam', 'gcp_iam' => new IAMSigner(
                    serviceAccountEmail: (string) ($signer['service_account'] ?? $signer['email'] ?? ''),
                    kid: isset($signer['kid']) ? (string) $signer['kid'] : null,
                    accessTokenResolver: $signer['access_token_resolver'] ?? $signer['access_token'] ?? null,
                ),
                'kms', 'gcp_kms' => new KmsSigner(
                    keyVersionName: (string) ($signer['key_version'] ?? $signer['key'] ?? ''),
                    kid: isset($signer['kid']) ? (string) $signer['kid'] : null,
                    algorithm: (string) ($signer['algorithm'] ?? 'RS256'),
                ),
                'openssl', 'pem' => new OpenSslSigner(
                    privateKey: (string) ($signer['private_key'] ?? $signer['key'] ?? ''),
                    passphrase: isset($signer['passphrase']) ? (string) $signer['passphrase'] : null,
                    kid: isset($signer['kid']) ? (string) $signer['kid'] : null,
                    algorithm: (string) ($signer['algorithm'] ?? 'RS256'),
                ),
                default => throw new ConfigurationException(\sprintf('Unknown JWT signer type [%s]', $type)),
            };
        }

        throw new ConfigurationException('Invalid JWT signer configuration');
    }
}
