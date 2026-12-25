<?php

declare(strict_types=1);

namespace PakPay\PakPay\WhatsApp;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use PakPay\PakPay\Support\Money;
use PakPay\PakPay\Support\Redactor;
use Throwable;

/**
 * Minimal WhatsApp Cloud API client (Meta Graph API) for payment receipts
 * and payment links.
 *
 * Optional and OFF by default: when pakpay.whatsapp.enabled is false, or the
 * API token / phone number id are missing, every send is a silent no-op
 * returning false — no exception, no HTTP call — so WhatsApp can never break
 * a payment flow. HTTP failures are caught, logged as a redacted warning
 * (the token is never logged), and reported as false.
 *
 * Numbers may be given in any common Pakistani form (0301..., +92301...,
 * 0092301..., 92301...) and are normalised to the international digits-only
 * form the Cloud API expects.
 */
final class WhatsAppClient
{
    /** Is the WhatsApp feature switched on in config? */
    public function enabled(): bool
    {
        return (bool) config('pakpay.whatsapp.enabled', false);
    }

    /** Are the Meta credentials present (token + phone number id)? */
    public function configured(): bool
    {
        return $this->token() !== '' && $this->phoneNumberId() !== '';
    }

    /** Ready to actually send: enabled AND configured. */
    public function ready(): bool
    {
        return $this->enabled() && $this->configured();
    }

    /**
     * Send a free-form text message. Only deliverable inside the 24-hour
     * window after the customer's last message to you; outside it, Meta
     * rejects the message and this returns false (use a template instead).
     */
    public function sendText(string $to, string $body): bool
    {
        $number = self::normaliseNumber($to);

        if ($number === null || trim($body) === '') {
            return false;
        }

        return $this->send([
            'messaging_product' => 'whatsapp',
            'recipient_type' => 'individual',
            'to' => $number,
            'type' => 'text',
            'text' => ['preview_url' => false, 'body' => $body],
        ]);
    }

    /**
     * Send a pre-approved template message (the only kind Meta allows
     * outside the 24-hour window).
     *
     * @param  array<int, string|int>  $params  Body parameters in order: {{1}}, {{2}}, ...
     */
    public function sendTemplate(string $to, string $template, string $language, array $params = []): bool
    {
        $number = self::normaliseNumber($to);

        if ($number === null || trim($template) === '') {
            return false;
        }

        $templatePayload = [
            'name' => trim($template),
            'language' => ['code' => $language !== '' ? $language : 'ur'],
        ];

        if ($params !== []) {
            $parameters = [];
            foreach ($params as $param) {
                $parameters[] = ['type' => 'text', 'text' => (string) $param];
            }
            $templatePayload['components'] = [
                ['type' => 'body', 'parameters' => $parameters],
            ];
        }

        return $this->send([
            'messaging_product' => 'whatsapp',
            'recipient_type' => 'individual',
            'to' => $number,
            'type' => 'template',
            'template' => $templatePayload,
        ]);
    }

    /**
     * Send a payment link message. $amount is in paisa.
     */
    public function sendPaymentLink(string $to, string $url, int $amount, string $shop = ''): bool
    {
        if (trim($url) === '' || $amount <= 0) {
            return false;
        }

        $shop = trim($shop) !== '' ? trim($shop) : trim((string) config('pakpay.whatsapp.shop_name', ''));
        $rs = self::formatRupees($amount);

        $body = $this->language() === 'en'
            ? 'Assalam o Alaikum! '.($shop !== '' ? $shop.' — ' : '')
                ."your payment of Rs {$rs} is ready. Pay online here: {$url}"
            : 'Assalam o Alaikum! '.($shop !== '' ? $shop.' se ' : '')
                ."aap ki Rs {$rs} ki payment tayyar hai. Online pay karne ke liye ye link kholein: {$url}";

        return $this->sendText($to, $body);
    }

    /**
     * Send a payment receipt. $amount is in paisa. When a receipt template
     * is configured it is used (body params: order id, amount, gateway) so
     * the receipt also works outside the 24-hour window; otherwise a plain
     * text receipt in the configured language ('ur' Roman Urdu or 'en').
     */
    public function sendReceipt(
        string $to,
        string $orderId,
        int $amount,
        string $gateway = '',
        ?string $language = null
    ): bool {
        if (trim($orderId) === '' || $amount <= 0) {
            return false;
        }

        $language = $language !== null && trim($language) !== ''
            ? strtolower(trim($language))
            : $this->language();
        $rs = self::formatRupees($amount);
        $template = trim((string) config('pakpay.whatsapp.receipt_template', ''));

        if ($template !== '') {
            // Meta template language codes: 'ur' exists as-is, English
            // templates are normally registered as 'en_US'.
            $code = $language === 'en' ? 'en_US' : $language;

            return $this->sendTemplate($to, $template, $code, [
                $orderId,
                'Rs '.$rs,
                $gateway !== '' ? $gateway : 'PakPay',
            ]);
        }

        $body = $language === 'en'
            ? "Payment received. Thank you!\nOrder: {$orderId}\nAmount: Rs {$rs}"
                .($gateway !== '' ? "\nGateway: {$gateway}" : '')
            : "Payment mil gayi hai. Shukriya!\nOrder: {$orderId}\nAmount: Rs {$rs}"
                .($gateway !== '' ? "\nGateway: {$gateway}" : '');

        return $this->sendText($to, $body);
    }

