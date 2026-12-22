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
    public function __construct(private string $gatewayName = 'fake') {}
    public function name(): string { return $this->gatewayName; }
    public function supports(string $capability): bool { return true; }
    /** @return list<string> The flows the fake implements. supports() stays true for every capability, so app tests never need to special-case the fake. */
    public function capabilities(): array { return ['checkout', 'beginCheckout', 'charge', 'verifyCallback', 'refund', 'status']; }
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
            success: true, state: PaymentState::PAID,
            transactionId: 'fake_txn_' . $request->orderId,
            orderId: $request->orderId, amount: $request->amount,
            gateway: $this->gatewayName,
        );
    }
    public function verifyCallback(Request $request): PaymentResult
    {
        $this->calls[] = ['method' => 'verifyCallback', 'args' => [$request]];
        return new PaymentResult(
            success: true, state: PaymentState::PAID,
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
        return new RefundResult(success: true, transactionId: $txnId, refundId: 'fake_refund_' . $txnId, amount: $amount, gateway: $this->gatewayName);
    }
    public function status(string $txnId): PaymentStatus
    {
        $this->calls[] = ['method' => 'status', 'args' => [$txnId]];
        return new PaymentStatus(state: PaymentState::PAID, transactionId: $txnId, gateway: $this->gatewayName);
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
}
