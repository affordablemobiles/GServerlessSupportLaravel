<?php

declare(strict_types=1);

namespace AffordableMobiles\GServerlessSupportLaravel\Http\Support;

use Illuminate\Support\Str;
use Psr\Http\Message\UriInterface;

class UriMatcher
{
    private const TRANSPORT_KEYS = [
        'proxy',
        'verify',
        'resolve',
    ];

    /**
     * Match a URI (or host and path) against a pattern mapping array.
     *
     * @param array<string,mixed> $map
     */
    public static function match(array $map, string|UriInterface $uri): mixed
    {
        [$host, $path] = self::parseUri($uri);

        return self::matchHostAndPath($map, $host, $path);
    }

    /**
     * Match a host and path against a pattern mapping array.
     *
     * @param array<string,mixed> $map
     */
    public static function matchHostAndPath(array $map, string $host, string $path = '/'): mixed
    {
        if (empty($map)) {
            return null;
        }

        $host = strtolower(trim($host));
        $path = '/'.ltrim(trim($path), '/');

        $candidates       = [];
        $hostOnlyDefaults = [];

        foreach ($map as $rawKey => $value) {
            $trimmedKey = trim((string) $rawKey);

            // 1. Key contains a path component (e.g. 'host/path' or 'host/path/*')
            if (str_contains($trimmedKey, '/')) {
                [$hostPart, $pathPart] = explode('/', $trimmedKey, 2);
                $hostPattern           = strtolower(trim($hostPart));
                $pathPattern           = '/'.$pathPart;

                if (Str::is($hostPattern, $host) && Str::is($pathPattern, $path)) {
                    $candidates[] = [
                        'host_score' => self::calculateScore($hostPattern, null),
                        'score'      => self::calculateScore($hostPattern, $pathPattern),
                        'value'      => $value,
                    ];
                }

                continue;
            }

            // 2. Key is host-only (exact match, wildcard, or catch-all '*')
            $hostKey = strtolower($trimmedKey);
            if (Str::is($hostKey, $host)) {
                $hostScore = self::calculateScore($hostKey, null);

                if (\is_array($value) && !self::isPathMap($value)) {
                    $hostOnlyDefaults[] = [
                        'host_score' => $hostScore,
                        'score'      => $hostScore,
                        'value'      => $value,
                    ];
                }

                if (\is_array($value) && isset($value['paths']) && \is_array($value['paths'])) {
                    foreach ($value['paths'] as $subPath => $subValue) {
                        $subPathPattern = '/'.ltrim((string) $subPath, '/');
                        if (Str::is($subPathPattern, $path)) {
                            $merged = \is_array($subValue) ? array_merge($value, $subValue) : $subValue;
                            if (\is_array($merged)) {
                                unset($merged['paths']);
                            }
                            $candidates[] = [
                                'host_score' => $hostScore,
                                'score'      => self::calculateScore($hostKey, $subPathPattern),
                                'value'      => $merged,
                            ];
                        }
                    }
                }

                if (\is_array($value) && self::isPathMap($value)) {
                    foreach ($value as $subPath => $subValue) {
                        $subPathPattern = '/'.ltrim((string) $subPath, '/');
                        if (Str::is($subPathPattern, $path)) {
                            $candidates[] = [
                                'host_score' => $hostScore,
                                'score'      => self::calculateScore($hostKey, $subPathPattern),
                                'value'      => $subValue,
                            ];
                        }
                    }

                    continue;
                }

                $candidates[] = [
                    'host_score' => $hostScore,
                    'score'      => $hostScore,
                    'value'      => $value,
                ];
            }
        }

        if (empty($candidates)) {
            return null;
        }

        usort(
            $candidates,
            static fn (array $a, array $b): int => ($b['host_score'] <=> $a['host_score'])
                ?: ($b['score'] <=> $a['score'])
        );

        $winner          = $candidates[0]['value'];
        $winnerHostScore = $candidates[0]['host_score'];

        // Inherit shared network transport options (proxy, verify, resolve) from matching host-level config of equal or higher host specificity
        if (\is_array($winner) && !empty($hostOnlyDefaults)) {
            usort($hostOnlyDefaults, static fn (array $a, array $b): int => $b['score'] <=> $a['score']);
            if ($hostOnlyDefaults[0]['host_score'] >= $winnerHostScore) {
                $hostBase = $hostOnlyDefaults[0]['value'];
                foreach (self::TRANSPORT_KEYS as $tKey) {
                    if (\array_key_exists($tKey, $hostBase) && !\array_key_exists($tKey, $winner)) {
                        $winner[$tKey] = $hostBase[$tKey];
                    }
                }
            }
        }

        return $winner;
    }

    /**
     * Parse host and path from a UriInterface or string.
     *
     * @return array{0: string, 1: string}
     */
    public static function parseUri(string|UriInterface $uri): array
    {
        if ($uri instanceof UriInterface) {
            return [
                $uri->getHost(),
                $uri->getPath() ?: '/',
            ];
        }

        $str = (string) $uri;

        if (str_contains($str, '://')) {
            $host = parse_url($str, PHP_URL_HOST) ?? '';
            $path = parse_url($str, PHP_URL_PATH) ?: '/';

            return [$host, $path];
        }

        if (str_contains($str, '/')) {
            [$h, $p] = explode('/', $str, 2);

            return [$h, '/'.$p];
        }

        return [$str, '/'];
    }

    /**
     * Check if an array represents a path-to-value map (e.g. ['/v1/*' => 'aud-1', '*' => 'aud-2']).
     */
    private static function isPathMap(array $arr): bool
    {
        if (empty($arr) || isset($arr['audience']) || isset($arr['report_5xx']) || isset($arr['driver']) || isset($arr['type'])) {
            return false;
        }

        foreach (array_keys($arr) as $k) {
            if (\is_string($k) && (str_starts_with($k, '/') || '*' === $k)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Calculate specificity score for a host and path pattern combination.
     *
     * Host specificity strictly outranks path specificity:
     * Exact host (10000+) > Wildcard host (1000+) > Global catch-all '*' (100+).
     */
    private static function calculateScore(string $hostPattern, ?string $pathPattern): int
    {
        $score = 0;

        if ('*' === $hostPattern) {
            $score += 100;
        } elseif (str_contains($hostPattern, '*')) {
            $score += 1000 + \strlen($hostPattern);
        } else {
            $score += 10000 + \strlen($hostPattern);
        }

        if (null !== $pathPattern) {
            if ('/*' === $pathPattern || '*' === $pathPattern) {
                $score += 50;
            } elseif (str_contains($pathPattern, '*')) {
                $score += 200 + \strlen($pathPattern);
            } else {
                $score += 500 + \strlen($pathPattern);
            }
        }

        return $score;
    }
}
