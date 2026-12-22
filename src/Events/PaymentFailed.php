<?php

declare(strict_types=1);

namespace PakPay\PakPay\Events;

use PakPay\PakPay\DTOs\PaymentResult;

/** Fired when a charge/callback through the PakPay facade reports failure. */
final class PaymentFailed
{
    public function __construct(public PaymentResult $result)
    {
    }
}
