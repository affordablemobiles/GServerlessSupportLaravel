<?php

declare(strict_types=1);

namespace AffordableMobiles\GServerlessSupportLaravel\Http\Auth\Strategies;

use AffordableMobiles\GServerlessSupportLaravel\Http\Auth\Contracts\RequestAuthenticatorInterface;
use AffordableMobiles\GServerlessSupportLaravel\Http\Soap\WsTrustAuthenticator;
use Psr\Http\Message\RequestInterface;

class ChainAuthenticator implements RequestAuthenticatorInterface
{
    /**
     * @param array<RequestAuthenticatorInterface> $authenticators
     */
    public function __construct(
        protected readonly array $authenticators,
    ) {}

    public function authenticate(RequestInterface $request, #[\SensitiveParameter] array &$options = []): RequestInterface
    {
        foreach ($this->authenticators as $authenticator) {
            if ($authenticator instanceof RequestAuthenticatorInterface) {
                $request = $authenticator->authenticate($request, $options);
            }
        }

        return $request;
    }

    /**
     * Invalidate cached tokens across all child authenticators.
     */
    public function invalidateToken(?RequestInterface $request = null): bool
    {
        $invalidated = false;

        foreach ($this->authenticators as $authenticator) {
            if (
                $authenticator instanceof WsTrustAuthenticator
                || $authenticator instanceof GoogleOidcAuthenticator
                || $authenticator instanceof self
            ) {
                if ($authenticator->invalidateToken($request)) {
                    $invalidated = true;
                }
            } elseif (
                $authenticator instanceof AbstractOAuth2Authenticator
                || $authenticator instanceof GoogleOAuth2Authenticator
            ) {
                if ($authenticator->invalidateToken()) {
                    $invalidated = true;
                }
            } elseif (method_exists($authenticator, 'invalidateToken')) {
                if ($authenticator->invalidateToken()) {
                    $invalidated = true;
                }
            }
        }

        return $invalidated;
    }

    /**
     * Check if any child authenticator is an OAuth2, OIDC, or WS-Trust authenticator supporting token invalidation.
     */
    public function hasOAuth2Authenticator(): bool
    {
        foreach ($this->authenticators as $authenticator) {
            if (
                $authenticator instanceof AbstractOAuth2Authenticator
                || $authenticator instanceof WsTrustAuthenticator
                || $authenticator instanceof GoogleOidcAuthenticator
                || $authenticator instanceof GoogleOAuth2Authenticator
            ) {
                return true;
            }

            if ($authenticator instanceof self && $authenticator->hasOAuth2Authenticator()) {
                return true;
            }
        }

        return false;
    }

    /**
     * Check if any child authenticator is a WsTrustAuthenticator.
     */
    public function hasWsTrustAuthenticator(): bool
    {
        foreach ($this->authenticators as $authenticator) {
            if ($authenticator instanceof WsTrustAuthenticator) {
                return true;
            }

            if ($authenticator instanceof self && $authenticator->hasWsTrustAuthenticator()) {
                return true;
            }
        }

        return false;
    }

    /**
     * Check if any child authenticator is a GoogleOidcAuthenticator (for trace propagation classification).
     */
    public function hasOidcAuthenticator(): bool
    {
        foreach ($this->authenticators as $authenticator) {
            if ($authenticator instanceof GoogleOidcAuthenticator) {
                return true;
            }

            if ($authenticator instanceof self && $authenticator->hasOidcAuthenticator()) {
                return true;
            }
        }

        return false;
    }
}
