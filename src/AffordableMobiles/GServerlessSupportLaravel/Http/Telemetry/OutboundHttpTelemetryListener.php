<?php

declare(strict_types=1);

namespace AffordableMobiles\GServerlessSupportLaravel\Http\Telemetry;

use AffordableMobiles\GServerlessSupportLaravel\Http\Auth\Exceptions\OutboundAuthenticationException;
use AffordableMobiles\GServerlessSupportLaravel\Http\Middleware\AuthTokenMiddleware;
use AffordableMobiles\GServerlessSupportLaravel\Http\Support\UriMatcher;
use AffordableMobiles\GServerlessSupportLaravel\Http\Telemetry\Exceptions\UpstreamClientException;
use AffordableMobiles\GServerlessSupportLaravel\Http\Telemetry\Exceptions\UpstreamServerException;
use AffordableMobiles\GServerlessSupportLaravel\Security\Redaction\ExceptionRedactor;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Events\ConnectionFailed;
use Illuminate\Http\Client\Events\ResponseReceived;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;

class OutboundHttpTelemetryListener
{
    /**
     * Default critical 4xx status codes to report (authentication, authorization, rate limiting).
     *
     * @var array<int>
     */
    public const DEFAULT_REPORT_4XX = [
        401, // Unauthorized / Bad Credentials
        403, // Forbidden / IP Whitelist / Scope Issue
        429, // Too Many Requests / Rate Limited
    ];

    protected readonly ConfigRepository $config;

    /**
     * Tracks reported Throwable / PSR-7 ResponseInterface instances so wrapper deduplication
     * only suppresses domain exceptions whose underlying failure was actually reported.
     *
     * @var null|\WeakMap<object,bool>
     */
    private static ?\WeakMap $reportedItems = null;

    public function __construct(?ConfigRepository $config = null)
    {
        $this->config = $config ?? app('config');
    }

    /**
     * Check whether an exception or PSR-7 response was already evaluated/reported by this listener.
     */
    public static function wasReported(object $exception): bool
    {
        if (null === self::$reportedItems) {
            return false;
        }

        if (isset(self::$reportedItems[$exception])) {
            return true;
        }

        if ($exception instanceof RequestException) {
            $psr = $exception->response->toPsrResponse();
            if (isset(self::$reportedItems[$psr])) {
                return true;
            }
        }

        if ($exception instanceof OutboundAuthenticationException && null !== $exception->getResponse()) {
            $psr = $exception->getResponse();
            if (isset(self::$reportedItems[$psr])) {
                return true;
            }
        }

        return false;
    }

    /**
     * Walk the causal exception chain to determine whether any wrapped cause was already reported.
     */
    public static function wasCauseReported(\Throwable $exception): bool
    {
        $depth = 0;
        $prev  = $exception->getPrevious();

        while (null !== $prev && $depth < 10) {
            if (self::wasReported($prev)) {
                return true;
            }

            $prev = $prev->getPrevious();
            ++$depth;
        }

        return false;
    }

    /**
     * Record an exception or PSR-7 response as reported by this listener.
     */
    public static function markReported(object $item): void
    {
        self::$reportedItems ??= new \WeakMap();
        self::$reportedItems[$item] = true;
    }

    /**
     * Register the listeners for the subscriber.
     */
    public function subscribe(Dispatcher $events): void
    {
        $events->listen(ConnectionFailed::class, [$this, 'handleConnectionFailed']);
        $events->listen(ResponseReceived::class, [$this, 'handleResponseReceived']);
    }

    /**
     * Handle outbound connection failures (transport errors like timeouts and DNS resolution failures).
     */
    public function handleConnectionFailed(ConnectionFailed $event): void
    {
        [$host, $path] = UriMatcher::parseUri($event->request->url());
        $hostConfig    = $this->resolveHostConfig($host, $path);

        if (isset($hostConfig['enabled']) && false === $hostConfig['enabled']) {
            return;
        }

        $sanitized = $this->sanitizeConnectionException($event->exception);
        report($sanitized);
        self::markReported($event->exception);
        self::markReported($sanitized);
    }

    /**
     * Handle completed outbound HTTP responses.
     */
    public function handleResponseReceived(ResponseReceived $event): void
    {
        $response = $event->response;

        if ($response->successful()) {
            return;
        }

        [$host, $path] = UriMatcher::parseUri($event->request->url());

        if (!$this->shouldReportResponse($host, $path, $response, $event->request)) {
            return;
        }

        // Do not attach a synthetic RequestException as $previous: Google Cloud Error Reporting
        // groups nested PHP exception chains by the innermost exception type and top frames,
        // which would collapse UpstreamServerException and UpstreamClientException into one
        // generic RequestException group. Response-level deduplication below already covers
        // any subsequent $response->throw() call.
        $exception = $response->serverError()
            ? new UpstreamServerException($event->request, $response)
            : new UpstreamClientException($event->request, $response);

        report($exception);

        self::markReported($exception);
        self::markReported($response->toPsrResponse());
    }

