<?php

declare(strict_types=1);

namespace PakPay\PakPay;

use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use PakPay\PakPay\Console\DoctorCommand;
use PakPay\PakPay\Console\ReconcileCommand;
use PakPay\PakPay\Events\PaymentPaid;
use PakPay\PakPay\WhatsApp\SendWhatsAppReceipt;
use PakPay\PakPay\WhatsApp\WhatsAppClient;

/**
 * Registers PakPay with the Laravel container.
 *
 * A plain, framework-native provider (no third-party package-tools dependency)
 * so the package installs and runs unchanged on Laravel 8 through 13. It merges
 * and publishes config/pakpay.php, loads the hosted-redirect route, and binds
 * the {@see PakPayManager} singleton resolved by the PakPay facade.
 */
final class PakPayServiceProvider extends ServiceProvider
{
    /**
     * Register container bindings.
     */
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/pakpay.php', 'pakpay');

        $this->app->singleton(PakPayManager::class, static function ($app): PakPayManager {
            return new PakPayManager($app);
        });

        // Allow `app('pakpay')` and the facade accessor to resolve the manager.
        $this->app->alias(PakPayManager::class, 'pakpay');

        // Optional WhatsApp client (reads config lazily; a silent no-op
        // until pakpay.whatsapp is enabled and configured).
        $this->app->singleton(WhatsAppClient::class, static function (): WhatsAppClient {
            return new WhatsAppClient;
        });
    }

    /**
     * Bootstrap package services (publishing + routes).
     */
    public function boot(): void
    {
        $this->loadRoutesFrom(__DIR__.'/../routes/web.php');

        // WhatsApp receipts: only listen when the feature is switched on.
        // The listener itself no-ops when no customer mobile is known, and
        // sends on the queue so payments never wait on WhatsApp.
        if (config('pakpay.whatsapp.enabled', false)) {
            Event::listen(PaymentPaid::class, SendWhatsAppReceipt::class);
        }

        if ($this->app->runningInConsole()) {
            $this->commands([DoctorCommand::class, ReconcileCommand::class]);

            $this->publishes([
                __DIR__.'/../config/pakpay.php' => $this->app->configPath('pakpay.php'),
            ], 'pakpay-config');
            $this->publishes([
                __DIR__.'/../database/migrations/2026_12_24_000000_create_pakpay_idempotency_keys_table.php' => $this->app->databasePath('migrations/2026_12_24_000000_create_pakpay_idempotency_keys_table.php'),
            ], 'pakpay-migrations');
        }
    }

    /**
     * Services provided by this provider.
     *
     * @return array<int, string>
     */
    public function provides(): array
    {
        return [PakPayManager::class, 'pakpay'];
    }
}
