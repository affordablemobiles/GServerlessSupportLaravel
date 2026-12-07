<?php

declare(strict_types=1);

namespace AffordableMobiles\GServerlessSupportLaravel\Http\Middleware;

use AffordableMobiles\GServerlessSupportLaravel\Integration\Guzzle\Tools;
use AffordableMobiles\GServerlessSupportLaravel\Security\Redaction\UrlRedactor;
use AffordableMobiles\GServerlessSupportLaravel\Trace\Instrumentation\SimpleSpan;
use Google\Cloud\Core\ExponentialBackoff;
use GuzzleHttp\Exception\BadResponseException;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Support\Facades\Log;
use OpenTelemetry\API\Instrumentation\CachedInstrumentation;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * GuzzleRetryMiddleware is a Guzzle Middleware that implements exponential backoff retry
 * for a sensible range of connection error cases we might experience in Google Serverless,
 * with logging so that the frequency of the errors are still visible, while ensuring a solid level of reliability.
 *
 * Adapted from the awesome:
 *  https://github.com/caseyamcl/guzzle_retry_middleware
 */
class GuzzleRetryMiddleware
{
    // HTTP date format
    public const DATE_FORMAT = 'D, d M Y H:i:s T';

    // Default retry header (off by default; configurable)
    public const DEFAULT_RETRY_HEADER = 'X-Retry-Counter';

    // Default retry-after header
    public const RETRY_AFTER_HEADER = 'Retry-After';

    // Default connect timeout in seconds (kept short so retries fit inside give_up_after_secs)
    public const DEFAULT_CONNECT_TIMEOUT = 2;

    /**
     * @var array<string,mixed>
     */
    private $defaultOptions = [
        // Retry enabled. Toggle retry on or off per request
        'retry_enabled' => true,

        // Default connect_timeout (supports integer or fractional seconds, e.g. 1.5)
        'connect_timeout' => self::DEFAULT_CONNECT_TIMEOUT,

        // Optional fixed or callback delay in milliseconds (overrides exponential backoff when set;
        // Retry-After response headers still take precedence). Accepts int|float or callable(int $count, ?ResponseInterface $response): int|float
        'retry_delay_ms' => null,

        // Optional upper cap in milliseconds applied to client-computed retry delays (exponential backoff / callbacks)
        'max_retry_delay_ms' => null,

        // If server doesn't provide a Retry-After header and retry_delay_ms is not set, scale exponential backoff delay
        // NOTE: This can either be a float multiplier, or a callable returning delay in seconds (accepts 1-indexed count and response|null)
        'default_retry_multiplier' => 1.5,

        // Set a maximum number of retry attempts per request
        'max_retry_attempts' => 4,

        // Maximum structural timeout before we give up
        'give_up_after_secs' => 10,

        // Set to true to retry only if the HTTP Retry-After header is specified
        'retry_only_if_retry_after_header' => false,

        // Only retry when status is equal to these response codes
        'retry_on_status' => ['503', '429'],

        // Callback to trigger before delay occurs (accepts count, delay, request, response, options)
        'on_retry_callback' => null,

        // Retry on connect timeout?
        'retry_on_timeout' => true,

        // Add the number of retries to an X-Header
        'expose_retry_header' => false,

        // The header key
        'retry_header' => self::DEFAULT_RETRY_HEADER,

        // The retry after header key
        'retry_after_header' => self::RETRY_AFTER_HEADER,

        // Date format
        'retry_after_date_format' => self::DATE_FORMAT,

        // Function to use instead of usleep
        'sleep_function' => 'usleep',
    ];

    /**
     * @var callable
     */
    private $nextHandler;

    /**
     * GuzzleRetryMiddleware constructor.
     *
     * @param array<string,mixed> $defaultOptions
     */
    final public function __construct(callable $nextHandler, array $defaultOptions = [])
    {
        $this->nextHandler    = $nextHandler;
        $this->defaultOptions = array_replace($this->defaultOptions, $defaultOptions);
    }

