<?php

declare(strict_types=1);

namespace AffordableMobiles\GServerlessSupportLaravel\Http\Middleware;

use AffordableMobiles\GServerlessSupportLaravel\Http\Support\UriMatcher;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\TransferStats;
use Illuminate\Cache\NullStore;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Log;
use Psr\Http\Message\RequestInterface;
use Psr\SimpleCache\CacheInterface;

/**
 * TlsCertificateMonitorMiddleware is a passive, zero-probe Guzzle middleware that
 * inspects remote TLS certificate expiration dates during normal HTTPS handshakes
 * via libcurl's CURLOPT_CERTINFO option and emits structured warning logs when a
 * certificate is approaching expiry.
 *
 * To avoid per-request overhead and log spam, inspections are throttled per
 * host:port using an in-process map backed by the instance-scoped cache store.
 * Expiration thresholds are lifetime-aware — min(warning_days, lifetime * fraction)
 * — so short-lived automated certificates (e.g. 6-day ACME certs) do not cause
 * false-positive alert fatigue.
 */
class TlsCertificateMonitorMiddleware
{
    public const DEFAULT_WARNING_DAYS           = 6.0;
    public const DEFAULT_LIFETIME_FRACTION      = 0.25;
    public const DEFAULT_CHECK_INTERVAL_SECONDS = 21600; // 6 hours
    public const DEFAULT_LOG_LEVEL              = 'warning';

    /**
     * In-process cache of host:port -> UNIX timestamp until which checks are skipped.
     *
     * @var array<string,int>
     */
    private static array $checkedUntil = [];

    /**
     * @var callable
     */
    private $nextHandler;

    /**
     * @var array<string,mixed>
     */
    private array $defaultOptions;

    /**
     * @var null|callable(): int
     */
    private $clock;

    /**
     * @param array<string,mixed>  $defaultOptions
     * @param null|callable(): int $clock          Optional UNIX timestamp provider (primarily for testing)
     */
    final public function __construct(callable $nextHandler, array $defaultOptions = [], ?callable $clock = null)
    {
        $this->nextHandler    = $nextHandler;
        $this->clock          = $clock;
        $this->defaultOptions = array_replace([
            'enabled'                => true,
            'warning_days'           => self::DEFAULT_WARNING_DAYS,
            'lifetime_fraction'      => self::DEFAULT_LIFETIME_FRACTION,
            'check_interval_seconds' => self::DEFAULT_CHECK_INTERVAL_SECONDS,
            'check_chain'            => true,
            'log_level'              => self::DEFAULT_LOG_LEVEL,
            'log_channel'            => null,
            'hosts'                  => [],
        ], $defaultOptions);
    }

    /**
     * @param array<string,mixed> $options
     */
    public function __invoke(RequestInterface $request, array $options): PromiseInterface
    {
        // Prevent duplicate execution when registered in nested stacks
        if (!empty($options['_gserverless_tls_monitor_applied'])) {
            return ($this->nextHandler)($request, $options);
        }
        $options['_gserverless_tls_monitor_applied'] = true;

        // Per-request opt-out
        if (\array_key_exists('tls_monitor_enabled', $options) && false === $options['tls_monitor_enabled']) {
            return ($this->nextHandler)($request, $options);
        }

        $uri = $request->getUri();
        if ('https' !== strtolower($uri->getScheme())) {
            return ($this->nextHandler)($request, $options);
        }

        $host = strtolower(trim($uri->getHost()));
        if ('' === $host) {
            return ($this->nextHandler)($request, $options);
        }

        $effectiveConfig = $this->resolveEffectiveConfig($host, $uri->getPath() ?: '/');
        if (empty($effectiveConfig['enabled'])) {
            return ($this->nextHandler)($request, $options);
        }

        $port     = $uri->getPort() ?? 443;
        $hostPort = \sprintf('%s:%d', $host, $port);
        $interval = max(0, (int) ($effectiveConfig['check_interval_seconds'] ?? self::DEFAULT_CHECK_INTERVAL_SECONDS));

        if ($interval > 0 && $this->isRecentlyChecked($hostPort)) {
            return ($this->nextHandler)($request, $options);
        }

        // Inject CURLOPT_CERTINFO only on cache misses to keep steady-state overhead at zero
        if (\defined('CURLOPT_CERTINFO')) {
            $options['curl'] ??= [];
            if (\is_array($options['curl'])) {
                $options['curl'][CURLOPT_CERTINFO] = true;
            }
        }

        $existingOnStats     = $options['on_stats'] ?? null;
        $options['on_stats'] = function (TransferStats $stats) use ($existingOnStats, $host, $port, $hostPort, $interval, $effectiveConfig): void {
            try {
                $this->inspectTransferStats($stats, $host, $port, $hostPort, $interval, $effectiveConfig);
            } catch (\Throwable) {
                // Passive TLS monitoring must never disrupt outbound requests
            }

            if (\is_callable($existingOnStats)) {
                $existingOnStats($stats);
            }
        };

        return ($this->nextHandler)($request, $options);
    }

