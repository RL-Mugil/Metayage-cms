<?php

namespace App\Ai;

use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\Cache;

/**
 * Spreads AI traffic over the (up to four) API keys of a provider: each request takes the key with the
 * fewest requests running right now, a key that answered 429/5xx rests for a while, and a key already
 * running its maximum is skipped. Counters live in Redis when it is available (atomic increments), else in
 * the default cache store. Every slot has a TTL, so a crashed request cannot hold a key forever.
 */
class KeyPool
{
    /** Requests that may run on one key at once. */
    public const PER_KEY_LIMIT = 3;

    /** A slot that was never released frees itself after this many seconds. */
    private const SLOT_TTL = 150;

    /** Seconds to wait for a free key before telling the user the assistant is busy. */
    public const MAX_WAIT = 15;

    private static ?Repository $store = null;

    public static function store(): Repository
    {
        if (self::$store) {
            return self::$store;
        }
        $name = config('cache.default');
        if ($name !== 'array' && config('cache.stores.redis')) {
            try {
                $redis = Cache::store('redis');
                $redis->get('ai.pool.ping');   // fails fast when Redis is down
                $name = 'redis';
                self::$store = $redis;

                return $redis;
            } catch (\Throwable) {
                // fall through to the default store
            }
        }

        return self::$store = Cache::store($name);
    }

    /** Forget the chosen store (tests swap the cache driver). */
    public static function reset(): void
    {
        self::$store = null;
    }

    private static function inflightKey(string $provider, int $slot, string $poolId = 'default'): string
    {
        return "ai.pool.{$provider}.{$poolId}.{$slot}.inflight";
    }

    private static function restKey(string $provider, int $slot, string $poolId = 'default'): string
    {
        return "ai.pool.{$provider}.{$poolId}.{$slot}.rest";
    }

    private static function globalKey(string $provider, string $poolId = 'default'): string
    {
        return "ai.pool.{$provider}.{$poolId}.global";
    }

    /**
     * Take the least busy key that is not resting and not full.
     *
     * @param  array<int, string>  $keys
     * @return array{slot: int, key: string}|null  null when every key is busy or resting
     */
    public static function acquire(string $provider, array $keys, ?int $perKeyLimit = null, ?int $globalLimit = null, string $poolId = 'default'): ?array
    {
        $store = self::store();
        $perKeyLimit ??= self::PER_KEY_LIMIT;
        $globalLimit ??= max(1, count($keys) * $perKeyLimit);
        $lock = $store->lock("ai.pool.{$provider}.{$poolId}.claim", 5);
        try {
            $lock->block(2);
            $gk = self::globalKey($provider, $poolId);
            $store->add($gk, 0, self::SLOT_TTL);
            if ((int) $store->get($gk, 0) >= $globalLimit) return null;
            $best = null;
            foreach (array_values($keys) as $slot => $key) {
                if ($store->has(self::restKey($provider, $slot, $poolId))) continue;
                $n = (int) $store->get(self::inflightKey($provider, $slot, $poolId), 0);
                if ($n >= $perKeyLimit) continue;
                if ($best === null || $n < $best['n']) $best = ['slot' => $slot, 'key' => $key, 'n' => $n];
            }
            if ($best === null) return null;
            $ik = self::inflightKey($provider, $best['slot'], $poolId);
            $store->add($ik, 0, self::SLOT_TTL);
            $store->increment($ik);
            $store->increment($gk);
            return ['slot' => $best['slot'], 'key' => $best['key'], 'pool_id' => $poolId];
        } finally {
            $lock->release();
        }
    }

    public static function release(string $provider, int $slot, string $poolId = 'default'): void
    {
        $store = self::store();
        $ik = self::inflightKey($provider, $slot, $poolId);
        if ((int) $store->get($ik, 0) > 0) {
            $store->decrement($ik);
            $gk = self::globalKey($provider, $poolId);
            if ((int) $store->get($gk, 0) > 0) $store->decrement($gk);
        }
    }

    /** Let a key rest (it answered 429 or a server error). */
    public static function rest(string $provider, int $slot, int $seconds, string $poolId = 'default'): void
    {
        self::store()->put(self::restKey($provider, $slot, $poolId), 1, max(5, min(300, $seconds)));
    }

    /**
     * Wait up to MAX_WAIT seconds for a key to free up.
     *
     * @param  array<int, string>  $keys
     * @return array{slot: int, key: string}|null
     */
    public static function acquireWaiting(string $provider, array $keys, ?int $perKeyLimit = null, ?int $globalLimit = null, string $poolId = 'default', ?int $maxWaitMs = null): ?array
    {
        $maxWaitMs ??= (int) config('ai.pool.wait_seconds', self::MAX_WAIT) * 1000;
        $waited = 0;
        while (true) {
            if ($lease = self::acquire($provider, $keys, $perKeyLimit, $globalLimit, $poolId)) {
                return $lease;
            }
            if ($waited >= $maxWaitMs) {
                return null;
            }
            usleep(250_000);
            $waited += 250;
        }
    }

    /** Per user: how many streams may run at once (each holds a PHP worker). */
    public static function enterStream(int $userId, int $max = 2): bool
    {
        $store = self::store();
        $k = "ai.streams.user.{$userId}";
        $store->add($k, 0, self::SLOT_TTL);
        if ((int) $store->increment($k) > $max) {
            $store->decrement($k);

            return false;
        }

        return true;
    }

    public static function leaveStream(int $userId): void
    {
        $store = self::store();
        $k = "ai.streams.user.{$userId}";
        if ((int) $store->get($k, 0) > 0) {
            $store->decrement($k);
        }
    }

    /**
     * What the Integrations page may show: per key slot, how many requests run and whether it rests.
     *
     * @return array<int, array{slot: int, in_flight: int, resting: bool}>
     */
    public static function status(string $provider, int $keyCount, string $poolId = 'default'): array
    {
        $store = self::store();
        $out = [];
        for ($slot = 0; $slot < $keyCount; $slot++) {
            $out[] = ['slot' => $slot + 1, 'in_flight' => (int) $store->get(self::inflightKey($provider, $slot, $poolId), 0), 'resting' => $store->has(self::restKey($provider, $slot, $poolId))];
        }

        return $out;
    }
}
