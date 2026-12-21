<?php

declare(strict_types=1);

use PakPay\PakPay\DTOs\Customer;
use PakPay\PakPay\DTOs\PaymentRequest;
use PakPay\PakPay\Exceptions\DuplicatePaymentException;
use PakPay\PakPay\Exceptions\SignatureVerificationException;
use PakPay\PakPay\Facades\PakPay;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

it('callback fuzz: tampered or malformed payloads never verify', function (array $payload): void {
    PakPay::gateway('jazzcash')->verifyCallback(Request::create('/cb', 'POST', $payload));
})->with([
    'empty' => [[]],
    'no hash' => [['pp_ResponseCode' => '000']],
    'wrong hash' => [['pp_ResponseCode' => '000', 'pp_SecureHash' => str_repeat('A', 64)]],
    'array field' => [['pp_ResponseCode' => ['000'], 'pp_SecureHash' => str_repeat('B', 64)]],
    'null hash' => [['pp_ResponseCode' => '000', 'pp_SecureHash' => null]],
])->throws(SignatureVerificationException::class);

it('duplicate charge is refused even when the first is still in flight', function (): void {
    Http::fake([
        'sandbox.jazzcash.test/wallet' => Http::response([
            'pp_ResponseCode' => '000', 'pp_TxnRefNo' => 'T1', 'pp_Amount' => '10000',
        ], 200),
    ]);

    $request = new PaymentRequest(
        amount: 10000,
        orderId: 'O-DUP',
        customer: new Customer(mobile: '03019680302', cnicLast6: '123456'),
    );

    PakPay::gateway('jazzcash')->charge($request);

    expect(fn () => PakPay::gateway('jazzcash')->charge($request))
        ->toThrow(DuplicatePaymentException::class);

    Http::assertSentCount(1);
});

it('gateway timestamps use Pakistan time even on a UTC server', function (): void {
    config()->set('app.timezone', 'UTC');
    date_default_timezone_set('UTC');

    $session = PakPay::gateway('jazzcash')->beginCheckout(
        new PaymentRequest(amount: 10000, orderId: 'O-TZ')
    );

    // Transaction reference embeds Karachi YmdHis: within 2 minutes of Karachi now,
    // and (unless the clocks coincide) not UTC now.
    $karachi = new DateTimeImmutable('now', new DateTimeZone('Asia/Karachi'));
    $stamp = substr((string) $session->transactionId, 1, 14);
    $diff = abs(strtotime($karachi->format('Y-m-d H:i:s')) - strtotime(
        substr($stamp, 0, 4) . '-' . substr($stamp, 4, 2) . '-' . substr($stamp, 6, 2) . ' '
        . substr($stamp, 8, 2) . ':' . substr($stamp, 10, 2) . ':' . substr($stamp, 12, 2)
    ));

    expect($diff)->toBeLessThan(120);
});

it('redirect token is one-time and prefetch does not burn it', function (): void {
    $session = PakPay::gateway('jazzcash')->beginCheckout(
        new PaymentRequest(amount: 10000, orderId: 'O-REDIRECT')
    );
    $url = $session->redirect->getTargetUrl();
    $path = parse_url($url, PHP_URL_PATH);

    // Prefetch: token survives.
    $this->get($path, ['Sec-Purpose' => 'prefetch'])->assertNoContent();

    // Real visit: form renders once.
    $this->get($path)->assertOk();

    // Second visit: gone.
    $this->get($path)->assertStatus(410);
});
