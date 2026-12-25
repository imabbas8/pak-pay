<?php

declare(strict_types=1);

namespace PakPay\PakPay\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use PakPay\PakPay\DTOs\Customer;
use PakPay\PakPay\DTOs\PaymentRequest;
use PakPay\PakPay\PakPayManager;
use PakPay\PakPay\Support\Money;
use PakPay\PakPay\WhatsApp\WhatsAppClient;
use Throwable;

/**
 * Optional WhatsApp command bot webhook (Meta Cloud API).
 *
 * GET  — Meta's one-time verification handshake: hub.mode=subscribe and a
 *        hub.verify_token matching config (constant-time compare) get the
 *        hub.challenge echoed back; anything else is 403.
 * POST — incoming messages. When an app secret is configured the
 *        X-Hub-Signature-256 header must be a valid HMAC-SHA256 of the raw
 *        body or the request is 403. Commands (case-insensitive):
 *
 *          help            menu of commands
 *          pay <amount>    payment link for that many rupees (bounded by
 *                          pakpay.whatsapp.bot_min_amount/bot_max_amount)
 *          status <id>     payment state for a transaction/order id
 *          anything else   the help menu
 *
 * The route is only registered when pakpay.whatsapp.bot_enabled is true
 * (see routes/web.php) and is rate-limited with the throttle middleware.
 * It deliberately runs WITHOUT the web middleware group: Meta's POST has
 * no session/CSRF token — the signature check is the authentication.
 * Replies go out through WhatsAppClient, so they are silent no-ops when
 * WhatsApp sending is not configured; the webhook still answers 200 so
 * Meta does not retry-storm.
 */
final class WhatsAppWebhookController
{
    public function __construct(
        private WhatsAppClient $whatsApp,
        private PakPayManager $pakpay,
    ) {}

    /** GET verification handshake + POST message handling. */
    public function __invoke(Request $request): Response
    {
        if (! (bool) config('pakpay.whatsapp.bot_enabled', false)) {
            return new Response('Not Found', 404);
        }

        return $request->isMethod('GET')
            ? $this->verify($request)
            : $this->handle($request);
    }

    private function verify(Request $request): Response
    {
        // PHP/Laravel turn "hub.mode" into "hub_mode"; accept both forms.
        $mode = (string) ($request->query('hub.mode') ?? $request->query('hub_mode') ?? '');
        $token = (string) ($request->query('hub.verify_token') ?? $request->query('hub_verify_token') ?? '');
        $challenge = (string) ($request->query('hub.challenge') ?? $request->query('hub_challenge') ?? '');
        $expected = trim((string) config('pakpay.whatsapp.verify_token', ''));

        if ($mode !== 'subscribe' || $expected === '' || ! hash_equals($expected, $token)) {
            return new Response('Forbidden', 403);
        }

        return new Response($challenge, 200, ['Content-Type' => 'text/plain']);
    }

    private function handle(Request $request): Response
    {
        if (! $this->signatureIsValid($request)) {
            return new Response('Forbidden', 403);
        }

        $payload = $request->json()->all();

        foreach ($this->incomingMessages($payload) as $message) {
            $this->process($message['from'], $message['body'], $message['id']);
        }

        // Always 200 for a verified delivery (even for statuses/unknown
        // shapes) so Meta does not keep re-delivering it.
        return new Response('EVENT_RECEIVED', 200);
    }

    private function signatureIsValid(Request $request): bool
    {
        $secret = trim((string) config('pakpay.whatsapp.app_secret', ''));

        if ($secret === '') {
            // No secret configured = cannot verify, so fail closed:
            // without WHATSAPP_APP_SECRET anyone who finds the URL could
            // fake commands. Set the secret to use the bot.
            Log::warning('pakpay.whatsapp.webhook_without_app_secret');

            return false;
        }

        $header = trim((string) $request->header('X-Hub-Signature-256', ''));
        $expected = 'sha256='.hash_hmac('sha256', $request->getContent(), $secret);

        return $header !== '' && hash_equals($expected, $header);
    }

    /**
     * Text messages from a Cloud API webhook payload; delivery statuses
     * and non-text messages are ignored.
     *
     * @param  array<string, mixed>  $payload
     * @return array<int, array{from: string, body: string, id: string}>
     */
    private function incomingMessages(array $payload): array
    {
        $messages = [];

        foreach ((array) ($payload['entry'] ?? []) as $entry) {
            if (! is_array($entry)) {
                continue;
            }
            foreach ((array) ($entry['changes'] ?? []) as $change) {
                if (! is_array($change) || ! is_array($change['value'] ?? null)) {
                    continue;
                }
                foreach ((array) ($change['value']['messages'] ?? []) as $message) {
                    if (! is_array($message) || ($message['type'] ?? '') !== 'text'
                        || ! is_array($message['text'] ?? null)) {
                        continue;
                    }

                    $from = (string) ($message['from'] ?? '');
                    $body = trim((string) ($message['text']['body'] ?? ''));

                    if ($from !== '' && $body !== '') {
                        $messages[] = [
                            'from' => $from,
                            'body' => $body,
                            'id' => (string) ($message['id'] ?? ''),
                        ];
                    }
                }
            }
        }

        return $messages;
    }

