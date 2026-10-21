<?php

declare(strict_types=1);

namespace AffordableMobiles\GServerlessSupportLaravel\Auth\Token;

use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\Cache;
use Psr\SimpleCache\CacheInterface;

class TokenCache
{
    public const DEFAULT_BUFFER_SECONDS = 120;
    public const DEFAULT_FALLBACK_TTL   = 3600;
    public const MIN_CACHE_TTL_SECONDS  = 30;

    /**
     * Generate a collision-free SHA-256 cache key based on identity parameters.
     *
     * @param array<string,mixed> $params
     */
    public static function key(array $params): string
    {
        $normalized = self::normalizeForKey($params);

        return 'outbound_token_'.hash('sha256', serialize($normalized));
    }

    /**
     * Recursively normalize parameters into a deterministic, safely serializable structure
     * (sorting associative arrays and converting Closures/objects into stable fingerprints).
     */
    public static function normalizeForKey(mixed $value, int $depth = 0): mixed
    {
        if ($depth >= 6) {
            return \is_scalar($value) || null === $value
                ? $value
                : (\is_object($value) ? $value::class : \gettype($value));
        }

        if (\is_array($value)) {
            if (!array_is_list($value)) {
                ksort($value);
            }

            $out = [];
            foreach ($value as $k => $v) {
                $out[$k] = self::normalizeForKey($v, $depth + 1);
            }

            return $out;
        }

        if ($value instanceof \Closure) {
            try {
                $ref         = new \ReflectionFunction($value);
                $static      = self::normalizeForKey($ref->getStaticVariables(), $depth + 1);
                $closureThis = $ref->getClosureThis();

                return [
                    '__closure' => ($ref->getFileName() ?: 'runtime').':'.$ref->getStartLine().'-'.$ref->getEndLine(),
                    'static'    => $static,
                    'this'      => null !== $closureThis ? self::normalizeForKey($closureThis, $depth + 1) : null,
                ];
            } catch (\Throwable) {
                return '__closure:'.spl_object_id($value);
            }
        }

        if (\is_object($value)) {
            try {
                $ref   = new \ReflectionObject($value);
                $props = [];
                foreach ($ref->getProperties() as $prop) {
                    $propVal = $prop->getValue($value);
                    if (\is_scalar($propVal) || null === $propVal || \is_array($propVal)) {
                        $props[$prop->getName()] = self::normalizeForKey($propVal, $depth + 1);
                    }
                }
                ksort($props);

                return [
                    '__class' => $value::class,
                    'props'   => $props,
                ];
            } catch (\Throwable) {
                return '__object:'.$value::class.':'.spl_object_id($value);
            }
        }

        if (\is_resource($value)) {
            return '__resource:'.get_resource_type($value);
        }

        return $value;
    }

    /**
     * Retrieve an item from the instance-scoped cache, or execute the given Closure and store the result.
     */
    public static function remember(
        string $key,
        callable $callback,
        int $fallbackTtl = self::DEFAULT_FALLBACK_TTL,
        int $bufferSeconds = self::DEFAULT_BUFFER_SECONDS,
    ): string {
        $cache = self::store();

        $cached = $cache->get($key);
        if (null !== $cached && '' !== $cached) {
            return (string) $cached;
        }

        $result = $callback();

        // Callback can return either ['token' => ..., 'expires_in' => ...] or just string token
        if (\is_array($result)) {
            $token     = (string) ($result['token'] ?? $result['access_token'] ?? '');
            $expiresIn = (int) ($result['expires_in'] ?? $fallbackTtl);
        } else {
            $token     = (string) $result;
            $expiresIn = $fallbackTtl;
        }

        if ('' !== $token && $expiresIn > 0) {
            $effectiveBuffer = max(0, $bufferSeconds);
            $ttl             = $expiresIn > self::MIN_CACHE_TTL_SECONDS
                ? max(self::MIN_CACHE_TTL_SECONDS, $expiresIn - $effectiveBuffer)
                : max(1, $expiresIn - min($effectiveBuffer, (int) floor($expiresIn / 2)));

            if ($ttl > 0) {
                $cache->put($key, $token, $ttl);
            }
        }

        return $token;
    }

    /**
     * Invalidate a cached token (e.g. after a 401 response).
     */
    public static function forget(string $key): bool
    {
        return self::store()->forget($key);
    }

    /**
     * Access the instance-scoped cache repository.
     */
    protected static function store(): CacheInterface|Repository
    {
        try {
            return Cache::store('instance-scoped');
        } catch (\Throwable) {
            return Cache::store();
        }
    }
}
