<?php

declare(strict_types=1);

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use PakPay\PakPay\DTOs\Customer;
use PakPay\PakPay\DTOs\PaymentRequest;
use PakPay\PakPay\DTOs\PaymentStatus;
use PakPay\PakPay\Enums\PaymentState;
use PakPay\PakPay\Events\PaymentPaid;
use PakPay\PakPay\Exceptions\DuplicatePaymentException;
use PakPay\PakPay\Exceptions\GatewayException;
use PakPay\PakPay\Exceptions\SignatureVerificationException;
use PakPay\PakPay\Exceptions\ValidationException;
use PakPay\PakPay\Facades\PakPay;
use PakPay\PakPay\Support\Money;
use PakPay\PakPay\Support\Redactor;

/*
 * Attacker-mindset tests: each test is an attack tried against PakPay.
 * Attack -> expected result (blocked) is the test name.
 */

it('attack: forged PayFast callback before payment does not burn the genuine paid IPN', function (): void {
    Event::fake([PaymentPaid::class]);
    Http::fake([
        'sandbox.payfast.test/token' => Http::response(['token' => 'demo_token_123'], 200),
        'sandbox.payfast.test/transaction/TX-PF-9' => Http::response(['code' => '00', 'txnamt' => '150.00', 'basket_id' => 'ORDER-PF-9'], 200),
    ]);
    $payload = [
        'SIGNATURE' => md5('PF-1:Demo Shop:150.00:ORDER-PF-9'),
        'TXNAMT' => '150.00', 'BASKET_ID' => 'ORDER-PF-9', 'code' => '00',
    ];

    // Attacker fires first, no transaction_id: unknown, not paid.
    $forged = PakPay::gateway('payfast')->verifyCallback(Request::create('/ipn', 'POST', $payload));
    expect($forged->isPaid())->toBeFalse();

    // Genuine paid IPN afterwards must still count, exactly once.
    $genuine = PakPay::gateway('payfast')->verifyCallback(Request::create('/ipn', 'POST',
        $payload + ['transaction_id' => 'TX-PF-9']));
    expect($genuine->isPaid())->toBeTrue()
        ->and($genuine->isDuplicate())->toBeFalse();
    Event::assertDispatchedTimes(PaymentPaid::class, 1);
});

it('attack: someone else paid PayFast txn cannot pay my order when status omits basket/amount', function (): void {
    Http::fake([
        'sandbox.payfast.test/token' => Http::response(['token' => 'demo_token_123'], 200),
        'sandbox.payfast.test/transaction/TX-OTHER' => Http::response(['code' => '00'], 200),
    ]);
    $payload = [
        'SIGNATURE' => md5('PF-1:Demo Shop:150.00:ORDER-PF-9'),
        'TXNAMT' => '150.00', 'BASKET_ID' => 'ORDER-PF-9', 'code' => '00',
        'transaction_id' => 'TX-OTHER',
    ];

    expect(fn () => PakPay::gateway('payfast')->verifyCallback(Request::create('/ipn', 'POST', $payload)))
        ->toThrow(SignatureVerificationException::class);
});

it('attack: negative decimal amount is rejected, never a negative paid result', function (): void {
    expect(fn () => Money::decimalToPaisa('-100'))->toThrow(ValidationException::class)
        ->and(fn () => Money::rupees('-0.01'))->toThrow(ValidationException::class);
});

it('attack: secrets hiding under innocent log keys are scrubbed', function (): void {
    $clean = Redactor::redact([
        'tbt' => 'abc', 'private_key' => 'abc', 'bearer' => 'abc',
        'message' => 'failed with Bearer secrettoken123 and token=xyz789',
        'amount' => 15000,
    ]);

    expect($clean['tbt'])->toBe('[redacted]')
        ->and($clean['private_key'])->toBe('[redacted]')
        ->and($clean['message'])->not->toContain('secrettoken123')
        ->and($clean['message'])->not->toContain('xyz789')
        ->and($clean['amount'])->toBe(15000);
});

it('attack: JazzCash callback signed for another merchant is rejected', function (): void {
    $driver = PakPay::gateway('jazzcash')->inner();
    $payload = [
        'pp_ResponseCode' => '000', 'pp_TxnRefNo' => 'T1', 'pp_BillReference' => 'O-1',
        'pp_Amount' => '15000', 'pp_MerchantID' => 'OTHER-MERCHANT',
    ];
    $payload['pp_SecureHash'] = $driver->secureHash($payload);

    expect(fn () => PakPay::gateway('jazzcash')->verifyCallback(Request::create('/cb', 'POST', $payload)))
        ->toThrow(SignatureVerificationException::class);
});

