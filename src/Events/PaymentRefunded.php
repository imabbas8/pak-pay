<?php

declare(strict_types=1);

namespace PakPay\PakPay\Events;

use PakPay\PakPay\DTOs\RefundResult;

/** Fired when a refund through the PakPay facade is accepted. */
final class PaymentRefunded
{
    public function __construct(public RefundResult $result)
    {
    }
}
