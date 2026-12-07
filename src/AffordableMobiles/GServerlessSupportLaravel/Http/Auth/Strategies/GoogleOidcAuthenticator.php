<?php

declare(strict_types=1);

namespace AffordableMobiles\GServerlessSupportLaravel\Http\Auth\Strategies;

use AffordableMobiles\GServerlessSupportLaravel\Auth\Token\OIDC;
use AffordableMobiles\GServerlessSupportLaravel\Http\Auth\Contracts\RequestAuthenticatorInterface;
use AffordableMobiles\GServerlessSupportLaravel\Http\Auth\Exceptions\OutboundAuthenticationException;
use AffordableMobiles\GServerlessSupportLaravel\Http\Auth\Exceptions\TokenExchangeException;
use AffordableMobiles\GServerlessSupportLaravel\Http\Auth\TokenCache;
use AffordableMobiles\GServerlessSupportLaravel\Security\Redaction\ExceptionRedactor;
use AffordableMobiles\GServerlessSupportLaravel\Security\Redaction\UrlRedactor;
use Illuminate\Support\Facades\Facade;
use Psr\Http\Message\RequestInterface;

class GoogleOidcAuthenticator implements RequestAuthenticatorInterface
{
    protected ?string $lastCacheKey = null;

    /**
     * @param callable|string $audience target audience string or callable resolving it from RequestInterface
     */
    public function __construct(
        protected readonly mixed $audience,
    ) {}

    public function authenticate(RequestInterface $request, #[\SensitiveParameter] array &$options = []): RequestInterface
    {
        $targetAudience = \is_callable($this->audience)
            ? (string) ($this->audience)($request)
            : (string) $this->audience;

        $cacheKey           = TokenCache::key(['driver' => 'google_oidc', 'audience' => $targetAudience]);
        $this->lastCacheKey = $cacheKey;

        try {
            $app      = Facade::getFacadeApplication();
            $hasCache = null !== $app && $app->bound('cache');

            if ($hasCache) {
                $token = TokenCache::remember(
                    $cacheKey,
                    static function () use ($targetAudience): array {
                        $jwt = OIDC::fetchToken($targetAudience);

                        return [
                            'token'      => $jwt,
                            'expires_in' => self::extractJwtExpiresIn($jwt) ?? TokenCache::DEFAULT_FALLBACK_TTL,
                        ];
                    },
                );
            } else {
                $token = OIDC::fetchToken($targetAudience);
            }
        } catch (OutboundAuthenticationException $e) {
            throw $e;
        } catch (\Throwable $e) {
            ExceptionRedactor::redactChain($e, true);

            throw new TokenExchangeException(
                message: \sprintf(
                    'Failed to fetch Google OIDC token for audience [%s]: %s',
                    UrlRedactor::redactInText($targetAudience),
                    UrlRedactor::redactInText($e->getMessage()),
                ),
                code: (int) $e->getCode(),
                previous: $e,
                driver: 'google_oidc',
                targetUri: $request->getUri(),
            );
        }

        return $request->withHeader('Authorization', 'Bearer '.$token);
    }

    public function invalidateToken(?RequestInterface $request = null): bool
    {
        $key = $this->lastCacheKey;
        if (null === $key) {
            if (\is_callable($this->audience)) {
                if (null === $request) {
                    return false;
                }
                $targetAudience = (string) ($this->audience)($request);
            } else {
                $targetAudience = (string) $this->audience;
            }
            $key = TokenCache::key(['driver' => 'google_oidc', 'audience' => $targetAudience]);
        }

        $app = Facade::getFacadeApplication();
        if (null === $app || !$app->bound('cache')) {
            return false;
        }

        return TokenCache::forget($key);
    }

    protected static function extractJwtExpiresIn(#[\SensitiveParameter] string $jwt): ?int
    {
        $parts = explode('.', $jwt);
        if (3 !== \count($parts)) {
            return null;
        }

        $payloadJson = base64_decode(strtr($parts[1], '-_', '+/'), true);
        if (false === $payloadJson) {
            return null;
        }

        $payload = json_decode($payloadJson, true);
        if (\is_array($payload) && isset($payload['exp']) && is_numeric($payload['exp'])) {
            return max(0, (int) $payload['exp'] - time());
        }

        return null;
    }
}
