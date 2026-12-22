<?php

declare(strict_types=1);

use PakPay\PakPay\DTOs\PaymentRequest;
use PakPay\PakPay\DTOs\PaymentResult;
use PakPay\PakPay\DTOs\PaymentStatus;
use PakPay\PakPay\DTOs\RefundResult;
use PakPay\PakPay\Enums\PaymentState;
use PakPay\PakPay\Exceptions\ValidationException;
use PakPay\PakPay\Facades\PakPay;

it('round-trips a payment result through toArray and fromArray', function (): void {
    $result = new PaymentResult(
        success: true,
        state: PaymentState::PAID,
        transactionId: 'T123',
        orderId: 'ORDER-1',
        amount: 15000,
        gatewayCode: '000',
        message: 'Success',
        raw: ['pp_ResponseCode' => '000', 'fee' => '32.77'],
        gateway: 'jazzcash',
        createdAt: new DateTimeImmutable('2026-12-22T19:00:00+05:00'),
        duplicate: true,
    );

    $rebuilt = PaymentResult::fromArray($result->toArray());

    expect($rebuilt->toArray())->toBe($result->toArray())
        ->and($rebuilt->isPaid())->toBeTrue()
        ->and($rebuilt->isDuplicate())->toBeTrue()
        ->and($rebuilt->matches('ORDER-1', 15000))->toBeTrue()
        ->and($rebuilt->createdAt->format(DATE_ATOM))->toBe('2026-12-22T19:00:00+05:00');
});

it('round-trips a payment result stored as JSON', function (): void {
    $result = new PaymentResult(
        success: false,
        state: PaymentState::FAILED,
        transactionId: 'T124',
        orderId: 'ORDER-2',
        amount: 5000,
        gateway: 'easypaisa',
    );

    $stored = json_decode(json_encode($result), true);
    $rebuilt = PaymentResult::fromArray($stored);

    expect($rebuilt->toArray())->toBe($result->toArray())
        ->and($rebuilt->isPaid())->toBeFalse();
});

it('round-trips a payment status through toArray and fromArray', function (): void {
    $status = new PaymentStatus(
        state: PaymentState::PAID,
        transactionId: 'T123',
        amount: 15000,
        gatewayCode: '000',
        message: 'Success',
        raw: ['data' => ['state' => 'paid']],
        gateway: 'safepay',
        createdAt: new DateTimeImmutable('2026-12-22T19:05:00+05:00'),
    );

    $rebuilt = PaymentStatus::fromArray($status->toArray());

    expect($rebuilt->toArray())->toBe($status->toArray())
        ->and($rebuilt->isPaid())->toBeTrue()
        ->and($rebuilt->isFinal())->toBeTrue();
});

it('round-trips a refund result through toArray and fromArray', function (): void {
    $refund = new RefundResult(
        success: true,
        transactionId: 'T123',
        refundId: 'RF-1',
        amount: 5000,
        gatewayCode: '000',
        message: 'Refunded',
        raw: ['pp_ResponseCode' => '000'],
        gateway: 'jazzcash',
        createdAt: new DateTimeImmutable('2026-12-22T19:10:00+05:00'),
    );

    $rebuilt = RefundResult::fromArray($refund->toArray());

    expect($rebuilt->toArray())->toBe($refund->toArray())
        ->and($rebuilt->success)->toBeTrue()
        ->and($rebuilt->refundId)->toBe('RF-1');
});

it('rehydrates stored results with database-shaped values', function (): void {
    $result = PaymentResult::fromArray([
        'success' => 1,
        'state' => 'paid',
        'transaction_id' => 98765,
        'order_id' => 42,
        'amount' => '15000',
        'gateway_code' => 0,
        'message' => 'Success',
        'raw' => ['fee' => '32.77', 'net' => '117.23'],
        'gateway' => 'jazzcash',
        'duplicate' => '0',
        'created_at' => '2026-12-22 19:00:00',
    ]);

    expect($result->success)->toBeTrue()
        ->and($result->transactionId)->toBe('98765')
        ->and($result->orderId)->toBe('42')
        ->and($result->amount)->toBe(15000)
        ->and($result->gatewayCode)->toBe('0')
        ->and($result->duplicate)->toBeFalse()
        ->and($result->createdAt)->toBeInstanceOf(DateTimeImmutable::class);
});

