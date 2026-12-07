<?php

declare(strict_types=1);

namespace AffordableMobiles\GServerlessSupportLaravel\Http\Telemetry\Exceptions;

use AffordableMobiles\GServerlessSupportLaravel\Security\Redaction\ExceptionRedactor;
use AffordableMobiles\GServerlessSupportLaravel\Security\Redaction\UrlRedactor;
use Illuminate\Http\Client\HttpClientException;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\Response;

abstract class UpstreamHttpException extends HttpClientException
{
    public const DEFAULT_SUMMARY_LENGTH = ExceptionRedactor::DEFAULT_SUMMARY_LENGTH;

    public function __construct(
        public readonly Request $request,
        public readonly Response $response,
        ?\Throwable $previous = null,
        ?int $summaryTruncateAt = self::DEFAULT_SUMMARY_LENGTH,
    ) {
        if (null !== $previous) {
            ExceptionRedactor::redactChain($previous, true);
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
            'http_url'    => UrlRedactor::redact($this->request->url()),
            'http_path'   => UrlRedactor::redactPath(parse_url($this->request->url(), PHP_URL_PATH) ?? '/'),
            'http_status' => $this->getStatus(),
        ];
    }

    /**
     * Build the structured multi-line exception message.
     */
    protected function prepareMessage(Request $request, Response $response, ?int $truncateAt): string
    {
        $status = $response->status();
        $url    = UrlRedactor::redact($request->url());
        $host   = parse_url($request->url(), PHP_URL_HOST) ?? 'unknown-host';
        $method = $request->method();
        $reason = $response->reason();

        $firstLine = \sprintf('[%s] %s -> %d %s', $host, $method, $status, $reason);
        $urlLine   = \sprintf('URL: %s', $url);

        if (null === $truncateAt || $truncateAt <= 0) {
            return \sprintf("%s\n%s", $firstLine, $urlLine);
        }

        $psrResponse = $response->toPsrResponse();
        $bodySummary = ExceptionRedactor::summarizeBody($psrResponse, $truncateAt);

        return null !== $bodySummary
            ? \sprintf("%s\n%s\nResponse summary:\n%s", $firstLine, $urlLine, $bodySummary)
            : \sprintf("%s\n%s", $firstLine, $urlLine);
    }
}
