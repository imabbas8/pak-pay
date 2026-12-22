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
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use stdClass;

/**
 * In-memory gateway for your app tests: PakPay::fake() swaps every gateway
 * for this, records calls, and returns paid results unless you queue others.
 * No network, no cache claims, no real money.
 *
 * Each gateway (and each merchant profile) gets its own instance carrying
 * that gateway's name, so results are labelled with the gateway that was
 * actually called. The instances share one call log and one result queue,
 * so the fake returned by PakPay::fake() sees and controls every gateway.
 */
final class FakeGatewayDriver implements GatewayDriver
{
    /**
     * Every recorded call, shared across all gateway instances of one fake.
     *
     * @var list<array{method: string, args: array<int, mixed>, gateway: string, profile: string|null}>
     */
    public array $calls = [];

    /** @var list<PaymentResult> */
    private array $chargeResults = [];

    /** Shared call log and queue, so per-gateway instances stay in sync. */
    private stdClass $state;

    public function __construct(
        private string $gatewayName = 'fake',
        ?stdClass $state = null,
        private ?string $profileName = null,
    ) {
        $this->state = $state ?? (object) ['calls' => [], 'chargeResults' => []];
        $this->calls = &$this->state->calls;
        $this->chargeResults = &$this->state->chargeResults;
    }

    /**
     * The same fake wearing another gateway's identity, sharing the call
     * log and queued results with this instance.
     */
    public function forGateway(string $gatewayName, ?string $profile = null): self
    {
        if ($gatewayName === $this->gatewayName && $profile === $this->profileName) {
            return $this;
        }

        return new self($gatewayName, $this->state, $profile);
    }

    public function name(): string
    {
        return $this->gatewayName;
    }

    /** The merchant profile this instance was resolved for, if any. */
    public function profile(): ?string
    {
        return $this->profileName;
    }

    public function supports(string $capability): bool
    {
        return true;
    }

    /** Queue the result the next charge() returns, on any gateway. */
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
        $this->record('checkout', [$request]);

        return new CheckoutSession(
            redirect: new RedirectResponse('https://fake.pakpay.test/checkout/' . $request->orderId),
            transactionId: 'fake_txn_' . $request->orderId,
            gateway: $this->gatewayName,
            orderId: $request->orderId,
        );
    }

    public function charge(PaymentRequest $request): PaymentResult
    {
        $this->record('charge', [$request]);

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
        $this->record('refund', [$txnId, $amount]);

        return new RefundResult(
            success: true,
            transactionId: $txnId,
            refundId: 'fake_refund_' . $txnId,
            amount: $amount,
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
    private function record(string $method, array $args): void
    {
        $this->calls[] = [
            'method' => $method,
            'args' => $args,
            'gateway' => $this->gatewayName,
            'profile' => $this->profileName,
        ];
    }
}
