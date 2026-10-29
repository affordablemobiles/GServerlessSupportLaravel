<?php

declare(strict_types=1);

namespace AffordableMobiles\GServerlessSupportLaravel\Auth\Token\Middleware;

use AffordableMobiles\GServerlessSupportLaravel\Auth\Contracts\RequestAuthenticatorInterface;
use AffordableMobiles\GServerlessSupportLaravel\Auth\Exception\OutboundAuthenticationException;
use AffordableMobiles\GServerlessSupportLaravel\Auth\Outbound\AbstractOAuth2Authenticator;
use AffordableMobiles\GServerlessSupportLaravel\Auth\Outbound\ChainAuthenticator;
use AffordableMobiles\GServerlessSupportLaravel\Auth\Outbound\GoogleOAuth2Authenticator;
use AffordableMobiles\GServerlessSupportLaravel\Auth\Outbound\GoogleOidcAuthenticator;
use AffordableMobiles\GServerlessSupportLaravel\Auth\Outbound\WsTrustAuthenticator;
use AffordableMobiles\GServerlessSupportLaravel\Auth\OutboundAuth;
use AffordableMobiles\GServerlessSupportLaravel\Auth\Token\OAuth2;
use AffordableMobiles\GServerlessSupportLaravel\Auth\Token\OIDC;
use AffordableMobiles\GServerlessSupportLaravel\Integration\HttpClient\Listeners\OutboundHttpTelemetryListener;
use AffordableMobiles\GServerlessSupportLaravel\Integration\HttpClient\Support\CertificateMaterializer;
use AffordableMobiles\GServerlessSupportLaravel\Integration\HttpClient\Support\UriMatcher;
use AffordableMobiles\GServerlessSupportLaravel\Trace\Instrumentation\SimpleSpan;
use GuzzleHttp\Exception\BadResponseException;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\UriResolver;
use GuzzleHttp\Psr7\Utils;
use OpenTelemetry\API\Instrumentation\CachedInstrumentation;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\UriInterface;

/**
 * AuthTokenMiddleware is a Guzzle Middleware that adds outbound authentication
 * to requests, supporting Google IAP/OIDC, Google OAuth2, OAuth 2.0 (RFC 6749 / RFC 7523),
 * OAuth 1.0a TBA (RFC 5849), WS-Trust, and custom API keys.
 */
class AuthTokenMiddleware
{
    /**
     * Maps PSR-7 ResponseInterface instances to the final mutated PSR-7 RequestInterface.
     *
     * @var null|\WeakMap<ResponseInterface,RequestInterface>
     */
    private static ?\WeakMap $sentRequests = null;

    /**
     * Tracks initial PSR-7 RequestInterface instances that are eligible for single-retry on 401.
     *
     * @var null|\WeakMap<RequestInterface,bool>
     */
    private static ?\WeakMap $retryableRequests = null;

    /**
     * Tracks initial 401/500 PSR-7 ResponseInterface instances that are being retried.
     *
     * @var null|\WeakMap<ResponseInterface,bool>
     */
    private static ?\WeakMap $retriedResponses = null;

    /**
     * Binds explicit outbound_auth scope tokens/objects to their initial request origin (scheme://host:port)
     * so cross-origin redirects never re-inject explicit credentials.
     *
     * @var null|\WeakMap<object,array{origin: string, headers: array<int,string>}>
     */
    private static ?\WeakMap $boundAuthOrigins = null;

    /**
     * Tracks cross-origin redirect target origins seen on 3xx responses.
     *
     * @var array<string,array<int,string>>
     */
    private static array $pendingCrossOriginRedirectHeaders = [];

    /**
     * @var null|callable
     */
    private $audienceSource;

    /**
     * @var null|callable
     */
    private $tokenTypeSource;

    /**
     * @var array<string,mixed>
     */
    private array $audienceMap = [];

    /**
     * @param null|callable       $audienceSource  (optional) callable to return target_audience for OIDC
     * @param null|callable       $tokenTypeSource (optional) callable to return token_type
     * @param array<string,mixed> $audienceMap     (optional) full audience / outbound auth mapping array
     */
    public function __construct(
        ?callable $audienceSource = null,
        ?callable $tokenTypeSource = null,
        array $audienceMap = [],
    ) {
        $this->audienceSource  = $audienceSource;
        $this->tokenTypeSource = $tokenTypeSource;
        $this->audienceMap     = $audienceMap;
    }

