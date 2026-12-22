<?php

declare(strict_types=1);

namespace PakPay\PakPay\Testing;

use PakPay\PakPay\Contracts\GatewayDriver;
use PakPay\PakPay\Drivers\EasyPaisaDriver;
use PakPay\PakPay\Drivers\JazzCashDriver;
use PakPay\PakPay\Drivers\NayaPayDriver;
use PakPay\PakPay\Drivers\PayFastDriver;
use PakPay\PakPay\Drivers\RaastDriver;
use PakPay\PakPay\Drivers\SafepayDriver;
use PakPay\PakPay\DTOs\CheckoutSession;
use PakPay\PakPay\DTOs\PaymentRequest;
use PakPay\PakPay\DTOs\PaymentResult;
use PakPay\PakPay\DTOs\PaymentStatus;
use PakPay\PakPay\DTOs\RefundResult;
use PakPay\PakPay\Enums\PaymentState;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * In-memory gateway for your app tests: PakPay::fake() swaps every gateway
 * for this, records calls, and returns paid results unless you queue others.
 * No network, no cache claims, no real money.
 *
 * Failure paths are queueable for every flow, not just charge: queue a
 * failed callback, a pending status or a refused refund and the next call
 * returns it, so unhappy-path code gets tested too. Capability answers
 * mirror the real gateway this fake stands in for.
 */
final class FakeGatewayDriver implements GatewayDriver
{
    /** @var list<array{method: string, args: array<int, mixed>}> */
    public array $calls = [];

    /** @var list<PaymentResult> */
    private array $chargeResults = [];

    /** @var list<PaymentResult> */
    private array $callbackResults = [];

    /** @var list<PaymentStatus> */
    private array $statusResults = [];

    /** @var list<RefundResult> */
    private array $refundResults = [];

    /** @var list<string>|null */
    private ?array $capabilities = null;

    public function __construct(private string $gatewayName = 'fake')
    {
    }

    public function name(): string
    {
        return $this->gatewayName;
    }

    /**
     * Capabilities of the real gateway this fake stands in for, read from
     * that gateway's own driver so the answer cannot drift from
     * production. EasyPaisa has no refund API, so a fake standing in for
     * EasyPaisa says supports('refund') is false, exactly like the real
     * driver. An unknown or custom gateway name reports the flows this
     * fake implements, since there is no real driver to mirror.
     *
     * The flows themselves still return fake results when called, so a
     * test can queue a failure for any path. Use supports() to branch the
     * way production code does.
     *
     * @return list<string>
     */
    public function capabilities(): array
    {
        if ($this->capabilities !== null) {
            return $this->capabilities;
        }

        $class = [
            'jazzcash' => JazzCashDriver::class,
            'easypaisa' => EasyPaisaDriver::class,
            'safepay' => SafepayDriver::class,
            'nayapay' => NayaPayDriver::class,
            'payfast' => PayFastDriver::class,
            'raast' => RaastDriver::class,
        ][$this->gatewayName] ?? null;

        return $this->capabilities = $class !== null
            ? (new $class([], 'sandbox'))->capabilities()
            : ['checkout', 'charge', 'verifyCallback', 'refund', 'status'];
    }

    public function supports(string $capability): bool
    {
        return in_array($capability, $this->capabilities(), true);
    }

    /** Queue the result the next charge() returns. */
    public function queueChargeResult(PaymentResult $result): self
    {
        $this->chargeResults[] = $result;

        return $this;
    }

    /** Queue the result the next verifyCallback() returns. */
    public function queueCallbackResult(PaymentResult $result): self
    {
        $this->callbackResults[] = $result;

        return $this;
    }

    /** Queue the result the next status() returns. */
    public function queueStatusResult(PaymentStatus $result): self
    {
        $this->statusResults[] = $result;

        return $this;
    }

    /** Queue the result the next refund() returns. */
    public function queueRefundResult(RefundResult $result): self
    {
        $this->refundResults[] = $result;

        return $this;
    }

    public function checkout(PaymentRequest $request): RedirectResponse
    {
        return $this->beginCheckout($request)->redirect;
    }

    public function beginCheckout(PaymentRequest $request): CheckoutSession
    {
        $this->calls[] = ['method' => 'checkout', 'args' => [$request]];

        return new CheckoutSession(
            redirect: new RedirectResponse('https://fake.pakpay.test/checkout/' . $request->orderId),
            transactionId: 'fake_txn_' . $request->orderId,
            gateway: $this->gatewayName,
            orderId: $request->orderId,
        );
    }

    public function charge(PaymentRequest $request): PaymentResult
    {
        $this->calls[] = ['method' => 'charge', 'args' => [$request]];

        return array_shift($this->chargeResults) ?? new PaymentResult(
            success: true,
            state: PaymentState::PAID,
            transactionId: 'fake_txn_' . $request->orderId,
            orderId: $request->orderId,
            amount: $request->amount,
            gateway: $this->gatewayName,
        );
    }

    public function verifyCallback(Request $request): PaymentResult
    {
        $this->calls[] = ['method' => 'verifyCallback', 'args' => [$request]];

        return array_shift($this->callbackResults) ?? new PaymentResult(
            success: true,
            state: PaymentState::PAID,
            transactionId: (string) $request->input('transaction_id', 'fake_txn'),
            orderId: $request->input('order_id') !== null ? (string) $request->input('order_id') : null,
            amount: $request->input('amount') !== null ? (int) $request->input('amount') : null,
            gateway: $this->gatewayName,
            raw: $request->all(),
        );
    }

    public function refund(string $txnId, int $amount, ?string $idempotencyKey = null): RefundResult
    {
        $this->calls[] = ['method' => 'refund', 'args' => [$txnId, $amount]];

        return array_shift($this->refundResults) ?? new RefundResult(
            success: true,
            transactionId: $txnId,
            refundId: 'fake_refund_' . $txnId,
            amount: $amount,
            gateway: $this->gatewayName,
        );
    }

    public function status(string $txnId): PaymentStatus
    {
        $this->calls[] = ['method' => 'status', 'args' => [$txnId]];

        return array_shift($this->statusResults) ?? new PaymentStatus(
            state: PaymentState::PAID,
            transactionId: $txnId,
            gateway: $this->gatewayName,
        );
    }

    public function assertCharged(?string $orderId = null): bool
    {
        foreach ($this->calls as $call) {
            if ($call['method'] === 'charge' && ($orderId === null || $call['args'][0]->orderId === $orderId)) {
                return true;
            }
        }

        return false;
    }

    /** Was a hosted checkout started, optionally for this order? */
    public function assertCheckout(?string $orderId = null): bool
    {
        foreach ($this->calls as $call) {
            if ($call['method'] === 'checkout' && ($orderId === null || $call['args'][0]->orderId === $orderId)) {
                return true;
            }
        }

        return false;
    }

    /** Was a refund issued, optionally for this transaction and amount? */
    public function assertRefunded(?string $txnId = null, ?int $amount = null): bool
    {
        foreach ($this->calls as $call) {
            if ($call['method'] !== 'refund') {
                continue;
            }

            if ($txnId !== null && $call['args'][0] !== $txnId) {
                continue;
            }

            if ($amount !== null && $call['args'][1] !== $amount) {
                continue;
            }

            return true;
        }

        return false;
    }

    /** True when no charge() call was recorded at all. */
    public function assertNothingCharged(): bool
    {
        return ! $this->assertCharged();
    }
}
