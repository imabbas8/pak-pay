<?php

declare(strict_types=1);

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use PakPay\PakPay\DTOs\Customer;
use PakPay\PakPay\DTOs\PaymentRequest;
use PakPay\PakPay\DTOs\PaymentResult;
use PakPay\PakPay\Enums\PaymentState;
use PakPay\PakPay\Exceptions\SignatureVerificationException;
use PakPay\PakPay\Facades\PakPay;

it('PayFast hosted checkout with demo keys builds a signed form', function (): void {
    Http::fake([
        'sandbox.payfast.test/token' => Http::response(['token' => 'demo_token_123', 'code' => '00'], 200),
    ]);

    $session = PakPay::gateway('payfast')->beginCheckout(new PaymentRequest(
        amount: 15000,
        orderId: 'ORDER-PF-1',
        customer: new Customer(email: 'demo@shop.test', mobile: '03019680302'),
    ));

    expect($session->gateway)->toBe('payfast')
        ->and($session->transactionId)->toBe('ORDER-PF-1')
        ->and($session->redirect->getTargetUrl())->toContain('/pakpay/redirect/');
});

it('PayFast status and refund with demo keys', function (): void {
    Http::fake([
        'sandbox.payfast.test/token' => Http::response(['token' => 'demo_token_123'], 200),
        'sandbox.payfast.test/transaction/TX1' => Http::response(['code' => '00', 'status_msg' => 'Processed OK', 'txnamt' => '150.00'], 200),
        'sandbox.payfast.test/transaction/refund/TX1' => Http::response(['code' => '00', 'message' => 'Refund ok'], 200),
    ]);

    expect(PakPay::gateway('payfast')->status('TX1')->isPaid())->toBeTrue()
        ->and(PakPay::gateway('payfast')->refund('TX1', 15000)->success)->toBeTrue();
});

it('PayFast IPN signature is verified and tampering rejected', function (): void {
    Http::fake([
        'sandbox.payfast.test/token' => Http::response(['token' => 'demo_token_123'], 200),
        'sandbox.payfast.test/transaction/TX-PF-1' => Http::response(['code' => '00', 'status_msg' => 'Processed OK', 'txnamt' => '150.00', 'basket_id' => 'ORDER-PF-1'], 200),
    ]);

    $signature = md5('PF-1:Demo Shop:150.00:ORDER-PF-1');
    $payload = ['SIGNATURE' => $signature, 'TXNAMT' => '150.00', 'BASKET_ID' => 'ORDER-PF-1', 'code' => '00', 'transaction_id' => 'TX-PF-1'];

    $result = PakPay::gateway('payfast')->verifyCallback(Request::create('/ipn', 'POST', $payload));
    expect($result->isPaid())->toBeTrue()->and($result->amount)->toBe(15000);

    $payload['TXNAMT'] = '1.00';
    expect(fn () => PakPay::gateway('payfast')->verifyCallback(Request::create('/ipn', 'POST', $payload)))
        ->toThrow(SignatureVerificationException::class);
});

it('multi-merchant profile and per-gateway mode work', function (): void {
    config()->set('pakpay.gateways.jazzcash.profiles.shop2', [
        'merchant_id' => 'MC9999',
        'password' => 'shop2-pass',
        'integrity_salt' => 'shop2salt',
        'mode' => 'production',
    ]);

    $driver = PakPay::gateway('jazzcash', profile: 'shop2');
    $session = $driver->beginCheckout(new PaymentRequest(amount: 10000, orderId: 'O-SHOP2'));

    expect($session->gateway)->toBe('jazzcash');
});

it('payment link and reconciliation summary', function (): void {
    PakPay::fake();
    $link = PakPay::paymentLink(new PaymentRequest(amount: 10000, orderId: 'O-LINK'));
    expect($link['url'])->toContain('fake.pakpay.test')
        ->and($link['transaction_id'])->toBe('fake_txn_O-LINK');

    $summary = PakPay::reconcile([
        new PaymentResult(success: true, state: PaymentState::PAID, amount: 15000, raw: ['fee' => '32.77', 'net' => '117.23']),
        new PaymentResult(success: false, state: PaymentState::FAILED, amount: 5000),
    ]);

    expect($summary['paid_count'])->toBe(1)
        ->and($summary['paid_amount'])->toBe(15000)
        ->and($summary['fee'])->toBe(3277)
        ->and($summary['net'])->toBe(11723);
});