    /**
     * Normalise a mobile number to international digits (no '+'), e.g.
     * 03001234567 / +923001234567 / 00923001234567 all become 923001234567.
     * Returns null when the number cannot be a real mobile number.
     */
    public static function normaliseNumber(string $number): ?string
    {
        $digits = preg_replace('/\D+/', '', trim($number)) ?? '';

        if (str_starts_with($digits, '0092')) {
            $digits = '92'.substr($digits, 4);
        } elseif (str_starts_with($digits, '03') && strlen($digits) === 11) {
            $digits = '92'.substr($digits, 1);
        }

        // E.164 without '+': 8–15 digits, never starting with 0.
        if (preg_match('/^[1-9]\d{7,14}$/', $digits) !== 1) {
            return null;
        }

        return $digits;
    }

    /** Paisa -> "1,500.00" (display only; integer math, no floats). */
    public static function formatRupees(int $paisa): string
    {
        $decimal = Money::paisaToDecimal($paisa);
        $negative = str_starts_with($decimal, '-');
        $decimal = ltrim($decimal, '-');
        [$whole, $frac] = array_pad(explode('.', $decimal, 2), 2, '00');

        $grouped = '';
        while (strlen($whole) > 3) {
            $grouped = ','.substr($whole, -3).$grouped;
            $whole = substr($whole, 0, -3);
        }

        return ($negative ? '-' : '').$whole.$grouped.'.'.$frac;
    }

    /**
     * POST one message payload to the Graph API. Silent false when the
     * feature is off/unconfigured; false (never an exception) on failure.
     *
     * @param  array<string, mixed>  $payload
     */
    private function send(array $payload): bool
    {
        if (! $this->ready()) {
            return false;
        }

        $version = trim((string) config('pakpay.whatsapp.api_version', 'v21.0'));
        $version = $version !== '' ? trim($version, '/') : 'v21.0';
        $url = 'https://graph.facebook.com/'.$version.'/'.$this->phoneNumberId().'/messages';
        $timeout = (int) config('pakpay.whatsapp.timeout', 15);

        try {
            $request = Http::withToken($this->token())
                ->acceptJson()
                ->asJson()
                ->timeout($timeout > 0 ? $timeout : 15);

            // A redirect from the Graph API is never legitimate; do not
            // follow it (and never re-send the bearer token elsewhere).
            // withoutRedirecting() needs Laravel 9+, so fall back to the
            // Guzzle option on Laravel 8.
            $request = $this->withoutRedirects($request);

            $response = $request->post($url, $payload);
        } catch (Throwable $e) {
            // Message only — exception text must never carry the token.
            Log::warning('pakpay.whatsapp.send_failed', [
                'error' => $e->getMessage(),
                'to_last4' => substr((string) ($payload['to'] ?? ''), -4),
            ]);

            return false;
        }

        if ($response->successful()) {
            return true;
        }

        Log::warning('pakpay.whatsapp.send_failed', [
            'status' => $response->status(),
            'to_last4' => substr((string) ($payload['to'] ?? ''), -4),
            'error' => Redactor::redact(is_array($response->json()) ? $response->json() : []),
        ]);

        return false;
    }

    private function withoutRedirects(PendingRequest $request): PendingRequest
    {
        // withoutRedirecting exists on Laravel 9+; withOptions covers 8.
        return method_exists($request, 'withoutRedirecting') /* @phpstan-ignore function.alreadyNarrowedType */
            ? $request->withoutRedirecting()
            : $request->withOptions(['allow_redirects' => false]);
    }

    private function token(): string
    {
        return trim((string) config('pakpay.whatsapp.api_token', ''));
    }

    private function phoneNumberId(): string
    {
        return trim((string) config('pakpay.whatsapp.phone_number_id', ''));
    }

    private function language(): string
    {
        $language = strtolower(trim((string) config('pakpay.whatsapp.language', 'ur')));

        return $language === 'en' ? 'en' : 'ur';
    }
}
