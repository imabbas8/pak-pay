<?php
declare(strict_types=1);
namespace PakPay\PakPay\Console;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use PakPay\PakPay\PakPayManager;
/**
 * php artisan pakpay:doctor, checks mode, default gateway, per-gateway keys,
 * return URLs, endpoints and cache, and reports problems in plain words.
 * Secret values are never printed, only whether they are set.
 *
 * With --json the same checks print one JSON object instead of the human
 * lines, for CI and deployment gates: ok, mode, default, problems,
 * warnings, per-gateway detail and cache state. The exit code is the
 * same either way, success only when there are no problems. Warnings are
 * findings that do not fail the command, problems are findings that do.
 */
final class DoctorCommand extends Command
{
    protected $signature = 'pakpay:doctor {--json : Output the results as JSON for CI and deployment checks}';
    protected $description = 'Check PakPay configuration: mode, keys, return URLs, endpoints, cache';

    private bool $json = false;

    /** @var list<string> */
    private array $problems = [];

    /** @var list<string> */
    private array $warnings = [];

    /** @var array<string, array{default: bool, missing_keys: list<string>, problems: list<string>, warnings: list<string>}> */
    private array $gateways = [];

    public function handle(): int
    {
        $this->json = (bool) $this->option('json');
        $this->problems = [];
        $this->warnings = [];
        $required = [
            'jazzcash' => ['merchant_id', 'password', 'integrity_salt', 'return_url'],
            'easypaisa' => ['store_id', 'account_num', 'hash_key', 'return_url'],
            'safepay' => ['client_key', 'secret_key', 'webhook_secret'],
            'nayapay' => ['merchant_id', 'api_key', 'hash_key', 'return_url'],
            'payfast' => ['merchant_id', 'merchant_name', 'secured_key', 'return_url'],
        ];
        $defaultRaw = config('pakpay.default', 'jazzcash');
        $default = is_string($defaultRaw) ? PakPayManager::normaliseGatewayName($defaultRaw) : '';
        $this->gateways = [];
        foreach (array_keys($required) as $gateway) {
            $this->gateways[$gateway] = [
                'default' => $gateway === $default,
                'missing_keys' => [],
                'problems' => [],
                'warnings' => [],
            ];
        }

        $modeRaw = config('pakpay.mode', 'sandbox');
        $mode = is_scalar($modeRaw) ? (string) $modeRaw : '';
        $modeValid = in_array($mode, ['sandbox', 'production'], true);
        if (! $modeValid) {
            $this->report(true, "PAKPAY_MODE is [{$mode}], use sandbox or production.");
            $mode = 'sandbox';
        } else {
            $this->infoLine("Mode: {$mode}" . ($mode === 'production' ? ' (real money)' : ''));
        }
        $this->infoLine('Default gateway: ' . ($default !== '' ? $default : '(not set)'));
        if ($default === '') {
            $this->report(true, 'PAKPAY_GATEWAY is not set. Set it to one of: jazzcash, easypaisa, safepay, nayapay, payfast.');
        } elseif ($default === 'raast') {
            $this->report(true, 'Default gateway [raast] is a scaffold only and cannot take payments yet. Set PAKPAY_GATEWAY to an implemented gateway.');
        } elseif ($modeValid) {
            // Resolve the default the same way checkout will, so a typo is
            // caught here instead of on the first payment. Custom gateways
            // registered with extend() resolve here too, so they are not
            // flagged as unknown. Skipped when the mode is invalid, because
            // resolving would only repeat the mode problem above.
            try {
                app(PakPayManager::class)->gateway($default);
            } catch (\Throwable $e) {
                $this->report(
                    true,
                    "Default gateway [{$default}] cannot be resolved: " . $e->getMessage(),
                    gateway: isset($this->gateways[$default]) ? $default : null
                );
            }
        }
        foreach ($required as $gateway => $keys) {
            foreach ($keys as $key) {
                $value = config("pakpay.gateways.{$gateway}.{$key}");
                if (! is_string($value) || $value === '') {
                    $this->gateways[$gateway]['missing_keys'][] = $key;
                    $this->report($gateway === $default, "[{$gateway}] {$key} is not set.", gateway: $gateway, warnStyle: true);
                }
            }
            $returnUrl = config("pakpay.gateways.{$gateway}.return_url");
            if (is_string($returnUrl) && $returnUrl !== '' && $mode === 'production'
                && ! str_starts_with($returnUrl, 'https://')) {
                $this->report(true, "[{$gateway}] return_url must be https in production: {$returnUrl}", gateway: $gateway);
            }
            $endpoints = (array) config("pakpay.gateways.{$gateway}.endpoints.{$mode}", []);
            foreach ($endpoints as $name => $url) {
                if (is_string($url) && str_contains($url, '://') && ! str_starts_with($url, 'https://')) {
                    $this->report(true, "[{$gateway}] endpoint {$name} is not https: {$url}", gateway: $gateway);
                }
            }
        }
        $this->infoLine('PHP: ' . PHP_VERSION . ' · Laravel: ' . app()->version()
            . ' (PakPay supports PHP 8.0-8.4, Laravel 8-13)');
        $store = (string) config('cache.default', '');
        if (in_array($store, ['array', 'null'], true)) {
            // Array/null cache forgets between requests: replay + idempotency
            // guards would silently do nothing in production.
            $this->report(
                $mode === 'production',
                "Cache store [{$store}] forgets between requests, callback replay and idempotency guards need a persistent store (file, redis, memcached, database).",
                warnStyle: true
            );
        }
        $replayTtl = (int) config('pakpay.callback_replay_ttl', 86400);
        $this->infoLine('Callback replay window: ' . ($replayTtl > 0 ? $replayTtl . 's' : 'OFF')
            . ' · duplicate IPN: ' . (config('pakpay.callback_duplicate_ack', true) ? 'acknowledged flagged duplicate' : 'rejected'));
        $cacheWorking = null;
        try {
            Cache::put('pakpay:doctor', 'ok', 10);
            $cacheWorking = Cache::pull('pakpay:doctor') === 'ok';
            $this->infoLine('Cache: ' . ($cacheWorking ? 'working (idempotency + redirect stash need it)' : 'NOT working'));
            if (! $cacheWorking) {
                $this->report(true, 'Cache: NOT working', silent: true);
            }
        } catch (\Throwable $e) {
            $cacheWorking = false;
            $this->report(true, 'Cache: failed, ' . $e->getMessage());
        }

        $problemCount = count($this->problems);
        if ($this->json) {
            $this->line((string) json_encode([
                'ok' => $problemCount === 0,
                'mode' => is_scalar($modeRaw) ? (string) $modeRaw : null,
                'default' => $default !== '' ? $default : null,
                'problems' => $this->problems,
                'warnings' => $this->warnings,
                'gateways' => $this->gateways,
                'cache' => [
                    'store' => $store,
                    'working' => $cacheWorking,
                ],
                'php_version' => PHP_VERSION,
                'laravel_version' => app()->version(),
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE));
        } else {
            $this->info($problemCount === 0 ? 'PakPay looks ready.' : "Found {$problemCount} problem(s) to fix.");
        }

        return $problemCount === 0 ? self::SUCCESS : self::FAILURE;
    }

    /** Human-only line, suppressed in JSON mode so stdout stays parseable. */
    private function infoLine(string $message): void
    {
        if (! $this->json) {
            $this->info($message);
        }
    }

    /**
     * Record one finding and, in human mode, print it with the same
     * wording and styling as before. Problems fail the command, warnings
     * do not. $warnStyle keeps the yellow warning styling for findings
     * that read as warnings even when they count, such as missing keys
     * on the default gateway and the cache store in production. $silent
     * records a problem the human output already shows on an info line.
     */
    private function report(
        bool $isProblem,
        string $message,
        ?string $gateway = null,
        bool $warnStyle = false,
        bool $silent = false
    ): void {
        if ($isProblem) {
            $this->problems[] = $message;
        } else {
            $this->warnings[] = $message;
        }
        if ($gateway !== null && isset($this->gateways[$gateway])) {
            $this->gateways[$gateway][$isProblem ? 'problems' : 'warnings'][] = $message;
        }
        if ($this->json || $silent) {
            return;
        }
        if ($warnStyle || ! $isProblem) {
            $this->warn($message);
        } else {
            $this->error($message);
        }
    }
}
