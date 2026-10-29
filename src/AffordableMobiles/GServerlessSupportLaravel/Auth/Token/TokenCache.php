<?php

declare(strict_types=1);

namespace AffordableMobiles\GServerlessSupportLaravel\Auth\Token;

use AffordableMobiles\GServerlessSupportLaravel\Integration\HttpClient\Support\CertificateMaterializer;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\Cache;
use Psr\SimpleCache\CacheInterface;

class TokenCache
{
    public const DEFAULT_BUFFER_SECONDS = 120;
    public const DEFAULT_FALLBACK_TTL   = 3600;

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
     * Check whether a non-empty token is currently present in the instance-scoped cache.
     */
    public static function has(string $key): bool
    {
        try {
            $cached = self::store()->get($key);

            return null !== $cached && '' !== $cached;
        } catch (\Throwable) {
            return false;
        }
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
                : (\is_object($value) ? '__object:'.$value::class.':'.spl_object_id($value) : \gettype($value));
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
            if (method_exists($value, 'getCacheIdentity')) {
                return [
                    '__class'    => $value::class,
                    '__identity' => self::normalizeForKey($value->getCacheIdentity(), $depth + 1),
                ];
            }

            try {
                $ref   = new \ReflectionObject($value);
                $props = [];
                foreach ($ref->getProperties() as $prop) {
                    $props[$prop->getName()] = self::normalizeForKey($prop->getValue($value), $depth + 1);
                }
                ksort($props);

                if ([] === $props) {
                    return '__object:'.$value::class.':'.spl_object_id($value);
                }

                return [
                    '__class' => $value::class,
                    'props'   => $props,
                ];
            } catch (\Throwable) {
                return '__object:'.$value::class.':'.spl_object_id($value);
            }
        }

        if (\is_resource($value)) {
            return '__resource:'.get_resource_type($value).':'.(int) $value;
        }

        return $value;
    }

    /**
     * Retrieve an item from the instance-scoped cache, or execute the given Closure under a per-key lock and store the result.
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

        return self::synchronize($key, static function () use ($cache, $key, $callback, $fallbackTtl, $bufferSeconds): string {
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
                $ttl = $expiresIn - max(0, $bufferSeconds);
                if ($ttl > 0) {
                    $cache->put($key, $token, $ttl);
                }
            }

            return $token;
        });
    }

    /**
     * Execute a callback under an exclusive cross-worker lock for the given lock key.
     *
     * @template T
     *
     * @param callable(): T $callback
     *
     * @return T
     */
    public static function synchronize(string $lockKey, callable $callback): mixed
    {
        $cache = self::store();
        if ($cache instanceof Repository && method_exists($cache, 'getStore')) {
            $driver = $cache->getStore();
            if ($driver instanceof LockProvider) {
                $lock     = null;
                $acquired = false;

                try {
                    $lock     = $driver->lock('lock_'.$lockKey, 15);
                    $acquired = (bool) $lock->block(10);
                } catch (LockTimeoutException $e) {
                    throw $e;
                } catch (\Throwable) {
                    $acquired = false;
                }

                if ($acquired && null !== $lock) {
                    try {
                        return $callback();
                    } finally {
                        try {
                            $lock->release();
                        } catch (\Throwable) {
                            // Ignore release failure
                        }
                    }
                }
            }
        }

        $lockFile = self::getLockFilePath($lockKey);
        $handle   = @fopen($lockFile, 'c');
        if (false === $handle) {
            return $callback();
        }

        try {
            @flock($handle, LOCK_EX);

            return $callback();
        } finally {
            @flock($handle, LOCK_UN);
            @fclose($handle);
        }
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

    private static function getLockFilePath(string $lockKey): string
    {
        try {
            $baseDir = (string) config('gserverlesssupport.system_cache_path', CertificateMaterializer::DEFAULT_SYSTEM_CACHE_PATH);
        } catch (\Throwable) {
            $baseDir = CertificateMaterializer::DEFAULT_SYSTEM_CACHE_PATH;
        }

        $dir = $baseDir.'/locks';
        if (!is_dir($dir)) {
            @mkdir($dir, 0o700, true);
        }

        return $dir.'/lock_'.hash('sha256', $lockKey).'.lock';
    }
}
