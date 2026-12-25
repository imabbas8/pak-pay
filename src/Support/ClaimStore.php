<?php

declare(strict_types=1);

namespace PakPay\PakPay\Support;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PakPay\PakPay\Exceptions\GatewayException;

/** Atomic claim storage: cache (default) or database (durable, multi-server). */
final class ClaimStore
{
    public static function database(): bool
    {
        return strtolower((string) config('pakpay.idempotency_store', 'cache')) === 'database';
    }

    private static function table(): string
    {
        $t = (string) config('pakpay.idempotency_table', 'pakpay_idempotency_keys');
        if (! preg_match('/^[A-Za-z0-9_]+$/', $t)) {
            throw GatewayException::fromResponse('pakpay', 'Invalid pakpay.idempotency_table.');
        } if (! Schema::hasTable($t)) {
            throw GatewayException::fromResponse('pakpay', "Idempotency store is database but table [{$t}] is missing. Publish and run the PakPay migration first.");
        }

return $t;
    }

    public static function add(string $key, int $ttl): bool
    {
        if (! self::database()) {
            return Cache::add($key, true, now()->addSeconds($ttl));
        }
        $t = self::table();
        // Scoped cleanup only: deleting every expired row on each claim is
        // a contention amplifier under callback load.
        DB::table($t)->where('key', hash('sha256', $key))->where('expires_at', '<', now())->delete();
        try {
            DB::table($t)->insert(['key' => hash('sha256', $key), 'value' => '1', 'expires_at' => now()->addSeconds($ttl), 'created_at' => now(), 'updated_at' => now()]);

            return true;
        } catch (\Throwable $e) {
            if (DB::table($t)->where('key', hash('sha256', $key))->exists()) {
                return false;
            } throw $e;
        }
    }

    public static function forget(string $key): void
    {
        if ($key === '') {
            return;
        } if (! self::database()) {
            Cache::forget($key);

            return;
        } DB::table(self::table())->where('key', hash('sha256', $key))->delete();
    }

    public static function getInt(string $key): int
    {
        if (! self::database()) {
            return (int) Cache::get($key, 0);
        } $r = DB::table(self::table())->where('key', hash('sha256', $key))->where('expires_at', '>=', now())->first();

        return $r ? (int) $r->value : 0;
    }

    /** Atomic increment (cache increment / DB increment in a transaction). */
    public static function incrementInt(string $key, int $by, int $ttl): int
    {
        if (! self::database()) {
            Cache::add($key, 0, now()->addSeconds($ttl));
            $value = (int) Cache::increment($key, $by);
            Cache::put($key, $value, now()->addSeconds($ttl));

            return $value;
        }
        $t = self::table();
        $hashed = hash('sha256', $key);

        return DB::transaction(function () use ($t, $hashed, $by, $ttl): int {
            $row = DB::table($t)->where('key', $hashed)->lockForUpdate()->first();
            if ($row === null || $row->expires_at < now()) {
                DB::table($t)->updateOrInsert(['key' => $hashed],
                    ['value' => (string) $by, 'expires_at' => now()->addSeconds($ttl), 'updated_at' => now(), 'created_at' => now()]);

                return $by;
            }
            DB::table($t)->where('key', $hashed)->increment('value', $by,
                ['expires_at' => now()->addSeconds($ttl), 'updated_at' => now()]);

            return (int) $row->value + $by;
        });
    }

    public static function putInt(string $key, int $value, int $ttl): void
    {
        if (! self::database()) {
            Cache::put($key, $value, now()->addSeconds($ttl));

            return;
        } DB::table(self::table())->updateOrInsert(['key' => hash('sha256', $key)], ['value' => (string) $value, 'expires_at' => now()->addSeconds($ttl), 'updated_at' => now(), 'created_at' => now()]);
    }
}
