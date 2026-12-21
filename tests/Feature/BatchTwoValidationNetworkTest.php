<?php

declare(strict_types=1);

use PakPay\PakPay\DTOs\Customer;
use PakPay\PakPay\DTOs\PaymentRequest;
use PakPay\PakPay\Exceptions\GatewayException;
use PakPay\PakPay\Exceptions\SignatureVerificationException;
use PakPay\PakPay\Facades\PakPay;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;

it('normalises Pakistani mobile numbers to local form', function (string $input): void {
    expect((new Customer(mobile: $input))->mobile)->toBe('03019680302');
})->with(['03019680302', '+923019680302', '923019680302', '00923019680302', '0301 968-0302']);

it('rejects a bad mobile, email and CNIC with a clear error', function (): void {
    expect(fn () => new Customer(mobile: '12345'))->toThrow(InvalidArgumentException::class, 'mobile')
        ->and(fn () => new Customer(email: 'not-an-email'))->toThrow(InvalidArgumentException::class, 'email')
        ->and(fn () => new Customer(cnicLast6: '12345'))->toThrow(InvalidArgumentException::class, '6 digits')
        ->and(fn () => new Customer(cnicLast6: '12345a'))->toThrow(InvalidArgumentException::class, '6 digits');
});

it('rejects zero/negative refunds and empty transaction ids before any gateway call', function (): void {
    Http::fake();

    expect(fn () => PakPay::gateway('jazzcash')->refund('T1', 0))->toThrow(InvalidArgumentException::class)
        ->and(fn () => PakPay::gateway('jazzcash')->refund('T1', -500))->toThrow(InvalidArgumentException::class)
        ->and(fn () => PakPay::gateway('safepay')->refund('', 500))->toThrow(InvalidArgumentException::class)
        ->and(fn () => PakPay::gateway('jazzcash')->status(''))->toThrow(InvalidArgumentException::class);

    Http::assertNothingSent();
});

it('rejects an unsupported currency for the gateway', function (): void {
    PakPay::gateway('jazzcash')->checkout(new PaymentRequest(amount: 10000, orderId: 'O1', currency: 'USD'));
})->throws(GatewayException::class, 'not supported');

it('accepts gateway name spellings merchants actually type', function (): void {
    expect(PakPay::gateway('JazzCash')->name())->toBe('jazzcash')
        ->and(PakPay::gateway('jazz-cash')->name())->toBe('jazzcash')
        ->and(PakPay::gateway('Easy Paisa')->name())->toBe('easypaisa')
        ->and(PakPay::gateway('naya_pay')->name())->toBe('nayapay');
});

it('fails loudly on a PAKPAY_MODE typo instead of silently using sandbox', function (): void {
    config()->set('pakpay.mode', 'prodution');

    PakPay::gateway('jazzcash');
})->throws(GatewayException::class, 'PAKPAY_MODE');

it('fails loudly on an unknown default gateway', function (): void {
    config()->set('pakpay.default', 'paypal');

    PakPay::gateway();
})->throws(GatewayException::class, 'Unknown gateway');

it('rejects a non-https return URL and endpoint', function (): void {
    expect(fn () => new PaymentRequest(amount: 10000, orderId: 'O1', returnUrl: 'http://shop.example/return'))
        ->toThrow(InvalidArgumentException::class, 'https');

    config()->set('pakpay.gateways.jazzcash.endpoints.sandbox.checkout', 'http://sandbox.jazzcash.example/checkout');

    PakPay::gateway('jazzcash')->checkout(new PaymentRequest(amount: 10000, orderId: 'O2'));
})->throws(GatewayException::class, 'https');

it('gives a clear error for wrong types in fromArray instead of crashing', function (): void {
    expect(fn () => PaymentRequest::fromArray(['amount' => 150.5, 'order_id' => 'O1']))
        ->toThrow(InvalidArgumentException::class, 'amount')
        ->and(fn () => PaymentRequest::fromArray(['amount' => 15000, 'order_id' => ['O1']]))
        ->toThrow(InvalidArgumentException::class, 'order_id')
        ->and(fn () => Customer::fromArray(['mobile' => ['0301']]))
        ->toThrow(InvalidArgumentException::class, 'mobile')
        ->and(PaymentRequest::fromArray(['amount' => '15000', 'order_id' => 'O1'])->amount)->toBe(15000);
});

it('reports an HTTP 500 as a gateway error, not a failed payment', function (): void {
    Http::fake([
        'sandbox.jazzcash.test/wallet' => Http::response(['message' => 'Server exploded'], 500),
    ]);

    PakPay::gateway('jazzcash')->charge(new PaymentRequest(
        amount: 10000,
        orderId: 'O-500',
        customer: new Customer(mobile: '03019680302', cnicLast6: '123456'),
    ));
})->throws(GatewayException::class, '500');

it('reports a network failure as network_error with an unknown outcome', function (): void {
    Http::fake(fn () => throw new ConnectionException('Connection timed out'));

    try {
        PakPay::gateway('jazzcash')->charge(new PaymentRequest(
            amount: 10000,
            orderId: 'O-NET',
            customer: new Customer(mobile: '03019680302', cnicLast6: '123456'),
        ));
        $this->fail('Network failure was not reported.');
    } catch (GatewayException $e) {
        expect($e->getMessage())->toContain('network_error')
            ->and($e->getMessage())->toContain('unknown');
    }
});

it('retries a status inquiry after a 429, honouring Retry-After', function (): void {
    Http::fake([
        'sandbox.jazzcash.test/status' => Http::sequence()
            ->push(['message' => 'Slow down'], 429, ['Retry-After' => '0'])
            ->push(['pp_ResponseCode' => '000', 'pp_Amount' => '10000', 'pp_Status' => 'Completed'], 200),
    ]);

    $status = PakPay::gateway('jazzcash')->status('T123');

    expect($status->isPaid())->toBeTrue();
    Http::assertSentCount(2);
});

it('rejects a callback whose signature field is an array', function (): void {
    PakPay::gateway('jazzcash')->verifyCallback(Request::create('/cb', 'POST', [
        'pp_ResponseCode' => '000',
        'pp_SecureHash' => ['not', 'a', 'string'],
    ]));
})->throws(SignatureVerificationException::class);

it('rejects a gateway response whose field is an array instead of a scalar', function (): void {
    Http::fake([
        'sandbox.jazzcash.test/status' => Http::response([
            'pp_ResponseCode' => ['000'],
            'pp_Status' => 'Completed',
        ], 200),
    ]);

    PakPay::gateway('jazzcash')->status('T123');
})->throws(GatewayException::class, 'scalar');
