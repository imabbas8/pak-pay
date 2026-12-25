<?php

declare(strict_types=1);

namespace PakPay\PakPay\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use PakPay\PakPay\DTOs\Customer;
use PakPay\PakPay\DTOs\PaymentRequest;
use PakPay\PakPay\Exceptions\DuplicatePaymentException;
use PakPay\PakPay\PakPayManager;
use Throwable;

/**
 * Durable payment-link landing route.
 *
 * The token is the encrypted (app-key) payment payload with an expiry and
 * a random id inside: amount/order cannot be tampered with, the link is
 * not guessable, and checkout only starts when the customer actually
 * clicks — so a WhatsApp/email link opened hours later still works,
 * unlike the 10-minute one-time redirect stash. Revoked/expired links
 * return 410. Prefetch/preview requests never start a checkout.
 */
final class PaymentLinkController
{
    public function __construct(private PakPayManager $pakpay) {}

    public function __invoke(string $token, Request $request): Response|RedirectResponse
    {
        $purpose = strtolower((string) ($request->header('Sec-Purpose') ?? $request->header('Purpose') ?? ''));
        if (str_contains($purpose, 'prefetch') || str_contains($purpose, 'preview')) {
            return new Response('', 204);
        }

        try {
            $payload = json_decode(Crypt::decryptString($token), true, flags: JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            return new Response('This payment link is invalid.', 410);
        }

        if (! is_array($payload) || (int) ($payload['exp'] ?? 0) < time()) {
            return new Response('This payment link has expired. Please ask for a new one.', 410);
        }

        if (Cache::has('pakpay:paylink-revoked:'.hash('sha256', (string) ($payload['jti'] ?? '')))) {
            return new Response('This payment link has been cancelled.', 410);
        }

        try {
            $customer = null;
            if (is_array($payload['customer'] ?? null)) {
                $customer = new Customer(
                    name: $payload['customer']['name'] ?? null,
                    email: $payload['customer']['email'] ?? null,
                    mobile: $payload['customer']['mobile'] ?? null,
                );
            }
            $payment = new PaymentRequest(
                amount: (int) $payload['amount'],
                orderId: (string) $payload['order_id'],
                currency: (string) ($payload['currency'] ?? 'PKR'),
                description: $payload['description'] ?? null,
                customer: $customer,
                returnUrl: $payload['return_url'] ?? null,
                meta: is_array($payload['meta'] ?? null) ? $payload['meta'] : [],
                idempotencyKey: $payload['idempotency_key'] ?? null,
                cancelUrl: $payload['cancel_url'] ?? null,
            );
            $gateway = isset($payload['gateway']) && is_string($payload['gateway']) ? $payload['gateway'] : null;
            $session = $gateway !== null
                ? $this->pakpay->gateway($gateway)->beginCheckout($payment)
                : $this->pakpay->beginCheckout($payment);

            return $session->redirect;
        } catch (DuplicatePaymentException) {
            return new Response('This payment has already been started. Please check its status instead of paying again.', 410);
        } catch (Throwable) {
            return new Response('This payment link could not be started. Please ask for a new one.', 410);
        }
    }
}