    /**
     * Factory method returning a closure suitable for HandlerStack::push().
     *
     * @param array<string,mixed>  $defaultOptions
     * @param null|callable(): int $clock
     */
    public static function factory(array $defaultOptions = [], ?callable $clock = null): \Closure
    {
        if (empty($defaultOptions)) {
            $defaultOptions = self::loadConfigOptions();
        }

        return static fn (callable $handler): self => new static($handler, $defaultOptions, $clock);
    }

    /**
     * Clear the in-process throttle cache (primarily for testing).
     */
    public static function resetThrottleCache(): void
    {
        self::$checkedUntil = [];
    }

    /**
     * Inspect libcurl TransferStats certinfo and emit warning logs if any certificate is nearing expiry.
     *
     * @param array<string,mixed> $effectiveConfig
     */
    protected function inspectTransferStats(
        TransferStats $stats,
        string $host,
        int $port,
        string $hostPort,
        int $interval,
        array $effectiveConfig,
    ): void {
        $handlerStats = $stats->getHandlerStats();
        $certInfo     = $handlerStats['certinfo'] ?? null;

        // Reused keep-alive sockets or mocked handlers (e.g. Http::fake()) do not populate certinfo;
        // do not mark the host as checked so the next fresh TLS handshake is inspected.
        if (!\is_array($certInfo) || empty($certInfo)) {
            return;
        }

        if ($interval > 0 && !$this->claimCheckInterval($hostPort, $interval)) {
            return;
        }

        $checkChain       = (bool) ($effectiveConfig['check_chain'] ?? true);
        $warningDays      = max(0.0, (float) ($effectiveConfig['warning_days'] ?? self::DEFAULT_WARNING_DAYS));
        $rawFraction      = \array_key_exists('lifetime_fraction', $effectiveConfig)
            ? $effectiveConfig['lifetime_fraction']
            : self::DEFAULT_LIFETIME_FRACTION;
        $lifetimeFraction = null !== $rawFraction && is_numeric($rawFraction) && (float) $rawFraction > 0.0
            ? min(1.0, (float) $rawFraction)
            : null;
        $logLevel   = (string) ($effectiveConfig['log_level'] ?? self::DEFAULT_LOG_LEVEL);
        $logChannel = isset($effectiveConfig['log_channel']) && \is_string($effectiveConfig['log_channel']) && '' !== $effectiveConfig['log_channel']
            ? $effectiveConfig['log_channel']
            : null;

        $now = $this->now();

        foreach (array_values($certInfo) as $index => $cert) {
            if (!$checkChain && $index > 0) {
                break;
            }

            if (!\is_array($cert)) {
                continue;
            }

            $expireRaw = $this->extractCertField($cert, 'Expire date');
            if (null === $expireRaw) {
                continue;
            }

            $expiresAt = $this->parseCertDate($expireRaw);
            if (null === $expiresAt) {
                continue;
            }

            $startRaw = $this->extractCertField($cert, 'Start date');
            $startsAt = null !== $startRaw ? $this->parseCertDate($startRaw) : null;

            $secondsRemaining          = $expiresAt->getTimestamp() - $now;
            $warningSeconds            = $warningDays * 86400.0;
            $effectiveThresholdSeconds = $warningSeconds;
            $totalLifetimeSeconds      = null;

            if (null !== $startsAt) {
                $lifetime = $expiresAt->getTimestamp() - $startsAt->getTimestamp();
                if ($lifetime > 0) {
                    $totalLifetimeSeconds = $lifetime;
                    if (null !== $lifetimeFraction) {
                        $effectiveThresholdSeconds = min($warningSeconds, $lifetime * $lifetimeFraction);
                    }
                }
            }

            if ($secondsRemaining <= $effectiveThresholdSeconds) {
                $daysRemaining = round($secondsRemaining / 86400.0, 2);
                $message       = $secondsRemaining <= 0
                    ? \sprintf('[%s:%d] TLS certificate has expired (%.1f days ago)', $host, $port, abs(round($secondsRemaining / 86400.0, 1)))
                    : \sprintf('[%s:%d] TLS certificate expiring soon (%.1f days remaining)', $host, $port, round($secondsRemaining / 86400.0, 1));

                $context = [
                    'event'              => 'tls_certificate_expiring',
                    'tls_host'           => $host,
                    'tls_port'           => $port,
                    'tls_chain_index'    => $index,
                    'tls_cert_subject'   => $this->extractCertField($cert, 'Subject'),
                    'tls_cert_issuer'    => $this->extractCertField($cert, 'Issuer'),
                    'tls_starts_at'      => $startsAt?->setTimezone(new \DateTimeZone('UTC'))->format(\DateTimeInterface::ATOM),
                    'tls_expires_at'     => $expiresAt->setTimezone(new \DateTimeZone('UTC'))->format(\DateTimeInterface::ATOM),
                    'tls_days_remaining' => $daysRemaining,
                    'tls_lifetime_days'  => null !== $totalLifetimeSeconds ? round($totalLifetimeSeconds / 86400.0, 2) : null,
                    'tls_threshold_days' => round($effectiveThresholdSeconds / 86400.0, 2),
                ];

                $this->writeLog($logLevel, $logChannel, $message, $context);
            }
        }
    }

