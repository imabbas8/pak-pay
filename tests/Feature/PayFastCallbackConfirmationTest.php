<?php

declare(strict_types=1);

use PakPay\PakPay\Enums\PaymentState;
use PakPay\PakPay\Exceptions\SignatureVerificationException;
use PakPay\PakPay\Facades\PakPay;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;

function payfastCallbackPayload(array $overrides = []): array
{
    return array_merge([
        'SIGNATURE' => md5('PF-1:Demo Shop:150.00:ORDER-PF-9'),
        'TXNAMT' => '150.00',
        'BASKET_ID' => 'ORDER-PF-9',
        'code' => '00',
        'transaction_id' => 'TX-PF-9',
    ], $overrides);
}

it('does not report paid from a PayFast callback alone', function (): void {
    $payload = payfastCallbackPayload();
    unset($payload['transaction_id']);

    $result = PakPay::gateway('payfast')->verifyCallback(Request::create('/ipn', 'POST', $payload));

    expect($result->isPaid())->toBeFalse()
        ->and($result->state)->toBe(PaymentState::UNKNOWN);
});

it('uses the authenticated status state, not the callback code', function (): void {
    Http::fake([
        'sandbox.payfast.test/token' => Http::response(['token' => 'demo_token_123'], 200),
        'sandbox.payfast.test/transaction/TX-PF-9' => Http::response(['code' => '14', 'status_msg' => 'Declined', 'txnamt' => '150.00', 'basket_id' => 'ORDER-PF-9'], 200),
    ]);

    $result = PakPay::gateway('payfast')->verifyCallback(Request::create('/ipn', 'POST', payfastCallbackPayload()));

    expect($result->isPaid())->toBeFalse()
        ->and($result->state)->toBe(PaymentState::FAILED);
});

it('rejects a PayFast callback when confirmed amount differs', function (): void {
    Http::fake([
        'sandbox.payfast.test/token' => Http::response(['token' => 'demo_token_123'], 200),
        'sandbox.payfast.test/transaction/TX-PF-9' => Http::response(['code' => '00', 'txnamt' => '1.00', 'basket_id' => 'ORDER-PF-9'], 200),
    ]);

    expect(fn () => PakPay::gateway('payfast')->verifyCallback(Request::create('/ipn', 'POST', payfastCallbackPayload())))
        ->toThrow(SignatureVerificationException::class);
});

it('rejects a PayFast callback when confirmed basket differs', function (): void {
    Http::fake([
        'sandbox.payfast.test/token' => Http::response(['token' => 'demo_token_123'], 200),
        'sandbox.payfast.test/transaction/TX-PF-9' => Http::response(['code' => '00', 'txnamt' => '150.00', 'basket_id' => 'ORDER-OTHER'], 200),
    ]);

    expect(fn () => PakPay::gateway('payfast')->verifyCallback(Request::create('/ipn', 'POST', payfastCallbackPayload())))
        ->toThrow(SignatureVerificationException::class);
});

it('reports paid only when status confirmation agrees', function (): void {
    Http::fake([
        'sandbox.payfast.test/token' => Http::response(['token' => 'demo_token_123'], 200),
        'sandbox.payfast.test/transaction/TX-PF-9' => Http::response(['code' => '00', 'status_msg' => 'Processed OK', 'txnamt' => '150.00', 'basket_id' => 'ORDER-PF-9'], 200),
    ]);

    $result = PakPay::gateway('payfast')->verifyCallback(Request::create('/ipn', 'POST', payfastCallbackPayload()));

    expect($result->isPaid())->toBeTrue()
        ->and($result->amount)->toBe(15000)
        ->and($result->transactionId)->toBe('TX-PF-9');
});

it('retries the PayFast token call after a timeout before status inquiry', function (): void {
    $tokenAttempts = 0;

    Http::fake(function ($request) use (&$tokenAttempts) {
        if (str_contains($request->url(), '/token')) {
            $tokenAttempts++;

            if ($tokenAttempts === 1) {
                throw new ConnectionException('Connection timed out');
            }

            return Http::response(['token' => 'demo_token_123'], 200);
        }

        return Http::response(['code' => '00', 'status_msg' => 'Processed OK', 'txnamt' => '150.00'], 200);
    });

    $status = PakPay::gateway('payfast')->status('TX-PF-9');

    expect($status->isPaid())->toBeTrue()
        ->and($tokenAttempts)->toBe(2);
});
