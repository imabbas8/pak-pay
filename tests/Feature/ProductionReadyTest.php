<?php

declare(strict_types=1);

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use PakPay\PakPay\Contracts\GatewayDriver;
use PakPay\PakPay\Drivers\AbstractGatewayDriver;
use PakPay\PakPay\DTOs\Customer;
use PakPay\PakPay\DTOs\PaymentRequest;
use PakPay\PakPay\DTOs\PaymentResult;
use PakPay\PakPay\DTOs\PaymentStatus;
use PakPay\PakPay\DTOs\RefundResult;
use PakPay\PakPay\Enums\PaymentState;
use PakPay\PakPay\Exceptions\GatewayException;
use PakPay\PakPay\Exceptions\ValidationException;
use PakPay\PakPay\Facades\PakPay;
use PakPay\PakPay\PakPayManager;
use PakPay\PakPay\Support\Growth;
use PakPay\PakPay\Support\Money;
use PakPay\PakPay\Support\Redactor;
use PakPay\PakPay\Testing\FakeGatewayDriver;

/** Custom driver with only the contract refund/void signatures. */
final class ProductionReadyCustomDriver extends AbstractGatewayDriver
{
    public function name(): string
    {
        return 'prodbank';
    }

    public function refund(string $txnId, int $amount): RefundResult
    {
        return new RefundResult(success: true, transactionId: $txnId, amount: $amount, gateway: 'prodbank');
    }

    public function void(string $txnId): PaymentStatus
    {
        return new PaymentStatus(state: PaymentState::CANCELLED, transactionId: $txnId, gateway: 'prodbank');
    }
}

// ---- Growth ---------------------------------------------------------------

it('growth validation exception carries message first and gateway second', function (): void {
    try {
        Growth::split(1000, ['a' => 50]);
        $this->fail('expected ValidationException');
    } catch (ValidationException $e) {
        expect($e->getMessage())->toContain('total 100')
            ->and($e->gateway())->toBe('pakpay');
    }
});

it('split uses largest-remainder and gives 0 percent exactly zero', function (): void {
    expect(Growth::split(100001, ['seller' => 90, 'platform' => 10]))
        ->toBe(['seller' => 90001, 'platform' => 10000])
        ->and(Growth::split(101, ['a' => 50, 'b' => 50, 'c' => 0]))
        ->toBe(['a' => 51, 'b' => 50, 'c' => 0])
        ->and(array_sum(Growth::split(999, ['a' => 33.33, 'b' => 33.33, 'c' => 33.34])))->toBe(999);
});

it('split rejects non-finite, out-of-range and non-numeric percents', function (): void {
    expect(fn () => Growth::split(1000, ['a' => INF, 'b' => 0]))->toThrow(ValidationException::class)
        ->and(fn () => Growth::split(1000, ['a' => 101, 'b' => -1]))->toThrow(ValidationException::class)
        ->and(fn () => Growth::split(1000, ['a' => 'x', 'b' => 100]))->toThrow(ValidationException::class);
});

it('subscription schedule is strict about date, every and count', function (): void {
    expect(Growth::subscriptionSchedule(100, ' Monthly ', 2, '2026-01-31')[1]['due'])->toBe('2026-02-28')
        ->and(fn () => Growth::subscriptionSchedule(100, 'monthly', 2, '2026-02-30'))
        ->toThrow(ValidationException::class)
        ->and(fn () => Growth::subscriptionSchedule(100, 'monthly', 2, '31-01-2026'))
        ->toThrow(ValidationException::class)
        ->and(fn () => Growth::subscriptionSchedule(100, 'monthly', 601, '2026-01-31'))
        ->toThrow(ValidationException::class)
        ->and(fn () => Growth::installments(100000, 601))->toThrow(ValidationException::class);
});

it('whatsapp link strips shop control characters and requires https', function (): void {
    $customer = new Customer('Ali', null, '03019680302');
    $link = Growth::whatsAppLink($customer, 'https://pay.test/x', "My\nShop\r\nEvil");
    $text = urldecode((string) parse_url($link, PHP_URL_QUERY));

    expect($text)->toContain('My Shop Evil se')
        ->and($text)->not->toContain("\n")
        ->and(fn () => Growth::whatsAppLink($customer, 'http://pay.test/x'))
        ->toThrow(ValidationException::class)
        ->and(fn () => Growth::recoveryMessage($customer, 'javascript:alert(1)'))
        ->toThrow(ValidationException::class);
});

it('urdu labels cover every payment state', function (): void {
    $labels = Growth::urduLabels();

    foreach (PaymentState::all() as $state) {
        expect($labels)->toHaveKey($state);
    }
    expect($labels['refunded'])->toBe('واپس شدہ');
});

