<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Graylog\Services;

use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Redis-aware Cache Manager with epoch-based global invalidation,
 * distributed locking for multi-poller clusters, and separate concurrency
 * budgets for interactive vs scheduled Graylog requests.
 */
final class CacheManager
{
    private const EPOCH_KEY = 'graylog_plugin:cache_epoch';

    /**
     * Resolve the configured cache store (prefers `GRAYLOG_PLUGIN_CACHE_STORE`,
     * e.g. `redis`, falling back to LibreNMS's default cache store).
     */
    public static function store(): ?Repository
    {
        if (! class_exists(Cache::class)) {
            return null;
        }

        try {
            $preferred = trim((string) SettingsStore::cfg('graylog_plugin.cache_store', ''));
            if ($preferred !== '') {
                return Cache::store($preferred);
            }

            return Cache::store();
        } catch (Throwable) {
            try {
                return Cache::store();
            } catch (Throwable) {
                return null;
            }
        }
    }

    /**
     * Return the current cache invalidation epoch (incremented on settings/identity saves).
     */
    public static function epoch(): int
    {
        $store = self::store();
        if ($store === null) {
            return 1;
        }

        try {
            $val = $store->get(self::EPOCH_KEY);

            return is_numeric($val) && (int) $val > 0 ? (int) $val : 1;
        } catch (Throwable) {
            return 1;
        }
    }

    /**
     * Atomically invalidate all plugin caches across all web/poller nodes by
     * bumping the epoch counter (no destructive Cache::flush()).
     */
    public static function invalidateAll(): int
    {
        $store = self::store();
        if ($store === null) {
            return 1;
        }

        try {
            $next = self::epoch() + 1;
            $store->forever(self::EPOCH_KEY, $next);

            return $next;
        } catch (Throwable) {
            return 1;
        }
    }

    /**
     * Prefix a cache key with the current invalidation epoch.
     */
    public static function scopedKey(string $key): string
    {
        return 'glp:e'.self::epoch().':'.$key;
    }

    /**
     * Remember a value using the configured (Redis-aware) store and epoch-scoped key.
     * Runs `$fn()` exactly once outside cache error handling so callback exceptions
     * always propagate instead of re-executing the callback.
     */
    public static function remember(string $key, int $ttlSeconds, callable $fn): mixed
    {
        $store = self::store();
        if ($ttlSeconds <= 0 || $store === null) {
            return $fn();
        }

        $scoped = self::scopedKey($key);
        $hit = false;
        $cached = null;
        try {
            $sentinel = new \stdClass();
            $val = $store->get($scoped, $sentinel);
            if ($val !== $sentinel) {
                $hit = true;
                $cached = $val;
            }
        } catch (Throwable) {
            return $fn();
        }

        if ($hit) {
            return $cached;
        }

        $result = $fn();
        try {
            $store->put($scoped, $result, $ttlSeconds);
        } catch (Throwable) {
            // Non-fatal: return freshly computed result even if cache write failed
        }

        return $result;
    }

    /**
     * Resolve the underlying lock provider for a cache repository.
     * Laravel's `Repository` delegates `lock()` via `__call()` to stores implementing
     * `LockProvider`, so `method_exists($store, 'lock')` alone returns false.
     */
    private static function lockProvider(Repository $store): ?\Illuminate\Contracts\Cache\LockProvider
    {
        if (method_exists($store, 'getStore')) {
            try {
                $inner = $store->getStore();
                if ($inner instanceof \Illuminate\Contracts\Cache\LockProvider) {
                    return $inner;
                }
            } catch (Throwable) {
                return null;
            }
        }

        return $store instanceof \Illuminate\Contracts\Cache\LockProvider ? $store : null;
    }

    /**
     * Execute a callback under a distributed lock (e.g. Redis atomic lock) so
     * multi-poller clusters never run overlapping background collectors.
     * Callback exceptions always propagate and never re-run without the lock.
     *
     * @return array{acquired: bool, result: mixed}
     */
    public static function withLock(string $lockName, int $ttlSeconds, callable $fn): array
    {
        $store = self::store();
        $provider = $store !== null ? self::lockProvider($store) : null;
        if ($provider === null) {
            return ['acquired' => true, 'result' => $fn()];
        }

        $lock = null;
        $acquired = false;
        try {
            $lock = $provider->lock('graylog_plugin:lock:'.$lockName, max(5, $ttlSeconds));
            $acquired = (bool) $lock->get();
        } catch (Throwable) {
            // Store driver cannot lock; run callback once without re-running on callback failure.
            return ['acquired' => true, 'result' => $fn()];
        }

        if (! $acquired) {
            return ['acquired' => false, 'result' => null];
        }

        try {
            return ['acquired' => true, 'result' => $fn()];
        } finally {
            try {
                $lock->release();
            } catch (Throwable) {
                // Lock will expire via TTL
            }
        }
    }

    /**
     * Execute a callback within a bounded concurrency pool (`interactive` or `scheduled`)
     * so traffic spikes or scheduled jobs cannot overwhelm Graylog.
     * Callback exceptions always propagate and never re-run without the lock.
     *
     * @return array{acquired: bool, result: mixed}
     */
    public static function withConcurrencyLimit(string $pool, callable $fn, int $lockTtlSeconds = 30): array
    {
        $maxSlots = $pool === 'scheduled'
            ? max(1, min(16, (int) SettingsStore::cfg('graylog_plugin.max_scheduled_concurrency', 2)))
            : max(1, min(64, (int) SettingsStore::cfg('graylog_plugin.max_interactive_concurrency', 8)));

        $store = self::store();
        $provider = $store !== null ? self::lockProvider($store) : null;
        if ($provider === null) {
            return ['acquired' => true, 'result' => $fn()];
        }

        $lock = null;
        $acquired = false;
        for ($slot = 1; $slot <= $maxSlots; $slot++) {
            try {
                $candidate = $provider->lock("graylog_plugin:conc:{$pool}:{$slot}", max(5, $lockTtlSeconds));
                if ($candidate->get()) {
                    $lock = $candidate;
                    $acquired = true;
                    break;
                }
            } catch (Throwable) {
                return ['acquired' => true, 'result' => $fn()];
            }
        }

        if (! $acquired || $lock === null) {
            return ['acquired' => false, 'result' => null];
        }

        try {
            return ['acquired' => true, 'result' => $fn()];
        } finally {
            try {
                $lock->release();
            } catch (Throwable) {
                // Expires via TTL
            }
        }
    }
}
