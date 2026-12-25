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
        VelocityGuard::check($r);

        return $this->inner->checkout($r);
    }

    public function charge(PaymentRequest $r): PaymentResult
    {
        VelocityGuard::check($r);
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

    /** Verify, run $assert (expected order/amount) BEFORE announcing paid. */
    public function verifyCallbackChecked(Request $r, callable $assert): PaymentResult
    {
        $x = $this->inner->verifyCallback($r);
        $assert($x);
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

    public function name(): string
    {
        return method_exists($this->inner, 'name') ? $this->inner->name() : 'gateway';
    }

    public function supports(string $capability): bool
    {
        return method_exists($this->inner, 'supports') && $this->inner->supports($capability);
    }

    /** @return list<string> */
    public function capabilities(): array
    {
        return method_exists($this->inner, 'capabilities') ? $this->inner->capabilities() : [];
    }

    public function beginCheckout(PaymentRequest $r): \PakPay\PakPay\DTOs\CheckoutSession
    {
        VelocityGuard::check($r);

        return method_exists($this->inner, 'beginCheckout')
            ? $this->inner->beginCheckout($r)
            : new \PakPay\PakPay\DTOs\CheckoutSession($this->inner->checkout($r), null, $this->name(), $r->orderId);
    }

    public function __call($m, $args)
    {
        return $this->inner->$m(...$args);
    }
}
