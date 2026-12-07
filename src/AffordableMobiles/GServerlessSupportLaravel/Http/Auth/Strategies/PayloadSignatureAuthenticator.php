<?php

declare(strict_types=1);

namespace AffordableMobiles\GServerlessSupportLaravel\Http\Auth\Strategies;

use AffordableMobiles\GServerlessSupportLaravel\Http\Auth\Contracts\RequestAuthenticatorInterface;
use AffordableMobiles\GServerlessSupportLaravel\Http\Auth\Exceptions\SigningException;
use AffordableMobiles\GServerlessSupportLaravel\Http\Support\HeaderValueResolver;
use AffordableMobiles\GServerlessSupportLaravel\Security\Certificates\CertificateMaterializer;
use AffordableMobiles\GServerlessSupportLaravel\Security\Signers\JwtSignerInterface;
use GuzzleHttp\Psr7\Utils;
use Psr\Http\Message\RequestInterface;

class PayloadSignatureAuthenticator implements RequestAuthenticatorInterface
{
    /**
     * @param JwtSignerInterface|string $key             HMAC secret, PEM private key, or JwtSignerInterface instance
     * @param string                    $headerName      Header to store computed signature in
     * @param null|string               $timestampHeader Optional header to store current UNIX timestamp in
     * @param string                    $bodySeparator   Optional separator between timestamp and body (e.g. '|')
     * @param array<string,mixed>       $extraHeaders    Additional static or dynamic headers to inject (e.g. partner IDs)
     * @param string                    $algorithm       Signature algorithm ('sha256', 'sha1', etc.)
     * @param string                    $signatureFormat Signature output format ('base64' or 'hex')
     * @param string                    $signerType      Signer type: 'auto', 'hmac', or 'openssl'
     */
    public function __construct(
        #[\SensitiveParameter]
        protected readonly mixed $key,
        protected readonly string $headerName = 'X-Signature',
        protected readonly ?string $timestampHeader = null,
        protected readonly string $bodySeparator = '',
        protected readonly array $extraHeaders = [],
        protected readonly string $algorithm = 'sha256',
        protected readonly string $signatureFormat = 'base64',
        protected readonly string $signerType = 'auto',
    ) {}

    public function authenticate(RequestInterface $request, #[\SensitiveParameter] array &$options = []): RequestInterface
    {
        $bodyStream = $request->getBody();
        $body       = (string) $bodyStream;

        if ($bodyStream->isSeekable()) {
            $bodyStream->rewind();
        } else {
            $request = $request->withBody(Utils::streamFor($body));
        }

        $toSign = $body;

        if (null !== $this->timestampHeader && '' !== $this->timestampHeader) {
            if ($request->hasHeader($this->timestampHeader)) {
                $timestamp = $request->getHeaderLine($this->timestampHeader);
            } else {
                $timestamp = (string) time();
                $request   = $request->withHeader($this->timestampHeader, $timestamp);
            }

            $toSign = '' !== $this->bodySeparator
                ? $timestamp.$this->bodySeparator.$body
                : $timestamp.$body;
        }

        $signature = $this->computeSignature($toSign);

        $request = $request->withHeader($this->headerName, $signature);

        foreach ($this->extraHeaders as $name => $val) {
            if (!$request->hasHeader($name)) {
                $request = $request->withHeader($name, HeaderValueResolver::resolve($val, $request));
            }
        }

        return $request;
    }

    protected function computeSignature(string $data): string
    {
        if ($this->key instanceof JwtSignerInterface) {
            $raw = $this->key->sign($data);

            return 'hex' === $this->signatureFormat ? bin2hex($raw) : base64_encode($raw);
        }

        $keyString = (string) $this->key;

        $isOpenSsl = 'openssl' === $this->signerType
            || str_contains($keyString, 'BEGIN PRIVATE KEY')
            || str_contains($keyString, 'BEGIN RSA PRIVATE KEY');

        if ($isOpenSsl) {
            $normalizedKey = CertificateMaterializer::normalize($keyString);
            if ('' !== $normalizedKey && !CertificateMaterializer::isPem($normalizedKey) && file_exists($normalizedKey)) {
                $normalizedKey = (string) file_get_contents($normalizedKey);
            }

            $pkey = openssl_pkey_get_private($normalizedKey);
            if (false === $pkey) {
                throw new SigningException('Failed to load private key for payload signing');
            }

            $algo = match (strtoupper($this->algorithm)) {
                'RS256', 'SHA256' => OPENSSL_ALGO_SHA256,
                'RS384', 'SHA384' => OPENSSL_ALGO_SHA384,
                'RS512', 'SHA512' => OPENSSL_ALGO_SHA512,
                'SHA1'            => OPENSSL_ALGO_SHA1,
                default           => $this->algorithm,
            };

            $rawSignature = '';
            if (!openssl_sign($data, $rawSignature, $pkey, $algo)) {
                throw new SigningException('OpenSSL payload signing failed');
            }

            return 'hex' === $this->signatureFormat ? bin2hex($rawSignature) : base64_encode($rawSignature);
        }

        // Default: HMAC signing
        $rawHmac = hash_hmac($this->algorithm, $data, $keyString, true);

        return 'hex' === $this->signatureFormat ? bin2hex($rawHmac) : base64_encode($rawHmac);
    }
}
