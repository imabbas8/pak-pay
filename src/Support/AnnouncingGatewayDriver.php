<?php

declare(strict_types=1);

namespace PakPay\PakPay\Support;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use PakPay\PakPay\Contracts\GatewayDriver;
use PakPay\PakPay\DTOs\PaymentRequest;
use PakPay\PakPay\DTOs\PaymentResult;
use PakPay\PakPay\DTOs\PaymentStatus;
use PakPay\PakPay\DTOs\RefundResult;

/** Profile driver wrapper: events/logging/WhatsApp fire exactly like the facade. */
final class AnnouncingGatewayDriver implements GatewayDriver
{
    /** @param callable(PaymentResult, ?PaymentRequest): void $announce @param callable(RefundResult): void $announceRefund */
    public function __construct(private GatewayDriver $inner, private \Closure $announce, private \Closure $announceRefund, public ?string $profile = null) {}

    public function inner(): GatewayDriver
    {
        return $this->inner;
    }

    public function checkout(PaymentRequest $r): RedirectResponse
    {
        return $this->inner->checkout($r);
    }

    public function charge(PaymentRequest $r): PaymentResult
    {
        $x = $this->inner->charge($r);
        ($this->announce)($x, $r);

        return $x;
    }

    public function verifyCallback(Request $r): PaymentResult
    {
        $x = $this->inner->verifyCallback($r);
        ($this->announce)($x, null);

        return $x;
    }

    public function refund(string $t, int $a, ?string $k = null): RefundResult
    {
        $x = (new \ReflectionMethod($this->inner, 'refund'))->getNumberOfParameters() >= 3 ? call_user_func([$this->inner, 'refund'] /* @phpstan-ignore arguments.count */, $t, $a, $k) : $this->inner->refund($t, $a);
        ($this->announceRefund)($x);

        return $x;
    }

    public function status(string $t): PaymentStatus
    {
        return $this->inner->status($t);
    }

    public function __call($m, $args)
    {
        return $this->inner->$m(...$args);
    }
}
