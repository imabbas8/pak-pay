<?php

declare(strict_types=1);

namespace PakPay\PakPay\DTOs;

use Illuminate\Http\RedirectResponse;
use JsonSerializable;

/**
 * A started hosted checkout: the redirect to send the customer to, plus the
 * transaction id / tracker the gateway will know this payment by, so you can
 * store it against the order and reconcile later with status().
 */
/**
 * @property-read RedirectResponse $redirect
 * @property-read ?string $transactionId
 * @property-read ?string $gateway
 * @property-read ?string $orderId
 */
final class CheckoutSession implements JsonSerializable
{
    use ImmutableDto;

    public function __construct(
        private RedirectResponse $redirect,
        private ?string $transactionId = null,
        private ?string $gateway = null,
        private ?string $orderId = null,
    ) {}

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'transaction_id' => $this->transactionId,
            'gateway' => $this->gateway,
            'order_id' => $this->orderId,
            'redirect_url' => $this->redirect->getTargetUrl(),
        ];
    }
}
