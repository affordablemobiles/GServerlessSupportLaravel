<?php

declare(strict_types=1);

namespace AffordableMobiles\GServerlessSupportLaravel\Security\Redaction;

class UrlRedactor
{
    protected const MAX_URL_REDACTION_DEPTH = 5;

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

    /**
     * Register a custom query parameter name that carries credentials so redact() redacts it.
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
     * Redact userinfo, path-embedded secrets, and sensitive query/fragment parameters (including bracketed keys) from a URL.
     */
    public static function redact(string $url): string
    {
        return self::redactInternal($url, 0);
    }

    /**
     * Redact secrets, tokens, JWTs, matrix credentials, and high-entropy bearer strings embedded inside a URL path.
     */
    public static function redactPath(string $path): string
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
            $matrixParts = explode(';', $rawSegment);
            $baseSegment = array_shift($matrixParts) ?? '';
            $cleanMatrix = [];

            foreach ($matrixParts as $matrixParam) {
                if (str_contains($matrixParam, '=')) {
                    [$mKey, $mVal] = explode('=', $matrixParam, 2);
                    $cleanMatrix[] = self::isSensitiveParameterName($mKey)
                        ? $mKey.'=[REDACTED]'
                        : $mKey.'='.self::redactPathSegmentValue($mVal);
                } else {
                    $cleanMatrix[] = self::redactPathSegmentValue($matrixParam);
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
                    : $segKey.'='.self::redactPathSegmentValue($segVal);
            } else {
                $baseSegment = self::redactPathSegmentValue($baseSegment);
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
     * Redact any URLs embedded inside an arbitrary diagnostic text or exception message.
     */
    public static function redactInText(string $text): string
    {
        if (str_contains($text, '://')) {
            $text = self::redactEmbeddedUrls($text, false);

            // Conservatively redact an already-truncated URL whose authority was cut off before any path
            // (e.g. a raw Guzzle message ending in "https://user:1234 (truncated...)").
            if (str_contains($text, ' (truncated...)')) {
                $text = (string) preg_replace(
                    '#(https?://)(?!\[REDACTED\]@)[^\s"\'<>`/?\#]+(?= \(truncated\.\.\.\))#i',
                    '$1[REDACTED]',
                    $text,
                );
            }
        }

        if (str_contains($text, ':\/\/')) {
            $text = self::redactEmbeddedUrls($text, true);

            if (str_contains($text, ' (truncated...)')) {
                $text = (string) preg_replace(
                    '#(https?:\\\/\\\/)(?!\[REDACTED\]@)(?:(?!\\\/)[^\s"\'<>`?\#])+(?= \(truncated\.\.\.\))#i',
                    '$1[REDACTED]',
                    $text,
                );
            }
        }

        return $text;
    }

    /**
     * Conservatively redact an incomplete trailing URL that straddles a bounded read cutoff.
     */
    public static function redactIncompleteTrailingUrl(string $text): string
    {
        if (str_contains($text, '://')) {
            $text = (string) preg_replace('#(https?://)[^\s"<>`]+$#i', '$1[REDACTED]', $text);
        }

        if (str_contains($text, ':\/\/')) {
            $text = (string) preg_replace('#(https?:\\\/\\\/)[^\s"<>`]+$#i', '$1[REDACTED]', $text);
        }

        return $text;
    }

    private static function redactInternal(string $url, int $depth): string
    {
        // Strip userinfo (user:pass@) strictly within the authority (never crossing /, ?, #, or whitespace)
        $sanitized = (string) preg_replace('~^([a-z][a-z0-9+.-]*://)[^/?#\s]+@~i', '$1[REDACTED]@', $url);

        // Conservatively redact truncated/malformed userinfo (e.g. https://user:secret cut off before @)
        // while preserving valid host:port and IPv6 literals ([::1]:8080).
        $sanitized = (string) preg_replace(
            '~^([a-z][a-z0-9+.-]*://)(?!\[)[^/@:?#]+:(?!(?:\d{1,5})(?:[/?#]|$))[^/?#]*~i',
            '$1[REDACTED]',
            $sanitized,
        );

        $fragment = '';
        if (str_contains($sanitized, '#')) {
            [$sanitized, $rawFrag] = explode('#', $sanitized, 2);
            $fragment              = '#'.(str_contains($rawFrag, '=') ? self::redactQueryString($rawFrag, $depth) : $rawFrag);
        }

        $query = null;
        if (str_contains($sanitized, '?')) {
            [$base, $rawQuery] = explode('?', $sanitized, 2);
            $query             = self::redactQueryString($rawQuery, $depth);
        } else {
            $base = $sanitized;
        }

        if (1 === preg_match('#^([a-z][a-z0-9+.-]*://[^/]+)(/.*)$#i', $base, $matches)) {
            $path = $matches[2];
            if (str_contains($path, '://') && $depth < self::MAX_URL_REDACTION_DEPTH) {
                $path = self::redactEmbeddedUrls($path, false, $depth + 1);
            }
            $base = $matches[1].self::redactPath($path);
        } elseif (!str_contains($base, '://') && str_starts_with($base, '/')) {
            $base = self::redactPath($base);
        }

        return null !== $query
            ? $base.'?'.$query.$fragment
            : $base.$fragment;
    }

    private static function redactEmbeddedUrls(string $text, bool $jsonEscaped, int $depth = 0): string
    {
        $pattern         = $jsonEscaped ? '#https?:\\\/\\\/#i' : '#https?://#i';
        $adjacentPattern = '#\Ghttps?:(?://|\\\/\\\/)#i';
        $length          = \strlen($text);
        $offset          = 0;
        $result          = '';

        while ($offset < $length && 1 === preg_match($pattern, $text, $match, PREG_OFFSET_CAPTURE, $offset)) {
            $scheme = $match[0][0];
            $start  = (int) $match[0][1];

            $result .= substr($text, $offset, $start - $offset);

            $enclosedInSingleQuote = $start > 0 && "'" === $text[$start - 1];
            $pos                   = $start + \strlen($scheme);
            $singleQuoteDepth      = 0;
            $parenDepth            = 0;

            while ($pos < $length) {
                $ch = $text[$pos];

                if (str_contains(" \t\n\r\f\v\"<>`", $ch)) {
                    break;
                }

                if (
                    (',' === $ch || ';' === $ch)
                    && $pos + 1 < $length
                    && 1 === preg_match($adjacentPattern, $text, $adjacentMatch, 0, $pos + 1)
                    && (0 === $parenDepth || !self::hasClosingParenInToken($text, $pos + 1))
                ) {
                    break;
                }

                if ('(' === $ch) {
                    ++$parenDepth;
                    ++$pos;

                    continue;
                }

                if (')' === $ch) {
                    if ($parenDepth > 0) {
                        --$parenDepth;
                        ++$pos;

                        continue;
                    }

                    $next = $pos + 1 < $length ? $text[$pos + 1] : '';
                    if ('' === $next || str_contains(" \t\n\r\f\v\"'<>`,;:]}.", $next)) {
                        break;
                    }

                    ++$pos;

                    continue;
                }

                if ("'" === $ch) {
                    $next = $pos + 1 < $length ? $text[$pos + 1] : '';
                    if (
                        0 === $parenDepth
                        && ('' === $next || str_contains(" \t\n\r\f\v\"<>`,;:)]}.", $next))
                        && (0 === $singleQuoteDepth || $enclosedInSingleQuote)
                    ) {
                        break;
                    }

                    $singleQuoteDepth = 1 - $singleQuoteDepth;
                    ++$pos;

                    continue;
                }

                ++$pos;
            }

            $matched             = substr($text, $start, $pos - $start);
            $trailingPunctuation = '';
            while ('' !== $matched && str_contains('.,;', $matched[-1])) {
                $trailingPunctuation = $matched[-1].$trailingPunctuation;
                $matched             = substr($matched, 0, -1);
            }

            if ($jsonEscaped) {
                $sanitized = str_replace('/', '\/', self::redactInternal(str_replace('\/', '/', $matched), $depth));
            } else {
                $sanitized = self::redactInternal($matched, $depth);
            }

            $result .= $sanitized.$trailingPunctuation;
            $offset = $pos;
        }

        if ($offset < $length) {
            $result .= substr($text, $offset);
        }

        return $result;
    }

    private static function hasClosingParenInToken(string $text, int $offset): bool
    {
        $span = strcspn($text, ") \t\n\r\f\v\"<>`", $offset);

        return $offset + $span < \strlen($text) && ')' === $text[$offset + $span];
    }

    private static function redactQueryString(string $query, int $depth = 0): string
    {
        $segments = [];
        foreach (explode('&', $query) as $segment) {
            if ('' === $segment) {
                continue;
            }
            $parts = explode('=', $segment, 2);
            if (self::isSensitiveParameterName($parts[0])) {
                $segments[] = $parts[0].'=[REDACTED]';
            } elseif (isset($parts[1]) && $depth < self::MAX_URL_REDACTION_DEPTH) {
                $segments[] = $parts[0].'='.self::redactQueryValue($parts[1], $depth);
            } else {
                $segments[] = $segment;
            }
        }

        return implode('&', $segments);
    }

    private static function redactQueryValue(string $value, int $depth): string
    {
        $sanitized = $value;
        $baseDepth = $depth;

        if (str_contains($sanitized, '://')) {
            $sanitized = self::redactUrlValue($sanitized, $depth + 1);
            $baseDepth = $depth + 1;
        }

        if (!str_contains($sanitized, '%')) {
            return $sanitized;
        }

        $decoded   = $sanitized;
        $layers    = 0;
        $maxLayers = self::MAX_URL_REDACTION_DEPTH - $baseDepth;

        while ($layers < $maxLayers && str_contains($decoded, '%')) {
            $next = rawurldecode($decoded);
            if ($next === $decoded) {
                break;
            }
            $decoded = $next;
            ++$layers;

            if (str_contains($decoded, '://')) {
                $sanitizedDecoded = self::redactUrlValue($decoded, $baseDepth + $layers);
                if ($sanitizedDecoded !== $decoded) {
                    $reencoded = $sanitizedDecoded;
                    for ($i = 0; $i < $layers; ++$i) {
                        $reencoded = rawurlencode($reencoded);
                    }

                    return $reencoded;
                }
            }
        }

        return $sanitized;
    }

    private static function redactUrlValue(string $value, int $nextDepth): string
    {
        if (1 === preg_match('#^[a-z][a-z0-9+.-]*://#i', $value) && 1 !== preg_match('#^https?://#i', $value)) {
            return self::redactInternal($value, $nextDepth);
        }

        if (1 === preg_match('#https?://#i', $value)) {
            return self::redactEmbeddedUrls($value, false, $nextDepth);
        }

        return $value;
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

    private static function redactPathSegmentValue(string $segment): string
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
