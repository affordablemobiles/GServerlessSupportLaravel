<?php

declare(strict_types=1);

namespace AffordableMobiles\GServerlessSupportLaravel\Http\Auth;

use AffordableMobiles\GServerlessSupportLaravel\Security\Certificates\CertificateMaterializer;
use Illuminate\Cache\FileStore;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\Cache;
use Psr\SimpleCache\CacheInterface;

class TokenCache
{
    public const DEFAULT_BUFFER_SECONDS     = 120;
    public const DEFAULT_FALLBACK_TTL       = 3600;
    public const DEFAULT_LOCK_LEASE_SECONDS = 60;
    public const DEFAULT_LOCK_WAIT_SECONDS  = 30;
    public const MAX_KEY_DEPTH              = 32;

    /**
     * Generate a collision-free SHA-256 cache key based on identity parameters.
     *
     * @param array<string,mixed> $params
     */
    public static function key(#[\SensitiveParameter] array $params): string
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
     *
     * Preserves nested credential data up to {@see self::MAX_KEY_DEPTH} and detects cyclic
     * object references cleanly instead of silently collapsing distinct nested arrays.
     *
     * @param array<int,bool> $visitedObjects
     */
    public static function normalizeForKey(#[\SensitiveParameter] mixed $value, int $depth = 0, array $visitedObjects = []): mixed
    {
        if (\is_scalar($value) || null === $value) {
            return $value;
        }

        if ($depth > self::MAX_KEY_DEPTH) {
            throw new \InvalidArgumentException(\sprintf(
                'TokenCache identity exceeded maximum nesting depth of %d.',
                self::MAX_KEY_DEPTH,
            ));
        }

        if (\is_array($value)) {
            if (!array_is_list($value)) {
                ksort($value);
            }

            $out = [];
            foreach ($value as $k => $v) {
                $out[$k] = self::normalizeForKey($v, $depth + 1, $visitedObjects);
            }

            return $out;
        }

        if ($value instanceof \Closure) {
            $objectId = spl_object_id($value);
            if (isset($visitedObjects[$objectId])) {
                return '__cycle:Closure:'.$objectId;
            }
            $visitedObjects[$objectId] = true;

            try {
                $ref         = new \ReflectionFunction($value);
                $static      = self::normalizeForKey($ref->getStaticVariables(), $depth + 1, $visitedObjects);
                $closureThis = $ref->getClosureThis();

                return [
                    '__closure' => ($ref->getFileName() ?: 'runtime').':'.$ref->getStartLine().'-'.$ref->getEndLine(),
                    'static'    => $static,
                    'this'      => null !== $closureThis ? self::normalizeForKey($closureThis, $depth + 1, $visitedObjects) : null,
                ];
            } catch (\InvalidArgumentException $e) {
                throw $e;
            } catch (\Throwable) {
                return '__closure:'.$objectId;
            }
        }

        if (\is_object($value)) {
            $objectId = spl_object_id($value);
            if (isset($visitedObjects[$objectId])) {
                return '__cycle:'.$value::class.':'.$objectId;
            }
            $visitedObjects[$objectId] = true;

            if (method_exists($value, 'getCacheIdentity')) {
                return [
                    '__class'    => $value::class,
                    '__identity' => self::normalizeForKey($value->getCacheIdentity(), $depth + 1, $visitedObjects),
                ];
            }

            try {
                $ref   = new \ReflectionObject($value);
                $props = [];
                foreach ($ref->getProperties() as $prop) {
                    if (!$prop->isInitialized($value)) {
                        continue;
                    }
                    $props[$prop->getName()] = self::normalizeForKey($prop->getValue($value), $depth + 1, $visitedObjects);
                }
                ksort($props);

                if ([] === $props) {
                    return '__object:'.$value::class.':'.$objectId;
                }

                return [
                    '__class' => $value::class,
                    'props'   => $props,
                ];
            } catch (\InvalidArgumentException $e) {
                throw $e;
            } catch (\Throwable) {
                return '__object:'.$value::class.':'.$objectId;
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
        #[\SensitiveParameter]
        callable $callback,
        int $fallbackTtl = self::DEFAULT_FALLBACK_TTL,
        int $bufferSeconds = self::DEFAULT_BUFFER_SECONDS,
        int $lockLeaseSeconds = self::DEFAULT_LOCK_LEASE_SECONDS,
        int $lockWaitSeconds = self::DEFAULT_LOCK_WAIT_SECONDS,
    ): string {
        $cache = self::store();

        $cached = $cache->get($key);
        if (null !== $cached && '' !== $cached) {
            return (string) $cached;
        }

        return self::synchronize(
            $key,
            static function () use ($cache, $key, $callback, $fallbackTtl, $bufferSeconds): string {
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
            },
            $lockLeaseSeconds,
            $lockWaitSeconds,
        );
    }

    /**
     * Execute a callback under an exclusive cross-worker lock for the given lock key.
     *
     * For local {@see FileStore} caches (the default `instance-scoped` store), kernel-enforced
     * `flock(LOCK_EX)` is used so the lock is held for the complete lifetime of the callback
     * without premature TTL expiry and is automatically released on process exit/crash.
     * For distributed {@see LockProvider} stores (e.g. Redis), `$leaseSeconds` sizes the lock
     * to cover the full token exchange budget.
     *
     * @template T
     *
     * @param callable(): T $callback
     *
     * @return T
     */
    public static function synchronize(
        string $lockKey,
        #[\SensitiveParameter]
        callable $callback,
        int $leaseSeconds = self::DEFAULT_LOCK_LEASE_SECONDS,
        int $waitSeconds = self::DEFAULT_LOCK_WAIT_SECONDS,
    ): mixed {
        $effectiveLease = max(15, $leaseSeconds);
        $effectiveWait  = max(1, $waitSeconds);

        $cache = self::store();
        if ($cache instanceof Repository && method_exists($cache, 'getStore')) {
            $driver = $cache->getStore();

            // Use kernel-enforced flock for local FileStore so the lock can never expire mid-exchange
            if ($driver instanceof LockProvider && !$driver instanceof FileStore) {
                $lock     = null;
                $acquired = false;

                try {
                    $lock     = $driver->lock('lock_'.$lockKey, $effectiveLease);
                    $acquired = (bool) $lock->block($effectiveWait);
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

        $deadline = microtime(true) + $effectiveWait;
        $locked   = false;

        try {
            while (!($locked = @flock($handle, LOCK_EX | LOCK_NB))) {
                if (microtime(true) >= $deadline) {
                    throw new LockTimeoutException(\sprintf('Timed out waiting for token lock [%s].', $lockKey));
                }
                usleep(50_000);
            }

            return $callback();
        } finally {
            if ($locked) {
                @flock($handle, LOCK_UN);
            }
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
