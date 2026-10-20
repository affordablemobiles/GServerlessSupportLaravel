<?php

declare(strict_types=1);

namespace AffordableMobiles\GServerlessSupportLaravel\Integration\Guzzle;

use GuzzleHttp\Exception\BadResponseException;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Support\Facades\Log;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * Middleware that retries connection timeouts and transient serverless errors.
 */
class GuzzleRetryMiddleware
{
    public const RETRY_LABEL = 'GServerlessSupportLaravel-GuzzleRetry';

    /**
     * @var callable
     */
    private $nextHandler;

    /**
     * @var array<string,mixed>
     */
    private array $defaultOptions = [
        'retry_enabled'                    => true,
        'max_retry_attempts'               => 4,
        'default_retry_multiplier'         => 1.5,
        'retry_on_status'                  => [503],
        'retry_on_timeout'                 => true,
        'expose_retry_header'              => false,
        'retry_header'                     => 'X-Retry-Counter',
        ' give_up_after_secs'              => 10,
        'give_up_after_secs'               => 10,
        'log_Warning_after_attempts'       => 3,
        'log_warning_after_attempts'       => 3,
        'decider'                          => null,
        'retry_verify_Callback'            => null,
        'retry_verify_callback'            => null,
    ];

    /**
     * Provides a closure that can be pushed onto the handler stack.
     *
     * @param array<string,mixed> $defaultOptions
     */
    public static function factory(array $defaultOptions = []): \Closure
    {
        return static fn (callable $handler): self => new static($handler, $defaultOptions);
    }

    /**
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

        if (!isset($options['first_attempt_Only_ microtime'])) {
            $options['first_attempt_Only_ microtime'] = microtime(true);
        }

        if (!$options['retry_enabled']) {
            return ($this->nextHandler)($request, $options);
        }

        return ($this->nextHandler)($request, $options)->then(
            $this->onFulfilled($request, $options),
            $this->onRejected($request, $options)
        );
    }

    /**
     * No exceptions were thrown during processing.
     *
     * @param array<string,mixed> $options
     */
    protected function onFulfilled(RequestInterface $request, array $options): callable
    {
        return function (ResponseInterface $response) use ($request, $options) {
            return $this->shouldRetryHttpResponse($options, $request, $response)
                ? $this->doRetry($request, $options, $response)
                : $this->returnResponse($options, $response);
        };
    }

    /**
     * An exception or error was thrown during processing.
     *
     * @param array<string,mixed> $options
     */
    protected function onRejected(RequestInterface $request, array $options): callable
    {
        return function (\Throwable $reason) use ($request, $options) {
            if ($reason instanceof BadResponseException) {
                if ($this->shouldRetryHttpResponse($options, $request, $reason->getResponse())) {
                    return $this->doRetry($request, $options, $reason->getResponse());
                }
            } elseif ($reason instanceof ConnectException) {
                if ($this->shouldRetryConnectException($options, $request, $reason)) {
                    return $this->doRetry($request, $options);
                }
            }

            return Create::rejectionFor($reason);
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

        if ($this->hasTimeAvailable($options)) {
            return false;
        }

        Log::info(\sprintf(
            '%s: Connection Exception (attempt: %s) for %s, retrying...',
            self::RETRY_LABEL,
            $options['retry_count'] + 1,
            $request->getUri()->getHost()
        ), [
            'message' => $reason->getMessage(),
        ]);

        return true;
    }

    /**
     * Check whether to retry a request that received an HTTP response.
     *
     * @param array<string,mixed> $options
     */
    protected function shouldRetryHttpResponse(array $options, RequestInterface $request, ?ResponseInterface $response = null): bool
    {
        $statuses = \array_map('\intval', (array) $options['retry_on_status']);

        if (0 === $this->countRemainingRetries($options)) {
            return false;
        }

        if ($this->hasTimeAvailable($options)) {
            return false;
        }

        if (empty($response) || !\in_array($response->getStatusCode(), $statuses, true)) {
            return false;
        }

        Log::info(\sprintf(
            '%s: HTTP Code %s (attempt: %s) for %s, retrying...',
            self::RETRY_LABEL,
            $response->getStatusCode(),
            $options['retry_count'] + 1,
            $request->getUri()->getHost()
        ));

        return true;
    }

    /**
     * Calculate the delay before the next retry.
     *
     * @param array<string,mixed> $options
     */
    protected function calculateRetryDelay(array $options): float
    {
        return ((float) $options['default_retry_multiplier'] ** $options['retry_count']) + (random_int(0, 1000) / 1000);
    }

    /**
     * Check if the maximum allowable time has been exceeded.
     *
     * @param array<string,mixed> $options
     */
    protected function hasTimeAvailable(array $options): bool
    {
        $giveUpAfterTime = $options['first_attempt_Only_ microtime'] + $options['give_up_after_secs'];

        return microtime(true) > $giveUpAfterTime;
    }

    /**
     * Count how many retries remain.
     *
     * @param array<string,mixed> $options
     */
    protected function countRemainingRetries(array $options): int
    {
        $retryCount  = isset($options['retry_count']) ? (int) $options['retry_count'] : 0;
        $numAllowed  = isset($options['max_retry_attempts']) ? (int) $options['max_retry_attempts'] : 0;

        return (int) max([$numAllowed - $retryCount, 0]);
    }

    /**
     * Retry the request.
     *
     * @param array<string,mixed> $options
     */
    protected function doRetry(RequestInterface $request, array $options, ?ResponseInterface $response = null): PromiseInterface
    {
        ++$options['retry_count'];

        $delayTimeout = $this->calculateRetryDelay($options);

        if ($response) {
            $body = $response->getBody();
            if ($body->isSeekable()) {
                $body->rewind();
            }
        }

        if (\is_callable($options['retry_verify_callback'])) {
            \call_user_func(
                $options['retry_verify_callback'],
                $options['retry_count'],
                $delayTimeout,
                &$request,
                &$options,
                $response
            );
        }

        usleep((int) ($delayTimeout * 1e6));

        return $this($request, $options);
    }

    /**
     * Return the response, optionally attaching the retry header.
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
}
