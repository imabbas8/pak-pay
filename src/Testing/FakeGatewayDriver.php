<?php

declare(strict_types=1);

namespace PakPay\PakPay\Testing;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use PakPay\PakPay\Contracts\GatewayDriver;
use PakPay\PakPay\DTOs\CheckoutSession;
use PakPay\PakPay\DTOs\PaymentRequest;
use PakPay\PakPay\DTOs\PaymentResult;
use PakPay\PakPay\DTOs\PaymentStatus;
use PakPay\PakPay\DTOs\RefundResult;
use PakPay\PakPay\Enums\PaymentState;
use PakPay\PakPay\Exceptions\ValidationException;
use PakPay\PakPay\Support\CapabilityNames;

/**
 * In-memory gateway for your app tests: PakPay::fake() swaps every gateway
 * for this, records calls, and returns paid results unless you queue others.
 * No network, no cache claims, no real money.
 */
final class FakeGatewayDriver implements GatewayDriver
{
    /** @var list<array{method: string, args: array<int, mixed>}> */
    public array $calls = [];

    /** @var list<PaymentResult> */
    private array $chargeResults = [];

    /** @var list<PaymentStatus> */
    private array $statusResults = [];

    /** @var list<RefundResult> */
    private array $refundResults = [];

    /** @var list<PaymentResult> */
    private array $callbackResults = [];

    /** Real per-gateway capabilities, so app tests cannot pass on a flow production lacks. */
    private const CAPABILITIES = [
        'jazzcash' => ['checkout', 'charge', 'verifyCallback', 'refund', 'status'],
        'easypaisa' => ['checkout', 'charge', 'verifyCallback', 'status'],
        'safepay' => ['checkout', 'smartButton', 'verifyCallback', 'refund', 'status'],
        'nayapay' => ['checkout', 'verifyCallback', 'status'],
        'payfast' => ['checkout', 'verifyCallback', 'refund', 'status', 'void'],
        'raast' => [],
    ];

    public function __construct(private string $gatewayName = 'fake') {}

    public function name(): string
    {
        return $this->gatewayName;
    }

    public function supports(string $capability): bool
    {
        $caps = self::CAPABILITIES[$this->gatewayName] ?? null;

        return $caps === null || in_array(CapabilityNames::normalise($capability), $caps, true);
    }

    /** @return list<string> */
    public function capabilities(): array
    {
        return self::CAPABILITIES[$this->gatewayName] ?? ['checkout', 'charge', 'verifyCallback', 'refund', 'status', 'void'];
    }

    /** Queue the result the next charge() returns. */
    public function queueChargeResult(PaymentResult $result): self
    {
        $this->chargeResults[] = $result;

        return $this;
    }

    public function queueStatusResult(PaymentStatus $result): self
    {
        $this->statusResults[] = $result;

        return $this;
    }

    public function queueRefundResult(RefundResult $result): self
    {
        $this->refundResults[] = $result;

        return $this;
    }

    public function queueCallbackResult(PaymentResult $result): self
    {
        $this->callbackResults[] = $result;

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
            redirect: new RedirectResponse('https://fake.pakpay.test/checkout/'.rawurlencode($request->orderId)),
            transactionId: 'fake_txn_'.$request->orderId,
            gateway: $this->gatewayName,
            orderId: $request->orderId,
        );
    }

    public function charge(PaymentRequest $request): PaymentResult
    {
        $this->calls[] = ['method' => 'charge', 'args' => [$request]];

        return array_shift($this->chargeResults) ?? new PaymentResult(
            success: true, state: PaymentState::PAID,
            transactionId: 'fake_txn_'.$request->orderId,
            orderId: $request->orderId, amount: $request->amount,
            gateway: $this->gatewayName,
        );
    }

    public function verifyCallback(Request $request): PaymentResult
    {
        $this->calls[] = ['method' => 'verifyCallback', 'args' => [$request]];

        return array_shift($this->callbackResults) ?? new PaymentResult(
            success: true, state: PaymentState::PAID,
            transactionId: (string) $request->input('transaction_id', 'fake_txn'),
            orderId: $request->input('order_id') !== null ? (string) $request->input('order_id') : null,
            amount: is_numeric($request->input('amount')) && (int) $request->input('amount') >= 0 ? (int) $request->input('amount') : null,
            gateway: $this->gatewayName,
            raw: $request->all(),
        );
    }

    public function refund(string $txnId, int $amount, ?string $idempotencyKey = null): RefundResult
    {
        // Mirror the real drivers' validation so app tests cannot pass with
        // input production would reject.
        if (trim($txnId) === '') {
            throw new ValidationException('Transaction id must not be empty.');
        }
        if ($amount <= 0) {
            throw new ValidationException('Refund amount must be a positive integer in paisa.');
        }
        $this->calls[] = ['method' => 'refund', 'args' => [$txnId, $amount, $idempotencyKey]];

        return array_shift($this->refundResults) ?? new RefundResult(success: true, transactionId: $txnId, refundId: 'fake_refund_'.$txnId, amount: $amount, gateway: $this->gatewayName);
    }

    public function void(string $txnId, ?string $idempotencyKey = null): PaymentStatus
    {
        if (trim($txnId) === '') {
            throw new ValidationException('Transaction id must not be empty.');
        }
        $this->calls[] = ['method' => 'void', 'args' => [$txnId, $idempotencyKey]];

        return new PaymentStatus(state: PaymentState::CANCELLED, transactionId: $txnId, gateway: $this->gatewayName);
    }

    /** @return array<string, string|null> */
    public function smartButtonData(PaymentRequest $request): array
    {
        $this->calls[] = ['method' => 'smartButtonData', 'args' => [$request]];

        return [
            'environment' => 'sandbox',
            'clientKey' => 'fake_client_key',
            'tracker' => 'fake_txn_'.$request->orderId,
            'orderId' => $request->orderId,
            'amount' => (string) $request->amount,
            'currency' => $request->currency,
        ];
    }

    public function checkoutForm(PaymentRequest $request): string
    {
        $this->calls[] = ['method' => 'checkoutForm', 'args' => [$request]];
        $action = 'https://fake.pakpay.test/checkout/'.rawurlencode($request->orderId);

        return '<form method="POST" action="'.htmlspecialchars($action, ENT_QUOTES, 'UTF-8').'">'
            .'<input type="hidden" name="order_id" value="'
            .htmlspecialchars($request->orderId, ENT_QUOTES, 'UTF-8').'"></form>';
    }

    public function status(string $txnId): PaymentStatus
    {
        $this->calls[] = ['method' => 'status', 'args' => [$txnId]];

        return array_shift($this->statusResults)
            ?? new PaymentStatus(state: PaymentState::PAID, transactionId: $txnId, gateway: $this->gatewayName);
    }

    public function assertCharged(?string $orderId = null): bool
    {
        return $this->assertCalled('charge', $orderId);
    }

    public function assertCheckoutStarted(?string $orderId = null): bool
    {
        return $this->assertCalled('checkout', $orderId);
    }

    public function assertRefunded(?string $txnId = null): bool
    {
        foreach ($this->calls as $call) {
            if ($call['method'] === 'refund' && ($txnId === null || $call['args'][0] === $txnId)) {
                return true;
            }
        }

        return false;
    }

    public function assertNothingCharged(): bool
    {
        return ! $this->assertCharged();
    }

    private function assertCalled(string $method, ?string $orderId): bool
    {
        foreach ($this->calls as $call) {
            if ($call['method'] === $method && ($orderId === null || $call['args'][0]->orderId === $orderId)) {
                return true;
            }
        }

        return false;
    }
}
