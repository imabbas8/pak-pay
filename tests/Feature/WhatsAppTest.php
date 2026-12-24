<?php

declare(strict_types=1);

/*
 * WhatsApp receipts / payment links / bot webhook.
 *
 * All credentials here are dummies and every Graph API call is faked with
 * Http::fake — no real Meta account, token or message is ever involved.
 */

use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use PakPay\PakPay\DTOs\Customer;
use PakPay\PakPay\DTOs\PaymentRequest;
use PakPay\PakPay\DTOs\PaymentResult;
use PakPay\PakPay\Enums\PaymentState;
use PakPay\PakPay\Events\PaymentPaid;
use PakPay\PakPay\Facades\PakPay;
use PakPay\PakPay\Jobs\SendWhatsAppReceiptJob;
use PakPay\PakPay\PakPayServiceProvider;
use PakPay\PakPay\WhatsApp\SendWhatsAppReceipt;
use PakPay\PakPay\WhatsApp\WhatsAppClient;

/** Switch WhatsApp on with dummy Meta credentials (overridable per test). */
function waEnable(array $overrides = []): void
{
    config(['pakpay.whatsapp' => array_merge([
        'enabled' => true,
        'api_token' => 'dummy-token-for-tests',
        'phone_number_id' => '1234567890',
        'api_version' => 'v21.0',
        'verify_token' => 'dummy-verify-token',
        'app_secret' => 'dummy-app-secret',
        'receipt_template' => null,
        'language' => 'ur',
        'shop_name' => null,
        'queue' => null,
        'timeout' => 15,
        'bot_enabled' => false,
        'webhook_path' => 'pakpay/whatsapp/webhook',
        'webhook_rate_limit' => 1000,
        'bot_min_amount' => 100,
        'bot_max_amount' => 100000000,
    ], $overrides)]);
}

/** Enable the bot and register its route (routes file gates on config). */
function waEnableBot(array $overrides = []): void
{
    waEnable(array_merge(['bot_enabled' => true], $overrides));
    require __DIR__ . '/../../routes/web.php';
}

/** A Cloud API incoming-text-message webhook payload as raw JSON. */
function waPayload(string $body, string $id = 'wamid.test1', string $from = '923001234567'): string
{
    return (string) json_encode([
        'object' => 'whatsapp_business_account',
        'entry' => [[
            'id' => '111',
            'changes' => [[
                'field' => 'messages',
                'value' => [
                    'messaging_product' => 'whatsapp',
                    'messages' => [[
                        'from' => $from,
                        'id' => $id,
                        'timestamp' => '1700000000',
                        'type' => 'text',
                        'text' => ['body' => $body],
                    ]],
                ],
            ]],
        ]],
    ]);
}

/** Server vars for a correctly signed webhook POST. */
function waSignedServer(string $json, string $secret = 'dummy-app-secret'): array
{
    return [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_X_HUB_SIGNATURE_256' => 'sha256=' . hash_hmac('sha256', $json, $secret),
    ];
}

function waPaidResult(array $raw = []): PaymentResult
{
    return new PaymentResult(
        success: true,
        state: PaymentState::PAID,
        transactionId: 'TXN-1',
        orderId: 'ORDER-1',
        amount: 150000,
        gateway: 'jazzcash',
        raw: $raw,
    );
}

// ---------------------------------------------------------------- client

it('sends a text message to the Graph API with bearer auth', function (): void {
    waEnable();
    Http::fake(['graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.1']]], 200)]);

    expect(app(WhatsAppClient::class)->sendText('03001234567', 'Salam'))->toBeTrue();

    Http::assertSent(function ($request): bool {
        return $request->url() === 'https://graph.facebook.com/v21.0/1234567890/messages'
            && $request->hasHeader('Authorization', 'Bearer dummy-token-for-tests')
            && $request['messaging_product'] === 'whatsapp'
            && $request['to'] === '923001234567'
            && $request['type'] === 'text'
            && $request['text']['body'] === 'Salam';
    });
});

