<?php

declare(strict_types=1);

namespace AffordableMobiles\GServerlessSupportLaravel\Integration\Guzzle;

use GuzzleHttp\Exception\ConnectException;

class Tools
{
    public static function isConnectionError(\Throwable $ex, float $timeout = 2, ?float $totalTimeout = null): bool
    {
        if (!$ex instanceof ConnectException) {
            return false;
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
     * @deprecated Retained for backwards compatibility with subclasses; isConnectionError() evaluates millisecond bounds directly.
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
