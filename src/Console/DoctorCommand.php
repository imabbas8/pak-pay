<?php

declare(strict_types=1);

namespace PakPay\PakPay\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use PakPay\PakPay\PakPayManager;

/**
 * php artisan pakpay:doctor — checks mode, default gateway, per-gateway keys,
 * return URLs, endpoints and cache, and reports problems in plain words.
 * Secret values are never printed, only whether they are set.
 */
final class DoctorCommand extends Command
{
    protected $signature = 'pakpay:doctor';
    protected $description = 'Check PakPay configuration: mode, keys, return URLs, endpoints, cache';
    public function handle(): int
    {
        $problems = 0;
        $mode = (string) config('pakpay.mode', 'sandbox');
        $modeValid = in_array($mode, ['sandbox', 'production'], true);
        if (! $modeValid) {
            $this->error("PAKPAY_MODE is [{$mode}] — use sandbox or production.");
            $problems++;
            $mode = 'sandbox';
        } else {
            $this->info("Mode: {$mode}" . ($mode === 'production' ? ' (real money)' : ''));
        }
        $defaultRaw = config('pakpay.default', 'jazzcash');
        $default = is_string($defaultRaw) ? PakPayManager::normaliseGatewayName($defaultRaw) : '';
        $this->info('Default gateway: ' . ($default !== '' ? $default : '(not set)'));
        if ($default === '') {
            $this->error('PAKPAY_GATEWAY is not set. Set it to one of: jazzcash, easypaisa, safepay, nayapay, payfast.');
            $problems++;
        } elseif ($default === 'raast') {
            $this->error('Default gateway [raast] is a scaffold only and cannot take payments yet. Set PAKPAY_GATEWAY to an implemented gateway.');
            $problems++;
        } elseif ($modeValid) {
            // Resolve the default the same way checkout will, so a typo is
            // caught here instead of on the first payment. Custom gateways
            // registered with extend() resolve here too, so they are not
            // flagged as unknown. Skipped when the mode is invalid, because
            // resolving would only repeat the mode problem above.
            try {
                app(PakPayManager::class)->gateway($default);
            } catch (\Throwable $e) {
                $this->error("Default gateway [{$default}] cannot be resolved: " . $e->getMessage());
                $problems++;
            }
        }
        $required = [
            'jazzcash' => ['merchant_id', 'password', 'integrity_salt', 'return_url'],
            'easypaisa' => ['store_id', 'account_num', 'hash_key', 'return_url'],
            'safepay' => ['client_key', 'secret_key', 'webhook_secret'],
            'nayapay' => ['merchant_id', 'api_key', 'hash_key', 'return_url'],
            'payfast' => ['merchant_id', 'merchant_name', 'secured_key', 'return_url'],
        ];
        foreach ($required as $gateway => $keys) {
            foreach ($keys as $key) {
                $value = config("pakpay.gateways.{$gateway}.{$key}");
                if (! is_string($value) || $value === '') {
                    $this->warn("[{$gateway}] {$key} is not set.");
                    if ($gateway === $default) {
                        $problems++;
                    }
                }
            }
            $returnUrl = config("pakpay.gateways.{$gateway}.return_url");
            if (is_string($returnUrl) && $returnUrl !== '' && $mode === 'production'
                && ! str_starts_with($returnUrl, 'https://')) {
                $this->error("[{$gateway}] return_url must be https in production: {$returnUrl}");
                $problems++;
            }
            $endpoints = (array) config("pakpay.gateways.{$gateway}.endpoints.{$mode}", []);
            foreach ($endpoints as $name => $url) {
                if (is_string($url) && str_contains($url, '://') && ! str_starts_with($url, 'https://')) {
                    $this->error("[{$gateway}] endpoint {$name} is not https: {$url}");
                    $problems++;
                }
            }
        }
        $this->info('PHP: ' . PHP_VERSION . ' · Laravel: ' . app()->version()
            . ' (PakPay supports PHP 8.0-8.4, Laravel 8-13)');
        $store = (string) config('cache.default', '');
        if (in_array($store, ['array', 'null'], true)) {
            // Array/null cache forgets between requests: replay + idempotency
            // guards would silently do nothing in production.
            $this->warn("Cache store [{$store}] forgets between requests — callback replay and idempotency guards need a persistent store (file, redis, memcached, database).");
            if ($mode === 'production') {
                $problems++;
            }
        }
        $replayTtl = (int) config('pakpay.callback_replay_ttl', 86400);
        $this->info('Callback replay window: ' . ($replayTtl > 0 ? $replayTtl . 's' : 'OFF')
            . ' · duplicate IPN: ' . (config('pakpay.callback_duplicate_ack', true) ? 'acknowledged flagged duplicate' : 'rejected'));
        try {
            Cache::put('pakpay:doctor', 'ok', 10);
            $ok = Cache::pull('pakpay:doctor') === 'ok';
            $this->info('Cache: ' . ($ok ? 'working (idempotency + redirect stash need it)' : 'NOT working'));
            if (! $ok) {
                $problems++;
            }
        } catch (\Throwable $e) {
            $this->error('Cache: failed — ' . $e->getMessage());
            $problems++;
        }
        $this->info($problems === 0 ? 'PakPay looks ready.' : "Found {$problems} problem(s) to fix.");
        return $problems === 0 ? self::SUCCESS : self::FAILURE;
    }
}