it('normalises Pakistani numbers and rejects junk', function (): void {
    expect(WhatsAppClient::normaliseNumber('03001234567'))->toBe('923001234567')
        ->and(WhatsAppClient::normaliseNumber('+92 300 1234567'))->toBe('923001234567')
        ->and(WhatsAppClient::normaliseNumber('00923001234567'))->toBe('923001234567')
        ->and(WhatsAppClient::normaliseNumber('923001234567'))->toBe('923001234567')
        ->and(WhatsAppClient::normaliseNumber('123'))->toBeNull()
        ->and(WhatsAppClient::normaliseNumber(''))->toBeNull()
        ->and(WhatsAppClient::formatRupees(150000))->toBe('1,500.00')
        ->and(WhatsAppClient::formatRupees(99))->toBe('0.99');
});

it('returns false without throwing when the Graph API fails', function (): void {
    waEnable();
    Http::fake(['graph.facebook.com/*' => Http::response(
        ['error' => ['message' => 'Invalid OAuth access token', 'code' => 190]],
        401
    )]);

    expect(app(WhatsAppClient::class)->sendText('03001234567', 'Salam'))->toBeFalse();
});

it('is a silent no-op with no HTTP call when disabled or unconfigured', function (): void {
    Http::fake();

    // Default config: disabled.
    expect(app(WhatsAppClient::class)->sendText('03001234567', 'Salam'))->toBeFalse();

    waEnable(['api_token' => null]);
    expect(app(WhatsAppClient::class)->sendText('03001234567', 'Salam'))->toBeFalse();

    waEnable(['phone_number_id' => '']);
    expect(app(WhatsAppClient::class)->sendReceipt('03001234567', 'ORDER-1', 150000, 'jazzcash'))->toBeFalse();

    Http::assertNothingSent();
});

it('sends a Roman Urdu receipt by default and English on request', function (): void {
    waEnable();
    Http::fake(['graph.facebook.com/*' => Http::response([], 200)]);
    $client = app(WhatsAppClient::class);

    expect($client->sendReceipt('03001234567', 'ORDER-1', 150000, 'jazzcash'))->toBeTrue()
        ->and($client->sendReceipt('03001234567', 'ORDER-1', 150000, 'jazzcash', 'en'))->toBeTrue();

    Http::assertSent(fn ($request): bool => str_contains((string) $request['text']['body'], 'Payment mil gayi hai')
        && str_contains((string) $request['text']['body'], 'ORDER-1')
        && str_contains((string) $request['text']['body'], 'Rs 1,500.00'));
    Http::assertSent(fn ($request): bool => str_contains((string) $request['text']['body'], 'Payment received'));
});

it('uses the approved template for receipts when one is configured', function (): void {
    waEnable(['receipt_template' => 'payment_receipt', 'language' => 'en']);
    Http::fake(['graph.facebook.com/*' => Http::response([], 200)]);

    expect(app(WhatsAppClient::class)->sendReceipt('03001234567', 'ORDER-9', 50000, 'safepay'))->toBeTrue();

    Http::assertSent(function ($request): bool {
        $template = $request['template'];

        return $request['type'] === 'template'
            && $template['name'] === 'payment_receipt'
            && $template['language']['code'] === 'en_US'
            && $template['components'][0]['parameters'][0]['text'] === 'ORDER-9'
            && $template['components'][0]['parameters'][1]['text'] === 'Rs 500.00'
            && $template['components'][0]['parameters'][2]['text'] === 'safepay';
    });
});

it('sends a template message with body parameters', function (): void {
    waEnable();
    Http::fake(['graph.facebook.com/*' => Http::response([], 200)]);

    expect(app(WhatsAppClient::class)->sendTemplate('03001234567', 'order_update', 'ur', ['ORDER-2', 'shipped']))
        ->toBeTrue();

    Http::assertSent(fn ($request): bool => $request['template']['name'] === 'order_update'
        && $request['template']['language']['code'] === 'ur'
        && $request['template']['components'][0]['parameters'][1]['text'] === 'shipped');
});

// ------------------------------------------------------- manager + hooks