    /**
     * Sanitize URL credentials in the connection exception and detach any unsanitized causal chain
     * while preserving the outer exception object identity for deduplication.
     */
    protected function sanitizeConnectionException(ConnectionException $exception): ConnectionException
    {
        ExceptionRedactor::redactChain($exception, true);

        return $exception;
    }

    /**
     * Determine whether an HTTP response error should be reported based on status and host configuration.
     */
    protected function shouldReportResponse(string $host, string $path, Response $response, ?Request $request = null): bool
    {
        $hostConfig = $this->resolveHostConfig($host, $path);

        if (isset($hostConfig['enabled']) && false === $hostConfig['enabled']) {
            return false;
        }

        $status = $response->status();

        // If 401 was intercepted for retry by AuthTokenMiddleware, suppress telemetry
        if (AuthTokenMiddleware::isResponseRetried($response->toPsrResponse())) {
            return false;
        }

        if (401 === $status && AuthTokenMiddleware::isInitialRetryableAttempt($request?->toPsrRequest(), $response->toPsrResponse())) {
            return false;
        }

        // 5xx Server Errors
        if ($response->serverError()) {
            if ($this->isSoapClientFault($response)) {
                self::markReported($response->toPsrResponse());

                return false;
            }

            return (bool) ($hostConfig['report_5xx'] ?? $this->config->get('gserverlesssupport.http.telemetry.report_5xx', true));
        }

        // 4xx Client Errors
        if ($response->clientError()) {
            $allowed4xx = $hostConfig['report_4xx'] ?? $this->config->get('gserverlesssupport.http.telemetry.report_4xx', self::DEFAULT_REPORT_4XX);

            if (false === $allowed4xx || [] === $allowed4xx) {
                return false;
            }

            return \in_array($status, (array) $allowed4xx, true);
        }

        return false;
    }

    /**
     * Resolve configuration options for a given host name and path.
     *
     * @return array<string,mixed>
     */
    protected function resolveHostConfig(string $host, string $path): array
    {
        $hosts = $this->config->get('gserverlesssupport.http.telemetry.hosts', []);

        if (empty($hosts) || !\is_array($hosts)) {
            return [];
        }

        $matched = UriMatcher::matchHostAndPath($hosts, $host, $path);

        return \is_array($matched) ? $matched : [];
    }

    /**
     * Check if an HTTP 500 response contains a client/sender-side SOAP Fault XML.
     */
    protected function isSoapClientFault(Response $response): bool
    {
        $body = trim($response->body());
        if ('' === $body || 1 !== preg_match('/<([a-zA-Z0-9_-]+:)?Fault[\s>]/i', $body)) {
            return false;
        }

        $doc                   = new \DOMDocument();
        $prevUseInternalErrors = libxml_use_internal_errors(true);
        $loaded                = $doc->loadXML($body);
        libxml_clear_errors();
        libxml_use_internal_errors($prevUseInternalErrors);

        if (!$loaded) {
            return false;
        }

        $stripPrefix = static fn (string $qname): string => str_contains($qname, ':')
            ? substr($qname, (int) strpos($qname, ':') + 1)
            : $qname;

        foreach ($doc->getElementsByTagName('*') as $element) {
            if (0 !== strcasecmp($stripPrefix($element->nodeName), 'Fault')) {
                continue;
            }

            foreach ($element->getElementsByTagName('*') as $child) {
                $childName  = $stripPrefix($child->nodeName);
                $parentName = $child->parentNode instanceof \DOMElement
                    ? $stripPrefix($child->parentNode->nodeName)
                    : '';

                $isFaultCode = 0 === strcasecmp($childName, 'faultcode');
                $isCodeValue = 0 === strcasecmp($childName, 'Value')
                    && (0 === strcasecmp($parentName, 'Code') || 0 === strcasecmp($parentName, 'Subcode'));

                if (!$isFaultCode && !$isCodeValue) {
                    continue;
                }

                $rawCode = trim((string) $child->textContent);
                if ('' === $rawCode) {
                    continue;
                }

                $unprefixed = $stripPrefix($rawCode);
                if (1 === preg_match('/^(Client|Sender|FailedAuthentication|ExpiredSecurityToken|InvalidSecurityToken|Validation|Invalid)(\b|\.)/i', $unprefixed)) {
                    return true;
                }
            }
        }

        return false;
    }
}
