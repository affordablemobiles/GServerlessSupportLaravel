<?php

declare(strict_types=1);

namespace AffordableMobiles\GServerlessSupportLaravel\Http\Auth\Strategies;

use AffordableMobiles\GServerlessSupportLaravel\Http\Auth\Contracts\RequestAuthenticatorInterface;
use AffordableMobiles\GServerlessSupportLaravel\Http\Auth\Exceptions\InvalidClientCredentialsException;
use AffordableMobiles\GServerlessSupportLaravel\Http\Auth\Exceptions\TokenExchangeException;
use AffordableMobiles\GServerlessSupportLaravel\Http\Auth\TokenCache;
use AffordableMobiles\GServerlessSupportLaravel\Http\Support\HeaderValueResolver;
use AffordableMobiles\GServerlessSupportLaravel\Security\Redaction\ExceptionRedactor;
use AffordableMobiles\GServerlessSupportLaravel\Security\Redaction\UrlRedactor;
use AffordableMobiles\GServerlessSupportLaravel\Trace\Instrumentation\SimpleSpan;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Exception\BadResponseException;
use GuzzleHttp\Psr7\Request as Psr7Request;
use Illuminate\Http\Client\Factory as HttpClientFactory;
use Illuminate\Http\Client\RequestException as LaravelRequestException;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Http;
use OpenTelemetry\API\Instrumentation\CachedInstrumentation;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

abstract class AbstractOAuth2Authenticator implements RequestAuthenticatorInterface
{
    public const DEFAULT_FALLBACK_TTL   = 3600;
    public const DEFAULT_BUFFER_SECONDS = 120;

    protected ?string $lastCacheKey = null;

    /**
     * @param string              $tokenUrl             OAuth 2.0 token endpoint URL
     * @param string              $headerName           Header to inject token into (default 'Authorization')
     * @param string              $tokenType            Token prefix (default 'Bearer')
     * @param array<string,mixed> $extraResourceHeaders Extra headers to inject on authenticated resource requests
     * @param array<string,mixed> $tokenClientOptions   Options for internal token endpoint Guzzle client (proxy, verify, headers)
     * @param string              $tokenResponseKey     JSON key or dot-notation path to extract token from response
     */
    public function __construct(
        protected readonly string $tokenUrl,
        protected readonly string $headerName = 'Authorization',
        protected readonly string $tokenType = 'Bearer',
        protected readonly array $extraResourceHeaders = [],
        #[\SensitiveParameter]
        protected readonly array $tokenClientOptions = [],
        protected readonly string $tokenResponseKey = 'access_token',
        protected readonly int $fallbackTtl = self::DEFAULT_FALLBACK_TTL,
        protected readonly int $bufferSeconds = self::DEFAULT_BUFFER_SECONDS,
    ) {}

