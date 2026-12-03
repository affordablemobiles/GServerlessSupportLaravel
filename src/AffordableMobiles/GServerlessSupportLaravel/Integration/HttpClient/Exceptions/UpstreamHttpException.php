<?php

declare(strict_types=1);

namespace AffordableMobiles\GServerlessSupportLaravel\Integration\HttpClient\Exceptions;

use GuzzleHttp\Psr7\Message;
use Illuminate\Http\Client\HttpClientException;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\Response;

abstract class UpstreamHttpException extends HttpClientException
{
    public const DEFAULT_SUMMARY_LENGTH = 250;

    protected const SENSITIVE_QUERY_KEYS = [
        'api_key',
        'api-key',
        'x-api-key',
        'apikey',
        'key',
        'token',
        'access_token',
        'refresh_token',
        'id_token',
        'auth_token',
        'security_token',
        'session_token',
        'client_secret',
        'consumer_secret',
        'shared_secret',
        'token_secret',
        'oauth_token',
        'oauth_token_secret',
        'oauth_signature',
        'password',
        'passwd',
        'pass',
        'pwd',
        'secret',
        'private_key',
        'sig',
        'signature',
        'x-amz-signature',
        'x-amz-security-token',
        'x-goog-signature',
        'code',
        'assertion',
        'client_assertion',
        'jwt',
        'samlrequest',
        'samlresponse',
        'credential',
        'credentials',
        'authorization',
        'bearer',
        'hmac',
        'otp',
        'pin',
        'jsessionid',
        'phpsessid',
        'sessionid',
    ];

    protected const CREDENTIAL_PATH_PREFIXES = [
        'token',
        'tokens',
        'secret',
        'secrets',
        'api-key',
        'api_key',
        'apikey',
        'password',
        'passwords',
        'reset-password',
        'verify-token',
        'magic-link',
        'auth-token',
    ];

    protected const SAFE_CREDENTIAL_ACTION_SEGMENTS = [
        'refresh',
        'revoke',
        'verify',
        'validate',
        'introspect',
        'exchange',
        'issue',
        'status',
        'rotate',
        'create',
        'new',
        'list',
        'check',
    ];

    /**
     * Dynamically registered sensitive query parameter names (e.g. from ApiKeyAuthenticator with in='query').
     *
     * @var array<string,bool>
     */
    private static array $customSensitiveQueryKeys = [];

    public function __construct(
        public readonly Request $request,
        public readonly Response $response,
        ?\Throwable $previous = null,
        ?int $summaryTruncateAt = self::DEFAULT_SUMMARY_LENGTH,
    ) {
        if (null !== $previous) {
            self::sanitizeExceptionChain($previous, true);
        }

        $message = $this->prepareMessage($request, $response, $summaryTruncateAt);

        parent::__construct($message, $response->status(), $previous);
    }

    /**
     * Register a custom query parameter name that carries credentials so sanitizeUrl() redacts it.
     */
    public static function registerSensitiveQueryKey(string $name): void
    {
        $normalized = strtolower(trim($name));
        if ('' !== $normalized) {
            self::$customSensitiveQueryKeys[$normalized] = true;
        }
    }

    /**
     * Clear dynamically registered sensitive query parameter names (primarily for testing).
     */
    public static function resetCustomSensitiveQueryKeys(): void
    {
        self::$customSensitiveQueryKeys = [];
    }

    /**
     * Named constructor for convenience.
     */
    public static function fromResponse(
        Request $request,
        Response $response,
        ?\Throwable $previous = null,
        ?int $summaryTruncateAt = self::DEFAULT_SUMMARY_LENGTH,
    ): static {
        return new static($request, $response, $previous, $summaryTruncateAt);
    }

    /**
     * Redact userinfo, path-embedded secrets, and sensitive query/fragment parameters (including bracketed keys) from a URL.
     */
    public static function sanitizeUrl(string $url): string
    {
        // Strip userinfo (user:pass@)
        $sanitized = (string) preg_replace('#^([a-z][a-z0-9+.-]*://)[^/@]+@#i', '$1[REDACTED]@', $url);

        $fragment = '';
        if (str_contains($sanitized, '#')) {
            [$sanitized, $rawFrag] = explode('#', $sanitized, 2);
            $fragment              = '#'.(str_contains($rawFrag, '=') ? self::sanitizeQueryString($rawFrag) : $rawFrag);
        }

        $query = null;
        if (str_contains($sanitized, '?')) {
            [$base, $rawQuery] = explode('?', $sanitized, 2);
            $query             = self::sanitizeQueryString($rawQuery);
        } else {
            $base = $sanitized;
        }

        if (1 === preg_match('#^([a-z][a-z0-9+.-]*://[^/]+)(/.*)$#i', $base, $matches)) {
            $base = $matches[1].self::sanitizePath($matches[2]);
        } elseif (!str_contains($base, '://') && str_starts_with($base, '/')) {
            $base = self::sanitizePath($base);
        }

        return null !== $query
            ? $base.'?'.$query.$fragment
            : $base.$fragment;
    }

