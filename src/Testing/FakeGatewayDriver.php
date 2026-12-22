<?php

declare(strict_types=1);

namespace PakPay\PakPay\Testing;

use PakPay\PakPay\Contracts\GatewayDriver;
use PakPay\PakPay\DTOs\CheckoutSession;
use PakPay\PakPay\DTOs\PaymentRequest;
use PakPay\PakPay\DTOs\PaymentResult;
use PakPay\PakPay\DTOs\PaymentStatus;
use PakPay\PakPay\DTOs\RefundResult;
use PakPay\PakPay\Enums\PaymentState;
use PakPay\PakPay\Support\AutoSubmitForm;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * In-memory gateway for your app tests: PakPay::fake() swaps every gateway
 * for this, records calls, and returns paid results unless you queue others.
 * No network, no cache claims, no real money.
 *
 * It implements every flow the manager can proxy, including void(),
 * smartButtonData() and checkoutForm(), so app code that works against a
 * real gateway does not throw UnsupportedFlowException under the fake.
 * Every recorded call carries the idempotency key it was made with, where
 * the flow has one.
 */
final class FakeGatewayDriver implements GatewayDriver
{
    /**
     * Every recorded call, in order.
     *
     * @var list<array{method: string, args: array<int, mixed>, idempotency_key: string|null}>
     */
    public array $calls = [];

    /** @var list<PaymentResult> */
    private array $chargeResults = [];

    public function __construct(private string $gatewayName = 'fake')
    {
    }

    public function name(): string
    {
        return $this->gatewayName;
    }

    /**
     * The flows this fake actually implements. supports() answers from
     * this list, so it never claims a capability that would then throw.
     *
     * @return list<string>
     */
    public function capabilities(): array
    {
        return [
            'checkout',
            'charge',
            'verifyCallback',
            'refund',
            'status',
            'void',
            'smartButton',
            'smartButtonData',
            'checkoutForm',
        ];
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

    public function checkout(PaymentRequest $request): RedirectResponse
    {
        return $this->beginCheckout($request)->redirect;
    }

    public function beginCheckout(PaymentRequest $request): CheckoutSession
    {
        $this->record('checkout', [$request], $request->idempotencyKey);

        return new CheckoutSession(
            redirect: new RedirectResponse('https://fake.pakpay.test/checkout/' . $request->orderId),
            transactionId: 'fake_txn_' . $request->orderId,
            gateway: $this->gatewayName,
            orderId: $request->orderId,
        );
    }

    /**
     * Hosted-checkout form HTML, the same shape JazzCash returns: a
     * self-submitting POST form, rendered through AutoSubmitForm so the
     * field escaping matches production. It posts to the fake checkout
     * URL, never a real gateway.
     */
    public function checkoutForm(PaymentRequest $request): string
    {
        $this->record('checkoutForm', [$request], $request->idempotencyKey);

        return AutoSubmitForm::render(
            'https://fake.pakpay.test/checkout/' . $request->orderId,
            [
                'order_id' => $request->orderId,
                'amount' => (string) $request->amount,
                'currency' => $request->currency,
                'transaction_id' => 'fake_txn_' . $request->orderId,
                'gateway' => $this->gatewayName,
            ],
            'Continue to payment'
        );
    }

    /**
     * Smart Button data with the same keys Safepay returns, so frontend
     * code reading environment, clientKey or tracker works unchanged.
     *
     * @return array<string, string|null>
     */
    public function smartButtonData(PaymentRequest $request): array
    {
        $this->record('smartButtonData', [$request], $request->idempotencyKey);

        return [
            'environment' => 'sandbox',
            'clientKey' => 'fake_client_key',
            'tracker' => 'fake_txn_' . $request->orderId,
            'orderId' => $request->orderId,
            'amount' => (string) $request->amount,
            'currency' => $request->currency,
        ];
    }

    public function charge(PaymentRequest $request): PaymentResult
    {
        $this->record('charge', [$request], $request->idempotencyKey);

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
        $this->record('verifyCallback', [$request]);

        return new PaymentResult(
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
        $this->record('refund', [$txnId, $amount, $idempotencyKey], $idempotencyKey);

        return new RefundResult(
            success: true,
            transactionId: $txnId,
            refundId: 'fake_refund_' . $txnId,
            amount: $amount,
            gateway: $this->gatewayName,
        );
    }

    /** Void an authorized transaction, returning a cancelled status. */
    public function void(string $txnId, ?string $idempotencyKey = null): PaymentStatus
    {
        $this->record('void', [$txnId, $idempotencyKey], $idempotencyKey);

        return new PaymentStatus(
            state: PaymentState::CANCELLED,
            transactionId: $txnId,
            gatewayCode: '00',
            message: 'Fake void accepted.',
            raw: ['fake' => true, 'idempotency_key' => $idempotencyKey],
            gateway: $this->gatewayName,
        );
    }

    public function status(string $txnId): PaymentStatus
    {
        $this->record('status', [$txnId]);

        return new PaymentStatus(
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

    /** @param array<int, mixed> $args */
    private function record(string $method, array $args, ?string $idempotencyKey = null): void
    {
        $this->calls[] = [
            'method' => $method,
            'args' => $args,
            'idempotency_key' => $idempotencyKey,
        ];
    }
}