it('feeds rehydrated stored results into reconcile', function (): void {
    $stored = [
        (new PaymentResult(
            success: true,
            state: PaymentState::PAID,
            amount: 15000,
            raw: ['fee' => '32.77', 'net' => '117.23'],
        ))->toArray(),
        (new PaymentResult(
            success: false,
            state: PaymentState::FAILED,
            amount: 5000,
        ))->toArray(),
    ];

    $summary = PakPay::reconcile(array_map(
        static fn (array $row): PaymentResult => PaymentResult::fromArray($row),
        $stored
    ));

    expect($summary['count'])->toBe(2)
        ->and($summary['paid_count'])->toBe(1)
        ->and($summary['paid_amount'])->toBe(15000)
        ->and($summary['failed_count'])->toBe(1)
        ->and($summary['fee'])->toBe(3277)
        ->and($summary['net'])->toBe(11723);
});

it('rejects stored results with missing or wrongly typed fields', function (): void {
    expect(fn () => PaymentResult::fromArray(['state' => 'paid']))
        ->toThrow(ValidationException::class, 'PaymentResult success is required')
        ->and(fn () => PaymentResult::fromArray(['success' => 'yes', 'state' => 'paid']))
        ->toThrow(ValidationException::class, 'PaymentResult success must be a boolean')
        ->and(fn () => PaymentResult::fromArray(['success' => true, 'state' => ['paid']]))
        ->toThrow(ValidationException::class, 'PaymentResult state must be a string')
        ->and(fn () => PaymentResult::fromArray(['success' => true, 'state' => 'paid', 'amount' => 150.5]))
        ->toThrow(ValidationException::class, 'PaymentResult amount must be an integer')
        ->and(fn () => PaymentResult::fromArray(['success' => true, 'state' => 'paid', 'raw' => 'oops']))
        ->toThrow(ValidationException::class, 'PaymentResult raw must be an array')
        ->and(fn () => PaymentResult::fromArray(['success' => true, 'state' => 'paid', 'created_at' => 'not a date']))
        ->toThrow(ValidationException::class, 'PaymentResult created_at is not a readable date and time')
        ->and(fn () => PaymentStatus::fromArray(['state' => 'paid']))
        ->toThrow(ValidationException::class, 'PaymentStatus transaction_id is required')
        ->and(fn () => RefundResult::fromArray(['success' => true]))
        ->toThrow(ValidationException::class, 'RefundResult transaction_id is required');
});

it('accepts expiry_minutes as a numeric string in PaymentRequest::fromArray', function (): void {
    $request = PaymentRequest::fromArray([
        'amount' => 15000,
        'order_id' => 'ORDER-1',
        'expiry_minutes' => '30',
    ]);

    expect($request->expiryMinutes)->toBe(30)
        ->and($request->toArray()['expiry_minutes'])->toBe(30);
});

it('rejects expiry_minutes values that are not whole minutes instead of dropping them', function (): void {
    expect(fn () => PaymentRequest::fromArray(['amount' => 15000, 'order_id' => 'O1', 'expiry_minutes' => 'soon']))
        ->toThrow(ValidationException::class, 'PaymentRequest expiry_minutes must be an integer')
        ->and(fn () => PaymentRequest::fromArray(['amount' => 15000, 'order_id' => 'O1', 'expiry_minutes' => 30.5]))
        ->toThrow(ValidationException::class, 'PaymentRequest expiry_minutes must be an integer')
        ->and(fn () => PaymentRequest::fromArray(['amount' => 15000, 'order_id' => 'O1', 'expiry_minutes' => true]))
        ->toThrow(ValidationException::class, 'PaymentRequest expiry_minutes must be an integer')
        ->and(fn () => PaymentRequest::fromArray(['amount' => 15000, 'order_id' => 'O1', 'expiry_minutes' => '']))
        ->toThrow(ValidationException::class, 'PaymentRequest expiry_minutes must be an integer')
        ->and(fn () => PaymentRequest::fromArray(['amount' => 15000, 'order_id' => 'O1', 'expiry_minutes' => '0']))
        ->toThrow(ValidationException::class, 'expiryMinutes must be positive');
});
