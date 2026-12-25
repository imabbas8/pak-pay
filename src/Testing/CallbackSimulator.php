<?php

declare(strict_types=1);

namespace PakPay\PakPay\Testing;

use Illuminate\Http\Request;
use PakPay\PakPay\Drivers\EasyPaisaDriver;
use PakPay\PakPay\Drivers\JazzCashDriver;
use PakPay\PakPay\Drivers\NayaPayDriver;
use PakPay\PakPay\Drivers\SafepayDriver;
use PakPay\PakPay\Exceptions\GatewayException;
use PakPay\PakPay\Support\AnnouncingGatewayDriver;
use PakPay\PakPay\Support\Money;

/**
 * Build correctly-signed callback payloads for local testing, using your
 * configured (sandbox) secrets — no gateway account or real payment
 * needed to test your callback handler end to end.
 *
 * PakPay::simulateCallback('jazzcash', orderId: 'O-1', amount: 15000)
 *   returns ['payload' => [...], 'headers' => [...]] ready to POST, or
 *   pass the payload to verifyCallback(Request::create(...)).
 *
 * PayFast is intentionally not simulated as "paid": its callback is only
 * a notification and must be confirmed via the status API, so a simulated
 * PayFast callback would teach the wrong lesson. Use Http::fake for the
 * status endpoint instead (see README).
 */
final class CallbackSimulator
{
    /**
     * @return array{payload: array<string, mixed>, headers: array<string, string>, raw: string|null}
     */
    public static function make(object $driver, string $gateway, string $orderId, int $amount, string $state = 'paid', ?string $transactionId = null): array
    {
        $inner = $driver instanceof AnnouncingGatewayDriver ? $driver->inner() : $driver;
        $txn = $transactionId ?? 'SIM-'.$orderId;
        $paid = $state === 'paid';

        switch ($gateway) {
            case 'jazzcash':
                if (! $inner instanceof JazzCashDriver) {
                    break;
                }
                $payload = [
                    'pp_ResponseCode' => $paid ? '000' : '124',
                    'pp_ResponseMessage' => $paid ? 'Success' : 'Failed',
                    'pp_TxnRefNo' => $txn,
                    'pp_BillReference' => $orderId,
                    'pp_Amount' => (string) $amount,
                    'pp_TxnCurrency' => 'PKR',
                ];
                $payload['pp_SecureHash'] = $inner->secureHash($payload);

                return ['payload' => $payload, 'headers' => [], 'raw' => null];
            case 'easypaisa':
                if (! $inner instanceof EasyPaisaDriver) {
                    break;
                }
                $payload = [
                    'status' => $paid ? '0000' : '9999',
                    'transactionId' => $txn,
                    'orderRefNum' => $orderId,
                    'amount' => Money::paisaToDecimal($amount),
                    'desc' => $paid ? 'Success' : 'Failed',
                ];
                $payload['signature'] = $inner->expectedReturnSignature($payload);

                return ['payload' => $payload, 'headers' => [], 'raw' => null];
            case 'nayapay':
                if (! $inner instanceof NayaPayDriver) {
                    break;
                }
                $payload = [
                    'status' => $paid ? 'paid' : 'failed',
                    'transaction_id' => $txn,
                    'order_id' => $orderId,
                    'amount' => (string) $amount,
                    'currency' => 'PKR',
                ];
                $payload['signature'] = $inner->computeSignature($payload);

                return ['payload' => $payload, 'headers' => [], 'raw' => null];
            case 'safepay':
                if (! $inner instanceof SafepayDriver) {
                    break;
                }
                $payload = ['type' => $paid ? 'payment.succeeded' : 'payment.failed', 'data' => [
                    'state' => $paid ? 'TRACKER_ENDED' : 'TRACKER_FAILED',
                    'tracker' => $txn,
                    'order_id' => $orderId,
                    'amount' => $amount,
                    'currency' => 'PKR',
                ]];
                $raw = json_encode($payload, JSON_THROW_ON_ERROR);

                return ['payload' => $payload, 'raw' => $raw, 'headers' => [
                    'X-SFPY-SIGNATURE' => $inner->computeWebhookSignature($raw),
                ]];
        }

        throw GatewayException::fromResponse('pakpay',
            "simulateCallback does not support gateway [{$gateway}]. Supported: jazzcash, easypaisa, nayapay, safepay.");
    }

    /** Convenience: a ready Request for verifyCallback(). */
    public static function request(object $driver, string $gateway, string $orderId, int $amount, string $state = 'paid', ?string $transactionId = null): Request
    {
        $sim = self::make($driver, $gateway, $orderId, $amount, $state, $transactionId);
        $request = Request::create('/pakpay/simulated-callback', 'POST', $sim['payload'], [], [], [], $sim['raw']);
        foreach ($sim['headers'] as $name => $value) {
            $request->headers->set($name, $value);
        }

        return $request;
    }
}