// ---- Manager --------------------------------------------------------------

it('cod and recovery validate the customer before starting a checkout', function (): void {
    $fake = PakPay::fake();
    $request = new PaymentRequest(amount: 10000, orderId: 'O-NOCUST');

    expect(fn () => PakPay::codToOnline($request))->toThrow(ValidationException::class)
        ->and(fn () => PakPay::recoverPayment($request))->toThrow(ValidationException::class)
        ->and($fake->calls)->toBe([]);
});

it('fake cannot be bypassed through a merchant profile', function (): void {
    $fake = PakPay::fake();

    expect(PakPay::gateway('jazzcash', profile: 'shop2'))->toBe($fake)
        ->and(PakPay::gateway('safepay'))->toBe($fake);
});

it('reconcile skips duplicate deliveries', function (): void {
    $summary = PakPay::reconcile([
        new PaymentResult(success: true, state: PaymentState::PAID, amount: 15000),
        new PaymentResult(success: true, state: PaymentState::PAID, amount: 15000, duplicate: true),
    ]);

    expect($summary['count'])->toBe(1)
        ->and($summary['paid_count'])->toBe(1)
        ->and($summary['paid_amount'])->toBe(15000)
        ->and($summary['duplicate_count'])->toBe(1);
});

it('remaining refundable rejects negative input', function (): void {
    expect(fn () => PakPay::remainingRefundable(-1, 0))->toThrow(ValidationException::class)
        ->and(fn () => PakPay::remainingRefundable(100, -1))->toThrow(ValidationException::class)
        ->and(PakPay::remainingRefundable(100, 150))->toBe(0);
});

it('custom driver idempotency keys are never silently dropped', function (): void {
    app(PakPayManager::class)->extend('prodbank', static fn (): GatewayDriver => new ProductionReadyCustomDriver([], 'sandbox'));
    config(['pakpay.default' => 'prodbank']);

    expect(PakPay::refund('T1', 1000)->success)->toBeTrue()
        ->and(fn () => PakPay::refund('T1', 1000, 'key-1'))->toThrow(GatewayException::class)
        ->and(fn () => PakPay::void('T1', 'key-1'))->toThrow(GatewayException::class);
});

// ---- Config ---------------------------------------------------------------

it('config parses boolean env values and clamps numeric values', function (): void {
    $keys = [
        'PAKPAY_CALLBACK_DUPLICATE_ACK' => 'off',
        'JAZZCASH_HOSTED_SEND_PASSWORD' => 'yes',
        'PAKPAY_REDIRECT_TTL' => '-5',
        'PAKPAY_HTTP_RETRIES' => '-2',
    ];
    foreach ($keys as $key => $value) {
        $_ENV[$key] = $value;
        $_SERVER[$key] = $value;
        putenv("{$key}={$value}");
    }
    unset($_ENV['PAYFAST_SANDBOX_API_URL'], $_SERVER['PAYFAST_SANDBOX_API_URL']);
    putenv('PAYFAST_SANDBOX_API_URL');

    try {
        $config = require __DIR__ . '/../../config/pakpay.php';
    } finally {
        foreach (array_keys($keys) as $key) {
            unset($_ENV[$key], $_SERVER[$key]);
            putenv($key);
        }
    }

    expect($config['callback_duplicate_ack'])->toBeFalse()
        ->and($config['gateways']['jazzcash']['hosted_send_password'])->toBeTrue()
        ->and($config['redirect_ttl'])->toBe(0)
        ->and($config['http_retries'])->toBe(0)
        // Sandbox must not default to the production host.
        ->and($config['gateways']['payfast']['endpoints']['sandbox']['api'])->toBeNull();
});

// ---- Doctor ---------------------------------------------------------------

it('doctor normalises mode and flags a configured gateway missing a key', function (): void {
    config([
        'pakpay.mode' => ' Sandbox ',
        'pakpay.gateways.safepay.secret_key' => '',
    ]);

    $exitCode = Artisan::call('pakpay:doctor');
    $output = Artisan::output();

    expect($exitCode)->toBe(1)
        ->and($output)->toContain('Mode: sandbox')
        ->and($output)->toContain('[safepay] secret_key is not set.');
});

