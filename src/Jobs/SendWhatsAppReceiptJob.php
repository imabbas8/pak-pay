<?php

declare(strict_types=1);

namespace PakPay\PakPay\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use PakPay\PakPay\WhatsApp\WhatsAppClient;
use RuntimeException;

/**
 * Queued WhatsApp receipt. Receipts run on the queue so a slow or failing
 * WhatsApp API can never slow down or break the payment flow that fired
 * them. A failed send throws so the queue retries with backoff; when the
 * feature has been switched off (or credentials removed) since dispatch,
 * the job quietly does nothing instead of failing.
 */
final class SendWhatsAppReceiptJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    /** Attempts before the job is marked failed. */
    public int $tries = 3;

    /** @var array<int, int> Seconds to wait between attempts. */
    public array $backoff = [10, 60, 300];

    public function __construct(
        public string $mobile,
        public string $orderId,
        public int $amount,
        public string $gateway = '',
        public ?string $language = null,
    ) {
    }

    public function handle(WhatsAppClient $client): void
    {
        if (! $client->ready()) {
            return;
        }

        $sent = $client->sendReceipt(
            $this->mobile,
            $this->orderId,
            $this->amount,
            $this->gateway,
            $this->language
        );

        if (! $sent) {
            // Let the queue retry with backoff (details already logged,
            // redacted, by the client).
            throw new RuntimeException('WhatsApp receipt could not be sent for order ' . $this->orderId . '.');
        }
    }
}
