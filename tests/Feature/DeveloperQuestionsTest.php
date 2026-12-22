<?php

declare(strict_types=1);

/*
 * Developer-comment fixes: duplicate IPN acknowledgement, strict replay
 * opt-out, raw payload API, void idempotency, doctor cache warning.
 */

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use PakPay\PakPay\DTOs\PaymentResult;
use PakPay\PakPay\DTOs\PaymentStatus;
use PakPay\PakPay\DTOs\RefundResult;
use PakPay\PakPay\Enums\PaymentState;
use PakPay\PakPay\Events\PaymentPaid;
use PakPay\PakPay\Exceptions\DuplicatePaymentException;
use PakPay\PakPay\Exceptions\SignatureVerificationException;
use PakPay\PakPay\Facades\PakPay;

it('strict mode rejects a duplicate callback when duplicate ack is off', function (): void {
    config(['pakpay.callback_duplicate_ack' => false]);
    $driver = PakPay::gateway('jazzcash');
    $payload = [
        'pp_ResponseCode' => '000',
        'pp_TxnRefNo' => 'T-STRICT',
        'pp_BillReference' => 'ORDER-STRICT',
        'pp_Amount' => '10000',
    ];
    $payload['pp_SecureHash'] = $driver->secureHash($payload);

    expect($driver->verifyCallback(Request::create('/cb', 'POST', $payload))->isDuplicate())->toBeFalse();

    $driver->verifyCallback(Request::create('/cb', 'POST', $payload));
})->throws(SignatureVerificationException::class);

it('does not fire PaymentPaid again for a duplicate IPN through the facade', function (): void {
    Event::fake([PaymentPaid::class]);
    config(['pakpay.default' => 'jazzcash']);
    $driver = PakPay::gateway('jazzcash');
    $payload = [
        'pp_ResponseCode' => '000',
        'pp_TxnRefNo' => 'T-DUP-EVENT',
        'pp_BillReference' => 'ORDER-DUP',
        'pp_Amount' => '10000',
    ];
    $payload['pp_SecureHash'] = $driver->secureHash($payload);

    PakPay::verifyCallback(Request::create('/cb', 'POST', $payload));
    $duplicate = PakPay::verifyCallback(Request::create('/cb', 'POST', $payload));

    expect($duplicate->isDuplicate())->toBeTrue();
    Event::assertDispatchedTimes(PaymentPaid::class, 1);
});

it('exposes the raw gateway payload explicitly on every result type', function (): void {
    $result = new PaymentResult(
        success: true,
        state: PaymentState::PAID,
        transactionId: 'T1',
        raw: ['data' => ['tracker' => 'track_1', 'fee' => 50]],
    );
    $status = new PaymentStatus(state: PaymentState::PAID, transactionId: 'T1', raw: ['data' => ['state' => 'TRACKER_ENDED']]);
    $refund = new RefundResult(success: true, transactionId: 'T1', raw: ['data' => ['refund_id' => 'rf_1']]);

    expect($result->rawPayload())->toBe(['data' => ['tracker' => 'track_1', 'fee' => 50]])
        ->and($result->rawValue('data.tracker'))->toBe('track_1')
        ->and($result->rawValue('data.missing', 'n/a'))->toBe('n/a')
        ->and($status->rawValue('data.state'))->toBe('TRACKER_ENDED')
        ->and($refund->rawValue('data.refund_id'))->toBe('rf_1');
});

it('refuses a duplicate PayFast void instead of voiding twice', function (): void {
    Http::fake([
        '*token*' => Http::response(['token' => 'TKN'], 200),
        '*void*' => Http::response(['code' => '00', 'message' => 'Voided'], 200),
    ]);

    expect(PakPay::gateway('payfast')->void('TXN-VOID-1')->state)->toBe(PaymentState::CANCELLED);

    PakPay::gateway('payfast')->void('TXN-VOID-1');
})->throws(DuplicatePaymentException::class);

it('doctor warns when the cache store forgets between requests', function (): void {
    config(['cache.default' => 'array', 'pakpay.mode' => 'sandbox']);

    // expectsOutputToContain() only exists on Laravel 9+; capture the
    // output instead so this also runs on the Laravel 8 matrix line.
    \Illuminate\Support\Facades\Artisan::call('pakpay:doctor');
    $output = \Illuminate\Support\Facades\Artisan::output();

    expect($output)->toContain('forgets between requests')
        ->and($output)->toContain('duplicate IPN');
});
