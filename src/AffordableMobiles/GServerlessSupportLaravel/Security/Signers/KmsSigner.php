<?php

declare(strict_types=1);

namespace AffordableMobiles\GServerlessSupportLaravel\Security\Signers;

use AffordableMobiles\GServerlessSupportLaravel\Http\Auth\Exceptions\SigningException;
use AffordableMobiles\GServerlessSupportLaravel\Security\Redaction\ExceptionRedactor;
use AffordableMobiles\GServerlessSupportLaravel\Security\Redaction\UrlRedactor;
use AffordableMobiles\GServerlessSupportLaravel\Trace\Instrumentation\SimpleSpan;
use Google\Cloud\Kms\V1\AsymmetricSignRequest;
use Google\Cloud\Kms\V1\Client\KeyManagementServiceClient;
use Google\Cloud\Kms\V1\Digest;
use OpenTelemetry\API\Instrumentation\CachedInstrumentation;

class KmsSigner implements JwtSignerInterface
{
    /**
     * @param string                          $keyVersionName Full KMS resource path (projects/.../cryptoKeyVersions/...)
     * @param null|string                     $kid            Optional Key ID for JWT header
     * @param string                          $algorithm      Signature algorithm (default 'RS256')
     * @param null|KeyManagementServiceClient $kmsClient      Optional injected KMS client
     */
    public function __construct(
        protected readonly string $keyVersionName,
        protected readonly ?string $kid = null,
        protected readonly string $algorithm = 'RS256',
        protected ?KeyManagementServiceClient $kmsClient = null,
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
        $digest = new Digest();
        $algo   = strtoupper($this->algorithm);

        if ('RS256' === $algo) {
            $digest->setSha256(hash('sha256', $signingInput, true));
        } elseif ('RS384' === $algo) {
            $digest->setSha384(hash('sha384', $signingInput, true));
        } elseif ('RS512' === $algo) {
            $digest->setSha512(hash('sha512', $signingInput, true));
        } else {
            throw new SigningException(\sprintf('Unsupported Cloud KMS JWT signing algorithm [%s]', $this->algorithm));
        }

        $instrumentation = new CachedInstrumentation('io.opentelemetry.contrib.php.guzzle');
        SimpleSpan::pre($instrumentation, 'KmsSigner/asymmetricSign', [
            'gcp.kms.key_version' => $this->keyVersionName,
            'jwt.alg'             => $algo,
        ]);

        try {
            $client = $this->kmsClient ?? new KeyManagementServiceClient();

            $request = (new AsymmetricSignRequest())
                ->setName($this->keyVersionName)
                ->setDigest($digest)
            ;

            $response  = $client->asymmetricSign($request);
            $signature = $response->getSignature();

            SimpleSpan::post(['gcp.kms.status' => 'success']);

            return $signature;
        } catch (SigningException $e) {
            SimpleSpan::post([
                'gcp.kms.status' => 'error',
                'gcp.kms.error'  => UrlRedactor::redactInText($e->getMessage()),
            ], $e);

            throw $e;
        } catch (\Throwable $e) {
            ExceptionRedactor::redactChain($e, true);
            $sanitizedError = UrlRedactor::redactInText($e->getMessage());

            SimpleSpan::post([
                'gcp.kms.status' => 'error',
                'gcp.kms.error'  => $sanitizedError,
            ], $e);

            throw new SigningException(
                \sprintf('Google Cloud KMS asymmetricSign failed for key [%s]: %s', $this->keyVersionName, $sanitizedError),
                (int) $e->getCode(),
                $e,
            );
        }
    }
}