    /**
     * Redact secrets, tokens, JWTs, matrix credentials, and high-entropy bearer strings embedded inside a URL path.
     */
    public static function sanitizePath(string $path): string
    {
        if ('' === $path || '/' === $path) {
            return $path;
        }

        $leadingSlash  = str_starts_with($path, '/');
        $trailingSlash = \strlen($path) > 1 && str_ends_with($path, '/');
        $rawSegments   = explode('/', trim($path, '/'));

        $sanitizedSegments      = [];
        $redactFollowingSegment = false;

        foreach ($rawSegments as $rawSegment) {
            if ('' === $rawSegment) {
                $sanitizedSegments[] = '';

                continue;
            }

            // Separate matrix parameters (;key=val) from the path segment itself
            $matrixParts  = explode(';', $rawSegment);
            $baseSegment  = array_shift($matrixParts) ?? '';
            $cleanMatrix  = [];

            foreach ($matrixParts as $matrixParam) {
                if (str_contains($matrixParam, '=')) {
                    [$mKey, $mVal] = explode('=', $matrixParam, 2);
                    $cleanMatrix[] = self::isSensitiveParameterName($mKey)
                        ? $mKey.'=[REDACTED]'
                        : $mKey.'='.self::sanitizePathSegmentValue($mVal);
                } else {
                    $cleanMatrix[] = self::sanitizePathSegmentValue($matrixParam);
                }
            }

            $decodedLower = strtolower(rawurldecode($baseSegment));

            if ($redactFollowingSegment) {
                $redactFollowingSegment = false;

                if (!\in_array($decodedLower, self::SAFE_CREDENTIAL_ACTION_SEGMENTS, true)) {
                    $baseSegment = '[REDACTED]';
                }
            } elseif (str_contains($baseSegment, '=')) {
                [$segKey, $segVal] = explode('=', $baseSegment, 2);
                $baseSegment       = self::isSensitiveParameterName($segKey)
                    ? $segKey.'=[REDACTED]'
                    : $segKey.'='.self::sanitizePathSegmentValue($segVal);
            } else {
                $baseSegment = self::sanitizePathSegmentValue($baseSegment);
            }

            if (\in_array($decodedLower, self::CREDENTIAL_PATH_PREFIXES, true)) {
                $redactFollowingSegment = true;
            }

            $rebuilt             = [] !== $cleanMatrix ? $baseSegment.';'.implode(';', $cleanMatrix) : $baseSegment;
            $sanitizedSegments[] = $rebuilt;
        }

        $result = implode('/', $sanitizedSegments);

        if ($leadingSlash) {
            $result = '/'.$result;
        }
        if ($trailingSlash && !str_ends_with($result, '/')) {
            $result .= '/';
        }

        return $result;
    }

    /**
     * Sanitize any URLs embedded inside an arbitrary diagnostic text or exception message.
     */
    public static function sanitizeTextUrls(string $text): string
    {
        if (!str_contains($text, '://')) {
            return $text;
        }

        return (string) preg_replace_callback(
            '#https?://[^\s"\'<>]+#i',
            static fn (array $m): string => self::sanitizeUrl($m[0]),
            $text,
        );
    }

    /**
     * Sanitize URLs inside an exception's message in-place (preserving object identity for deduplication)
     * and optionally detach its causal chain.
     */
    public static function sanitizeExceptionChain(\Throwable $exception, bool $detachPrevious = false): \Throwable
    {
        try {
            $curr = $exception;
            while ($curr instanceof \Throwable) {
                $baseClass = $curr instanceof \Error ? \Error::class : \Exception::class;

                $msgProp = new \ReflectionProperty($baseClass, 'message');
                $msgProp->setAccessible(true);
                $msgProp->setValue($curr, self::sanitizeTextUrls($curr->getMessage()));

                $next = $curr->getPrevious();
                if ($detachPrevious && $curr === $exception && null !== $next) {
                    $prevProp = new \ReflectionProperty($baseClass, 'previous');
                    $prevProp->setAccessible(true);
                    $prevProp->setValue($curr, null);
                }
                $curr = $next;
            }
        } catch (\Throwable) {
            // Ignore reflection errors
        }

        return $exception;
    }

    /**
     * Get the target host of the request.
     */
    public function getHost(): string
    {
        return parse_url($this->request->url(), PHP_URL_HOST) ?? 'unknown-host';
    }

