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
use AffordableMobiles\GServerlessSupportLaravel\Integration\HttpClient\Exceptions\UpstreamHttpException;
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
     * Binds per-request scope tokens/objects to their initial request origin (scheme://host:port)
     * and any cross-origin redirect target origins seen on 3xx responses, so cross-origin redirects
     * never re-inject credentials and unfollowed 3xx responses never leak state to unrelated requests.
     *
     * @var null|\WeakMap<object,array{origin: string, headers: array<int,string>, redirect_targets?: array<string,array<int,string>>}>
     */
    private static ?\WeakMap $boundAuthOrigins = null;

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
    {
        $instrumentation = new CachedInstrumentation('io.opentelemetry.contrib.php.guzzle');

        return function (RequestInterface $request, array $options) use ($handler, $instrumentation) {
            // Prevent duplicate authentication middleware instances from executing on the same request
            if (!empty($options['_gserverless_auth_applied'])) {
                return $handler($request, $options);
            }
            $options['_gserverless_auth_applied'] = true;

            // Ensure every request lifecycle has an isolated scope token object carried across RedirectMiddleware hops
            if (!isset($options['_outbound_auth_scope_token']) || !\is_object($options['_outbound_auth_scope_token'])) {
                $options['_outbound_auth_scope_token'] = isset($options['outbound_auth']) && \is_object($options['outbound_auth'])
                    ? $options['outbound_auth']
                    : new \stdClass();
            }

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
                        'auth.driver'     => $authenticator::class,
                        'auth.target_uri' => (string) $request->getUri()->withQuery(''),
                    ]);

                    try {
                        $request = $authenticator->authenticate($request, $options);
                        $request = $this->synchronizeRequestBody($request);
                        SimpleSpan::post(['auth.status' => 'success']);
                    } catch (\Throwable $e) {
                        SimpleSpan::post([
                            'auth.status' => 'error',
                            'auth.error'  => UpstreamHttpException::sanitizeTextUrls($e->getMessage()),
                        ], $e);

                        throw $e;
                    }
                }
            } catch (OutboundAuthenticationException $e) {
                if (config('gserverlesssupport.http-client.telemetry.enabled', true)) {
                    $cause = $e->getPrevious();
                    if (!OutboundHttpTelemetryListener::wasReported($e) && (null === $cause || !OutboundHttpTelemetryListener::wasReported($cause))) {
                        OutboundHttpTelemetryListener::markReported($e);
                        report($e);
                    }
                }

                throw $e;
            }

            $headersAfter    = array_keys(array_change_key_case($request->getHeaders(), CASE_LOWER));
            $injectedHeaders = array_values(array_diff($headersAfter, $headersBefore));
            $this->recordInitialAuthOrigin($options, $currentOrigin, $injectedHeaders);

            // Handle automatic single re-auth retry on 401 Unauthorized for cached OAuth2 / OIDC / WS-Trust tokens
            $canRetry = empty($options['_auth_retried']) && (
                $authenticator instanceof AbstractOAuth2Authenticator
                || $authenticator instanceof WsTrustAuthenticator
                || $authenticator instanceof GoogleOidcAuthenticator
                || $authenticator instanceof GoogleOAuth2Authenticator
                || ($authenticator instanceof ChainAuthenticator && $authenticator->hasOAuth2Authenticator())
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
                        $this->inspectRedirectResponse($request, $response, $options, $currentOrigin, $injectedHeaders);

                        if ($this->shouldRetryAuthResponse($response, $authenticator)) {
                            self::markResponseRetried($response);

                            SimpleSpan::pre($instrumentation, 'OutboundAuth/reauthenticate_retry', [
                                'auth.driver'               => $authenticator::class,
                                'auth.response_status_code' => (string) $response->getStatusCode(),
                            ]);

                            try {
                                $retryPromise = $this->retryWithFreshToken($handler, $initialRequest, $options, $authenticator);
                                SimpleSpan::post(['auth.retry_triggered' => 'true']);

                                return $retryPromise;
                            } catch (\Throwable $e) {
                                SimpleSpan::post([
                                    'auth.retry_triggered' => 'true',
                                    'auth.retry_error'     => UpstreamHttpException::sanitizeTextUrls($e->getMessage()),
                                ], $e);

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
                                    'auth.driver'               => $authenticator::class,
                                    'auth.response_status_code' => (string) $errResponse->getStatusCode(),
                                ]);

                                try {
                                    $retryPromise = $this->retryWithFreshToken($handler, $initialRequest, $options, $authenticator);
                                    SimpleSpan::post(['auth.retry_triggered' => 'true']);

                                    return $retryPromise;
                                } catch (\Throwable $e) {
                                    SimpleSpan::post([
                                        'auth.retry_triggered' => 'true',
                                        'auth.retry_error'     => UpstreamHttpException::sanitizeTextUrls($e->getMessage()),
                                    ], $e);

                                    throw $e;
                                }
                            }
                        }

                        throw $reason;
                    }
                );
            }

            return $promise->then(
                function (ResponseInterface $response) use ($request, $options, $currentOrigin, $injectedHeaders): ResponseInterface {
                    self::recordSentRequest($response, $request);
                    $this->inspectRedirectResponse($request, $response, $options, $currentOrigin, $injectedHeaders);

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
        $scheme = strtolower($uri->getScheme() ?: 'https');
        $host   = strtolower($uri->getHost());
        $port   = $uri->getPort() ?? ('http' === $scheme ? 80 : 443);

        return \sprintf('%s://%s:%d', $scheme, $host, $port);
    }

    /**
     * Dereference 'config:...' string pointers before inspecting transport/auth arrays.
     */
    protected static function dereferenceConfigPointer(mixed $value): mixed
    {
        $depth = 0;
        while (\is_string($value) && str_starts_with($value, 'config:') && $depth < 5) {
            ++$depth;

            try {
                $value = config(substr($value, 7));
            } catch (\Throwable) {
                return null;
            }
        }

        return $value;
    }

    /**
     * Does the URL belong to Google Cloud Functions (GCF)?
     */
    protected static function isCloudFunction(UriInterface $request_uri): bool
    {
        return str_ends_with($request_uri->getHost(), '.cloudfunctions.net');
    }

    /**
     * Record the initial request origin and injected header names for the request scope token.
     *
     * @param array<string,mixed> $options
     * @param array<int,string>   $injectedHeaders
     */
    protected function recordInitialAuthOrigin(array $options, string $origin, array $injectedHeaders): void
    {
        $scopeToken = $options['_outbound_auth_scope_token'] ?? null;
        if (!\is_object($scopeToken) && isset($options['outbound_auth']) && \is_object($options['outbound_auth'])) {
            $scopeToken = $options['outbound_auth'];
        }

        if (\is_object($scopeToken)) {
            self::$boundAuthOrigins ??= new \WeakMap();
            if (!isset(self::$boundAuthOrigins[$scopeToken])) {
                self::$boundAuthOrigins[$scopeToken] = [
                    'origin'           => $origin,
                    'headers'          => $injectedHeaders,
                    'redirect_targets' => [],
                ];
            }
        }
    }

    /**
     * Inspect 3xx redirect responses and record cross-origin target origins inside the request-scoped WeakMap
     * so RedirectMiddleware hops strip explicit auth without polluting process-wide static state.
     *
     * @param array<string,mixed> $options
     * @param array<int,string>   $injectedHeaders
     */
    protected function inspectRedirectResponse(
        RequestInterface $request,
        ResponseInterface $response,
        array $options,
        string $currentOrigin,
        array $injectedHeaders,
    ): void {
        $status = $response->getStatusCode();
        if ($status < 300 || $status >= 400 || !$response->hasHeader('Location')) {
            return;
        }

        $scopeToken = $options['_outbound_auth_scope_token'] ?? null;
        if (!\is_object($scopeToken)) {
            return;
        }

        try {
            $locationUri  = Utils::uriFor($response->getHeaderLine('Location'));
            $resolvedUri  = UriResolver::resolve($request->getUri(), $locationUri);
            $targetOrigin = self::resolveOrigin($resolvedUri);

            if ($targetOrigin !== $currentOrigin) {
                self::$boundAuthOrigins ??= new \WeakMap();
                $entry = self::$boundAuthOrigins[$scopeToken] ?? [
                    'origin'           => $currentOrigin,
                    'headers'          => $injectedHeaders,
                    'redirect_targets' => [],
                ];
                $targets                = $entry['redirect_targets'] ?? [];
                $targets[$targetOrigin] = array_values(array_unique(array_merge(
                    $targets[$targetOrigin] ?? [],
                    $injectedHeaders,
                    ['authorization', 'x-api-key', 'x-wsse', 'x-signature']
                )));
                $entry['redirect_targets']           = $targets;
                self::$boundAuthOrigins[$scopeToken] = $entry;
            }
        } catch (\Throwable) {
            // Ignore malformed Location header
        }
    }

    /**
     * Determine whether the current request is a cross-origin redirect hop from an earlier authenticated request.
     *
     * @param array<string,mixed> $options
     */
    protected function isCrossOriginRedirect(RequestInterface $request, array $options, string $currentOrigin): bool
    {
        $scopeToken = $options['_outbound_auth_scope_token'] ?? null;
        if (\is_object($scopeToken) && null !== self::$boundAuthOrigins && isset(self::$boundAuthOrigins[$scopeToken])) {
            $entry = self::$boundAuthOrigins[$scopeToken];
            if (isset($entry['redirect_targets'][$currentOrigin])) {
                return true;
            }

            return $entry['origin'] !== $currentOrigin;
        }

        return false;
    }

    /**
     * Strip explicit authentication options, mTLS credentials, and injected auth headers on cross-origin redirects.
     *
     * @param array<string,mixed> $options
     */
    protected function stripCrossOriginAuth(RequestInterface $request, array &$options, string $currentOrigin): RequestInterface
    {
        $headersToStrip = [
            'authorization',
            'x-api-key',
            'x-wsse',
            'x-signature',
        ];

        $scopeToken = $options['_outbound_auth_scope_token'] ?? null;
        if (\is_object($scopeToken) && null !== self::$boundAuthOrigins && isset(self::$boundAuthOrigins[$scopeToken])) {
            $entry          = self::$boundAuthOrigins[$scopeToken];
            $targetHeaders  = $entry['redirect_targets'][$currentOrigin] ?? [];
            $headersToStrip = array_values(array_unique(array_merge(
                $headersToStrip,
                $entry['headers'],
                $targetHeaders,
            )));
            unset($entry['redirect_targets'][$currentOrigin]);
            self::$boundAuthOrigins[$scopeToken] = $entry;
        }

        foreach ($headersToStrip as $headerName) {
            if ($request->hasHeader($headerName)) {
                $request = $request->withoutHeader($headerName);
            }
        }

        unset($options['outbound_auth'], $options['auth'], $options['cert'], $options['ssl_key']);
        if (isset($options['curl']) && \is_array($options['curl'])) {
            if (\defined('CURLOPT_SSLCERT_BLOB')) {
                unset($options['curl'][CURLOPT_SSLCERT_BLOB]);
            }
            if (\defined('CURLOPT_SSLKEY_BLOB')) {
                unset($options['curl'][CURLOPT_SSLKEY_BLOB]);
            }
        }

        return $request;
    }

    protected function shouldRetryAuthResponse(ResponseInterface $response, RequestAuthenticatorInterface $authenticator): bool
    {
        $status = $response->getStatusCode();

        if (401 === $status) {
            return true;
        }

        $isWsTrust = $authenticator instanceof WsTrustAuthenticator
            || ($authenticator instanceof ChainAuthenticator && $authenticator->hasWsTrustAuthenticator());

        if (500 === $status && $isWsTrust) {
            $bodyStream = $response->getBody();
            $body       = (string) $bodyStream;
            if ($bodyStream->isSeekable()) {
                try {
                    $bodyStream->rewind();
                } catch (\Throwable) {
                    // Ignore stream rewind errors
                }
            }

            if (str_contains($body, 'FailedAuthentication') || str_contains($body, 'ExpiredSecurityToken') || str_contains($body, 'InvalidSecurityToken')) {
                return true;
            }
        }

        return false;
    }

    /**
     * Resolve the appropriate authenticator for the outbound request,
     * and apply any matched transport options (proxy, verify, mTLS).
     *
     * @param array<string,mixed> $options
     */
    protected function resolveAuthenticator(RequestInterface $request, array &$options): ?RequestAuthenticatorInterface
    {
        $hasOutboundAuth = \array_key_exists('outbound_auth', $options) && null !== $options['outbound_auth'];
        $auth            = $hasOutboundAuth ? $options['outbound_auth'] : ($options['auth'] ?? 'google_dynamic');

        // Leave positional Guzzle auth tuples (e.g. ['username', 'password'] from Http::withBasicAuth()) to Guzzle
        if (!$hasOutboundAuth && \is_array($auth) && array_is_list($auth)) {
            return null;
        }

        $auth = self::dereferenceConfigPointer($auth);

        // 1. Explicit RequestAuthenticatorInterface passed in options
        if ($auth instanceof RequestAuthenticatorInterface) {
            return $auth;
        }

        // 2. Explicit associative config array passed in options
        if (\is_array($auth)) {
            $this->applyTransportOptions($auth, $options);

            return OutboundAuth::fromConfig($auth);
        }

        // 3. Explicit named driver strings
        if ('google_oidc' === $auth) {
            $audience = $this->fetchOIDCTargetAudience($request->getUri());

            return '' !== $audience ? new GoogleOidcAuthenticator($audience) : null;
        }

        if ('google_oauth2' === $auth) {
            return new GoogleOAuth2Authenticator();
        }

        // 4. Default dynamic resolution via request map, audience map & UriMatcher
        if ('google_dynamic' === $auth) {
            $requestMap = OutboundAuth::getRequestMap();
            if (!empty($requestMap)) {
                $matched = self::dereferenceConfigPointer(UriMatcher::match($requestMap, $request->getUri()));
                if (null !== $matched) {
                    if (\is_array($matched)) {
                        $this->applyTransportOptions($matched, $options);
                    }

                    return OutboundAuth::fromConfig($matched);
                }
            }

            $matched = self::dereferenceConfigPointer(UriMatcher::match($this->audienceMap, $request->getUri()));

            if (null !== $matched) {
                if (\is_array($matched)) {
                    $this->applyTransportOptions($matched, $options);
                }

                return OutboundAuth::fromConfig($matched);
            }

            if (null !== $this->tokenTypeSource && null !== $this->audienceSource) {
                $token = $this->fetchDynamicToken($request->getUri());
                if (!empty($token)) {
                    return new class($token) implements RequestAuthenticatorInterface {
                        public function __construct(protected readonly string $token) {}

                        public function authenticate(RequestInterface $request, array &$options = []): RequestInterface
                        {
                            return $request->withHeader('authorization', 'Bearer '.$this->token);
                        }
                    };
                }
            }

            if (self::isCloudFunction($request->getUri())) {
                $audience = \sprintf(
                    '%s://%s%s',
                    $request->getUri()->getScheme(),
                    $request->getUri()->getHost(),
                    $request->getUri()->getPath(),
                );

                return new GoogleOidcAuthenticator($audience);
            }
        }

        return null;
    }

    /**
     * Apply transport options (proxy, verify, resolve, mTLS cert & key) from matched host configuration.
     *
     * @param array<string,mixed> $config
     * @param array<string,mixed> $options
     */
    protected function applyTransportOptions(array $config, array &$options): void
    {
        if (!isset($options['proxy']) && !empty($config['proxy'])) {
            $proxy = (string) $config['proxy'];
            if (!str_contains($proxy, '://')) {
                $proxy = 'http://'.$proxy;
            }
            $options['proxy'] = $proxy;
        }

        if ((!isset($options['verify']) || true === $options['verify']) && isset($config['verify'])) {
            $options['verify'] = $config['verify'];
        }

        if (!empty($config['resolve'])) {
            $curlResolve = \defined('CURLOPT_RESOLVE') ? CURLOPT_RESOLVE : 10203;
            $options['curl'] ??= [];
            $options['curl'][$curlResolve] = array_values(array_unique(array_merge(
                (array) ($options['curl'][$curlResolve] ?? []),
                (array) $config['resolve']
            )));
        }

        $mtls = $config['mtls'] ?? $config;

        if (!empty($mtls['cert'])) {
            $inMemory = (bool) ($mtls['in_memory'] ?? true);
            CertificateMaterializer::bindToRequestOptions(
                $options,
                $mtls['cert'],
                $mtls['key']           ?? $mtls['ssl_key'] ?? null,
                $mtls['cert_password'] ?? $mtls['passphrase'] ?? null,
                $mtls['key_password']  ?? null,
                $inMemory,
            );
        }
    }

    /**
     * Invalidate cached token and retry request once.
     *
     * @param array<string,mixed> $options
     */
    protected function retryWithFreshToken(
        callable $handler,
        RequestInterface $request,
        array $options,
        AbstractOAuth2Authenticator|ChainAuthenticator|GoogleOAuth2Authenticator|GoogleOidcAuthenticator|WsTrustAuthenticator $authenticator,
    ): PromiseInterface {
        if (
            $authenticator instanceof WsTrustAuthenticator
            || $authenticator instanceof GoogleOidcAuthenticator
            || $authenticator instanceof ChainAuthenticator
        ) {
            $authenticator->invalidateToken($request);
        } else {
            $authenticator->invalidateToken();
        }

        $retryOptions                  = $options;
        $retryOptions['_auth_retried'] = true;

        if ($request->getBody()->isSeekable()) {
            try {
                $request->getBody()->rewind();
            } catch (\Throwable) {
                // Ignore stream rewind errors
            }
        }

        try {
            $freshRequest = $authenticator->authenticate($request, $retryOptions);
            $freshRequest = $this->synchronizeRequestBody($freshRequest);
        } catch (OutboundAuthenticationException $e) {
            if (config('gserverlesssupport.http-client.telemetry.enabled', true)) {
                $cause = $e->getPrevious();
                if (!OutboundHttpTelemetryListener::wasReported($e) && (null === $cause || !OutboundHttpTelemetryListener::wasReported($cause))) {
                    OutboundHttpTelemetryListener::markReported($e);
                    report($e);
                }
            }

            throw $e;
        }

        /** @var PromiseInterface $retryPromise */
        $retryPromise = $handler($freshRequest, $retryOptions);

        return $retryPromise->then(
            static function (ResponseInterface $response) use ($freshRequest): ResponseInterface {
                self::recordSentRequest($response, $freshRequest);

                return $response;
            }
        );
    }

    /**
     * Ensure request body stream pointer is rewound and Content-Length header matches actual body size.
     */
    protected function synchronizeRequestBody(RequestInterface $request): RequestInterface
    {
        $body = $request->getBody();

        if ($body->isSeekable()) {
            try {
                if ($body->tell() > 0) {
                    $body->rewind();
                }
            } catch (\Throwable) {
                // Ignore stream rewind errors
            }
        }

        $size = $body->getSize();
        if (null !== $size && $request->hasHeader('Content-Length')) {
            $currentLength = $request->getHeaderLine('Content-Length');
            if ((string) $size !== $currentLength) {
                $request = $request->withHeader('Content-Length', (string) $size);
            }
        }

        return $request;
    }

    /**
     * Call dynamic handler to fetch legacy token.
     */
    protected function fetchDynamicToken(UriInterface $request_uri): ?string
    {
        if (null === $this->tokenTypeSource) {
            return null;
        }

        $tokenType = \call_user_func($this->tokenTypeSource, $request_uri);

        return match ($tokenType) {
            'oidc'   => $this->fetchOIDCToken($request_uri),
            'oauth2' => $this->fetchOAuth2Token($request_uri),
            default  => null,
        };
    }

    /**
     * Call OIDC handler to fetch token.
     */
    protected function fetchOIDCToken(UriInterface $request_uri): string
    {
        $targetAudience = $this->fetchOIDCTargetAudience($request_uri);

        return OIDC::fetchToken($targetAudience);
    }

    /**
     * Resolve target audience string for URI.
     */
    protected function fetchOIDCTargetAudience(UriInterface $request_uri): string
    {
        if (null !== $this->audienceSource) {
            return (string) \call_user_func($this->audienceSource, $request_uri);
        }

        return '';
    }

    /**
     * Call OAuth2 handler to fetch token.
     */
    protected function fetchOAuth2Token(UriInterface $request_uri): string
    {
        return OAuth2::fetchToken();
    }
}