    /**
     * @param array<string,mixed> $options
     */
    public function __invoke(RequestInterface $request, array $options): PromiseInterface
    {
        // Prevent duplicate nested retry middleware instances from running on the same request
        // while allowing the owning instance to execute its own recursive retry attempts.
        $instanceId = spl_object_id($this);
        if (isset($options['_gserverless_retry_owner']) && $options['_gserverless_retry_owner'] !== $instanceId) {
            return ($this->nextHandler)($request, $options);
        }
        $options['_gserverless_retry_owner']  = $instanceId;
        $options['_gserverless_retry_active'] = true;

        // Combine options with defaults specified by this middleware
        $options = array_replace($this->defaultOptions, $options);

        // Set the retry count if not already set
        if (!isset($options['retry_count'])) {
            $options['retry_count'] = 0;
        }

        if (!$options['retry_enabled']) {
            return ($this->nextHandler)($request, $options);
        }

        if (!isset($options['first_attempt_microtime'])) {
            $options['first_attempt_microtime'] = microtime(true);
        }

        try {
            $promise = ($this->nextHandler)($request, $options);
        } catch (BadResponseException|ConnectException $e) {
            return $this->onRejected($request, $options)($e);
        }

        return $promise->then(
            $this->onFulfilled($request, $options),
            $this->onRejected($request, $options)
        );
    }

    /**
     * No-args factory method that returns a closure to push onto the handler stack.
     *
     * @param array<string,mixed> $defaultOptions
     */
    public static function factory(array $defaultOptions = []): \Closure
    {
        return static fn (callable $handler): self => new static($handler, $defaultOptions);
    }

    /**
     * No exceptions were thrown during processing.
     *
     * Depending on where this middleware is in the stack, the response could still
     * be unsuccessful (e.g. 429 or 503), so check to see if it should be retried.
     *
     * @param array<string,mixed> $options
     */
    protected function onFulfilled(RequestInterface $request, array $options): callable
    {
        return function (ResponseInterface $response) use ($request, $options) {
            if ($this->shouldRetryHttpResponse($options, $request, $response)) {
                $retry = $this->tryRetry($request, $options, $response);
                if (null !== $retry) {
                    return $retry;
                }
            }

            return $this->returnResponse($options, $response);
        };
    }

    /**
     * An exception or error was thrown during processing.
     *
     * If the reason is a BadResponseException exception, check to see if the request can still be retried.
     * Or if this was a connection timeout exception, test to see if we should retry based usage options
     *
     * @param array<string,mixed> $options
     */
    protected function onRejected(RequestInterface $request, array $options): callable
    {
        return function (\Throwable $reason) use ($request, $options) {
            $retry = null;

            if ($reason instanceof BadResponseException) {
                $response = $reason->getResponse();
                if ($this->shouldRetryHttpResponse($options, $request, $response)) {
                    $retry = $this->tryRetry($request, $options, $response);
                }
            } elseif ($reason instanceof ConnectException && $this->shouldRetryConnectException($options, $request, $reason)) {
                $retry = $this->tryRetry($request, $options);
            }

            if (null !== $retry) {
                return $retry;
            }

            // If made it here, then we have decided not to retry the request
            if (class_exists('\GuzzleHttp\Promise\Create')) {
                return Create::rejectionFor($reason);
            }

            return \GuzzleHttp\Promise\rejection_for($reason);
        };
    }

