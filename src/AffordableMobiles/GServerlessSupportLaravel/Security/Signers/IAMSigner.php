<?php

declare(strict_types=1);

namespace AffordableMobiles\GServerlessSupportLaravel\Security\Signers;

use AffordableMobiles\GServerlessSupportLaravel\Http\Auth\Exceptions\SigningException;
use AffordableMobiles\GServerlessSupportLaravel\Security\Redaction\ExceptionRedactor;
use AffordableMobiles\GServerlessSupportLaravel\Security\Redaction\UrlRedactor;
use AffordableMobiles\GServerlessSupportLaravel\Trace\Instrumentation\SimpleSpan;
use Google\Auth\ApplicationDefaultCredentials;
use GuzzleHttp\Client as GuzzleClient;
use Illuminate\Http\Client\Factory as HttpClientFactory;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Http;
use Lcobucci\JWT\Signer;
use Lcobucci\JWT\Signer\Key;
use OpenTelemetry\API\Instrumentation\CachedInstrumentation;

if (!interface_exists(Signer::class)) {
    require_once __DIR__.'/../../../../../lcobucci_stubs.php';
}

class IAMSigner implements JwtSignerInterface, Signer
{
    public const IAM_SIGN_BLOB_URL = 'https://iamcredentials.googleapis.com/v1/projects/-/serviceAccounts/%s:signBlob';

    protected ?string $activeKid = null;

    /**
     * @param string      $serviceAccountEmail Service account email to sign with
     * @param null|string $kid                 Optional Key ID for JWT header (if null, auto-discovered from IAM response)
     * @param mixed       $accessTokenResolver Optional callable or string providing the Google OAuth2 access token (for testing or custom credentials)
     */
    public function __construct(
        protected readonly string $serviceAccountEmail = '',
        protected readonly ?string $kid = null,
        #[\SensitiveParameter]
        protected readonly mixed $accessTokenResolver = null,
    ) {}

    /**
     * Return a deterministic cache identity for TokenCache.
     *
     * @return array<string,mixed>
     */
    public function getCacheIdentity(): array
    {
        return [
            'driver'          => 'iam',
            'service_account' => $this->serviceAccountEmail,
            'kid'             => $this->kid ?? '',
        ];
    }

    /**
     * JwtSignerInterface: Algorithm identifier.
     */
    public function getAlgorithm(): string
    {
        return 'RS256';
    }

    /**
     * Lcobucci\JWT\Signer: Returns the algorithm id.
     */
    public function algorithmId(): string
    {
        return 'RS256';
    }

    /**
     * Lcobucci\JWT\Signer: Apply changes on headers according with algorithm.
     *
     * @param array<string,mixed> $headers
     */
    public function modifyHeader(array &$headers): void
    {
        $headers['alg'] = $this->algorithmId();
    }

    /**
     * JwtSignerInterface: Return explicit kid if configured, or the active Google-managed keyId discovered from IAM.
     */
    public function getKid(): ?string
    {
        if (null !== $this->kid && '' !== $this->kid) {
            return $this->kid;
        }

        if (null !== $this->activeKid) {
            return $this->activeKid;
        }

        if ('' === $this->serviceAccountEmail) {
            return null;
        }

        try {
            $cached = Cache::store('instance-scoped')->get($this->getKidCacheKey());
            if (\is_string($cached) && '' !== $cached) {
                return $this->activeKid = $cached;
            }
        } catch (\Throwable) {
            // Ignore cache errors
        }

        return null;
    }

    /**
     * Sign the input payload (supports both JwtSignerInterface::sign($signingInput)
     * and legacy Lcobucci\JWT\Signer::sign($payload, $key)).
     */
    public function sign(string $signingInput, ?Key $key = null): string
    {
        if (null !== $key) {
            return $this->createHash($signingInput, $key);
        }

        return $this->signWithIam($signingInput, $this->serviceAccountEmail);
    }

    /**
     * Legacy Lcobucci\JWT\Signer method: Creates a hash for the given payload.
     *
     * @param string $payload
     */
    public function createHash($payload, Key $key): string
    {
        return $this->signWithIam((string) $payload, $key->contents());
    }

    /**
     * Legacy Lcobucci\JWT\Signer method: Returns if the expected hash matches with the data and key.
     */
    public function verify(string $expected, string $payload, Key $key): bool
    {
        return $this->doVerify($expected, $payload, $key);
    }

    /**
     * Legacy Lcobucci\JWT\Signer method: Performs the signature verification.
     *
     * @param string $expected
     * @param string $payload
     */
    public function doVerify($expected, $payload, Key $key): bool
    {
        throw new \Exception('signature verification is currently unsupported');
    }