it('doctor flags whitespace credentials and identical sandbox production endpoints', function (): void {
    config([
        'pakpay.gateways.jazzcash.password' => ' secret-pass ',
        'pakpay.gateways.jazzcash.endpoints.sandbox.checkout' => 'https://live.jazzcash.test/checkout',
    ]);

    $exitCode = Artisan::call('pakpay:doctor');
    $output = Artisan::output();

    expect($exitCode)->toBe(1)
        ->and($output)->toContain('[jazzcash] password has leading/trailing whitespace')
        ->and($output)->not->toContain('secret-pass')
        ->and($output)->toContain('sandbox and production checkout endpoints are identical');
});

it('doctor warns on hosted password and non-https cancel ipn urls in production', function (): void {
    config([
        'pakpay.mode' => 'production',
        'pakpay.gateways.jazzcash.hosted_send_password' => true,
        'pakpay.gateways.payfast.cancel_url' => 'http://shop.test/payfast/cancel',
        'pakpay.gateways.payfast.ipn_url' => 'http://shop.test/payfast/ipn',
    ]);

    $exitCode = Artisan::call('pakpay:doctor');
    $output = Artisan::output();

    expect($exitCode)->toBe(1)
        ->and($output)->toContain('hosted_send_password is ON in production')
        ->and($output)->toContain('[payfast] cancel_url must be https in production')
        ->and($output)->toContain('[payfast] ipn_url must be https in production');
});

// ---- Abstract driver ------------------------------------------------------

it('callback replay dedup is not bypassed by signature case', function (): void {
    $driver = PakPay::gateway('jazzcash');
    $payload = [
        'pp_ResponseCode' => '000',
        'pp_TxnRefNo' => 'T-REPLAY',
        'pp_BillReference' => 'ORDER-REPLAY',
        'pp_Amount' => '10000',
    ];
    $payload['pp_SecureHash'] = $driver->secureHash($payload);

    $first = $driver->verifyCallback(Request::create('/cb', 'POST', $payload));
    $payload['pp_SecureHash'] = strtolower($payload['pp_SecureHash']);
    $second = $driver->verifyCallback(Request::create('/cb', 'POST', $payload));

    expect($first->isDuplicate())->toBeFalse()
        ->and($second->isDuplicate())->toBeTrue();
});

it('hosted redirect uses the configured route name', function (): void {
    Route::get('custom-redirect/{token}', static fn (): string => 'ok')->name('custom.redirect');
    config(['pakpay.route.name' => 'custom.redirect']);

    $response = PakPay::gateway('jazzcash')->checkout(new PaymentRequest(amount: 10000, orderId: 'O-ROUTE'));

    expect($response->getTargetUrl())->toContain('/custom-redirect/');
});

it('request cancel url is validated and overrides config', function (): void {
    config(['pakpay.gateways.jazzcash.cancel_url' => 'http://evil.test/cancel']);

    $response = PakPay::gateway('jazzcash')->checkout(new PaymentRequest(
        amount: 10000,
        orderId: 'O-CANCEL',
        cancelUrl: 'https://shop.test/cancel',
    ));

    expect($response->getTargetUrl())->toContain('pakpay/redirect/');
});

it('gateway http redirects are surfaced, not followed', function (): void {
    Http::fake([
        'sandbox.jazzcash.test/status' => Http::response('', 302, ['Location' => 'https://evil.test/']),
    ]);

    expect(fn () => PakPay::gateway('jazzcash')->status('T1'))->toThrow(GatewayException::class);
    expect(Http::recorded())->toHaveCount(1);
});

it('gateway amounts are parsed strictly, never truncated', function (): void {
    Http::fake([
        'sandbox.jazzcash.test/status' => Http::response([
            'pp_ResponseCode' => '000', 'pp_Amount' => '10000.99', 'pp_Status' => 'Completed',
        ], 200),
        'sandbox.nayapay.test/status*' => Http::response([
            'status' => 'paid', 'amount' => 'abc',
        ], 200),
    ]);

    expect(PakPay::gateway('jazzcash')->status('T1')->amount)->toBeNull()
        ->and(PakPay::gateway('nayapay')->status('T2')->amount)->toBeNull();
});

// ---- Safepay --------------------------------------------------------------

it('safepay status url-encodes the transaction id', function (): void {
    Http::fake([
        '*reporter/api/v1/payments/*' => Http::response(['data' => ['tracker' => ['state' => 'TRACKER_ENDED']]], 200),
    ]);

    PakPay::gateway('safepay')->status('track/1?x=1');

    Http::assertSent(fn ($request): bool => str_contains($request->url(), 'track%2F1%3Fx%3D1'));
});