    /**
     * @return \Closure
     */
    public function __invoke(callable $handler)
    {\n        $instrumentation = new CachedInstrumentation('io.opentelemetry.contrib.php.guzzle');

        return function (RequestInterface $request, array $options) use ($handler, $instrumentation) {
            // Prevent duplicate authentication middleware instances from executing on the same request
            if (!empty($options['_gserverless_auth_applied'])) {
                return $handler($request, $options);
            }
            $options['_gserverless_auth_applied'] = true;

            $currentOrigin = self::resolveOrigin($request->getUri());

            // Check if this request is a cross-origin redirect and strip any explicit outbound_auth / leaked auth headers
            if ($this->isCrossOriginRedirect($request, $options, $currentOrigin)) {
                $request = $this->stripCrossOriginAuth($request, $options, $currentOrigin);
            }

            // Ensure non-seekable request bodies are converted into seekable streams so they can be replayed on 401 retry
            if (!$request->getBody()->isSeekable()) {
                $buffered = (string) $request->getBody();
                $request  = $request->withBody(Utils::streamFor($buffered));
            }

            $initialRequest = $request;
            $headersBefore  = array_keys(array_change_key_case($request->getHeaders(), CASE_LOWER));

            try {
                $authenticator = $this->resolveAuthenticator($request, $options);

                if (null !== $authenticator) {
                    // Phase 3: Trace high-level outbound authentication execution with sub-spans
                    SimpleSpan::pre($instrumentation, 'OutboundAuth/authenticate', [
                        'auth.driver' => $authenticator::class,
                        'auth.target_uri' => (string) $request->getUri()->withQuery(''),
                    ]);
                    try {
                        $request = $authenticator->authenticate($request, $options);
                        $request = $this->synchronizeRequestBody($request);
                        SimpleSpan::post(['auth.status' => 'success']);
                    } catch (\Throwable $e) {
                        SimpleSpan::post([
                            'auth.status' => 'error',
                            'auth.error' => $e->getMessage(),
                        ]);
                        throw $e;
                    }
                }
            } catch (OutboundAuthenticationException $e) {
                if (config('gserverlesssupport.http-client.telemetry.enabled', true)) {
                    $cause = $e->getPrevious();
                    if (null === $cause || !OutboundHttpTelemetryListener::wasReported($cause)) {
                        OutboundHttpTelemetryListener::markReported($e);
                        report($e);
                    }
                }

                throw $e;
            }

            $headersAfter    = array_keys(array_change_key_case($request->getHeaders(), CASE_LOWER));
            $injectedHeaders = array_values(array_diff($headersAfter, $headersBefore));
            $this->recordInitialAuthOrigin($options, $currentOrigin, $injectedHeaders);

            // Handle automatic single re-auth retry on 401 Unauthorized for cached OAuth2 / WS-Trust tokens
            $canRetry = empty($options['_auth_retried']) && (\
                $authenticator instanceof AbstractOAuth2Authenticator\
                || $authenticator instanceof WsTrustAuthenticator\
                || ($authenticator instanceof ChainAuthenticator && $authenticator->hasOAuth2Authenticator())\
            );

            if ($canRetry) {
                self::markRetryableRequest($request);
            }

            /** @var PromiseInterface $promise */
            $promise = $handler($request, $options);

            if ($canRetry && null !== $authenticator) {
                return $promise->then(
                    function (ResponseInterface $response) use ($handler, $initialRequest, $request, $options, $authenticator, $currentOrigin, $injectedHeaders, $instrumentation) {
                        self::unmarkRetryableRequest($request);
                        self::recordSentRequest($response, $request);
                        $this->inspectRedirectResponse($request, $response, $currentOrigin, $injectedHeaders);

                        if ($this->shouldRetryAuthResponse($response, $authenticator)) {
                            self::markResponseRetried($response);

                            SimpleSpan::pre($instrumentation, 'OutboundAuth/reauthenticate_retry', [
                                'auth.driver' => $authenticator::class,
                                'auth.response_status_code' => $response->getStatusCode(),
                            ]);
                            try {
                                $retryPromise = $this->retryWithFreshToken($handler, $initialRequest, $options, $authenticator);
                                SimpleSpan::post(['auth.retry_triggered' => 'true']);
                                return $retryPromise;
                            } catch (\Throwable $e) {
                                SimpleSpan::post([
                                    'auth.retry_triggered' => 'true',
                                    'auth.retry_error' => $e->getMessage(),
                                ]);
                                throw $e;
                            }
                        }

                        return $response;
                    },
                    function (\Throwable $reason) use ($handler, $initialRequest, $request, $options, $authenticator, $instrumentation) {
                        self::unmarkRetryableRequest($request);

                        if ($reason instanceof BadResponseException) {
                            $errResponse = $reason->getResponse();
                            self::recordSentRequest($errResponse, $request);

                            if ($this->shouldRetryAuthResponse($errResponse, $authenticator)) {
                                self::markResponseRetried($errResponse);

                                SimpleSpan::pre($instrumentation, 'OutboundAuth/reauthenticate_retry', [
                                    'auth.driver' => $authenticator::class,
                                    'auth.response_status_code' => $errResponse->getStatusCode(),
                                ]);
                                try {
                                    $retryPromise = $this->retryWithFreshToken($handler, $initialRequest, $options, $authenticator);
                                    SimpleSpan::post(['auth.retry_triggered' => 'true']);
                                    return $retryPromise;
                                } catch (\Throwable $e) {
                                    SimpleSpan::post([
                                        'auth.retry_triggered' => 'true',
                                        'auth.retry_error' => $e->getMessage(),
                                    ]);
                                    throw $e;
                                }
                            }
                        }

                        throw $reason;
                    }
                );
            }

            return $promise->then(
                function (ResponseInterface $response) use ($request, $currentOrigin, $injectedHeaders): ResponseInterface {
                    self::recordSentRequest($response, $request);
                    $this->inspectRedirectResponse($request, $response, $currentOrigin, $injectedHeaders);

                    return $response;
                }
            );
        };
    }

