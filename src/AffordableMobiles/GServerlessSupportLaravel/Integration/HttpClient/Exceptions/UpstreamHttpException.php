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
        'client_secret',
        'consumer_secret',
        'shared_secret',
        'password',
        'passwd',
        'pass',
        'secret',
        'sig',
        'signature',
    ];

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
     * Redact userinfo and sensitive query-string parameters (including bracketed keys) from a URL.
     */
    public static function sanitizeUrl(string $url): string
    {
        // Strip userinfo (user:pass@)
        $sanitized = (string) preg_replace('#^([a-z][a-z0-9+.-]*://)[^/@]+@#i', '$1[REDACTED]@', $url);

        if (!str_contains($sanitized, '?')) {
            return $sanitized;
        }

        [$base, $queryAndFragment] = explode('?', $sanitized, 2);
        $fragment                  = '';
        if (str_contains($queryAndFragment, '#')) {
            [$query, $frag] = explode('#', $queryAndFragment, 2);
            $fragment       = '#'.$frag;
        } else {
            $query = $queryAndFragment;
        }

        $segments = [];
        foreach (explode('&', $query) as $segment) {
            if ('' === $segment) {
                continue;
            }
            $parts      = explode('=', $segment, 2);
            $name       = strtolower(rawurldecode($parts[0]));
            $components = preg_split('/[\[\]]+/', $name, -1, PREG_SPLIT_NO_EMPTY) ?: [$name];

            $isSensitive = false;
            foreach ($components as $comp) {
                if (
                    \in_array($comp, self::SENSITIVE_QUERY_KEYS, true)
                    || 1 === preg_match('/(secret|password|passwd|token|api[-_]?key|signature|sig)$/i', $comp)
                ) {
                    $isSensitive = true;

                    break;
                }
            }

            if ($isSensitive) {
                $segments[] = $parts[0].'=[REDACTED]';
            } else {
                $segments[] = $segment;
            }
        }

        return $base.'?'.implode('&', $segments).$fragment;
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
    public static function sanitizeExceptionChain(\Throwable $exception, bool $detachPrevious = true): \Throwable
    {
        try {
            $msgProp = new \ReflectionProperty(\Exception::class, 'message');
            $msgProp->setAccessible(true);

            $prevProp = new \ReflectionProperty(\Exception::class, 'previous');
            $prevProp->setAccessible(true);

            $curr = $exception;
            while ($curr instanceof \Throwable) {
                if ($curr instanceof \Exception) {
                    $msgProp->setValue($curr, self::sanitizeTextUrls($curr->getMessage()));
                }
                $next = $curr->getPrevious();
                if ($detachPrevious && $curr === $exception && null !== $next && $curr instanceof \Exception) {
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
            'http_path'   => parse_url($this->request->url(), PHP_URL_PATH) ?? '/',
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
}