it('manager sends a receipt for a paid result and refuses an unpaid one', function (): void {
    waEnable();
    Http::fake(['graph.facebook.com/*' => Http::response([], 200)]);

    expect(PakPay::sendWhatsAppReceipt(waPaidResult(), '03001234567'))->toBeTrue();

    $unpaid = new PaymentResult(success: false, state: PaymentState::FAILED, orderId: 'ORDER-2', amount: 100);
    expect(PakPay::sendWhatsAppReceipt($unpaid, '03001234567'))->toBeFalse();

    Http::assertSentCount(1);
});

it('manager creates a payment link and sends it on WhatsApp', function (): void {
    waEnable();
    PakPay::fake();
    Http::fake(['graph.facebook.com/*' => Http::response([], 200)]);

    $link = PakPay::sendWhatsAppPaymentLink(new PaymentRequest(
        amount: 50000,
        orderId: 'ORDER-LINK-1',
        customer: new Customer(mobile: '03001234567'),
    ), null, 'My Shop');

    expect($link['whatsapp_sent'])->toBeTrue()
        ->and($link['url'])->toContain('fake.pakpay.test/checkout/ORDER-LINK-1');

    Http::assertSent(fn ($request): bool => str_contains((string) $request['text']['body'], 'My Shop')
        && str_contains((string) $request['text']['body'], 'Rs 500.00')
        && str_contains((string) $request['text']['body'], $link['url']));
});

it('listener queues a receipt only when a mobile is known', function (): void {
    waEnable();
    Queue::fake();
    $listener = new SendWhatsAppReceipt();

    $listener->handle(new PaymentPaid(waPaidResult()));
    Queue::assertNothingPushed();

    $listener->handle(new PaymentPaid(waPaidResult(['meta' => ['customer_mobile' => '03001234567']])));
    Queue::assertPushed(SendWhatsAppReceiptJob::class, function ($job): bool {
        return $job->mobile === '923001234567'
            && $job->orderId === 'ORDER-1'
            && $job->amount === 150000
            && $job->gateway === 'jazzcash';
    });
});

it('provider registers the receipt listener only when WhatsApp is enabled', function (): void {
    waEnable();
    Event::fake();

    (new PakPayServiceProvider(app()))->boot();

    Event::assertListening(PaymentPaid::class, SendWhatsAppReceipt::class);
});

it('receipt job sends, retries on failure, and no-ops when disabled', function (): void {
    waEnable();
    // One fake with a sequence: a second Http::fake() would not replace
    // the first stub, so the failure response would never be served.
    Http::fake(['graph.facebook.com/*' => Http::sequence()
        ->push([], 200)
        ->push(['error' => ['code' => 131047]], 400)]);
    $job = new SendWhatsAppReceiptJob('03001234567', 'ORDER-1', 150000, 'jazzcash');

    expect($job->tries)->toBe(3)->and($job->backoff)->toBe([10, 60, 300]);
    $job->handle(app(WhatsAppClient::class));
    Http::assertSentCount(1);

    expect(fn () => $job->handle(app(WhatsAppClient::class)))
        ->toThrow(RuntimeException::class);

    config(['pakpay.whatsapp.enabled' => false]);
    $job->handle(app(WhatsAppClient::class)); // no throw, no send
    Http::assertSentCount(2);
});

// ------------------------------------------------------------------ bot

it('bot webhook is not registered while the bot is disabled', function (): void {
    waEnable(); // sending on, bot off: no route at all

    $this->get('/pakpay/whatsapp/webhook?hub.mode=subscribe&hub.verify_token=dummy-verify-token&hub.challenge=x')
        ->assertNotFound();
    $this->postJson('/pakpay/whatsapp/webhook', [])->assertNotFound();
});

