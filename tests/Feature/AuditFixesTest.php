<?php

declare(strict_types=1);
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use PakPay\PakPay\DTOs\PaymentRequest;
use PakPay\PakPay\Events\PaymentPaid;
use PakPay\PakPay\Events\PaymentRefunded;
use PakPay\PakPay\Exceptions\DuplicatePaymentException;
use PakPay\PakPay\Exceptions\GatewayException;
use PakPay\PakPay\Exceptions\PaymentMismatchException;
use PakPay\PakPay\Exceptions\SignatureVerificationException;
use PakPay\PakPay\Facades\PakPay;

function auditJazzPayload(array $over = []): array
{
    $payload = array_merge(['pp_ResponseCode' => '000', 'pp_TxnRefNo' => 'T-AUDIT', 'pp_BillReference' => 'O-AUDIT', 'pp_Amount' => '10000', 'pp_TxnCurrency' => 'PKR'], $over);
    $payload['pp_SecureHash'] = PakPay::gateway('jazzcash')->secureHash($payload);

    return $payload;
}

it('does not fire PaymentPaid when callback amount does not match expected', function (): void {
    Event::fake([PaymentPaid::class]);
    expect(fn () => PakPay::verifyCallback(Request::create('/cb', 'POST', auditJazzPayload()), 'O-AUDIT', 9999, 'PKR'))
        ->toThrow(PaymentMismatchException::class);
    Event::assertNotDispatched(PaymentPaid::class);
});

it('does not fire PaymentPaid when callback currency does not match', function (): void {
    Event::fake([PaymentPaid::class]);
    expect(fn () => PakPay::verifyCallback(Request::create('/cb', 'POST', auditJazzPayload(['pp_TxnCurrency' => 'USD'])), 'O-AUDIT', 10000, 'PKR'))
        ->toThrow(PaymentMismatchException::class);
    Event::assertNotDispatched(PaymentPaid::class);
});

it('cumulative partial refunds cannot exceed captured amount', function (): void {
    Http::fake([
        'sandbox.jazzcash.test/status' => Http::response(['pp_ResponseCode' => '000', 'pp_Amount' => '10000'], 200),
        'sandbox.jazzcash.test/refund' => Http::response(['pp_ResponseCode' => '000'], 200),
    ]);
    expect(PakPay::gateway('jazzcash')->refund('T-CAP', 6000, 'r1')->success)->toBeTrue();
    expect(fn () => PakPay::gateway('jazzcash')->refund('T-CAP', 5000, 'r2'))
        ->toThrow(GatewayException::class, 'already refunded');
    // Facade-level guard with explicit history also refuses before gateway.
    expect(fn () => PakPay::refund('T-CAP', 5000, 'r3', paidAmount: 10000, alreadyRefunded: 6000))
        ->toThrow(GatewayException::class, 'exceed');
});

it('reconcile command recovers IPN-miss payment and announces once', function (): void {
    Event::fake([PaymentPaid::class]);
    Http::fake(['sandbox.jazzcash.test/status' => Http::response(['pp_ResponseCode' => '000', 'pp_Amount' => '10000', 'pp_TxnCurrency' => 'PKR'], 200)]);
    expect(Artisan::call('pakpay:reconcile', ['gateway' => 'jazzcash', '--txn' => ['T-IPN-MISS'], '--order' => 'O-AUDIT', '--amount' => '10000']))->toBe(0);
    Event::assertDispatchedTimes(PaymentPaid::class, 1);
    $again = PakPay::reconcileTransaction('jazzcash', 'T-IPN-MISS', 'O-AUDIT', 10000, 'PKR');
    expect($again->isDuplicate())->toBeTrue();
    Event::assertDispatchedTimes(PaymentPaid::class, 1);
});

it('profile driver fires paid and refunded events like the facade', function (): void {
    config()->set('pakpay.gateways.jazzcash.profiles.shop2', ['merchant_id' => 'MC9999', 'password' => 'shop2-pass', 'integrity_salt' => 'abc123salt']);
    Event::fake([PaymentPaid::class, PaymentRefunded::class]);
    $driver = PakPay::gateway('jazzcash', profile: 'shop2');
    $payload = auditJazzPayload(['pp_TxnRefNo' => 'T-PROFILE']);
    expect($driver->verifyCallback(Request::create('/cb', 'POST', $payload))->isPaid())->toBeTrue();
    Event::assertDispatched(PaymentPaid::class);
    Http::fake([
        'sandbox.jazzcash.test/status' => Http::response(['pp_ResponseCode' => '000', 'pp_Amount' => '10000'], 200),
        'sandbox.jazzcash.test/refund' => Http::response(['pp_ResponseCode' => '000'], 200),
    ]);
    expect($driver->refund('T-PROFILE', 10000)->success)->toBeTrue();
    Event::assertDispatched(PaymentRefunded::class);
});

it('direct checkoutFields cannot bypass the checkout idempotency claim', function (): void {
    $req = new PaymentRequest(amount: 10000, orderId: 'O-FIELDS');
    PakPay::gateway('easypaisa')->checkoutFields($req);
    expect(fn () => PakPay::gateway('easypaisa')->checkoutFields($req))
        ->toThrow(DuplicatePaymentException::class);
});

it('database idempotency store survives cache flush', function (): void {
    config()->set('database.default', 'testing');
    config()->set('database.connections.testing', ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
    DB::purge('testing');
    Schema::create('pakpay_idempotency_keys', function ($t): void {
        $t->id();
        $t->string('key', 64)->unique();
        $t->text('value')->nullable();
        $t->timestamp('expires_at')->index();
        $t->timestamps();
    });
    config()->set('pakpay.idempotency_store', 'database');
    $req = new PaymentRequest(amount: 10000, orderId: 'O-DB-CLAIM');
    PakPay::gateway('easypaisa')->checkoutFields($req);
    cache()->flush();
    expect(fn () => PakPay::gateway('easypaisa')->checkoutFields($req))
        ->toThrow(DuplicatePaymentException::class);
});

it('stale callback timestamp is rejected when max age is configured', function (): void {
    config()->set('pakpay.callback_max_age', 300);
    $payload = auditJazzPayload(['timestamp' => (string) (time() - 3600)]);
    expect(fn () => PakPay::gateway('jazzcash')->verifyCallback(Request::create('/cb','POST',$payload)))
        ->toThrow(SignatureVerificationException::class);
});
