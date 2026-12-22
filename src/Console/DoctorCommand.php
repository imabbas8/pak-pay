<?php
declare(strict_types=1);
namespace PakPay\PakPay\Console;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use PakPay\PakPay\PakPayManager;
/**
 * php artisan pakpay:doctor, checks mode, default gateway, per-gateway keys,
 * shop profiles, return URLs, endpoints and cache, and reports problems in
 * plain words. Secret values are never printed, only whether they are set.
 *
 * Severity follows whether a gateway is actually in use. The default
 * gateway, a gateway with credentials or a mode override configured, and
 * every configured shop profile are checked strictly: a missing key, an
 * invalid mode or a non-https URL there is a problem and fails the command.
 * A gateway with nothing configured is not in use, so the same findings
 * there are warnings only and never fail a merchant who does not use it.
 */
final class DoctorCommand extends Command
{
    protected $signature = 'pakpay:doctor';
    protected $description = 'Check PakPay configuration: mode, keys, return URLs, endpoints, cache';

    private int $problems = 0;

    public function handle(): int
    {
        $this->problems = 0;

        // Normalise the mode exactly like PakPayManager::mode() does, so a
        // value the manager accepts (Production, " production ") is not
        // rejected here, and a value it rejects is reported once.
        $modeRaw = config('pakpay.mode', 'sandbox');
        $modeNormalised = self::normalisedMode($modeRaw);
        $modeValid = $modeNormalised !== null;
        if (! $modeValid) {
            $this->report(true, 'PAKPAY_MODE is [' . self::displayValue($modeRaw) . '], use sandbox or production.');
            $mode = 'sandbox';
        } else {
            $mode = $modeNormalised;
            $this->info("Mode: {$mode}" . ($mode === 'production' ? ' (real money)' : ''));
        }
        $defaultRaw = config('pakpay.default', 'jazzcash');
        $default = is_string($defaultRaw) ? PakPayManager::normaliseGatewayName($defaultRaw) : '';
        $this->info('Default gateway: ' . ($default !== '' ? $default : '(not set)'));
        if ($default === '') {
            $this->report(true, 'PAKPAY_GATEWAY is not set. Set it to one of: jazzcash, easypaisa, safepay, nayapay, payfast.');
        } elseif ($default === 'raast') {
            $this->report(true, 'Default gateway [raast] is a scaffold only and cannot take payments yet. Set PAKPAY_GATEWAY to an implemented gateway.');
        } elseif ($modeValid && $this->gatewayModeIsValid($default)) {
            // Resolve the default the same way checkout will, so a typo is
            // caught here instead of on the first payment. Custom gateways
            // registered with extend() resolve here too, so they are not
            // flagged as unknown. Skipped when the global or per-gateway
            // mode is invalid, because resolving would only repeat the
            // mode problem reported for that gateway below.
            try {
                app(PakPayManager::class)->gateway($default);
            } catch (\Throwable $e) {
                $this->report(true, "Default gateway [{$default}] cannot be resolved: " . $e->getMessage());
            }
        }
        $required = [
            'jazzcash' => ['merchant_id', 'password', 'integrity_salt', 'return_url'],
            'easypaisa' => ['store_id', 'account_num', 'hash_key', 'return_url'],
            'safepay' => ['client_key', 'secret_key', 'webhook_secret'],
            'nayapay' => ['merchant_id', 'api_key', 'hash_key', 'return_url'],
            'payfast' => ['merchant_id', 'merchant_name', 'secured_key', 'return_url'],
        ];
        // True when anything that will really take payments runs in
        // production, even if the global mode is sandbox: the cache guard
        // below must then be a problem, not a warning.
        $productionInUse = $modeValid && $mode === 'production';
        foreach ($required as $gateway => $keys) {
            $gatewayConfig = config("pakpay.gateways.{$gateway}");
            if ($gatewayConfig !== null && ! is_array($gatewayConfig)) {
                $this->report(true, "[{$gateway}] config must be an array in config/pakpay.php.");
                continue;
            }
            $gatewayConfig = is_array($gatewayConfig) ? $gatewayConfig : [];
            $used = $this->gatewayIsUsed($gateway, $gatewayConfig, $keys, $default);
            $effectiveMode = $this->effectiveMode($gatewayConfig, $mode, "[{$gateway}]");
            if ($used && $effectiveMode === 'production') {
                $productionInUse = true;
            }
            $this->checkConfig($gatewayConfig, $keys, $effectiveMode, $used, "[{$gateway}]");
            if ($this->checkProfiles($gateway, $gatewayConfig, $keys, $mode)) {
                $productionInUse = true;
            }
        }
        $this->info('PHP: ' . PHP_VERSION . ' · Laravel: ' . app()->version()
            . ' (PakPay supports PHP 8.0-8.4, Laravel 8-13)');
        $store = (string) config('cache.default', '');
        if (in_array($store, ['array', 'null'], true)) {
            // Array/null cache forgets between requests: replay + idempotency
            // guards would silently do nothing in production.
            $this->report(
                $productionInUse,
                "Cache store [{$store}] forgets between requests, callback replay and idempotency guards need a persistent store (file, redis, memcached, database).",
                warnStyle: true
            );
        }
        $replayTtl = (int) config('pakpay.callback_replay_ttl', 86400);
        $this->info('Callback replay window: ' . ($replayTtl > 0 ? $replayTtl . 's' : 'OFF')
            . ' · duplicate IPN: ' . (config('pakpay.callback_duplicate_ack', true) ? 'acknowledged flagged duplicate' : 'rejected'));
        try {
            Cache::put('pakpay:doctor', 'ok', 10);
            $ok = Cache::pull('pakpay:doctor') === 'ok';
            $this->info('Cache: ' . ($ok ? 'working (idempotency + redirect stash need it)' : 'NOT working'));
            if (! $ok) {
                $this->problems++;
            }
        } catch (\Throwable $e) {
            $this->report(true, 'Cache: failed, ' . $e->getMessage());
        }
        $this->info($this->problems === 0 ? 'PakPay looks ready.' : "Found {$this->problems} problem(s) to fix.");
        return $this->problems === 0 ? self::SUCCESS : self::FAILURE;
    }