    public function authenticate(RequestInterface $request, #[\SensitiveParameter] array &$options = []): RequestInterface
    {
        $cacheKey           = $this->resolveEffectiveCacheKey($options);
        $this->lastCacheKey = $cacheKey;

        // Phase 3: Track token cache lookup hit vs miss
        $instrumentation = new CachedInstrumentation('io.opentelemetry.contrib.php.guzzle');
        $cacheHit        = TokenCache::has($cacheKey);

        SimpleSpan::pre($instrumentation, 'OutboundAuth/resolveToken', [
            'auth.token_cache_hit' => $cacheHit ? 'true' : 'false',
            'auth.token_url'       => UrlRedactor::redact($this->tokenUrl),
        ]);

        try {
            $lockLeaseSeconds = $this->calculateLockLeaseSeconds($options);
            $token            = TokenCache::remember(
                $cacheKey,
                fn (): array => $this->fetchToken($options),
                $this->fallbackTtl,
                $this->bufferSeconds,
                $lockLeaseSeconds,
                $lockLeaseSeconds,
            );
            SimpleSpan::post(['auth.resolve_status' => 'success']);
        } catch (\Throwable $e) {
            SimpleSpan::post([
                'auth.resolve_status' => 'error',
                'auth.resolve_error'  => UrlRedactor::redactInText($e->getMessage()),
            ], $e);

            throw $e;
        }

        $authValue = '' !== $this->tokenType ? $this->tokenType.' '.$token : $token;
        $request   = $request->withHeader($this->headerName, $authValue);

        foreach ($this->extraResourceHeaders as $name => $value) {
            if (!$request->hasHeader($name)) {
                $request = $request->withHeader($name, HeaderValueResolver::resolve($value, $request));
            }
        }

        return $request;
    }

    /**
     * Invalidate cached token (e.g. after target returns 401).
     */
    public function invalidateToken(): bool
    {
        $key = $this->lastCacheKey ?? $this->resolveEffectiveCacheKey();

        return TokenCache::forget($key);
    }

    /**
     * Cache key uniquely identifying this credential set.
     */
    abstract protected function getCacheKey(): string;

    /**
     * Fetch access token from remote token endpoint.
     *
     * @param array<string,mixed> $options
     *
     * @return array{token: string, expires_in: int, raw?: array<string,mixed>}
     */
    abstract protected function fetchToken(#[\SensitiveParameter] array $options = []): array;

    /**
     * Compute a conservative lock lease (in seconds) covering the worst-case token exchange duration
     * including configured request timeouts and connection retry backoff so distributed locks cannot expire mid-exchange.
     *
     * @param array<string,mixed> $runtimeOptions
     */
    protected function calculateLockLeaseSeconds(#[\SensitiveParameter] array $runtimeOptions = []): int
    {
        $globalOptions      = [];
        $globalRetryEnabled = true;
        $globalRetryOptions = [];

        try {
            $globalOptions      = (array) config('gserverlesssupport.http.options', []);
            $globalRetryEnabled = (bool) config('gserverlesssupport.http.retry.enabled', true);
            $globalRetryOptions = (array) config('gserverlesssupport.http.retry.options', []);
        } catch (\Throwable) {
            // Fall back to defaults outside a Laravel container
        }

        $timeout        = (float) ($this->tokenClientOptions['timeout'] ?? $runtimeOptions['timeout'] ?? $globalOptions['timeout'] ?? 15);
        $connectTimeout = (float) ($this->tokenClientOptions['connect_timeout'] ?? $runtimeOptions['connect_timeout'] ?? $globalOptions['connect_timeout'] ?? $globalRetryOptions['connect_timeout'] ?? 5);
        $retryEnabled   = $this->tokenClientOptions['retry_enabled']      ?? $runtimeOptions['retry_enabled'] ?? $globalRetryEnabled;
        $giveUpAfter    = $this->tokenClientOptions['give_up_after_secs'] ?? $runtimeOptions['give_up_after_secs'] ?? $globalRetryOptions['give_up_after_secs'] ?? null;
        $maxAttempts    = (int) ($this->tokenClientOptions['max_retry_attempts'] ?? $runtimeOptions['max_retry_attempts'] ?? $globalRetryOptions['max_retry_attempts'] ?? 4);

        $perAttempt = max(1.0, $timeout, $connectTimeout);

        if (false === $retryEnabled || $maxAttempts <= 0) {
            $worstCase = $perAttempt;
        } elseif (null !== $giveUpAfter && is_numeric($giveUpAfter) && (float) $giveUpAfter > 0) {
            $worstCase = (float) $giveUpAfter + $perAttempt;
        } else {
            // Bounded attempts + exponential backoff sum (2^n seconds upper bound with jitter)
            $boundedAttempts = min($maxAttempts, 6);
            $backoffBudget   = (float) ((1 << $boundedAttempts) + $boundedAttempts);
            $worstCase       = (($boundedAttempts + 1) * $perAttempt) + $backoffBudget;
        }

        return max(TokenCache::DEFAULT_LOCK_LEASE_SECONDS, (int) ceil($worstCase) + 15);
    }

    /**
     * Combine the grant's base cache key with a fingerprint of effective token client / mTLS auth options.
     *
     * @param array<string,mixed> $runtimeOptions
     */
    protected function resolveEffectiveCacheKey(#[\SensitiveParameter] array $runtimeOptions = []): string
    {
        return $this->appendEffectiveAuthIdentity($this->getCacheKey(), $runtimeOptions);
    }

    /**
     * Append effective token-client / runtime mTLS identity to a base cache key.
     *
     * @param array<string,mixed> $runtimeOptions
     */
    protected function appendEffectiveAuthIdentity(string $baseKey, #[\SensitiveParameter] array $runtimeOptions = []): string
    {
        $tokenCurl = isset($this->tokenClientOptions['curl']) && \is_array($this->tokenClientOptions['curl'])
            ? $this->tokenClientOptions['curl']
            : [];
        $runtimeCurl = isset($runtimeOptions['curl']) && \is_array($runtimeOptions['curl'])
            ? $runtimeOptions['curl']
            : [];

        $authIdentity = [
            'token_response_key'    => 'access_token' !== $this->tokenResponseKey ? $this->tokenResponseKey : null,
            'token_client_auth'     => $this->tokenClientOptions['auth']    ?? null,
            'token_client_headers'  => $this->tokenClientOptions['headers'] ?? null,
            'token_client_query'    => $this->tokenClientOptions['query']   ?? null,
            'token_client_cert'     => $this->tokenClientOptions['cert']    ?? null,
            'token_client_ssl_key'  => $this->tokenClientOptions['ssl_key'] ?? null,
            'token_client_curl'     => $tokenCurl,
            'runtime_cert'          => $runtimeOptions['cert']    ?? null,
            'runtime_ssl_key'       => $runtimeOptions['ssl_key'] ?? null,
            'runtime_curl_cert'     => \defined('CURLOPT_SSLCERT_BLOB') ? ($runtimeCurl[CURLOPT_SSLCERT_BLOB] ?? null) : null,
            'runtime_curl_key'      => \defined('CURLOPT_SSLKEY_BLOB') ? ($runtimeCurl[CURLOPT_SSLKEY_BLOB] ?? null) : null,
        ];

        $filtered = array_filter($authIdentity, static fn (mixed $v): bool => null !== $v && [] !== $v && '' !== $v);
        if (empty($filtered)) {
            return $baseKey;
        }

        $normalized = TokenCache::normalizeForKey($filtered);

        return $baseKey.'_'.hash('sha256', serialize($normalized));
    }

    /**
     * Encode OAuth 2.0 client_secret_basic credentials per RFC 6749 §2.3.1 (application/x-www-form-urlencoded before Base64).
     */
    protected function buildBasicAuthHeader(string $clientId, #[\SensitiveParameter] string $clientSecret): string
    {
        return 'Basic '.base64_encode(urlencode($clientId).':'.urlencode($clientSecret));
    }

    /**
     * Build Guzzle request options for client authentication ('client_secret_basic', 'client_secret_post', 'client_secret_json', 'client_secret_query').
     *
     * @param array<string,mixed> $params
     *
     * @return array<string,mixed>
     */
    protected function buildClientAuthRequestOptions(#[\SensitiveParameter] array $params, string $clientId, #[\SensitiveParameter] string $clientSecret, string $authMethod): array
    {
        $requestOptions = [];

        if ('client_secret_basic' === $authMethod) {
            $requestOptions['headers'] = [
                'Authorization' => $this->buildBasicAuthHeader($clientId, $clientSecret),
            ];
            $requestOptions['form_params'] = $params;
        } elseif ('client_secret_json' === $authMethod) {
            $params['client_id']     = $clientId;
            $params['client_secret'] = $clientSecret;
            $requestOptions['json']  = $params;
        } elseif ('client_secret_query' === $authMethod) {
            $params['client_id']     = $clientId;
            $params['client_secret'] = $clientSecret;
            $requestOptions['query'] = $params;
        } else {
            $params['client_id']           = $clientId;
            $params['client_secret']       = $clientSecret;
            $requestOptions['form_params'] = $params;
        }

        return $requestOptions;
    }

    /**
     * Execute HTTP token request with clean Guzzle client and standard error handling.
     *
     * @param array<string,mixed> $requestOptions
     * @param array<string,mixed> $runtimeOptions
     *
     * @return array<string,mixed>
     */
    protected function executeTokenRequest(#[\SensitiveParameter] array $requestOptions, #[\SensitiveParameter] array $runtimeOptions = []): array
    {
        $clientConfig = array_merge([
            'timeout'         => 10,
            'connect_timeout' => 5,
            'http_errors'     => true,
        ], $this->tokenClientOptions);

        if (isset($runtimeOptions['proxy']) && !isset($clientConfig['proxy'])) {
            $clientConfig['proxy'] = $runtimeOptions['proxy'];
        }

        if (isset($runtimeOptions['verify']) && !isset($clientConfig['verify'])) {
            $clientConfig['verify'] = $runtimeOptions['verify'];
        }

        if (isset($runtimeOptions['cert']) && !isset($clientConfig['cert'])) {
            $clientConfig['cert'] = $runtimeOptions['cert'];
        }

        if (isset($runtimeOptions['ssl_key']) && !isset($clientConfig['ssl_key'])) {
            $clientConfig['ssl_key'] = $runtimeOptions['ssl_key'];
        }

        if (isset($runtimeOptions['curl']) && \is_array($runtimeOptions['curl'])) {
            $clientConfig['curl'] = array_replace($runtimeOptions['curl'], $clientConfig['curl'] ?? []);
        }

        if (!empty($clientConfig['proxy']) && \is_string($clientConfig['proxy']) && !str_contains($clientConfig['proxy'], '://')) {
            $clientConfig['proxy'] = 'http://'.$clientConfig['proxy'];
        }

        $tokenPsrRequest = new Psr7Request('POST', $this->tokenUrl);

        if (!empty($clientConfig['headers']) && \is_array($clientConfig['headers'])) {
            $clientConfig['headers'] = HeaderValueResolver::resolveAll($clientConfig['headers'], $tokenPsrRequest);
        }

        if (!empty($requestOptions['headers']) && \is_array($requestOptions['headers'])) {
            $requestOptions['headers'] = HeaderValueResolver::resolveAll($requestOptions['headers'], $tokenPsrRequest);
        }

        $sanitizedTokenUrl = UrlRedactor::redact($this->tokenUrl);

        // Phase 3: Trace outbound token exchange wire request
        $instrumentation = new CachedInstrumentation('io.opentelemetry.contrib.php.guzzle');
        SimpleSpan::pre($instrumentation, 'OutboundAuth/fetchToken', [
            'auth.token_url' => $sanitizedTokenUrl,
        ]);

        try {
            $http = class_exists(Http::class) && null !== Facade::getFacadeApplication()
                ? Http::getFacadeRoot()
                : null;

            if ($http instanceof HttpClientFactory) {
                $pendingRequest = $http->withOptions(array_merge($clientConfig, [
                    '_gserverless_auth_applied' => true,
                ]));

                if (isset($requestOptions['form_params'])) {
                    $pendingRequest = $pendingRequest->asForm();
                } elseif (isset($requestOptions['json'])) {
                    $pendingRequest = $pendingRequest->asJson();
                }

                if (!empty($requestOptions['headers']) && \is_array($requestOptions['headers'])) {
                    $pendingRequest = $pendingRequest->withHeaders($requestOptions['headers']);
                    unset($requestOptions['headers']);
                }

                try {
                    $response = $pendingRequest->send('POST', $this->tokenUrl, $requestOptions);
                    if ($response->failed()) {
                        $this->handleTokenErrorResponse($response->toPsrResponse());
                    }
                    $psrResponse = $response->toPsrResponse();
                } catch (TokenExchangeException $e) {
                    throw $e;
                } catch (BadResponseException $e) {
                    $this->handleTokenErrorResponse($e->getResponse());
                } catch (LaravelRequestException $e) {
                    $this->handleTokenErrorResponse($e->response->toPsrResponse());
                } catch (\Throwable $e) {
                    $host = parse_url($this->tokenUrl, PHP_URL_HOST) ?? 'unknown-host';
                    ExceptionRedactor::redactChain($e, true);

                    throw new TokenExchangeException(
                        message: \sprintf("[%s] POST -> Connection Error\nURL: %s\nResponse summary:\n%s", $host, $sanitizedTokenUrl, UrlRedactor::redactInText($e->getMessage())),
                        code: (int) $e->getCode(),
                        previous: $e,
                        tokenEndpoint: $sanitizedTokenUrl,
                    );
                }
            } else {
                $client = new GuzzleClient(array_merge($clientConfig, [
                    '_gserverless_auth_applied' => true,
                ]));

                try {
                    $psrResponse = $client->post($this->tokenUrl, $requestOptions);
                    if ($psrResponse->getStatusCode() >= 400) {
                        $this->handleTokenErrorResponse($psrResponse);
                    }
                } catch (TokenExchangeException $e) {
                    throw $e;
                } catch (BadResponseException $e) {
                    $this->handleTokenErrorResponse($e->getResponse());
                } catch (\Throwable $e) {
                    $host = parse_url($this->tokenUrl, PHP_URL_HOST) ?? 'unknown-host';
                    ExceptionRedactor::redactChain($e, true);

                    throw new TokenExchangeException(
                        message: \sprintf("[%s] POST -> Connection Error\nURL: %s\nResponse summary:\n%s", $host, $sanitizedTokenUrl, UrlRedactor::redactInText($e->getMessage())),
                        code: (int) $e->getCode(),
                        previous: $e,
                        tokenEndpoint: $sanitizedTokenUrl,
                    );
                }
            }

            $body = (string) $psrResponse->getBody();
            $data = json_decode($body, true);

            $token = \is_array($data) ? data_get($data, $this->tokenResponseKey) : null;

            if (empty($token) || !\is_string($token)) {
                $host = parse_url($this->tokenUrl, PHP_URL_HOST) ?? 'unknown-host';

                throw new TokenExchangeException(
                    message: \sprintf("[%s] POST -> 200 OK\nURL: %s\nResponse summary:\nMissing token response key [%s]", $host, $sanitizedTokenUrl, $this->tokenResponseKey),
                    tokenEndpoint: $sanitizedTokenUrl,
                    response: $psrResponse,
                );
            }

            SimpleSpan::post([
                'auth.token_exchange'       => 'success',
                'auth.response_status_code' => (string) $psrResponse->getStatusCode(),
            ]);

            return $data;
        } catch (\Throwable $e) {
            SimpleSpan::post([
                'auth.token_exchange'       => 'error',
                'auth.token_exchange_error' => UrlRedactor::redactInText($e->getMessage()),
            ], $e);

            throw $e;
        }
    }

    /**
     * Inspect error response from token endpoint and throw typed exception.
     */
    protected function handleTokenErrorResponse(?ResponseInterface $response): never
    {
        $sanitizedTokenUrl = UrlRedactor::redact($this->tokenUrl);
        $host              = parse_url($this->tokenUrl, PHP_URL_HOST) ?? 'unknown-host';
        $status            = $response?->getStatusCode()              ?? 0;
        $reason            = $response?->getReasonPhrase()            ?? 'Error';
        $body              = $response ? (string) $response->getBody() : '';
        $data              = json_decode($body, true);

        $error       = \is_array($data) ? ($data['error'] ?? '') : '';
        $description = \is_array($data) ? ($data['error_description'] ?? '') : '';

        $firstLine = \sprintf('[%s] POST -> %d %s', $host, $status, $reason);
        $urlLine   = \sprintf('URL: %s', $sanitizedTokenUrl);

        if ('' !== $description) {
            $summary = UrlRedactor::redactInText($description);
        } elseif ('' !== $error) {
            $summary = UrlRedactor::redactInText($error);
        } elseif (null !== $response) {
            $summary = ExceptionRedactor::summarizeBody($response) ?? 'No response body';
        } else {
            $summary = 'No response body';
        }

        $message = \sprintf("%s\n%s\nResponse summary:\n%s", $firstLine, $urlLine, $summary);

        if (401 === $status || 'invalid_client' === $error) {
            throw new InvalidClientCredentialsException(
                message: $message,
                code: $status,
                tokenEndpoint: $sanitizedTokenUrl,
                response: $response,
            );
        }

        throw new TokenExchangeException(
            message: $message,
            code: $status,
            tokenEndpoint: $sanitizedTokenUrl,
            response: $response,
        );
    }
}
