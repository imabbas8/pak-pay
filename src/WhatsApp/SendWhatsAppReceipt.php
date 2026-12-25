<?php

declare(strict_types=1);

namespace PakPay\PakPay\WhatsApp;

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use PakPay\PakPay\DTOs\PaymentResult;
use PakPay\PakPay\Events\PaymentPaid;
use PakPay\PakPay\Jobs\SendWhatsAppReceiptJob;
use Throwable;

/**
 * PaymentPaid listener that queues a WhatsApp receipt — but only when the
 * customer's mobile number is actually known.
 *
 * A PaymentResult does not carry the customer mobile (gateways do not
 * reliably return it), so this listener looks for one in the result's raw
 * payload / metadata under common keys and silently does nothing when
 * there is none. If your app knows the number (it usually does — you took
 * the order), either put it in the PaymentRequest meta as
 * 'customer_mobile' where your gateway echoes meta back, or call
 * PakPay::sendWhatsAppReceipt($result, $mobile) yourself.
 *
 * Registered by the service provider only when WhatsApp is enabled.
 * Dispatch failures are caught and logged: a receipt problem must never
 * break the payment flow.
 */
final class SendWhatsAppReceipt
{
    /** Raw-payload keys checked for the customer mobile, in order. */
    private const MOBILE_KEYS = [
        'customer_mobile',
        'meta.customer_mobile',
        'customer.mobile',
        'mobile',
        'meta.mobile',
        'msisdn',
        'meta.msisdn',
        'data.metadata.customer_mobile',
        'metadata.customer_mobile',
        'data.metadata.mobile',
        'metadata.mobile',
    ];

    public function handle(PaymentPaid $event): void
    {
        $result = $event->result;

        if (! $result->isPaid() || $result->isDuplicate()) {
            return;
        }

        $mobile = self::mobileFromResult($result);
        $orderId = (string) ($result->orderId ?? '');
        $amount = (int) ($result->amount ?? 0);

        if ($mobile === null || $orderId === '' || $amount <= 0) {
            return;
        }

        try {
            $job = new SendWhatsAppReceiptJob(
                $mobile,
                $orderId,
                $amount,
                (string) ($result->gateway ?? '')
            );

            $queue = trim((string) config('pakpay.whatsapp.queue', ''));
            if ($queue !== '') {
                Queue::pushOn($queue, $job);
            } else {
                Queue::push($job);
            }
        } catch (Throwable $e) {
            Log::warning('pakpay.whatsapp.receipt_dispatch_failed', [
                'order_id' => $orderId,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /** The customer mobile from the result raw payload, if present. */
    public static function mobileFromResult(PaymentResult $result): ?string
    {
        foreach (self::MOBILE_KEYS as $key) {
            $value = $result->rawValue($key);

            if (is_string($value) || is_int($value)) {
                $number = WhatsAppClient::normaliseNumber((string) $value);
                if ($number !== null) {
                    return $number;
                }
            }
        }

        return null;
    }
}
