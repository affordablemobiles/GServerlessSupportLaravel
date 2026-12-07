<?php

declare(strict_types=1);

namespace AffordableMobiles\GServerlessSupportLaravel\Security\Redaction;

use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Psr\Http\Message\MessageInterface;

class ExceptionRedactor
{
    public const DEFAULT_SUMMARY_LENGTH = 250;

    /**
     * Extra lookahead bytes read beyond the truncation limit so URLs spanning the summary cutoff
     * can be redacted completely before truncating while keeping response-body reads bounded.
     */
    protected const SUMMARY_READ_LOOKAHEAD_BYTES = 4096;

    /**
     * Redact URLs inside an exception's message in-place (preserving object identity for deduplication)
     * and optionally detach its causal chain.
     */
    public static function redactChain(\Throwable $exception, bool $detachPrevious = false): \Throwable
    {
        $curr = $exception;
        while ($curr instanceof \Throwable) {
            $next      = $curr->getPrevious();
            $baseClass = $curr instanceof \Error ? \Error::class : \Exception::class;

            try {
                $msgProp = new \ReflectionProperty($baseClass, 'message');
                $msgProp->setAccessible(true);

                $sanitizedMessage = $curr instanceof RequestException
                    ? self::prepareSanitizedRequestExceptionMessage($curr)
                    : UrlRedactor::redactInText($curr->getMessage());

                $msgProp->setValue($curr, $sanitizedMessage);

                if ($curr instanceof RequestException && property_exists($curr, 'hasBeenSummarized')) {
                    $curr->hasBeenSummarized = true;
                }
            } catch (\Throwable) {
                // Ignore reflection errors on this node and continue scrubbing the remaining chain
            }

            if ($detachPrevious && $curr === $exception && null !== $next) {
                try {
                    $prevProp = new \ReflectionProperty($baseClass, 'previous');
                    $prevProp->setAccessible(true);
                    $prevProp->setValue($curr, null);
                } catch (\Throwable) {
                    // Ignore reflection errors
                }
            }

            $curr = $next;
        }

        return $exception;
    }

    /**
     * Produce a printable, URL-redacted summary of a PSR-7 message body by reading a bounded
     * prefix, redacting credentials before truncation, and conservatively redacting any incomplete
     * trailing URL that straddles the bounded read boundary.
     */
    public static function summarizeBody(MessageInterface $message, int $truncateAt = self::DEFAULT_SUMMARY_LENGTH): ?string
    {
        if ($truncateAt <= 0) {
            return null;
        }

        $body = $message->getBody();

        if (!$body->isSeekable() || !$body->isReadable()) {
            return null;
        }

        $size = $body->getSize();
        if (0 === $size) {
            return null;
        }

        $readLimit = $truncateAt + self::SUMMARY_READ_LOOKAHEAD_BYTES;
        $body->rewind();

        try {
            $raw = '';
            while (\strlen($raw) < $readLimit + 4 && !$body->eof()) {
                $chunk = $body->read(($readLimit + 4) - \strlen($raw));
                if ('' === $chunk) {
                    break;
                }
                $raw .= $chunk;
            }

            if ('' === $raw) {
                return null;
            }

            $readWasTruncated = false;
            $readLookahead    = '';
            if (\strlen($raw) > $readLimit) {
                $readWasTruncated = true;
                $readLookahead    = substr($raw, $readLimit, 3);
                $raw              = substr($raw, 0, $readLimit);
            } elseif (null !== $size && $size > \strlen($raw)) {
                $readWasTruncated = true;
            }

            if ($readWasTruncated && '' !== $readLookahead && 1 !== preg_match('//u', $raw)) {
                $raw = self::trimTrailingIncompleteUtf8Character($raw, $readLookahead);
            }
        } finally {
            $body->rewind();
        }

        if ($readWasTruncated) {
            $raw = UrlRedactor::redactIncompleteTrailingUrl($raw);
        }

        $sanitized    = UrlRedactor::redactInText($raw);
        $wasTruncated = $readWasTruncated || \strlen($sanitized) > $truncateAt;

        if (\strlen($sanitized) > $truncateAt) {
            $summary = substr($sanitized, 0, $truncateAt);
            if (1 !== preg_match('//u', $summary)) {
                $summary = self::trimTrailingIncompleteUtf8Character($summary, substr($sanitized, $truncateAt, 3));
            }
        } else {
            $summary = $sanitized;
        }

        // Matches any printable character, including unicode characters:
        // letters, marks, numbers, punctuation, spacing, and separators.
        if (0 !== preg_match('/[^\pL\pM\pN\pP\pS\pZ\n\r\t]/u', $summary)) {
            return null;
        }

        return $wasTruncated ? $summary.' (truncated...)' : $summary;
    }

    private static function prepareSanitizedRequestExceptionMessage(RequestException $exception): string
    {
        try {
            $response = $exception->response;
            if (!$response instanceof Response) {
                return UrlRedactor::redactInText($exception->getMessage());
            }

            $status      = $response->status();
            $message     = "HTTP request returned status code {$status}";
            $truncateAt  = $exception->truncateExceptionsAt ?? RequestException::$truncateAt;
            $psrResponse = $response->toPsrResponse();

            if (\is_int($truncateAt)) {
                $summary = self::summarizeBody($psrResponse, $truncateAt);

                return null !== $summary ? $message.":\n{$summary}\n" : $message;
            }
        } catch (\Throwable) {
            // Fall back to redacting the existing message if the response stream cannot be re-read
        }

        return UrlRedactor::redactInText($exception->getMessage());
    }

    private static function trimTrailingIncompleteUtf8Character(string $text, string $lookahead): string
    {
        $length = \strlen($text);
        if (0 === $length) {
            return $text;
        }

        $start = $length - 1;
        while ($start >= 0) {
            $byte = \ord($text[$start]);
            if ($byte < 0x80 || $byte > 0xBF) {
                break;
            }
            --$start;
        }

        if ($start < 0) {
            return $text;
        }

        $lead = \ord($text[$start]);
        if ($lead >= 0xC2 && $lead <= 0xDF) {
            $expectedLength = 2;
        } elseif ($lead >= 0xE0 && $lead <= 0xEF) {
            $expectedLength = 3;
        } elseif ($lead >= 0xF0 && $lead <= 0xF4) {
            $expectedLength = 4;
        } else {
            return $text;
        }

        $availableLength = $length - $start;
        if ($availableLength >= $expectedLength) {
            return $text;
        }

        $sequence = substr($text, $start).substr($lookahead, 0, $expectedLength - $availableLength);
        if (\strlen($sequence) !== $expectedLength || 1 !== preg_match('//u', $sequence)) {
            return $text;
        }

        return substr($text, 0, $start);
    }
}
