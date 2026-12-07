<?php

declare(strict_types=1);

namespace AffordableMobiles\GServerlessSupportLaravel\Integration\Guzzle;

use GuzzleHttp\Exception\ConnectException;

class Tools
{
    /**
     * Deterministically evaluate cURL handlerContext for CURLE_OPERATION_TIMEDOUT (errno 28).
     *
     * Returns true when pretransfer_time <= 0.0 (timed out during DNS/TCP/Proxy/TLS before any
     * HTTP request bytes were sent), false when pretransfer_time > 0.0 (response timeout after
     * request transmission began), or null when cURL timing context is absent/inapplicable.
     */
    public static function isPreTransmissionTimeout(ConnectException $ex): ?bool
    {
        $context = $ex->getHandlerContext();
        if (
            [] !== $context
            && isset($context['errno'])
            && is_numeric($context['errno'])
            && (int) $context['errno'] === (\defined('CURLE_OPERATION_TIMEDOUT') ? CURLE_OPERATION_TIMEDOUT : 28)
            && \array_key_exists('pretransfer_time', $context)
            && is_numeric($context['pretransfer_time'])
        ) {
            return (float) $context['pretransfer_time'] <= 0.0;
        }

        return null;
    }

    public static function isConnectionError(\Throwable $ex, float $timeout = 2, ?float $totalTimeout = null): bool
    {
        if (!$ex instanceof ConnectException) {
            return false;
        }

        $preTransmission = self::isPreTransmissionTimeout($ex);
        if (null !== $preTransmission) {
            return $preTransmission;
        }

        $message = $ex->getMessage();

        if (1 === preg_match('/Proxy CONNECT aborted due to timeout|SSL connection timeout|Failed to connect to [^\r\n]+: (Connection )?(timed out|time-out)/i', $message)) {
            return true;
        }

        if (1 === preg_match('/(?P<phase>Operation|Connection|Resolving) (timed out|timeout) after (?P<ms>[0-9]+) (ms|milliseconds)/i', $message, $matches)) {
            if ($timeout <= 0) {
                return true;
            }

            $elapsedMs  = (int) $matches['ms'];
            $expectedMs = (int) round($timeout * 1000.0);
            $minMs      = max(0, $expectedMs - 50);
            $maxMs      = $expectedMs + 999;

            if ('operation' === strtolower($matches['phase']) && null !== $totalTimeout && $totalTimeout > $timeout) {
                $totalMs = (int) round($totalTimeout * 1000.0);
                $maxMs   = min($maxMs, max($expectedMs, $totalMs - 50));
            }

            return $elapsedMs >= $minMs && $elapsedMs <= $maxMs;
        }

        return false;
    }

    /**
     * @deprecated retained for backwards compatibility with subclasses; isConnectionError() evaluates millisecond bounds directly
     */
    protected static function getRegexp(string $timeout): string
    {
        $msPattern = '' === $timeout ? '[0-9]+' : preg_quote($timeout, '/').'[0-9]{3}';

        return '/'.implode('|', [
            '(Operation|Connection|Resolving) (timed out|timeout) after '.$msPattern.' (ms|milliseconds)',
            'Proxy CONNECT aborted due to timeout',
            'SSL connection timeout',
        ]).'/';
    }
}
