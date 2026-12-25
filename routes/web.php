<?php

declare(strict_types=1);

use PakPay\PakPay\Http\Controllers\PakPayRedirectController;
use PakPay\PakPay\Http\Controllers\PaymentLinkController;
use PakPay\PakPay\Http\Controllers\WhatsAppWebhookController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| PakPay routes
|--------------------------------------------------------------------------
|
| A single GET route that renders the self-submitting POST form used by
| hosted-redirect gateways (JazzCash / EasyPaisa / NayaPay). The URL prefix
| and middleware are configurable via config('pakpay.route').
|
*/

if (config('pakpay.route.enabled', true)) {
    Route::group([
        'prefix' => config('pakpay.route.prefix', 'pakpay'),
        'middleware' => config('pakpay.route.middleware', ['web']),
    ], function (): void {
        Route::get('redirect/{token}', PakPayRedirectController::class)
            ->middleware('throttle:' . (int) config('pakpay.route.rate_limit', 30) . ',1')
            ->name((string) config('pakpay.route.name', 'pakpay.redirect'));

        // Durable signed payment links (PakPay::createPaymentLink).
        Route::get('pay/{token}', PaymentLinkController::class)
            ->middleware('throttle:' . (int) config('pakpay.route.rate_limit', 30) . ',1')
            ->where('token', '.+')
            ->name('pakpay.paylink');
    });
}

/*
|--------------------------------------------------------------------------
| WhatsApp bot webhook (optional)
|--------------------------------------------------------------------------
|
| Registered ONLY when pakpay.whatsapp.bot_enabled is true. GET is Meta's
| verification handshake, POST receives customer messages (help / pay /
| status). Deliberately outside the 'web' middleware group — Meta sends no
| session or CSRF token; the controller authenticates POSTs with the
| X-Hub-Signature-256 HMAC instead. Rate-limited per IP via throttle.
|
*/

if (config('pakpay.whatsapp.bot_enabled', false)) {
    Route::match(
        ['get', 'post'],
        (string) config('pakpay.whatsapp.webhook_path', 'pakpay/whatsapp/webhook'),
        WhatsAppWebhookController::class
    )
        ->middleware('throttle:' . (int) config('pakpay.whatsapp.webhook_rate_limit', 60) . ',1')
        ->name('pakpay.whatsapp.webhook');
}
