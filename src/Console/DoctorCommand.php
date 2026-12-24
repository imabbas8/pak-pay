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
        $mode = strtolower(trim((string) config('pakpay.mode', 'sandbox')));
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
            // A gateway with ANY credential set is "configured": a missing
            // key on it is a real problem, not just a warning, because the
            // first payment through it will fail (or worse, half-work).
            $configured = $gateway === $default;
            foreach ($keys as $key) {
                $value = config("pakpay.gateways.{$gateway}.{$key}");
                if (is_string($value) && trim($value) !== '') {
                    $configured = true;
                }
            }
            foreach ($keys as $key) {
                $value = config("pakpay.gateways.{$gateway}.{$key}");
                if (! is_string($value) || trim($value) === '') {
                    $this->warn("[{$gateway}] {$key} is not set.");
                    if ($configured) {
                        $problems++;
                    }
                } elseif ($value !== trim($value)) {
                    // A copy-pasted credential with surrounding whitespace
                    // signs differently and fails at the gateway; the value
                    // itself is never printed.
                    $this->error("[{$gateway}] {$key} has leading/trailing whitespace — remove it, signatures will not match.");
                    $problems++;
                }
            }
            foreach (['return_url', 'cancel_url', 'ipn_url'] as $urlKey) {
                $url = config("pakpay.gateways.{$gateway}.{$urlKey}");
                if (! is_string($url) || trim($url) === '') {
                    continue;
                }
                if ((string) parse_url(trim($url), PHP_URL_HOST) === '') {
                    $this->error("[{$gateway}] {$urlKey} is not a valid URL: {$url}");
                    $problems++;
                } elseif ($mode === 'production' && ! str_starts_with(trim($url), 'https://')) {
                    $this->error("[{$gateway}] {$urlKey} must be https in production: {$url}");
                    $problems++;
                }
            }
            $endpoints = (array) config("pakpay.gateways.{$gateway}.endpoints.{$mode}", []);
            foreach ($endpoints as $name => $url) {
                if (is_string($url) && str_contains($url, '://') && ! str_starts_with($url, 'https://')) {
                    $this->error("[{$gateway}] endpoint {$name} is not https: {$url}");
                    $problems++;
                }
            }
            // Same host for sandbox and production usually means test
            // payments are hitting the live gateway (or live ones the
            // sandbox). Warning only: a few gateways share one host.
            $sandbox = (array) config("pakpay.gateways.{$gateway}.endpoints.sandbox", []);
            $production = (array) config("pakpay.gateways.{$gateway}.endpoints.production", []);
            foreach ($sandbox as $name => $url) {
                $prodUrl = $production[$name] ?? null;
                if (is_string($url) && is_string($prodUrl) && $url !== '' && $url === $prodUrl
                    && str_contains($url, '://')) {
                    $this->warn("[{$gateway}] sandbox and production {$name} endpoints are identical ({$url}) — check test payments are not hitting the live gateway.");
                }
            }
        }
        if ($mode === 'production'
            && filter_var(config('pakpay.gateways.jazzcash.hosted_send_password', false), FILTER_VALIDATE_BOOLEAN)) {
            $this->warn('[jazzcash] hosted_send_password is ON in production — pp_Password will be visible in the browser page source.');
            $problems++;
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
