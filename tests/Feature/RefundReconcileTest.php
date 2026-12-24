<?php

declare(strict_types=1);

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use PakPay\PakPay\Exceptions\DuplicatePaymentException;
use PakPay\PakPay\Exceptions\GatewayException;
use PakPay\PakPay\Facades\PakPay;

/*
 * Muhiminul's question: refund when the IPN never arrived but the gateway
 * shows success — plus duplicate/replay and multi-merchant isolation.
 */

it('refunds when the IPN never arrived but gateway status confirms paid', function (): void {
    Http::fake([
        'sandbox.jazzcash.test/status' => Http::response(['pp_ResponseCode' => '000', 'pp_Amount' => '10000'], 200),
        'sandbox.jazzcash.test/refund' => Http::response(['pp_ResponseCode' => '000', 'pp_RetreivalReferenceNo' => 'RRN-9'], 200),
    ]);

    expect(PakPay::gateway('jazzcash')->refund('T-NO-IPN', 10000)->success)->toBeTrue();
});

it('refuses refund when gateway does not confirm paid, without calling refund', function (): void {
    Http::fake([
        'sandbox.jazzcash.test/status' => Http::response(['pp_ResponseCode' => '124', 'pp_Status' => 'pending'], 200),
        'sandbox.jazzcash.test/refund' => Http::response(['pp_ResponseCode' => '000'], 200),
    ]);

    expect(fn () => PakPay::gateway('jazzcash')->refund('T-PENDING', 5000))
        ->toThrow(GatewayException::class, 'not paid');

    Http::assertNotSent(fn ($request) => str_contains($request->url(), '/refund'));
});

it('refuses refund above the captured amount reported by status', function (): void {
    Http::fake([
        'sandbox.jazzcash.test/status' => Http::response(['pp_ResponseCode' => '000', 'pp_Amount' => '5000'], 200),
        'sandbox.jazzcash.test/refund' => Http::response(['pp_ResponseCode' => '000'], 200),
    ]);

    expect(fn () => PakPay::gateway('jazzcash')->refund('T-SMALL', 5001))
        ->toThrow(GatewayException::class, 'exceeds the captured');

    Http::assertNotSent(fn ($request) => str_contains($request->url(), '/refund'));
});

it('refuses refund when paid status reports no captured amount, without calling refund', function (): void {
    // Paid alone is not enough: without the captured amount the
    // over-amount and cumulative caps cannot be checked, so a wrong
    // refund could reach the gateway. Refuse before the money moves.
    Http::fake([
        'sandbox.jazzcash.test/status' => Http::response(['pp_ResponseCode' => '000'], 200),
        'sandbox.jazzcash.test/refund' => Http::response(['pp_ResponseCode' => '000'], 200),
    ]);

    expect(fn () => PakPay::gateway('jazzcash')->refund('T-NO-AMOUNT', 5000))
        ->toThrow(GatewayException::class, 'no captured amount');

    Http::assertNotSent(fn ($request) => str_contains($request->url(), '/refund'));
});

it('a refused reconcile does not burn the idempotency claim', function (): void {
    Http::fake([
        'sandbox.jazzcash.test/status' => Http::sequence()
            ->push(['pp_ResponseCode' => '124', 'pp_Status' => 'pending'], 200)
            ->push(['pp_ResponseCode' => '000', 'pp_Amount' => '10000'], 200),
        'sandbox.jazzcash.test/refund' => Http::response(['pp_ResponseCode' => '000'], 200),
    ]);

    expect(fn () => PakPay::gateway('jazzcash')->refund('T-LATE', 5000))->toThrow(GatewayException::class);
    // Same txn+amount now succeeds once paid — no duplicate refusal.
    expect(PakPay::gateway('jazzcash')->refund('T-LATE', 5000)->success)->toBeTrue();
    // And a true duplicate after success is still refused.
    expect(fn () => PakPay::gateway('jazzcash')->refund('T-LATE', 5000))
        ->toThrow(DuplicatePaymentException::class);
});

it('profile never inherits base merchant secrets', function (): void {
    config()->set('pakpay.gateways.jazzcash.profiles.shop2', ['merchant_id' => 'MC9999']);

    expect(fn () => PakPay::gateway('jazzcash', profile: 'shop2'))
        ->toThrow(GatewayException::class, 'never inherited');
});

it('same txn refund is isolated per merchant profile', function (): void {
    config()->set('pakpay.gateways.jazzcash.profiles.shop2', [
        'merchant_id' => 'MC9999',
        'password' => 'shop2-pass',
        'integrity_salt' => 'shop2salt',
    ]);
    Http::fake([
        'sandbox.jazzcash.test/status' => Http::response(['pp_ResponseCode' => '000', 'pp_Amount' => '10000'], 200),
        'sandbox.jazzcash.test/refund' => Http::response(['pp_ResponseCode' => '000'], 200),
    ]);

    expect(PakPay::gateway('jazzcash')->refund('T-SHARED', 5000)->success)->toBeTrue()
        ->and(PakPay::gateway('jazzcash', profile: 'shop2')->refund('T-SHARED', 5000)->success)->toBeTrue();
});

it('same callback signature is isolated per merchant profile', function (): void {
    // Same salt, different merchant: identical signed payload.
    config()->set('pakpay.gateways.jazzcash.profiles.shop2', [
        'merchant_id' => 'MC9999',
        'password' => 'shop2-pass',
        'integrity_salt' => 'abc123salt',
    ]);

    $base = PakPay::gateway('jazzcash');
    $payload = ['pp_ResponseCode' => '000', 'pp_TxnRefNo' => 'T-CB', 'pp_BillReference' => 'O-1', 'pp_Amount' => '10000'];
    $payload['pp_SecureHash'] = $base->secureHash($payload);

    $first = $base->verifyCallback(Request::create('/cb', 'POST', $payload));
    $secondMerchant = PakPay::gateway('jazzcash', profile: 'shop2')
        ->verifyCallback(Request::create('/cb', 'POST', $payload));
    $replay = $base->verifyCallback(Request::create('/cb', 'POST', $payload));

    expect($first->isDuplicate())->toBeFalse()
        ->and($secondMerchant->isDuplicate())->toBeFalse()
        ->and($replay->isDuplicate())->toBeTrue();
});
