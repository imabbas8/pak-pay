<?php
declare(strict_types=1);
namespace PakPay\PakPay\Console;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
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
        if (! in_array($mode, ['sandbox', 'production'], true)) {
            $this->error("PAKPAY_MODE is [{$mode}] — use sandbox or production.");
            $problems++;
            $mode = 'sandbox';
        } else {
            $this->info("Mode: {$mode}" . ($mode === 'production' ? ' (real money)' : ''));
        }
        $default = (string) config('pakpay.default', 'jazzcash');
        $this->info("Default gateway: {$default}");
        $required = [
            'jazzcash' => ['merchant_id', 'password', 'integrity_salt', 'return_url'],
            'easypaisa' => ['store_id', 'account_num', 'hash_key', 'return_url'],
            'safepay' => ['client_key', 'secret_key', 'webhook_secret'],
            'nayapay' => ['merchant_id', 'api_key', 'hash_key', 'return_url'],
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