    private function process(string $from, string $body, string $messageId): void
    {
        // Meta re-delivers until it sees a 200; never run a command twice
        // for the same message id (a duplicate "pay" must not mint links).
        if ($messageId !== '' && ! \PakPay\PakPay\Support\ClaimStore::add('pakpay:whatsapp:msg:'.$messageId, 604800)) {
            return;
        }

        // Per-sender limit: route throttle is per-IP (Meta's shared IPs),
        // so without this one sender can mint links / probe ids freely.
        $limit = max(1, (int) config('pakpay.whatsapp.bot_sender_limit_per_hour', 20));
        $countKey = 'pakpay:whatsapp:sender:'.hash('sha256', $from);
        Cache::add($countKey, 0, 3600);
        if ((int) Cache::increment($countKey) > $limit) {
            return;
        }

        $command = strtolower(trim($body));

        if ($command === 'help' || $command === 'menu') {
            $this->whatsApp->sendText($from, $this->helpText());

            return;
        }

        if (preg_match('/^pay\s+([0-9]+(?:\.[0-9]{1,2})?)$/', $command, $matches) === 1) {
            $this->whatsApp->sendText($from, $this->payReply($from, $matches[1]));

            return;
        }

        if (preg_match('/^status\s+(\S+)$/', $command, $matches) === 1) {
            // Keep the id's original case: transaction ids can be
            // case-sensitive even though the command word is not.
            $id = trim(substr(trim($body), strlen('status')));
            $this->whatsApp->sendText($from, $this->statusReply($id));

            return;
        }

        $this->whatsApp->sendText($from, $this->helpText());
    }

    private function payReply(string $from, string $rupees): string
    {
        $urdu = $this->language() !== 'en';

        try {
            $amount = Money::decimalToPaisa($rupees);
        } catch (Throwable $e) {
            return $this->helpText();
        }

        $min = max(1, (int) config('pakpay.whatsapp.bot_min_amount', 100));
        $max = max($min, (int) config('pakpay.whatsapp.bot_max_amount', 100000000));

        if ($amount < $min || $amount > $max) {
            return $urdu
                ? 'Amount Rs '.WhatsAppClient::formatRupees($min).' se Rs '
                    .WhatsAppClient::formatRupees($max).' ke darmiyan hona chahiye. Misal: pay 500'
                : 'Amount must be between Rs '.WhatsAppClient::formatRupees($min).' and Rs '
                    .WhatsAppClient::formatRupees($max).'. Example: pay 500';
        }

        try {
            $customer = null;
            try {
                $customer = new Customer(mobile: $from);
            } catch (Throwable $e) {
                // Non-Pakistani sender: the link still works without a
                // customer record attached.
                $customer = null;
            }

            $link = $this->pakpay->paymentLink(new PaymentRequest(
                amount: $amount,
                orderId: 'WA-'.strtoupper(Str::random(10)),
                customer: $customer,
                description: 'WhatsApp bot payment',
            ));
        } catch (Throwable $e) {
            Log::warning('pakpay.whatsapp.bot_pay_failed', ['error' => $e->getMessage()]);

            return $urdu
                ? 'Payment link nahi ban saka. Thodi dair baad dobara try karein.'
                : 'Could not create the payment link. Please try again shortly.';
        }

        $rs = WhatsAppClient::formatRupees($amount);

        return $urdu
            ? "Rs {$rs} ki payment ke liye ye link kholein: {$link['url']}"
            : "Pay Rs {$rs} here: {$link['url']}";
    }

    private function statusReply(string $id): string
    {
        $urdu = $this->language() !== 'en';

        try {
            $status = $this->pakpay->status($id);
        } catch (Throwable $e) {
            Log::warning('pakpay.whatsapp.bot_status_failed', ['error' => $e->getMessage()]);

            return $urdu
                ? 'Is id ka status nahi mila. Id check karke dobara bhejein, misal: status TXN123'
                : 'No status found for that id. Check it and try again, e.g. status TXN123';
        }

        $reply = $urdu
            ? "Id {$id} ka status: {$status->state}"
            : "Status for {$id}: {$status->state}";

        // Amount deliberately not disclosed: the bot cannot prove the
        // sender owns this transaction id.

        return $reply;
    }

    private function helpText(): string
    {
        if ($this->language() === 'en') {
            return "Assalam o Alaikum! Commands:\n"
                ."pay <amount> — get a payment link, e.g. pay 500\n"
                ."status <id> — check a payment, e.g. status TXN123\n"
                .'help — this menu';
        }

        return "Assalam o Alaikum! Commands ye hain:\n"
            ."pay <amount> — payment link lein, misal: pay 500\n"
            ."status <id> — payment check karein, misal: status TXN123\n"
            .'help — ye menu';
    }

    private function language(): string
    {
        return strtolower(trim((string) config('pakpay.whatsapp.language', 'ur'))) === 'en' ? 'en' : 'ur';
    }
}
