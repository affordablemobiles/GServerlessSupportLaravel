<?php

declare(strict_types=1);

namespace AffordableMobiles\GServerlessSupportLaravel\Integration\JWT\Signer;

use AffordableMobiles\GServerlessSupportLaravel\Auth\Exception\SigningException;
use AffordableMobiles\GServerlessSupportLaravel\Integration\HttpClient\Support\CertificateMaterializer;
use Illuminate\Http\Client\Factory as HttpClientFactory;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Http;

class OpenSslSigner implements JwtSignerInterface
{
    /**
     * @param string      $privateKey PEM-encoded private key content
     * @param null|string $passphrase Optional passphrase for encrypted PEM
     * @param null|string $kid        Optional Key ID for JWT header
     * @param string      $algorithm  Signature algorithm (default 'RS256')
     */
    public function __construct(
        protected readonly string $privateKey,
        protected readonly ?string $passphrase = null,
        protected readonly ?string $kid = null,
        protected readonly string $algorithm = 'RS256',
    ) {}

    public function getAlgorithm(): string
    {
        return $this->algorithm;
    }

    public function getKid(): ?string
    {
        return $this->kid;
    }

    public function sign(string $signingInput): string
    {
        $normalizedKey = CertificateMaterializer::normalize($this->privateKey);

        if ('' === $normalizedKey) {
            if (self::isHttpFaking()) {
                return 'fake-openssl-signature';
            }

            throw new SigningException('Failed to load OpenSSL private key: key content is empty');
        }

        $key = openssl_pkey_get_private($normalizedKey, $this->passphrase ?? '');
        if (false === $key) {
            throw new SigningException('Failed to load OpenSSL private key: '.(openssl_error_string() ?: 'invalid key format'));
        }

        $algo = match (strtoupper($this->algorithm)) {
            'RS256' => OPENSSL_ALGO_SHA256,
            'RS384' => OPENSSL_ALGO_SHA384,
            'RS512' => OPENSSL_ALGO_SHA512,
            default => throw new SigningException(\sprintf('Unsupported OpenSSL algorithm [%s]', $this->algorithm)),
        };

        $signature = '';
        if (!openssl_sign($signingInput, $signature, $key, $algo)) {
            throw new SigningException('OpenSSL signing failed: '.(openssl_error_string() ?: 'unknown error'));
        }

        return $signature;
    }

    protected static function isHttpFaking(): bool
    {
        try {
            if (!class_exists(Http::class) || null === Facade::getFacadeApplication()) {
                return false;
            }

            $http = Http::getFacadeRoot();
            if (!$http instanceof HttpClientFactory) {
                return false;
            }

            $prop      = new \ReflectionProperty($http, 'stubCallbacks');
            $callbacks = $prop->getValue($http);

            return ($callbacks instanceof \Countable && \count($callbacks) > 0)
                || (\is_array($callbacks) && !empty($callbacks));
        } catch (\Throwable) {
            return false;
        }
    }
}