    /**
     * Retrieve the final mutated PSR-7 RequestInterface that produced the given ResponseInterface.
     */
    public static function getSentRequest(ResponseInterface $response): ?RequestInterface
    {
        if (null === self::$sentRequests || !isset(self::$sentRequests[$response])) {
            return null;
        }

        return self::$sentRequests[$response];
    }

    /**
     * Record the final mutated PSR-7 RequestInterface for a given ResponseInterface.
     */
    public static function recordSentRequest(ResponseInterface $response, RequestInterface $request): void
    {
        self::$sentRequests ??= new \WeakMap();
        self::$sentRequests[$response] = $request;
    }

    /**
     * Check whether a specific PSR-7 ResponseInterface was already intercepted and retried by AuthTokenMiddleware.
     */
    public static function isResponseRetried(?ResponseInterface $response): bool
    {
        return null !== $response && null !== self::$retriedResponses && isset(self::$retriedResponses[$response]);
    }

    /**
     * Check whether a 401 response corresponds to an initial pre-retry attempt that AuthTokenMiddleware will retry.
     */
    public static function isInitialRetryableAttempt(?RequestInterface $request, ?ResponseInterface $response = null): bool
    {
        if (self::isResponseRetried($response)) {
            return true;
        }

        if (null !== $request && null !== self::$retryableRequests && isset(self::$retryableRequests[$request])) {
            return true;
        }

        return false;
    }

    /**
     * Factory creating a configured AuthTokenMiddleware instance from configuration.
     *
     * @param array<string,mixed> $audienceMap
     */
    public static function factory(array $audienceMap = []): self
    {
        if (empty($audienceMap)) {
            try {
                $location    = config('gserverlesssupport.auth.middleware.audience_map_location', 'auth.middleware.audience');
                $audienceMap = (array) config($location, []);
            } catch (\Throwable) {
                $audienceMap = [];
            }
        }

        $audienceSource = static function (UriInterface $request_uri) use ($audienceMap) {
            $matched = self::dereferenceConfigPointer(UriMatcher::match($audienceMap, $request_uri));

            if (\is_array($matched)) {
                $matchedAudience = $matched['audience'] ?? $matched['target_audience'] ?? null;
                if (null !== $matchedAudience) {
                    return $matchedAudience;
                }
            } elseif (\is_string($matched) && '' !== $matched) {
                return $matched;
            }

            if (self::isCloudFunction($request_uri)) {
                return \sprintf(
                    '%s://%s%s',
                    $request_uri->getScheme(),
                    $request_uri->getHost(),
                    $request_uri->getPath(),
                );
            }

            return null;
        };

        $tokenTypeSource = static function (UriInterface $request_uri) use ($audienceMap) {
            $matched = self::dereferenceConfigPointer(UriMatcher::match($audienceMap, $request_uri));

            if (\is_array($matched)) {
                if (isset($matched['token_type'])) {
                    return $matched['token_type'];
                }

                $matchedAudience = $matched['audience'] ?? $matched['target_audience'] ?? null;
                if ('oauth2' === $matchedAudience) {
                    return 'oauth2';
                }

                return null !== $matchedAudience ? 'oidc' : false;
            }

            if ('oauth2' === $matched) {
                return 'oauth2';
            }

            if (\is_string($matched) && '' !== $matched) {
                return 'oidc';
            }

            if (self::isCloudFunction($request_uri)) {
                return 'oidc';
            }

            return false;
        };

        return new static($audienceSource, $tokenTypeSource, $audienceMap);
    }