    /**
     * Decide whether to retry on connect exception.
     *
     * @param array<string,mixed> $options
     */
    protected function shouldRetryConnectException(array $options, RequestInterface $request, ConnectException $reason): bool
    {
        if (false === $options['retry_on_timeout']) {
            return false;
        }

        if (0 === $this->countRemainingRetries($options)) {
            return false;
        }

        if (!$this->hasTimeAvailable($options)) {
            return false;
        }

        if (!$this->isRequestBodyReplayable($request)) {
            return false;
        }

        $connectTimeout = isset($options['connect_timeout']) && is_numeric($options['connect_timeout'])
            ? (float) $options['connect_timeout']
            : 2.0;
        $totalTimeout   = isset($options['timeout']) && is_numeric($options['timeout']) && (float) $options['timeout'] > 0
            ? (float) $options['timeout']
            : null;

        if (!Tools::isConnectionError($reason, $connectTimeout, $totalTimeout)) {
            return false;
        }

        // For non-idempotent methods (e.g. POST/PATCH), only retry pre-transmission connection establishment failures;
        // never retry ambiguous "Operation timed out" messages unless cURL handlerContext deterministically proves
        // pretransfer_time <= 0.0 (no HTTP bytes sent) or retry_non_idempotent is explicitly enabled.
        if (!$this->isIdempotentOrOptedIn($request, $options) && true !== Tools::isPreTransmissionTimeout($reason)) {
            $message = $reason->getMessage();
            if (1 === preg_match('/Operation (timed out|timeout)/i', $message)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Check whether to retry a request that received an HTTP response.
     *
     * @param array<string,mixed> $options
     *
     * @return bool TRUE if the response should be retried, FALSE if not
     */
    protected function shouldRetryHttpResponse(array $options, RequestInterface $request, ?ResponseInterface $response = null): bool
    {
        $statuses = array_map('\intval', (array) $options['retry_on_status']);

        if (0 === $this->countRemainingRetries($options)) {
            return false;
        }

        if (!$this->hasTimeAvailable($options)) {
            return false;
        }

        if (!$this->isIdempotentOrOptedIn($request, $options)) {
            return false;
        }

        if (!$this->isRequestBodyReplayable($request)) {
            return false;
        }

        if (empty($response) || !\in_array($response->getStatusCode(), $statuses, true)) {
            return false;
        }

        $retryAfterMicros = $this->parseRetryAfterMicroseconds($options, $response);
        if (!empty($options['retry_only_if_retry_after_header']) && null === $retryAfterMicros) {
            return false;
        }

        if (null !== $retryAfterMicros && !$this->hasTimeAvailable($options, $retryAfterMicros)) {
            return false;
        }

        return true;
    }

    /**
     * Check whether the request HTTP method is idempotent or non-idempotent retries were explicitly opted into.
     *
     * @param array<string,mixed> $options
     */
    protected function isIdempotentOrOptedIn(RequestInterface $request, array $options): bool
    {
        if (!empty($options['retry_non_idempotent'])) {
            return true;
        }

        $method = strtoupper($request->getMethod());

        return \in_array($method, ['GET', 'HEAD', 'OPTIONS', 'PUT', 'DELETE', 'TRACE'], true);
    }

    /**
     * Check if the request body stream can be replayed safely.
     */
    protected function isRequestBodyReplayable(RequestInterface $request): bool
    {
        $body = $request->getBody();

        if ($body->isSeekable()) {
            return true;
        }

        $size = $body->getSize();

        return 0 === $size && 0 === $body->tell();
    }

    /**
     * Count the number of retries remaining. Always returns 0 or greater.
     *
     * @param array<string,mixed> $options
     */
    protected function countRemainingRetries(array $options): int
    {
        $retryCount = isset($options['retry_count']) ? (int) $options['retry_count'] : 0;
        $numAllowed = isset($options['max_retry_attempts'])
            ? (int) $options['max_retry_attempts']
            : $this->defaultOptions['max_retry_attempts'];

        return (int) max([$numAllowed - $retryCount, 0]);
    }

    /**
     * Retry the request.
     *
     * @param array<string,mixed> $options
     */
    protected function doRetry(RequestInterface $request, array $options, ?ResponseInterface $response = null): PromiseInterface
    {
        // Increment the retry count
        ++$options['retry_count'];

        // Rewind seekable request body before re-sending
        $body = $request->getBody();
        if ($body->isSeekable() && $body->tell() > 0) {
            $body->rewind();
        }

        // Determine the delay timeout
        $delayTimeout = isset($options['_next_retry_delay_micros']) && is_numeric($options['_next_retry_delay_micros'])
            ? (float) $options['_next_retry_delay_micros']
            : $this->determineDelayTimeout($options, $response, (int) $options['retry_count']);
        unset($options['_next_retry_delay_micros']);

        // Phase 3: Trace exponential backoff sleep delay as active sub-span
        $instrumentation = new CachedInstrumentation('io.opentelemetry.contrib.php.guzzle');
        SimpleSpan::pre($instrumentation, 'GuzzleRetryMiddleware/backoff', [
            'http.retry_count'       => (string) $options['retry_count'],
            'http.retry_delay_ms'    => (string) round($delayTimeout / 1000, 2),
            'http.retry_status_code' => $response ? (string) $response->getStatusCode() : 'timeout',
        ]);

        $backoffException = null;
        $elapsed          = false;

        try {
            // Callback?
            $delayMicros = (int) round($delayTimeout);
            $callback    = $options['on_retry_callback'] ?? [$this, 'onRetry'];
            if (\is_callable($callback)) {
                ($callback)(
                    (int) $options['retry_count'],
                    $delayMicros,
                    $request,
                    $options,
                    $response,
                );
            }

            // Delay!
            \call_user_func($options['sleep_function'], $delayMicros);
            $elapsed = true;
        } catch (\Throwable $e) {
            $backoffException = $e;

            throw $e;
        } finally {
            SimpleSpan::post(
                $elapsed ? ['http.retry_delay' => 'elapsed'] : [],
                $backoffException,
            );
        }

        // Return
        return $this($request, $options);
    }

    /**
     * Default `on_retry_callback` handler, logs the fact we are retrying so it remains visible.
     *
     * @param array<string,mixed> $options
     */
    protected function onRetry(int $retryCount, int $delay, RequestInterface $request, array $options, ?ResponseInterface $response = null): void
    {
        $sanitizedUri = UrlRedactor::redact((string) $request->getUri());

        Log::info(\sprintf(
            'GuzzleRetryMiddleware Triggered: Request for %s %s failed, retry [%s/%s] in %ss',
            $request->getMethod(),
            $sanitizedUri,
            $retryCount,
            $options['max_retry_attempts'],
            round(((float) $delay) / 1e6, 3)
        ), [
            'method' => $request->getMethod(),
            'uri'    => $sanitizedUri,
            'status' => empty($response) ? null : $response->getStatusCode(),
        ]);
    }

    /**
     * Return the response, with retry header if enabled.
     *
     * @param array<string,mixed> $options
     */
    protected function returnResponse(array $options, ResponseInterface $response): ResponseInterface
    {
        if (false === $options['expose_retry_header'] || 0 === $options['retry_count']) {
            return $response;
        }

        return $response->withHeader($options['retry_header'], (string) $options['retry_count']);
    }

    /**
     * Determine the delay timeout (in microseconds) according to Retry-After, retry_delay_ms, or 0-indexed exponential backoff.
     *
     * @param array<string,mixed> $options
     *
     * @return float Delay timeout in microseconds
     */
    protected function determineDelayTimeout(array $options, ?ResponseInterface $response = null, ?int $retryCount = null): float
    {
        $retryAfterMicros = $this->parseRetryAfterMicroseconds($options, $response);
        if (null !== $retryAfterMicros) {
            return $retryAfterMicros;
        }

        $count = max(1, $retryCount ?? (int) ($options['retry_count'] ?? 1));

        if (isset($options['retry_delay_ms'])) {
            $delayMs = $options['retry_delay_ms'];
            if (\is_callable($delayMs)) {
                $delayMicros = max(0.0, (float) ($delayMs)($count, $response) * 1000.0);
            } elseif (is_numeric($delayMs)) {
                $delayMicros = max(0.0, (float) $delayMs * 1000.0);
            } else {
                $delayMicros = 0.0;
            }

            return $this->applyMaxRetryDelayCap($options, $delayMicros);
        }

        $multiplier = $options['default_retry_multiplier'] ?? 1.5;
        if (\is_callable($multiplier)) {
            $delayMicros = max(0.0, (float) ($multiplier)($count, $response) * 1e6);

            return $this->applyMaxRetryDelayCap($options, $delayMicros);
        }

        // ExponentialBackoff::calculateDelay() is 0-indexed (attempt 0 => 1-2s, attempt 1 => 2-3s, attempt 2 => 4-5s)
        $baseDelay = (float) ExponentialBackoff::calculateDelay($count - 1);
        if (is_numeric($multiplier) && 1.5 !== (float) $multiplier) {
            $baseDelay = max(0.0, $baseDelay * ((float) $multiplier / 1.5));
        }

        return $this->applyMaxRetryDelayCap($options, $baseDelay);
    }

    /**
     * Apply optional max_retry_delay_ms upper bound to client-computed delays.
     *
     * @param array<string,mixed> $options
     */
    protected function applyMaxRetryDelayCap(array $options, float $delayMicros): float
    {
        if (isset($options['max_retry_delay_ms']) && is_numeric($options['max_retry_delay_ms'])) {
            $capMicros = max(0.0, (float) $options['max_retry_delay_ms'] * 1000.0);

            return min($delayMicros, $capMicros);
        }

        return $delayMicros;
    }

    /**
     * Parse numeric or HTTP-date Retry-After header into microseconds if present on the response.
     *
     * @param array<string,mixed> $options
     */
    protected function parseRetryAfterMicroseconds(array $options, ?ResponseInterface $response = null): ?float
    {
        if (null === $response) {
            return null;
        }

        $headerName = (string) ($options['retry_after_header'] ?? self::RETRY_AFTER_HEADER);
        if (!$response->hasHeader($headerName)) {
            return null;
        }

        $raw = trim($response->getHeaderLine($headerName));
        if ('' === $raw) {
            return null;
        }

        if (is_numeric($raw)) {
            return max(0.0, (float) $raw * 1e6);
        }

        $dateFormat = (string) ($options['retry_after_date_format'] ?? self::DATE_FORMAT);
        $parsedDate = \DateTimeImmutable::createFromFormat($dateFormat, $raw);
        $timestamp  = false !== $parsedDate ? $parsedDate->getTimestamp() : strtotime($raw);

        if (false !== $timestamp) {
            return max(0.0, (float) ($timestamp - time()) * 1e6);
        }

        return null;
    }

    /**
     * Check if the maximum allowable time has NOT been exceeded (including an optional upcoming sleep delay).
     *
     * @param array<string,mixed> $options
     */
    protected function hasTimeAvailable(array $options, float $delayMicros = 0.0): bool
    {
        if (empty($options['give_up_after_secs'])) {
            return true;
        }

        $giveUpAfterTime = $options['first_attempt_microtime'] + abs((float) $options['give_up_after_secs']);

        return (microtime(true) + ($delayMicros / 1e6)) < $giveUpAfterTime;
    }

    /**
     * Compute backoff delay, verify remaining retry budget, and dispatch a retry if time permits.
     *
     * @param array<string,mixed> $options
     */
    private function tryRetry(RequestInterface $request, array $options, ?ResponseInterface $response = null): ?PromiseInterface
    {
        $delayTimeout = $this->determineDelayTimeout($options, $response, ((int) $options['retry_count']) + 1);
        if (!$this->hasTimeAvailable($options, $delayTimeout)) {
            return null;
        }

        $options['_next_retry_delay_micros'] = $delayTimeout;

        return $this->doRetry($request, $options, $response);
    }
}
