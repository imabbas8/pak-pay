<?php

declare(strict_types=1);

/*
 * Copy-paste IPN / webhook handler — the pattern developers asked for:
 * signature verification, duplicate delivery, raw payload audit,
 * order/amount guard, refund + void. Adapt the Order lines to your app.
 *
 * Register with PakPay::callbackRoute('jazzcash', $handler) or call
 * PakPay::gateway($gateway)->verifyCallback($request) in your controller.
 * CSRF: gateway POSTs need the callback route exempted (callbackRoute
 * does it) or the URI added to VerifyCsrfToken::$except.
 */

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use PakPay\PakPay\Exceptions\SignatureVerificationException;
use PakPay\PakPay\Facades\PakPay;

$handler = function ($result, Request $request) {
    // 1) Signature already verified (hash_equals) before any field was
    //    trusted. A tampered payload throws SignatureVerificationException
    //    in verifyCallback — catch it in your controller and return 400.

    // 2) Duplicate IPN/webhook: acknowledge with 200 so the gateway stops
    //    retrying, but never fulfil twice.
    if ($result->isDuplicate()) {
        return response('duplicate acknowledged', 200);
    }

    // 3) Keep the raw gateway payload for reconciliation / auditing.
    DB::table('payment_logs')->insert([
        'gateway' => $result->gateway,
        'transaction_id' => $result->transactionId,
        'order_id' => $result->orderId,
        'state' => $result->state,
        'raw' => json_encode($result->rawPayload()),
        'created_at' => now(),
    ]);

    if (! $result->isPaid()) {
        return response('not paid: ' . $result->state, 200);
    }

    // 4) A valid signature proves authenticity, not the right order/amount.
    $order = \App\Models\Order::where('id', $result->orderId)->firstOrFail();
    $result->assertMatches((string) $order->id, $order->amount_in_paisa);

    // 5) Your order state is the durable duplicate guard (unique constraint
    //    on the order + only fulfil while unpaid). Out-of-order delivery is
    //    reconciled with PakPay::gateway(...)->status($txnId) on a schedule.
    if ($order->isUnpaid()) {
        $order->markPaid($result->transactionId);
        // fulfil here, exactly once
    }

    return response('ok', 200);
};

// Refund (partial refunds each get their own idempotency key) and void:
//   PakPay::assertPartialRefundAllowed($paidPaisa, $alreadyRefundedPaisa, $refundPaisa);
//   PakPay::gateway('payfast')->refund($txnId, 50_00, 'refund-2');
//   PakPay::gateway('payfast')->void($txnId); // duplicate void is refused
// Check support first: PakPay::gateway('easypaisa')->supports('refund') === false
// (unsupported flows throw UnsupportedFlowException — never a fake result).

return $handler;