it('bot GET verification echoes the challenge only for the right token', function (): void {
    waEnableBot();

    $ok = $this->get('/pakpay/whatsapp/webhook?hub.mode=subscribe&hub.verify_token=dummy-verify-token&hub.challenge=abc123');
    $ok->assertOk();
    expect($ok->getContent())->toBe('abc123');

    $this->get('/pakpay/whatsapp/webhook?hub.mode=subscribe&hub.verify_token=wrong&hub.challenge=abc123')
        ->assertForbidden();
    $this->get('/pakpay/whatsapp/webhook?hub.mode=unsubscribe&hub.verify_token=dummy-verify-token&hub.challenge=abc123')
        ->assertForbidden();
});

it('bot rejects a POST with a bad signature', function (): void {
    waEnableBot();
    Http::fake();
    $json = waPayload('help');

    $this->call('POST', '/pakpay/whatsapp/webhook', [], [], [], waSignedServer($json, 'wrong-secret'), $json)
        ->assertForbidden();

    Http::assertNothingSent();
});

it('bot rejects a POST when no app secret is configured', function (): void {
    waEnableBot(['app_secret' => null]);
    Http::fake();
    $json = waPayload('help');

    $this->call('POST', '/pakpay/whatsapp/webhook', [], [], [], waSignedServer($json), $json)
        ->assertForbidden();

    Http::assertNothingSent();
});

it('bot replies to help and to unknown commands with the menu', function (): void {
    waEnableBot();
    Http::fake(['graph.facebook.com/*' => Http::response([], 200)]);

    $json = waPayload('help', 'wamid.help');
    $this->call('POST', '/pakpay/whatsapp/webhook', [], [], [], waSignedServer($json), $json)->assertOk();

    $json = waPayload('salam bhai', 'wamid.unknown');
    $this->call('POST', '/pakpay/whatsapp/webhook', [], [], [], waSignedServer($json), $json)->assertOk();

    Http::assertSentCount(2);
    Http::assertSent(fn ($request): bool => $request['to'] === '923001234567'
        && str_contains((string) $request['text']['body'], 'pay <amount>'));
});

it('bot pay command creates a payment link and enforces amount bounds', function (): void {
    waEnableBot();
    PakPay::fake();
    Http::fake(['graph.facebook.com/*' => Http::response([], 200)]);

    $json = waPayload('pay 500', 'wamid.pay');
    $this->call('POST', '/pakpay/whatsapp/webhook', [], [], [], waSignedServer($json), $json)->assertOk();
    Http::assertSent(fn ($request): bool => str_contains((string) $request['text']['body'], 'Rs 500.00')
        && str_contains((string) $request['text']['body'], 'fake.pakpay.test/checkout/WA-'));

    $json = waPayload('pay 0', 'wamid.pay0');
    $this->call('POST', '/pakpay/whatsapp/webhook', [], [], [], waSignedServer($json), $json)->assertOk();

    $json = waPayload('pay 99999999', 'wamid.paybig');
    $this->call('POST', '/pakpay/whatsapp/webhook', [], [], [], waSignedServer($json), $json)->assertOk();

    Http::assertSentCount(3);
    Http::assertSent(fn ($request): bool => str_contains((string) $request['text']['body'], 'ke darmiyan hona chahiye'));
});

it('bot status command replies with the gateway state', function (): void {
    waEnableBot();
    PakPay::fake();
    Http::fake(['graph.facebook.com/*' => Http::response([], 200)]);

    $json = waPayload('status TXN123', 'wamid.status');
    $this->call('POST', '/pakpay/whatsapp/webhook', [], [], [], waSignedServer($json), $json)->assertOk();

    Http::assertSent(fn ($request): bool => str_contains((string) $request['text']['body'], 'TXN123')
        && str_contains((string) $request['text']['body'], PaymentState::PAID));
});

it('bot ignores duplicate deliveries of the same message', function (): void {
    waEnableBot();
    Http::fake(['graph.facebook.com/*' => Http::response([], 200)]);
    $json = waPayload('help', 'wamid.dupe');

    $this->call('POST', '/pakpay/whatsapp/webhook', [], [], [], waSignedServer($json), $json)->assertOk();
    $this->call('POST', '/pakpay/whatsapp/webhook', [], [], [], waSignedServer($json), $json)->assertOk();

    Http::assertSentCount(1);
});