    /**
     * Report one finding. Problems are counted and fail the command;
     * warnings are shown but do not. $warnStyle keeps the yellow warning
     * styling for findings that read as warnings even when they count,
     * such as missing keys and the cache store.
     */
    private function report(bool $isProblem, string $message, bool $warnStyle = false): void
    {
        if ($isProblem) {
            $this->problems++;
        }
        if ($warnStyle || ! $isProblem) {
            $this->warn($message);
        } else {
            $this->error($message);
        }
    }

    /** The mode PakPayManager would accept, or null when it would throw. */
    private static function normalisedMode(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }
        $mode = strtolower(trim($value));

        return in_array($mode, ['sandbox', 'production'], true) ? $mode : null;
    }

    private static function displayValue(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : get_debug_type($value);
    }

    /**
     * Whether the default gateway's own mode override, if any, is valid.
     * Unknown and custom gateways have no mode override to check here.
     */
    private function gatewayModeIsValid(string $gateway): bool
    {
        $config = config("pakpay.gateways.{$gateway}");

        return ! is_array($config)
            || ! array_key_exists('mode', $config)
            || self::normalisedMode($config['mode']) !== null;
    }

    /**
     * A gateway counts as in use when it is the default, when any of its
     * credential keys is set, or when a per-gateway mode override is set.
     * A lone return_url does not count: it is the leftover most likely to
     * sit in config for a gateway the merchant never enabled. Shop
     * profiles do not make the base config used either, a merchant may
     * only ever call the profile, so profiles are checked on their own.
     *
     * @param array<string, mixed> $config
     * @param list<string>         $keys
     */
    private function gatewayIsUsed(string $gateway, array $config, array $keys, string $default): bool
    {
        if ($gateway === $default || array_key_exists('mode', $config)) {
            return true;
        }
        foreach ($keys as $key) {
            if ($key === 'return_url') {
                continue;
            }
            $value = $config[$key] ?? null;
            if ($value !== null && $value !== '') {
                return true;
            }
        }

        return false;
    }

    /**
     * The mode a gateway or profile config will really run in: its own
     * override when set, otherwise the global mode. An invalid override
     * is always a problem, because PakPayManager throws when resolving
     * that gateway, and the global mode is used for the checks that
     * follow so they still say something useful.
     *
     * @param array<string, mixed> $config
     */
    private function effectiveMode(array $config, string $globalMode, string $label, bool $reportInvalid = true): string
    {
        if (! array_key_exists('mode', $config)) {
            return $globalMode;
        }
        $mode = self::normalisedMode($config['mode']);
        if ($mode === null) {
            if ($reportInvalid) {
                $this->report(true, "{$label} mode is [" . self::displayValue($config['mode']) . '], use sandbox or production.');
            }

            return $globalMode;
        }

        return $mode;
    }

    /**
     * Check required keys, the return URL and the endpoints for the
     * effective mode of one gateway or merged profile config.
     *
     * @param array<string, mixed> $config
     * @param list<string>         $keys
     */
    private function checkConfig(array $config, array $keys, string $effectiveMode, bool $used, string $label): void
    {
        foreach ($keys as $key) {
            $value = $config[$key] ?? null;
            if (! is_string($value) || $value === '') {
                $this->report($used, "{$label} {$key} is not set.", warnStyle: true);
            }
        }
        $returnUrl = $config['return_url'] ?? null;
        if (is_string($returnUrl) && $returnUrl !== '' && $effectiveMode === 'production'
            && ! str_starts_with($returnUrl, 'https://')) {
            $this->report($used, "{$label} return_url must be https in production: {$returnUrl}");
        }
        $endpoints = $config['endpoints'][$effectiveMode] ?? [];
        if (is_array($endpoints)) {
            foreach ($endpoints as $name => $url) {
                if (is_string($url) && str_contains($url, '://') && ! str_starts_with($url, 'https://')) {
                    $this->report($used, "{$label} endpoint {$name} is not https: {$url}");
                }
            }
        }
    }

    /**
     * Validate every shop profile the way PakPayManager builds it: the
     * profile overrides merged over the base gateway config, with the
     * merged mode deciding which endpoints and URL rules apply. A
     * configured profile is by definition in use, so findings are
     * always problems. Returns true when any profile runs production.
     *
     * @param array<string, mixed> $gatewayConfig
     * @param list<string>         $keys
     */
    private function checkProfiles(string $gateway, array $gatewayConfig, array $keys, string $globalMode): bool
    {
        if (! array_key_exists('profiles', $gatewayConfig)) {
            return false;
        }
        $profiles = $gatewayConfig['profiles'];
        if (! is_array($profiles)) {
            $this->report(true, "[{$gateway}] profiles must be an array of profile overrides.");

            return false;
        }
        $productionInUse = false;
        foreach ($profiles as $name => $override) {
            if (! is_string($name) || trim($name) === '') {
                $this->report(true, "[{$gateway}] profile name must be a non-empty string.");
                continue;
            }
            $label = "[{$gateway} profile {$name}]";
            if (! is_array($override)) {
                $this->report(true, "{$label} config must be an array of overrides.");
                continue;
            }
            $merged = array_replace_recursive($gatewayConfig, $override);
            unset($merged['profiles']);
            // An invalid mode inherited from the base config was already
            // reported for the gateway itself, do not count it again for
            // every profile that inherits it.
            $effectiveMode = $this->effectiveMode(
                $merged,
                $globalMode,
                $label,
                reportInvalid: array_key_exists('mode', $override)
            );
            if ($effectiveMode === 'production') {
                $productionInUse = true;
            }
            $this->checkConfig($merged, $keys, $effectiveMode, true, $label);
        }

        return $productionInUse;
    }
}