it('safepay refund pending or unknown state is not success', function (): void {
    Http::fake([
        '*reporter/api/v1/payments/*' => Http::response(['data' => ['tracker' => ['state' => 'TRACKER_ENDED', 'purchase_totals' => ['quote_amount' => ['amount' => 10000]]]]], 200),
        '*order/v1/refund*' => Http::response(['data' => ['state' => 'TRACKER_STARTED']], 200),
    ]);

    expect(PakPay::gateway('safepay')->refund('track_1', 5000)->success)->toBeFalse();
});

it('safepay webhook state wins over the success flag', function (): void {
    $driver = PakPay::gateway('safepay');
    $body = '{"data":{"state":"TRACKER_FAILED","success":true,"tracker":"track_x","amount":15000}}';
    $request = Request::create('/webhook', 'POST', [], [], [], [
        'HTTP_X_SFPY_SIGNATURE' => $driver->computeWebhookSignature($body),
        'CONTENT_TYPE' => 'application/json',
    ], $body);

    $result = $driver->verifyCallback($request);

    expect($result->success)->toBeFalse()
        ->and($result->state)->toBe(PaymentState::FAILED);
});

// ---- Fake -----------------------------------------------------------------

it('fake supports void, smart button, checkout form and validates refunds', function (): void {
    $fake = new FakeGatewayDriver('jazzcash');
    $request = new PaymentRequest(amount: 10000, orderId: 'O/1 ?x');

    expect($fake->void('T1', 'key-1')->state)->toBe(PaymentState::CANCELLED)
        ->and($fake->smartButtonData($request)['tracker'])->toBe('fake_txn_O/1 ?x')
        ->and($fake->checkoutForm($request))->toContain('O%2F1%20%3Fx')
        ->and($fake->beginCheckout($request)->redirect->getTargetUrl())->toContain('O%2F1%20%3Fx')
        ->and(fn () => $fake->refund('', 100))->toThrow(ValidationException::class)
        ->and(fn () => $fake->refund('T1', 0))->toThrow(ValidationException::class);

    $fake->refund('T1', 100, 'key-2');
    $refundCalls = array_values(array_filter($fake->calls, static fn (array $c): bool => $c['method'] === 'refund'));
    expect($refundCalls[0]['args'])->toBe(['T1', 100, 'key-2']);
});

// ---- Redactor / DTOs / Money ----------------------------------------------

it('redactor covers gateway keys and personal identifiers', function (): void {
    $clean = Redactor::redact([
        'secured_key' => 'a', 'api_key' => 'b', 'client_key' => 'c',
        'phone' => '0301', 'otp' => '123456', 'pin' => '1111',
        'iban' => 'PK00', 'account_num' => '0301', 'amount' => 100,
    ]);

    foreach (['secured_key', 'api_key', 'client_key', 'phone', 'otp', 'pin', 'iban', 'account_num'] as $key) {
        expect($clean[$key])->toBe('[redacted]');
    }
    expect($clean['amount'])->toBe(100);
});

it('payment result toArray redacts raw but rawPayload keeps it', function (): void {
    $result = new PaymentResult(
        success: true,
        state: PaymentState::PAID,
        amount: 10000,
        raw: ['pp_Password' => 'secret', 'pp_ResponseCode' => '000'],
    );

    expect($result->toArray()['raw']['pp_Password'])->toBe('[redacted]')
        ->and($result->toArray()['raw']['pp_ResponseCode'])->toBe('000')
        ->and($result->rawPayload()['pp_Password'])->toBe('secret');
});

it('money and payment request reject overflow amounts', function (): void {
    expect(fn () => Money::decimalToPaisa('99999999999999999999.00'))->toThrow(ValidationException::class)
        ->and(fn () => PaymentRequest::fromArray(['amount' => '99999999999999999999', 'order_id' => 'O1']))
        ->toThrow(ValidationException::class)
        ->and(PaymentRequest::fromArray(['amount' => '15000', 'order_id' => 'O1', 'expiry_minutes' => '30'])->expiryMinutes)
        ->toBe(30)
        ->and(fn () => PaymentRequest::fromArray(['amount' => 15000, 'order_id' => 'O1', 'expiry_minutes' => 'soon']))
        ->toThrow(ValidationException::class);
});

it('result dtos validate state and amount', function (): void {
    expect(fn () => new PaymentResult(success: true, state: 'banana'))->toThrow(ValidationException::class)
        ->and(fn () => new PaymentResult(success: true, state: PaymentState::PAID, amount: -1))
        ->toThrow(ValidationException::class)
        ->and(fn () => new PaymentStatus(state: 'banana', transactionId: 'T1'))
        ->toThrow(ValidationException::class)
        ->and(fn () => new RefundResult(success: true, transactionId: 'T1', amount: -5))
        ->toThrow(ValidationException::class);
});