    /**
     * Resolve effective configuration for a host and path, merging per-host overrides.
     *
     * @return array<string,mixed>
     */
    protected function resolveEffectiveConfig(string $host, string $path): array
    {
        $config = $this->defaultOptions;
        $hosts  = $config['hosts'] ?? [];

        if (\is_array($hosts) && !empty($hosts)) {
            $matched = UriMatcher::matchHostAndPath($hosts, $host, $path);
            if (\is_array($matched)) {
                $config = array_replace($config, $matched);
            } elseif (\is_bool($matched)) {
                $config['enabled'] = $matched;
            }
        }

        return $config;
    }

    protected function isRecentlyChecked(string $hostPort): bool
    {
        $now = $this->now();

        if (isset(self::$checkedUntil[$hostPort])) {
            if (self::$checkedUntil[$hostPort] > $now) {
                return true;
            }
            unset(self::$checkedUntil[$hostPort]);
        }

        $cacheKey = $this->cacheKey($hostPort);

        try {
            $app = Facade::getFacadeApplication();
            if (null !== $app && $app->bound('cache')) {
                $store = $this->cacheStore();
                $until = $store->get($cacheKey);
                if (is_numeric($until) && (int) $until > $now) {
                    self::$checkedUntil[$hostPort] = (int) $until;

                    return true;
                }
            }
        } catch (\Throwable) {
            // Fall back to in-process throttle only
        }

        return false;
    }