    /**
     * Get the HTTP status code.
     */
    public function getStatus(): int
    {
        return $this->response->status();
    }

    /**
     * Get structured context for Monolog / Google Cloud Logging.
     *
     * @return array<string,mixed>
     */
    public function context(): array
    {
        return [
            'http_host'   => $this->getHost(),
            'http_method' => $this->request->method(),
            'http_url'    => self::sanitizeUrl($this->request->url()),
            'http_path'   => self::sanitizePath(parse_url($this->request->url(), PHP_URL_PATH) ?? '/'),
            'http_status' => $this->getStatus(),
        ];
    }

    /**
     * Build the structured multi-line exception message.
     */
    protected function prepareMessage(Request $request, Response $response, ?int $truncateAt): string
    {
        $status = $response->status();
        $url    = self::sanitizeUrl($request->url());
        $host   = parse_url($request->url(), PHP_URL_HOST) ?? 'unknown-host';
        $method = $request->method();
        $reason = $response->reason();

        $firstLine = \sprintf('[%s] %s -> %d %s', $host, $method, $status, $reason);
        $urlLine   = \sprintf('URL: %s', $url);

        if (null === $truncateAt || $truncateAt <= 0) {
            return \sprintf("%s\n%s", $firstLine, $urlLine);
        }

        $psrResponse = $response->toPsrResponse();
        $bodySummary = Message::bodySummary($psrResponse, $truncateAt);

        return null !== $bodySummary
            ? \sprintf("%s\n%s\nResponse summary:\n%s", $firstLine, $urlLine, self::sanitizeTextUrls($bodySummary))
            : \sprintf("%s\n%s", $firstLine, $urlLine);
    }

    private static function sanitizeQueryString(string $query): string
    {
        $segments = [];
        foreach (explode('&', $query) as $segment) {
            if ('' === $segment) {
                continue;
            }
            $parts = explode('=', $segment, 2);
            if (self::isSensitiveParameterName($parts[0])) {
                $segments[] = $parts[0].'=[REDACTED]';
            } else {
                $segments[] = $segment;
            }
        }

        return implode('&', $segments);
    }

    private static function isSensitiveParameterName(string $rawKey): bool
    {
        $decoded = strtolower(trim(rawurldecode($rawKey)));
        if ('' === $decoded) {
            return false;
        }

        if (isset(self::$customSensitiveQueryKeys[$decoded])) {
            return true;
        }

        $components = preg_split('/[\[\]]+/', $decoded, -1, PREG_SPLIT_NO_EMPTY) ?: [$decoded];

        foreach ($components as $comp) {
            if (
                isset(self::$customSensitiveQueryKeys[$comp])
                || \in_array($comp, self::SENSITIVE_QUERY_KEYS, true)
                || 1 === preg_match('/(secret|password|passwd|pwd|token|api[-_]?key|signature|sig|credential|assertion)$/i', $comp)
            ) {
                return true;
            }
        }

        return false;
    }

    private static function sanitizePathSegmentValue(string $segment): string
    {
        $decoded = rawurldecode($segment);

        // 1. JWTs (header.payload.signature)
        if (1 === preg_match('/^eyJ[A-Za-z0-9_-]{8,}\.[A-Za-z0-9_-]{8,}\.[A-Za-z0-9_-]*$/', $decoded)) {
            return '[REDACTED]';
        }

        // 2. Telegram / Bot-style inline path credentials (e.g. bot123456:ABC-DEF...)
        if (1 === preg_match('/^bot\d+:[A-Za-z0-9_-]{6,}$/i', $decoded)) {
            return 'bot[REDACTED]';
        }

        // 3. Well-known API key / webhook secret prefixes
        if (1 === preg_match('/^(?:sk|pk|rk|ak|whsec|ghp|gho|ghu|ghs|ghr|glpat|xox[baprs]|ya29)[-_][A-Za-z0-9_-]{8,}$/', $decoded)) {
            return '[REDACTED]';
        }

        // Preserve emails, domain names, and filenames with extensions (e.g. sa@proj.iam.gserviceaccount.com:signBlob, schema.xsd)
        if (str_contains($decoded, '@') || str_contains($decoded, '.')) {
            return $segment;
        }

        // 4. High-entropy hex (>=32 chars) or mixed-case alphanumeric/base64url (>=24 chars) opaque tokens
        if (
            1    === preg_match('/^[a-fA-F0-9]{32,}$/', $decoded)
            || 1 === preg_match('/^(?=.*[a-z])(?=.*[A-Z])(?=.*\d)[A-Za-z0-9_-]{24,}$/', $decoded)
        ) {
            return '[REDACTED]';
        }

        return $segment;
    }
}