    /**
     * Execute IAM signBlob call via Laravel Http client (supporting Http::fake) or fallback GuzzleClient.
     */
    protected function signWithIam(string $signingInput, string $serviceAccount): string
    {
        if ('' === $serviceAccount) {
            throw new SigningException('IAMSigner requires a non-empty service account email');
        }

        $instrumentation = new CachedInstrumentation('io.opentelemetry.contrib.php.guzzle');
        SimpleSpan::pre($instrumentation, 'IAMSigner/signBlob', [
            'gcp.iam.service_account' => $serviceAccount,
        ]);

        try {
            $http = class_exists(Http::class) && null !== Facade::getFacadeApplication()
                ? Http::getFacadeRoot()
                : null;

            $accessToken = $this->fetchAccessToken();
            $url         = \sprintf(self::IAM_SIGN_BLOB_URL, rawurlencode($serviceAccount));

            if ($http instanceof HttpClientFactory) {
                $response = $http
                    ->withOptions([
                        'timeout'                   => 10,
                        'connect_timeout'           => 5,
                        '_gserverless_auth_applied' => true,
                    ])
                    ->withToken($accessToken)
                    ->post($url, [
                        'payload' => base64_encode($signingInput),
                    ])
                ;

                if ($response->failed()) {
                    $summary = ExceptionRedactor::summarizeBody($response->toPsrResponse()) ?? 'No response body';

                    throw new SigningException(\sprintf('IAM signBlob returned HTTP %d: %s', $response->status(), $summary));
                }

                $data = $response->json();
            } else {
                $client = new GuzzleClient([
                    'timeout'         => 10,
                    'connect_timeout' => 5,
                    'http_errors'     => false,
                ]);

                $psrResponse = $client->post($url, [
                    'headers' => [
                        'Authorization' => 'Bearer '.$accessToken,
                        'Content-Type'  => 'application/json',
                    ],
                    'json' => [
                        'payload' => base64_encode($signingInput),
                    ],
                ]);

                if ($psrResponse->getStatusCode() >= 400) {
                    $summary = ExceptionRedactor::summarizeBody($psrResponse) ?? 'No response body';

                    throw new SigningException(\sprintf('IAM signBlob returned HTTP %d: %s', $psrResponse->getStatusCode(), $summary));
                }

                $data = json_decode((string) $psrResponse->getBody(), true);
            }

            if (!\is_array($data) || empty($data['signedBlob'])) {
                throw new SigningException('IAM signBlob response missing signedBlob field');
            }

            if (!empty($data['keyId']) && \is_string($data['keyId']) && $serviceAccount === $this->serviceAccountEmail) {
                $this->activeKid = $data['keyId'];

                if ('' !== $this->serviceAccountEmail) {
                    try {
                        Cache::store('instance-scoped')->put($this->getKidCacheKey(), $this->activeKid, 3600);
                    } catch (\Throwable) {
                        // Ignore cache errors
                    }
                }
            }

            $decoded = base64_decode((string) $data['signedBlob'], true);
            if (false === $decoded) {
                throw new SigningException('Failed to base64-decode signedBlob from IAM signBlob API');
            }

            SimpleSpan::post(['gcp.iam.status' => 'success']);

            return $decoded;
        } catch (SigningException $e) {
            SimpleSpan::post([
                'gcp.iam.status' => 'error',
                'gcp.iam.error'  => UrlRedactor::redactInText($e->getMessage()),
            ], $e);

            throw $e;
        } catch (\Throwable $e) {
            ExceptionRedactor::redactChain($e, true);
            $sanitizedError = UrlRedactor::redactInText($e->getMessage());

            SimpleSpan::post([
                'gcp.iam.status' => 'error',
                'gcp.iam.error'  => $sanitizedError,
            ], $e);

            throw new SigningException(
                \sprintf('Google IAM signBlob failed for service account [%s]: %s', $serviceAccount, $sanitizedError),
                (int) $e->getCode(),
                $e,
            );
        }
    }

    protected function fetchAccessToken(): string
    {
        if (\is_callable($this->accessTokenResolver) && !\is_string($this->accessTokenResolver)) {
            return (string) ($this->accessTokenResolver)();
        }

        if (\is_string($this->accessTokenResolver) && '' !== $this->accessTokenResolver) {
            return $this->accessTokenResolver;
        }

        $creds = ApplicationDefaultCredentials::getCredentials([
            'https://www.googleapis.com/auth/cloud-platform',
        ]);
        $token = $creds->fetchAuthToken();

        if (empty($token['access_token'])) {
            throw new SigningException('Unable to fetch Google access token for IAM signBlob');
        }

        return (string) $token['access_token'];
    }

    protected function getKidCacheKey(): string
    {
        return 'gcp_iam_active_kid_'.hash('sha256', $this->serviceAccountEmail);
    }
}
