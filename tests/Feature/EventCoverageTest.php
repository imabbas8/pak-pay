<?php

declare(strict_types=1);

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use PakPay\PakPay\Drivers\AbstractGatewayDriver;
use PakPay\PakPay\DTOs\PaymentRequest;
use PakPay\PakPay\DTOs\PaymentResult;
use PakPay\PakPay\DTOs\RefundResult;
use PakPay\PakPay\Enums\PaymentState;
use PakPay\PakPay\Events\PaymentFailed;
use PakPay\PakPay\Events\PaymentPaid;
use PakPay\PakPay\Events\PaymentRefunded;
use PakPay\PakPay\Facades\PakPay;
use PakPay\PakPay\PakPayManager;

/**
 * A driver whose refund is declined, for the no-event-on-failure case.
 */
final class EventCoverageDeclinedRefundDriver extends AbstractGatewayDriver
{
    public function name(): string
    {
        return 'jazzcash';
    }

    public function refund(string $txnId, int $amount, ?string $idempotencyKey = null): RefundResult
    {
        return new RefundResult(
            success: false,
            transactionId: $txnId,
            amount: $amount,
            gatewayCode: 'declined',
            message: 'Refund declined.',
            gateway: $this->name(),
        );
    }
}

it('fires PaymentFailed through the manager when a charge fails', function (): void {
    Event::fake([PaymentPaid::class, PaymentFailed::class, PaymentRefunded::class]);
    $fake = PakPay::fake();
    $fake->queueChargeResult(new PaymentResult(
        success: false,
        state: PaymentState::FAILED,
        transactionId: 'TXN-FAILED-1',
        orderId: 'ORDER-FAILED-1',
        amount: 10000,
        gatewayCode: 'declined',
        gateway: 'jazzcash',
    ));

    $result = PakPay::charge(new PaymentRequest(amount: 10000, orderId: 'ORDER-FAILED-1'));

    expect($result->state)->toBe(PaymentState::FAILED);
    Event::assertDispatchedTimes(PaymentFailed::class, 1);
    Event::assertDispatched(PaymentFailed::class, function (PaymentFailed $event): bool {
        return $event->result->orderId === 'ORDER-FAILED-1'
            && $event->result->transactionId === 'TXN-FAILED-1'
            && $event->result->state === PaymentState::FAILED;
    });
    Event::assertNotDispatched(PaymentPaid::class);
    Event::assertNotDispatched(PaymentRefunded::class);
});

it('fires PaymentFailed through the manager when a charge is cancelled', function (): void {
    Event::fake([PaymentPaid::class, PaymentFailed::class]);
    $fake = PakPay::fake();
    $fake->queueChargeResult(new PaymentResult(
        success: false,
        state: PaymentState::CANCELLED,
        transactionId: 'TXN-CANCELLED-1',
        orderId: 'ORDER-CANCELLED-1',
        amount: 10000,
        gateway: 'jazzcash',
    ));

    PakPay::charge(new PaymentRequest(amount: 10000, orderId: 'ORDER-CANCELLED-1'));

    Event::assertDispatchedTimes(PaymentFailed::class, 1);
    Event::assertDispatched(PaymentFailed::class, function (PaymentFailed $event): bool {
        return $event->result->state === PaymentState::CANCELLED;
    });
    Event::assertNotDispatched(PaymentPaid::class);
});

it('fires PaymentFailed once for a failed callback and nothing for its duplicate', function (): void {
    Event::fake([PaymentPaid::class, PaymentFailed::class]);
    config(['pakpay.default' => 'jazzcash']);
    $driver = PakPay::gateway('jazzcash');
    $payload = [
        'pp_ResponseCode' => '999',
        'pp_ResponseMessage' => 'Declined',
        'pp_TxnRefNo' => 'T-FAILED-DUP',
        'pp_BillReference' => 'ORDER-FAILED-DUP',
        'pp_Amount' => '10000',
    ];
    $payload['pp_SecureHash'] = $driver->secureHash($payload);

    $first = PakPay::verifyCallback(Request::create('/cb', 'POST', $payload));
    $duplicate = PakPay::verifyCallback(Request::create('/cb', 'POST', $payload));

    expect($first->state)->toBe(PaymentState::FAILED)
        ->and($first->isDuplicate())->toBeFalse()
        ->and($duplicate->isDuplicate())->toBeTrue();
    Event::assertDispatchedTimes(PaymentFailed::class, 1);
    Event::assertNotDispatched(PaymentPaid::class);
});

it('fires PaymentRefunded through the manager when a refund succeeds', function (): void {
    Event::fake([PaymentPaid::class, PaymentFailed::class, PaymentRefunded::class]);
    PakPay::fake();

    $result = PakPay::refund('TXN-REFUND-1', 5000);

    expect($result->success)->toBeTrue();
    Event::assertDispatchedTimes(PaymentRefunded::class, 1);
    Event::assertDispatched(PaymentRefunded::class, function (PaymentRefunded $event): bool {
        return $event->result->transactionId === 'TXN-REFUND-1'
            && $event->result->amount === 5000
            && $event->result->success === true;
    });
    Event::assertNotDispatched(PaymentPaid::class);
    Event::assertNotDispatched(PaymentFailed::class);
});

it('does not fire PaymentRefunded when the refund is not accepted', function (): void {
    Event::fake([PaymentRefunded::class]);
    config(['pakpay.default' => 'jazzcash']);
    app(PakPayManager::class)->extend(
        'jazzcash',
        static fn (): EventCoverageDeclinedRefundDriver => new EventCoverageDeclinedRefundDriver([], 'sandbox')
    );

    $result = PakPay::refund('TXN-REFUND-DECLINED', 5000);

    expect($result->success)->toBeFalse();
    Event::assertNotDispatched(PaymentRefunded::class);
});

it('fires no events for direct gateway() calls that bypass the manager', function (): void {
    Event::fake([PaymentPaid::class, PaymentFailed::class, PaymentRefunded::class]);
    $fake = PakPay::fake();
    $fake->queueChargeResult(new PaymentResult(
        success: false,
        state: PaymentState::FAILED,
        transactionId: 'TXN-DIRECT-1',
        orderId: 'ORDER-DIRECT-1',
        amount: 10000,
        gateway: 'jazzcash',
    ));

    // This pins the documented behaviour: events are dispatched by the
    // manager proxy methods, not by the driver returned from gateway().
    PakPay::gateway('jazzcash')->charge(new PaymentRequest(amount: 10000, orderId: 'ORDER-DIRECT-1'));
    PakPay::gateway('jazzcash')->refund('TXN-DIRECT-1', 5000);

    Event::assertNotDispatched(PaymentPaid::class);
    Event::assertNotDispatched(PaymentFailed::class);
    Event::assertNotDispatched(PaymentRefunded::class);
});