    protected static function markRetryableRequest(RequestInterface $request): void
    {
        self::$retryableRequests ??= new \WeakMap();
        self::$retryableRequests[$request] = true;
    }

    protected static function unmarkRetryableRequest(RequestInterface $request): void
    {
        if (null !== self::$retryableRequests) {
            unset(self::$retryableRequests[$request]);
        }
    }

    protected static function markResponseRetried(ResponseInterface $response): void
    {
        self::$retriedResponses ??= new \WeakMap();
        self::$retriedResponses[$response] = true;
    }

    /**
     * Normalize a URI into its RFC 6454 origin (scheme://host:port).
     */
    protected static function resolveOrigin(UriInterface $uri): string
    {
        $scheme = strtolower($uri->getScheme() ?: 'https');\n        $host   = strtolower($uri->getHost());\n        $port   = $uri->getPort() ?? ('http' === $scheme ? 80 : 443);\n\n        return \sprintf('%s://%s:%d', $scheme, $host, $port);\n    }\n\n    /**\n     * Dereference 'config:...' string pointers before inspecting transport/auth arrays.\n     */\n    protected static function dereferenceConfigPointer(mixed $value): mixed\n    {\n        $depth = 0;\n        while (\is_string($value) && str_starts_with($value, 'config:') && $depth < 5) {\n            ++$depth;\n\n            try {\n                $value = config(substr($value, 7));\n            } catch (\\Throwable) {\n                return null;\n            }\n        }\n\n        return $value;\n    }\n\n    /**\n     * Does the URL belong to Google Cloud Functions (GCF)?\n     */\n    protected static function isCloudFunction(UriInterface $request_uri): bool\n    {\n        return str_ends_with($request_uri->getHost(), '.cloudfunctions.net');\n    }\n\n    /**\n     * Record the initial request origin and injected header names for explicit outbound_auth.\n     *\n     * @param array<string,mixed> $options\n     * @param array<int,string>   $injectedHeaders\n     */\n    protected function recordInitialAuthOrigin(array $options, string $origin, array $injectedHeaders): void\n    {\n        $scopeToken = $options['_outbound_auth_scope_token'] ?? null;\n        if (!\is_object($scopeToken) && isset($options['outbound_auth']) && \is_object($options['outbound_auth'])) {\n            $scopeToken = $options['outbound_auth'];\n        }\n\n        if (\is_object($scopeToken)) {\n            self::$boundAuthOrigins ??= new \WeakMap();\n            if (!isset(self::$boundAuthOrigins[$scopeToken])) {\n                self::$boundAuthOrigins[$scopeToken] = [\n                    'origin'  => $origin,\n                    'headers' => $injectedHeaders,\n                ];\n            }\n        }\n    }\n\n    /**\n     * Inspect 3xx redirect responses and record cross-origin target origins so RedirectMiddleware hops strip explicit auth.\n     *\n     * @param array<int,string> $injectedHeaders\n     */\n    protected function inspectRedirectResponse(\n        RequestInterface $request,\n        ResponseInterface $response,\n        string $currentOrigin,\n        array $injectedHeaders,\n    ): void {\n        $status = $response->getStatusCode();\n        if ($status < 300 || $status >= 400 || !$response->hasHeader('Location')) {\n            return;\n        }\n\n        try {\n            $locationUri  = Utils::uriFor($response->getHeaderLine('Location'));\n            $resolvedUri  = UriResolver::resolve($request->getUri(), $locationUri);\n            $targetOrigin = self::resolveOrigin($resolvedUri);\n\n            if ($targetOrigin !== $currentOrigin) {\n                self::$pendingCrossOriginRedirectHeaders[$targetOrigin] = array_values(array_unique(array_merge(\n                    self::$pendingCrossOriginRedirectHeaders[$targetOrigin] ?? [],\n                    $injectedHeaders,\n                    ['authorization', 'x-api-key', 'x-wsse', 'x-signature']\n                )));\n            }\n        } catch (\\Throwable) {\n            // Ignore malformed Location header\n        }\n    }\n\n    /**\n     * Determine whether the current request is a cross-origin redirect hop from an earlier authenticated request.\n     *\n     * @param array<string,mixed> $options\n     */\n    protected function isCrossOriginRedirect(RequestInterface $request, array $options, string $currentOrigin): bool\n    {\n        if (isset(self::$pendingCrossOriginRedirectHeaders[$currentOrigin])) {\n            return true;\n        }\n\n        $scopeToken = $options['_outbound_auth_scope_token'] ?? null;\n        if (\is_object($scopeToken) && null !== self::$boundAuthOrigins && isset(self::$boundAuthOrigins[$scopeToken])) {\n            return self::$boundAuthOrigins[$scopeToken]['origin'] !== $currentOrigin;\n        }\n\n        return false;\n    }\n\n    /**\n     * Strip explicit authentication options, mTLS credentials, and injected auth headers on cross-origin redirects.\n     *\n     * @param array<string,mixed> $options\n     */\n    protected function stripCrossOriginAuth(RequestInterface $request, array &$options, string $currentOrigin): RequestInterface\n    {\n        $headersToStrip = self::$pendingCrossOriginRedirectHeaders[$currentOrigin] ?? [\n            'authorization',\n            'x-api-key',\n            'x-wsse',\n            'x-signature',\n        ];\n        unset(self::$pendingCrossOriginRedirectHeaders[$currentOrigin]);\n\n        $scopeToken = $options['_outbound_auth_scope_token'] ?? null;\n        if (\is_object($scopeToken) && null !== self::$boundAuthOrigins && isset(self::$boundAuthOrigins[$scopeToken])) {\n            $headersToStrip = array_values(array_unique(array_merge(\n                $headersToStrip,\n                self::$boundAuthOrigins[$scopeToken]['headers']\n            )));\n        }\n\n        foreach ($headersToStrip as $headerName) {\n            if ($request->hasHeader($headerName)) {\n                $request = $request->withoutHeader($headerName);\n            }\n        }\n\n        unset($options['outbound_auth'], $options['auth'], $options['cert'], $options['ssl_key']);\n        if (isset($options['curl']) && \is_array($options['curl'])) {\n            if (\defined('CURLOPT_SSLCERT_BLOB')) {\n                unset($options['curl'][CURLOPT_SSLCERT_BLOB]);\n            }\n            if (\defined('CURLOPT_SSLKEY_BLOB')) {\n                unset($options['curl'][CURLOPT_SSLKEY_BLOB]);\n            }\n        }\n\n        return $request;\n    }\n\n    protected function shouldRetryAuthResponse(ResponseInterface $response, RequestAuthenticatorInterface $authenticator): bool\n    {\n        $status = $response->getStatusCode();\n\n        if (401 === $status) {\n            return true;\n        }\n\n        $isWsTrust = $authenticator instanceof WsTrustAuthenticator\n            || ($authenticator instanceof ChainAuthenticator && $authenticator->hasWsTrustAuthenticator());\n\n        if (500 === $status && $isWsTrust) {\n            $bodyStream = $response->getBody();\n            $body       = (string) $bodyStream;\n            if ($bodyStream->isSeekable()) {\n                $bodyStream->rewind();\n            }\n\n            if (str_contains($body, 'FailedAuthentication') || str_contains($body, 'ExpiredSecurityToken') || str_contains($body, 'InvalidSecurityToken')) {\n                return true;\n            }\n        }\n\n        return false;\n    }\n\n    /**\n     * Resolve the appropriate authenticator for the outbound request,\n     * and apply any matched transport options (proxy, verify, mTLS).\n     *\n     * @param array<string,mixed> $options\n     */\n    protected function resolveAuthenticator(RequestInterface $request, array &$options): ?RequestAuthenticatorInterface\n    {\n        $hasOutboundAuth = \array_key_exists('outbound_auth', $options) && null !== $options['outbound_auth'];\n        $auth            = $hasOutboundAuth ? $options['outbound_auth'] : ($options['auth'] ?? 'google_dynamic');\n\n        // Leave positional Guzzle auth tuples (e.g. ['username', 'password'] from Http::withBasicAuth()) to Guzzle\n        if (!$hasOutboundAuth && \is_array($auth) && array_is_list($auth)) {\n            return null;\n        }\n\n        $auth = self::dereferenceConfigPointer($auth);\n\n        // 1. Explicit RequestAuthenticatorInterface passed in options\n        if ($auth instanceof RequestAuthenticatorInterface) {\n            return $auth;\n        }\n\n        // 2. Explicit associative config array passed in options\n        if (\is_array($auth)) {\n            $this->applyTransportOptions($auth, $options);\n\n            return OutboundAuth::fromConfig($auth);\n        }\n\n        // 3. Explicit named driver strings\n        if ('google_oidc' === $auth) {\n            $audience = $this->fetchOIDCTargetAudience($request->getUri());\n\n            return '' !== $audience ? new GoogleOidcAuthenticator($audience) : null;\n        }\n\n        if ('google_oauth2' === $auth) {\n            return new GoogleOAuth2Authenticator();\n        }\n\n        // 4. Default dynamic resolution via request map, audience map & UriMatcher\n        if ('google_dynamic' === $auth) {\n            $requestMap = OutboundAuth::getRequestMap();\n            if (!empty($requestMap)) {\n                $matched = self::dereferenceConfigPointer(UriMatcher::match($requestMap, $request->getUri()));\n                if (null !== $matched) {\n                    if (\is_array($matched)) {\n                        $this->applyTransportOptions($matched, $options);\n                    }\n\n                    return OutboundAuth::fromConfig($matched);\n                }\n            }\n\n            $matched = self::dereferenceConfigPointer(UriMatcher::match($this->audienceMap, $request->getUri()));\n\n            if (null !== $matched) {\n                if (\is_array($matched)) {\n                    $this->applyTransportOptions($matched, $options);\n                }\n\n                return OutboundAuth::fromConfig($matched);\n            }\n\n            if (null !== $this->tokenTypeSource && null !== $this->audienceSource) {\n                $token = $this->fetchDynamicToken($request->getUri());\n                if (!empty($token)) {\n                    return new class($token) implements RequestAuthenticatorInterface {\n                        public function __construct(protected readonly string $token) {}\n\n                        public function authenticate(RequestInterface $request, array &$options = []): RequestInterface\n                        {\n                            return $request->withHeader('authorization', 'Bearer '.$this->token);\n                        }\n                    };\n                }\n            }\n\n            if (self::isCloudFunction($request->getUri())) {\n                $audience = \sprintf(\n                    '%s://%s%s',\n                    $request->getUri()->getScheme(),\n                    $request->getUri()->getHost(),\n                    $request->getUri()->getPath(),\n                );\n\n                return new GoogleOidcAuthenticator($audience);\n            }\n        }\n\n        return null;\n    }\n\n    /**\n     * Apply transport options (proxy, verify, resolve, mTLS cert & key) from matched host configuration.\n     *\n     * @param array<string,mixed> $config\n     * @param array<string,mixed> $options\n     */\n    protected function applyTransportOptions(array $config, array &$options): void\n    {\n        if (!isset($options['proxy']) && !empty($config['proxy'])) {\n            $proxy = (string) $config['proxy'];\n            if (!str_contains($proxy, '://')) {\n                $proxy = 'http://'.$proxy;\n            }\n            $options['proxy'] = $proxy;\n        }\n\n        if ((!isset($options['verify']) || true === $options['verify']) && isset($config['verify'])) {\n            $options['verify'] = $config['verify'];\n        }\n\n        if (!empty($config['resolve'])) {\n            $curlResolve = \defined('CURLOPT_RESOLVE') ? CURLOPT_RESOLVE : 10203;\n            $options['curl'] ??= [];\n            $options['curl'][$curlResolve] = array_values(array_unique(array_merge(\n                (array) ($options['curl'][$curlResolve] ?? []),\n                (array) $config['resolve']\n            )));\n        }\n\n        $mtls = $config['mtls'] ?? $config;\n\n        if (!empty($mtls['cert'])) {\n            $inMemory = (bool) ($mtls['in_memory'] ?? true);\n            CertificateMaterializer::bindToRequestOptions(\n                $options,\n                $mtls['cert'],\n                $mtls['key']           ?? $mtls['ssl_key'] ?? null,\n                $mtls['cert_password'] ?? $mtls['passphrase'] ?? null,\n                $mtls['key_password']  ?? null,\n                $inMemory,\n            );\n        }\n    }\n\n    /**\n     * Invalidate cached token and retry request once.\n     *\n     * @param array<string,mixed> $options\n     */\n    protected function retryWithFreshToken(\n        callable $handler,\n        RequestInterface $request,\n        array $options,\n        AbstractOAuth2Authenticator|ChainAuthenticator|WsTrustAuthenticator $authenticator,\n    ): PromiseInterface {\n        if ($authenticator instanceof WsTrustAuthenticator || $authenticator instanceof ChainAuthenticator) {\n            $authenticator->invalidateToken($request);\n        } else {\n            $authenticator->invalidateToken();\n        }\n\n        $retryOptions                  = $options;\n        $retryOptions['_auth_retried'] = true;\n\n        if ($request->getBody()->isSeekable()) {\n            $request->getBody()->rewind();\n        }\n\n        try {\n            $freshRequest = $authenticator->authenticate($request, $retryOptions);\n            $freshRequest = $this->synchronizeRequestBody($freshRequest);\n        } catch (OutboundAuthenticationException $e) {\n            if (config('gserverlesssupport.http-client.telemetry.enabled', true)) {\n                $cause = $e->getPrevious();\n                if (null === $cause || !OutboundHttpTelemetryListener::wasReported($cause)) {\n                    OutboundHttpTelemetryListener::markReported($e);\n                    report($e);\n                }\n            }\n\n            throw $e;\n        }\n\n        /** @var PromiseInterface $retryPromise */\n        $retryPromise = $handler($freshRequest, $retryOptions);\n\n        return $retryPromise->then(\n            static function (ResponseInterface $response) use ($freshRequest): ResponseInterface {\n                self::recordSentRequest($response, $freshRequest);\n\n                return $response;\n            }\n        );\n    }\n\n    /**\n     * Ensure request body stream pointer is rewound and Content-Length header matches actual body size.\n     */\n    protected function synchronizeRequestBody(RequestInterface $request): RequestInterface\n    {\n        $body = $request->getBody();\n\n        if ($body->isSeekable() && $body->tell() > 0) {\n            $body->rewind();\n        }\n\n        $size = $body->getSize();\n        if (null !== $size && $request->hasHeader('Content-Length')) {\n            $currentLength = $request->getHeaderLine('Content-Length');\n            if ((string) $size !== $currentLength) {\n                $request = $request->withHeader('Content-Length', (string) $size);\n            }\n        }\n\n        return $request;\n    }\n\n    /**\n     * Call dynamic handler to fetch legacy token.\n     */\n    protected function fetchDynamicToken(UriInterface $request_uri): ?string\n    {\n        if (null === $this->tokenTypeSource) {\n            return null;\n        }\n\n        $tokenType = \call_user_func($this->tokenTypeSource, $request_uri);\n\n        return match ($tokenType) {\n            'oidc'   => $this->fetchOIDCToken($request_uri),\n            'oauth2' => $this->fetchOAuth2Token($request_uri),\n            default  => null,\n        };\n    }\n\n    /**\n     * Call OIDC handler to fetch token.\n     */\n    protected function fetchOIDCToken(UriInterface $request_uri): string\n    {\n        $targetAudience = $this->fetchOIDCTargetAudience($request_uri);\n\n        return OIDC::fetchToken($targetAudience);\n    }\n\n    /**\n     * Resolve target audience string for URI.\n     */\n    protected function fetchOIDCTargetAudience(UriInterface $request_uri): string\n    {\n        if (null !== $this->audienceSource) {\n            return (string) \call_user_func($this->audienceSource, $request_uri);\n        }\n\n        return '';\n    }\n\n    /**\n     * Call OAuth2 handler to fetch token.\n     */\n    protected function fetchOAuth2Token(UriInterface $request_uri): string\n    {\n        return OAuth2::fetchToken();\n    }\n}\n", "file_path": "src/AffordableMobiles/GServerlessSupportLaravel/Auth/Token/Middleware/AuthTokenMiddleware.php"}
\n