    /**
     * Atomically claim the inspection interval for a host:port so concurrent PHP workers sharing
     * the instance-scoped cache do not emit duplicate warnings within one interval, falling back
     * to the in-process throttle map if the cache is unavailable.
     */
    protected function claimCheckInterval(string $hostPort, int $intervalSeconds): bool
    {
        $now   = $this->now();
        $until = $now + $intervalSeconds;

        if (isset(self::$checkedUntil[$hostPort])) {
            if (self::$checkedUntil[$hostPort] > $now) {
                return false;
            }
            unset(self::$checkedUntil[$hostPort]);
        }

        $cacheKey = $this->cacheKey($hostPort);

        try {
            $app = Facade::getFacadeApplication();
            if (null !== $app && $app->bound('cache')) {
                $store = $this->cacheStore();

                if (method_exists($store, 'getStore') && $store->getStore() instanceof NullStore) {
                    self::$checkedUntil[$hostPort] = $until;

                    return true;
                }

                if (method_exists($store, 'add')) {
                    if ($store->add($cacheKey, $until, $intervalSeconds)) {
                        self::$checkedUntil[$hostPort] = $until;

                        return true;
                    }

                    // Confirm another worker actually holds a live claim before suppressing this check.
                    // Non-persisting or degraded cache backends may return false from add() without storing
                    // anything, in which case we fall back to the in-process throttle so warnings are not lost.
                    try {
                        $existingUntil = $store->get($cacheKey);
                    } catch (\Throwable) {
                        self::$checkedUntil[$hostPort] = $until;

                        return true;
                    }

                    if (is_numeric($existingUntil) && (int) $existingUntil > $now) {
                        self::$checkedUntil[$hostPort] = (int) $existingUntil;

                        return false;
                    }

                    self::$checkedUntil[$hostPort] = $until;

                    return true;
                }

                // Fallback for minimal PSR-16 CacheInterface implementations without add()
                $existingUntil = $store->get($cacheKey);
                if (is_numeric($existingUntil) && (int) $existingUntil > $now) {
                    self::$checkedUntil[$hostPort] = (int) $existingUntil;

                    return false;
                }

                $store->set($cacheKey, $until, $intervalSeconds);
                self::$checkedUntil[$hostPort] = $until;

                return true;
            }
        } catch (\Throwable) {
            // Fall back to in-process throttle when cache is unavailable
        }

        self::$checkedUntil[$hostPort] = $until;

        return true;
    }

    /**
     * @param array<string,mixed> $context
     */
    protected function writeLog(string $level, ?string $channel, string $message, array $context): void
    {
        try {
            if (null !== $channel) {
                Log::channel($channel)->log($level, $message, $context);
            } else {
                Log::log($level, $message, $context);
            }
        } catch (\Throwable) {
            // Avoid failing outbound requests if logging is unavailable
        }
    }

    protected function now(): int
    {
        return null !== $this->clock ? (int) ($this->clock)() : time();
    }

    /**
     * Extract a field from a libcurl certinfo array entry (case-insensitive key match).
     *
     * @param array<string,mixed> $cert
     */
    protected function extractCertField(array $cert, string $field): ?string
    {
        if (isset($cert[$field]) && \is_string($cert[$field]) && '' !== trim($cert[$field])) {
            return trim($cert[$field]);
        }

        $lower = strtolower($field);
        foreach ($cert as $key => $value) {
            if (strtolower((string) $key) === $lower && \is_string($value) && '' !== trim($value)) {
                return trim($value);
            }
        }

        return null;
    }

    protected function parseCertDate(string $raw): ?\DateTimeImmutable
    {
        try {
            return new \DateTimeImmutable($raw, new \DateTimeZone('UTC'));
        } catch (\Throwable) {
            return null;
        }
    }

    protected function cacheKey(string $hostPort): string
    {
        return 'tls_cert_monitor_'.hash('sha256', $hostPort);
    }

    /**
     * @return CacheInterface|Repository
     */
    protected function cacheStore()
    {
        try {
            return Cache::store('instance-scoped');
        } catch (\Throwable) {
            return Cache::store();
        }
    }

    /**
     * @return array<string,mixed>
     */
    private static function loadConfigOptions(): array
    {
        try {
            $options = config('gserverlesssupport.http.tls_monitor', []);

            return \is_array($options) ? $options : [];
        } catch (\Throwable) {
            return [];
        }
    }
}