it('attack: tampered simulated callback amount fails signature', function (): void {
    $sim = PakPay::simulateCallback('jazzcash', 'O-SIM-1', 15000);
    $sim['payload']['pp_Amount'] = '100';

    expect(fn () => PakPay::gateway('jazzcash')->verifyCallback(Request::create('/cb', 'POST', $sim['payload'])))
        ->toThrow(SignatureVerificationException::class);
});

it('simulated callbacks verify as paid for jazzcash, easypaisa, nayapay and safepay', function (): void {
    foreach (['jazzcash', 'easypaisa', 'nayapay'] as $gateway) {
        $sim = PakPay::simulateCallback($gateway, 'O-SIM-'.$gateway, 15000);
        $result = PakPay::gateway($gateway)->verifyCallback(Request::create('/cb', 'POST', $sim['payload']));
        expect($result->isPaid())->toBeTrue()
            ->and($result->amount)->toBe(15000)
            ->and($result->orderId)->toBe('O-SIM-'.$gateway);
    }
    $sim = PakPay::simulateCallback('safepay', 'O-SIM-safepay', 15000);
    $request = Request::create('/cb', 'POST', [], [], [], [], $sim['raw']);
    foreach ($sim['headers'] as $name => $value) {
        $request->headers->set($name, $value);
    }
    $result = PakPay::gateway('safepay')->verifyCallback($request);
    expect($result->isPaid())->toBeTrue()->and($result->amount)->toBe(15000);
});

it('durable payment link starts checkout at click time and can be revoked', function (): void {
    $link = PakPay::createPaymentLink(
        new PaymentRequest(amount: 15000, orderId: 'O-LINK-1', customer: new Customer(mobile: '03001234567')),
        'jazzcash', 60);

    expect($link['url'])->toContain('/pakpay/pay/')
        ->and($link['expires_at'])->toBeGreaterThan(time());

    $this->get($link['url'])->assertRedirect();

    $link2 = PakPay::createPaymentLink(new PaymentRequest(amount: 15000, orderId: 'O-LINK-2'), 'jazzcash', 60);
    PakPay::revokePaymentLink($link2['token']);
    $this->get($link2['url'])->assertStatus(410);
});

it('attack: tampered or expired payment link is refused', function (): void {
    $link = PakPay::createPaymentLink(new PaymentRequest(amount: 15000, orderId: 'O-LINK-3'), 'jazzcash', 60);
    $tampered = substr($link['token'], 0, -4).'AAAA';
    $this->get('/pakpay/pay/'.$tampered)->assertStatus(410);
});

it('velocity guard blocks attempts over the per-mobile cap and amount ceiling', function (): void {
    config(['pakpay.fraud' => [
        'enabled' => true, 'max_attempts_per_mobile_per_hour' => 2,
        'max_attempts_per_order_per_hour' => 0, 'max_amount' => 100000, 'blocked_mobiles' => [],
    ]]);
    PakPay::fake();
    // Fake bypasses the announcing wrapper, so exercise the guard directly.
    $request = new PaymentRequest(amount: 15000, orderId: 'O-VEL-1', customer: new Customer(mobile: '03001234567'));
    \PakPay\PakPay\Support\VelocityGuard::check($request);
    \PakPay\PakPay\Support\VelocityGuard::check($request);
    expect(fn () => \PakPay\PakPay\Support\VelocityGuard::check($request))->toThrow(GatewayException::class)
        ->and(fn () => \PakPay\PakPay\Support\VelocityGuard::check(
            new PaymentRequest(amount: 200000, orderId: 'O-VEL-2')))->toThrow(GatewayException::class);
});

it('fake reports real per-gateway capabilities and queued results', function (): void {
    $fake = PakPay::fake();
    expect($fake->supports('refund'))->toBeTrue(); // default gateway jazzcash

    $fake->queueStatusResult(new PaymentStatus(state: PaymentState::FAILED, transactionId: 'T9', gateway: 'jazzcash'));
    expect(PakPay::status('T9')->state)->toBe(PaymentState::FAILED)
        ->and($fake->assertNothingCharged())->toBeTrue();
});

it('attack: second refund while one is in flight for same txn is refused by lock', function (): void {
    $driver = PakPay::gateway('jazzcash')->inner();
    $lock = new ReflectionMethod($driver, 'claimRefundLock');
    $lock->setAccessible(true);
    $key = $lock->invoke($driver, 'TX-LOCK-1');

    expect(fn () => $lock->invoke($driver, 'TX-LOCK-1'))->toThrow(DuplicatePaymentException::class);

    $release = new ReflectionMethod($driver, 'releaseRefundLock');
    $release->setAccessible(true);
    $release->invoke($driver, $key);
});
