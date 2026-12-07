<?php

declare(strict_types=1);

namespace AffordableMobiles\GServerlessSupportLaravel\Http\Auth\Strategies;

use AffordableMobiles\GServerlessSupportLaravel\Http\Auth\Contracts\RequestAuthenticatorInterface;
use Psr\Http\Message\RequestInterface;

class WsseAuthenticator implements RequestAuthenticatorInterface
{
    /**
     * @param string $username     Username / API User
     * @param string $secret       Shared Secret / API Key
     * @param string $headerName   Header name (default 'X-WSSE')
     * @param bool   $binaryDigest Whether to compute SHA-1 in raw binary before base64 encoding (default true per OASIS spec; false for hex digest variants)
     * @param int    $nonceLength  Length of random nonce in bytes (default 16 bytes)
     * @param bool   $hexNonce     Whether to use hex-encoded nonce strings instead of standard base64-encoded raw bytes (default false)
     */
    public function __construct(
        protected readonly string $username,
        #[\SensitiveParameter]
        protected readonly string $secret,
        protected readonly string $headerName = 'X-WSSE',
        protected readonly bool $binaryDigest = true,
        protected readonly int $nonceLength = 16,
        protected readonly bool $hexNonce = false,
    ) {}

    public function authenticate(RequestInterface $request, #[\SensitiveParameter] array &$options = []): RequestInterface
    {
        $byteLength = max(1, $this->hexNonce ? (int) ceil($this->nonceLength / 2) : $this->nonceLength);
        $rawBytes   = random_bytes($byteLength);
        $created    = gmdate('Y-m-d\TH:i:s\Z');

        if ($this->hexNonce) {
            $nonceHeader = bin2hex($rawBytes);
            $nonceInput  = $nonceHeader;
        } else {
            $nonceHeader = base64_encode($rawBytes);
            $nonceInput  = $rawBytes;
        }

        $rawSha1 = sha1($nonceInput.$created.$this->secret, $this->binaryDigest);
        $digest  = base64_encode($rawSha1);

        $wsseHeader = \sprintf(
            'UsernameToken Username="%s", PasswordDigest="%s", Nonce="%s", Created="%s"',
            $this->username,
            $digest,
            $nonceHeader,
            $created
        );

        return $request->withHeader($this->headerName, $wsseHeader);
    }
}
