# PakPay

![PakPay v2.6.2 — Pakistani payment gateways for Laravel](preview-v2.6.1.svg)

**Latest release:** [v2.6.2](https://github.com/imabbas8/pak-pay/releases/tag/v2.6.2) · **GitHub:** [github.com/imabbas8/pak-pay](https://github.com/imabbas8/pak-pay) · **Install:** `composer require pak-pay/pak-pay`

[![Packagist Version](https://img.shields.io/packagist/v/pak-pay/pak-pay)](https://packagist.org/packages/pak-pay/pak-pay)
[![Packagist Downloads](https://img.shields.io/packagist/dt/pak-pay/pak-pay)](https://packagist.org/packages/pak-pay/pak-pay)
[![CI](https://github.com/imabbas8/pak-pay/actions/workflows/tests.yml/badge.svg)](https://github.com/imabbas8/pak-pay/actions/workflows/tests.yml)
[![Developer](https://img.shields.io/badge/developer-Abbas%20Aslam-blue)](https://github.com/imabbas8)
[![PHP](https://img.shields.io/badge/PHP-8.0%20--%208.4-777BB4?logo=php&logoColor=white)](#requirements)
[![Laravel](https://img.shields.io/badge/Laravel-8%20--%2013-FF2D20?logo=laravel&logoColor=white)](#requirements)
[![Tests](https://img.shields.io/badge/tests-CI-success)](#testing)
[![License](https://img.shields.io/badge/license-MIT-green)](#license)

A single, unified Laravel API for accepting payments through Pakistani payment gateways.
**JazzCash, EasyPaisa, Safepay, NayaPay and PayFast are implemented; Raast is on the roadmap**
(a scaffolded driver that throws `UnsupportedFlowException`, never a fake result).

Built and maintained by **[Abbas Aslam](https://github.com/imabbas8)** at **Debug Flow**.

```php
PakPay::gateway('jazzcash')->checkout($request);   // hosted redirect
PakPay::gateway('jazzcash')->charge($request);     // direct wallet
PakPay::gateway('jazzcash')->verifyCallback($req); // signed callback
```

One contract for every gateway. Every driver verifies its own callback signature with a constant-time comparison (`hash_equals`) and refuses to fake flows it does not support.

> **Status:** **JazzCash**, **EasyPaisa**, **Safepay**, **NayaPay**, **PayFast** implemented. **Raast** is scaffolded (resolves and throws `UnsupportedFlowException` until an aggregator API is available).

## What's new in v2.6.2

- **Installers get the new code:** the durable signed payment links, callback
  simulator, fraud/velocity guard, fake testing and the deep security fixes
  that shipped on `main` after v2.6.1 are now in a stable release, so
  `composer require pak-pay/pak-pay` installs all of it.
- **`php artisan pakpay:doctor --json`** — the same config checks as
  machine-readable JSON (`ok`, `problems`, `mode`, `default_gateway`,
  `checks[]`) for CI and scripts. Exit code still tells the truth.
- **DTO `fromArray()` everywhere:** `PaymentResult::fromArray()`,
  `PaymentStatus::fromArray()` and `RefundResult::fromArray()` rebuild a DTO
  from its `toArray()` array (queue payload, stored payment log) with the
  same validation as the constructor. `PaymentRequest`/`Customer` already had it.
- **Capability aliases:** `supports('verify_callback')` and
  `supports('smart_button')` now work alongside the canonical
  `verifyCallback`/`smartButton` names. Nothing renamed, nothing breaking.
  The fake now also reports Safepay's `smartButton`, matching the real driver.
- **Test toolchain:** the unused `pestphp/pest-plugin-laravel` dev dependency
  is removed, so the Laravel 13 test setup no longer needs the remove-plugin
  workaround.

## What's new in v2.6.1

- **Security fix:** PayFast callbacks are confirmed through the authenticated
  status API before a state is reported, so a forged callback cannot mark an
  order paid. Thanks to Ahsan Ali for finding this.
- **PayFast token retry:** the access-token call now retries after a
  timeout (same retry settings as the status call), so one slow token
  response no longer fails a status check or refund outright.
- **Refund reconciliation:** refunds check gateway status first — a missing
  IPN no longer blocks a legitimate refund, and duplicate or wrong refunds
  are refused before the gateway call.
- **Production audit fixes:** stricter replay protection and amount checks,
  safer test mode, better `pakpay:doctor` checks, and docs that match the code.
- **Optional WhatsApp (off by default):** payment receipts, payment links and
  a small command bot (`help` / `pay <amount>` / `status <id>`) through the
  official WhatsApp Cloud API. See
  [WhatsApp receipts, payment links and bot](#whatsapp-receipts-payment-links-and-bot-optional).
- **Durable signed payment links:** `PakPay::createPaymentLink()` creates an
  encrypted link with expiry and revoke; checkout starts at click time, so a
  WhatsApp/email link opened hours later still works.
- **Callback simulator:** `PakPay::simulateCallback()` builds correctly signed
  JazzCash/EasyPaisa/NayaPay/Safepay callbacks for local handler testing.
- **Optional fraud/velocity guard (off by default):** per-mobile/per-order
  hourly caps, amount ceiling and blocked mobiles (`PAKPAY_FRAUD_*`).
- **Money-safety audit fixes:** order/amount/currency match before
  `PaymentPaid`/WhatsApp receipt, cumulative refund cap with atomic ledger,
  `pakpay:reconcile` for missed IPNs, unknown gateway codes stay unknown,
  optional database idempotency store, and Safepay token kept out of the
  handed-out URL.
- **Deep security fixes:** a forged PayFast callback cannot burn the genuine
  paid IPN, confirmed-paid requires basket+amount proof, negative amounts and
  cross-merchant callbacks are refused, secrets stay out of logs, and the
  WhatsApp bot no longer discloses status amounts.
- Full history: [CHANGELOG.md](CHANGELOG.md).

## Table of contents

1. [What is PakPay? (simple words)](#what-is-pakpay-simple-words) 👈 **start here**
2. [How it works](#how-it-works)
3. [Requirements](#requirements)
4. [Install](#install)
5. [Configuration](#configuration) · [all env settings](#all-environment-settings-at-a-glance)
6. [Usage](#usage) — [⚠️ imports first](#read-this-first--you-must-import-the-classes-) · [full controller example](#complete-copy-paste-example-controller--routes)
7. [Class & variable reference](#class--variable-reference) — every class, every variable
8. [Gateway capability matrix](#gateway-capability-matrix)
9. [Security model](#security-model)
10. [Developer questions (FAQ)](#developer-questions-faq) — webhook signatures, duplicate IPN, refunds/void, replay, Laravel 8
11. [Troubleshooting (common errors)](#troubleshooting-common-errors)
12. [Testing](#testing)
13. [Developer](#developer) · [Company](#company) · [Contributing](#contributing) · [License](#license)
14. [Growth features (v2.6.0)](#growth-features-v260) · [WhatsApp receipts, payment links and bot](#whatsapp-receipts-payment-links-and-bot-optional) · [Changelog](CHANGELOG.md)

> **New here?** Read **[What is PakPay?](#what-is-pakpay-simple-words)** below, then
> copy the **[full controller example](#complete-copy-paste-example-controller--routes)** — that's all you need to take your first payment.

## What is PakPay? (simple words)

Imagine you have an online shop. A customer wants to **pay you money**. In Pakistan
people pay with **JazzCash, EasyPaisa, Safepay, NayaPay**, and others. Each one
works differently and is hard to set up.

**PakPay is your helper.** You learn **one** simple way, and PakPay talks to all
those payment apps for you. 🙌

> Think of PakPay like a **cashier** at a shop. You just say *"take 150 rupees from
> this customer"* — the cashier knows how to handle cash, card, or wallet. You
> don't need to learn each machine.

### A payment, told like a story 📖

1. 🛒 A customer clicks **"Pay"** on your website.
2. 🧾 Your app tells PakPay: *"Please collect **PKR 150** for order #1001."*
3. ➡️ PakPay sends the customer to **JazzCash / EasyPaisa** to pay.
4. ✅ The customer pays and comes **back** to your website.
5. 🔒 PakPay checks *"Is this payment real, or did someone fake it?"* and tells you
   **paid** or **not paid**. You then show *"Thank you!"* or *"Try again."*

That's the whole idea. PakPay does the hard, scary parts (signing, security,
talking to each gateway). You only write a few lines.

### The 3 baby steps 🍼

| Step | What you do | Where |
|:----:|-------------|-------|
| **1** | Install the package | `composer require pak-pay/pak-pay` |
| **2** | Put your secret keys (from the gateway) in your `.env` file | [Configuration](#configuration) |
| **3** | Write **2 tiny functions**: one to start the payment, one to receive the result | [Full example](#complete-copy-paste-example-controller--routes) |

The smallest possible payment looks like this 👇 (don't worry, the full example is below):

```php
// Step 3a — start the payment (send the customer to the gateway)
return PakPay::gateway('jazzcash')->checkout($request);

// Step 3b — when the customer comes back, check if they really paid
$result = PakPay::gateway('jazzcash')->verifyCallback($request);
if ($result->isPaid()) {
    // 🎉 money received — give the customer their order
}
```

**One golden rule for beginners:** at the very top of your PHP file you must add
the *import* lines (these tell PHP where PakPay lives). If you forget them you get
a *"Class not found"* error — see [imports first](#read-this-first--you-must-import-the-classes-).

```php
use PakPay\PakPay\Facades\PakPay;
use PakPay\PakPay\DTOs\PaymentRequest;
use PakPay\PakPay\DTOs\Customer;
```

Ready for the details? Keep reading 👇

## How it works

One facade → one manager → the gateway driver you pick. The driver signs the
outgoing payload and verifies the incoming callback signature.

```mermaid
flowchart LR
    A["Your Laravel app"] -->|"PakPay::gateway('jazzcash')"| B["PakPayManager"]
    B --> C["GatewayDriver<br/>(JazzCash / EasyPaisa / Safepay / NayaPay)"]
    C -->|"checkout() / charge()"| D["Payment Gateway"]
    D -->|"signed callback / webhook"| E["verifyCallback()<br/>hash_equals ✔"]
    E -->|"PaymentResult"| A
```

**Hosted checkout (redirect) sequence:**

```mermaid
sequenceDiagram
    participant U as Customer
    participant App as Your App
    participant PP as PakPay
    participant GW as Gateway
    App->>PP: checkout(PaymentRequest)
    PP-->>U: 302 → /pakpay/redirect/{token}
    U->>PP: GET redirect token (one-time)
    PP-->>U: auto-submitting POST form
    U->>GW: pay on hosted page
    GW-->>App: signed return / webhook
    App->>PP: verifyCallback(request)
    PP-->>App: PaymentResult (isPaid?)
```

> These diagrams render as images on GitHub. The badges at the top of this file
> are also live images (developer, company, PHP, Laravel, tests, license).

## Requirements

- PHP `^8.0` — runs on **every** PHP 8 line (8.0, 8.1, 8.2, 8.3, 8.4).
- Laravel `8` → `13` (`illuminate/*` `^8 || ^9 || ^10 || ^11 || ^12 || ^13`)

> The package source deliberately avoids PHP 8.1-only syntax (native `enum`,
> `readonly` properties) so it installs cleanly on PHP 8.0. See
> [Payment states](#payment-states) for how this affects `$result->state`.

## Install

```bash
composer require pak-pay/pak-pay
php artisan vendor:publish --tag="pakpay-config"
```

The service provider and `PakPay` facade are auto-discovered.

## Configuration

A single `mode` switch flips every gateway between sandbox and production:

```env
PAKPAY_MODE=sandbox        # or: production
PAKPAY_GATEWAY=jazzcash    # default gateway
```

Optional production settings:

```env
PAKPAY_ROUTE_PREFIX=pakpay              # URL prefix for the hosted-redirect route
PAKPAY_REDIRECT_TTL=10                  # minutes a stashed hosted-checkout payload stays valid
PAKPAY_IDEMPOTENCY_TTL=86400            # seconds a charge/refund claim is remembered (0 = off)
PAKPAY_CALLBACK_REPLAY_TTL=604800        # seconds a delivered callback signature is remembered (0 = off)
PAKPAY_CALLBACK_DUPLICATE_ACK=true      # duplicate IPN: acknowledge flagged duplicate (false = reject)
PAKPAY_HTTP_TIMEOUT=30                  # seconds before a gateway call times out
PAKPAY_HTTP_CONNECT_TIMEOUT=10          # seconds to establish the connection
PAKPAY_HTTP_RETRIES=2                   # retries for read-only status inquiries
JAZZCASH_HOSTED_SEND_PASSWORD=false     # keep pp_Password out of the browser form (default)
JAZZCASH_TXN_EXPIRY_MINUTES=60          # how long the customer has to pay
SAFEPAY_WEBHOOK_DEDUP_TTL=86400         # seconds a webhook signature is remembered (replay defence)
```

The redirect route's middleware is configurable via `config('pakpay.route.middleware')`
(default `['web']`).

### All environment settings at a glance

Copy the block you need into your app's `.env`. Only fill in the gateways you use.

| Setting | Default | What it does |
|---------|---------|--------------|
| `PAKPAY_MODE` | `sandbox` | Flips **every** gateway between `sandbox` and `production` endpoints. |
| `PAKPAY_GATEWAY` | `jazzcash` | Default gateway used when you call `PakPay::checkout()` without `gateway()`. |
| `PAKPAY_ROUTE_ENABLED` | `true` | Register the hosted-redirect route. |
| `PAKPAY_ROUTE_PREFIX` | `pakpay` | URL prefix for the hosted-redirect route (`/{prefix}/redirect/{token}`). |
| `PAKPAY_ROUTE_NAME` | `pakpay.redirect` | Name of the hosted-redirect route. |
| `PAKPAY_ROUTE_RATE_LIMIT` | `30` | Requests per minute per IP on the one-time redirect route. |
| `PAKPAY_LOGGING` | `false` | Opt-in redacted logging of charge/callback/refund results. |
| `PAKPAY_LOG_CHANNEL` | — | Log channel used when `PAKPAY_LOGGING` is on. |
| `PAKPAY_HTTP_TIMEOUT` | `30` | Seconds before a gateway call times out. |
| `PAKPAY_HTTP_CONNECT_TIMEOUT` | `10` | Seconds to establish the connection. |
| `PAKPAY_HTTP_RETRIES` | `2` | Retries for read-only status inquiries. |
| `PAKPAY_REDIRECT_TTL` | `10` | Minutes a signed hosted-checkout payload stays in the cache. The token is one-time regardless. |
| `PAKPAY_IDEMPOTENCY_TTL` | `86400` | Seconds a charge/refund idempotency claim is remembered; a repeat is refused. `0` disables. |
| `PAKPAY_CALLBACK_REPLAY_TTL` | `604800` (7 days) | Seconds a delivered callback signature is remembered. `0` disables. |
| `PAKPAY_CALLBACK_DUPLICATE_ACK` | `true` | Duplicate IPN/webhook returns a result flagged `duplicate` to acknowledge with 200; `false` rejects it with `SignatureVerificationException`. |
| **JazzCash** | | |
| `JAZZCASH_MERCHANT_ID` | — | Merchant ID (`pp_MerchantID`). |
| `JAZZCASH_PASSWORD` | — | Merchant password (`pp_Password`). |
| `JAZZCASH_INTEGRITY_SALT` | — | HMAC-SHA256 signing salt. |
| `JAZZCASH_RETURN_URL` | — | Where JazzCash posts the signed result. |
| `JAZZCASH_CURRENCY` | `PKR` | Transaction currency. |
| `JAZZCASH_LANGUAGE` | `EN` | Hosted form language. |
| `JAZZCASH_HOSTED_SEND_PASSWORD` | `false` | Secure default: `pp_Password` is **not** rendered into the browser form. Set `true` only if your Hosted Checkout requires it. |
| `JAZZCASH_TXN_EXPIRY_MINUTES` | `60` | How long the customer has to complete the payment (`pp_TxnExpiryDateTime`). |
| **EasyPaisa** | | |
| `EASYPAISA_STORE_ID` | — | Store ID from your onboarding pack. |
| `EASYPAISA_HASH_KEY` | — | 16-byte AES key used for `merchantHashedReq`. |
| `EASYPAISA_ACCOUNT_NUM` | — | Merchant account number. |
| `EASYPAISA_RETURN_URL` | — | Signed-return URL. |
| **Safepay** | | |
| `SAFEPAY_CLIENT_KEY` | — | Public key (safe for the browser / Smart Button). |
| `SAFEPAY_SECRET_KEY` | — | Secret API key (server-side only). |
| `SAFEPAY_WEBHOOK_SECRET` | — | Webhook signing secret. |
| `SAFEPAY_WEBHOOK_DEDUP_TTL` | `86400` | Seconds a delivered webhook signature is remembered, so a re-delivery is acknowledged flagged `duplicate`. |
| `SAFEPAY_RETURN_URL` | — | Success return URL. |
| `SAFEPAY_CANCEL_URL` | — | Cancel return URL. |
| `SAFEPAY_CURRENCY` | `PKR` | Transaction currency. |
| **NayaPay** | | |
| `NAYAPAY_MERCHANT_ID` | — | Merchant ID. |
| `NAYAPAY_API_KEY` | — | API key. |
| `NAYAPAY_HASH_KEY` | — | HMAC signing key. |
| `NAYAPAY_RETURN_URL` | — | Signed-return URL. |
| `NAYAPAY_CURRENCY` | `PKR` | Transaction currency. |
| **PayFast** | | Implemented — hosted checkout, status, refund, void, IPN verify. |
| `PAYFAST_MERCHANT_ID` | — | Merchant ID from onboarding. |
| `PAYFAST_MERCHANT_NAME` | — | Merchant name (part of the checkout signature). |
| `PAYFAST_SECURED_KEY` | — | Secured key (server-side only, never sent to the browser). |
| `PAYFAST_RETURN_URL` | — | Success return URL. |
| `PAYFAST_CANCEL_URL` | — | Cancel/failure return URL. |
| `PAYFAST_IPN_URL` | — | IPN (callback) URL. |
| `PAYFAST_CURRENCY` | `PKR` | Transaction currency. |
| `PAYFAST_CALLBACK_CONFIRM_STATUS` | `true` | Confirm callbacks through the authenticated status API before reporting a state (the callback signature does not authenticate the status code). |
| `PAYFAST_SANDBOX_API_URL` / `PAYFAST_SANDBOX_CHECKOUT_URL` | — | Sandbox base URLs from your merchant account. No default on purpose: sandbox must never silently point at the production host. |
| `PAYFAST_API_URL` / `PAYFAST_CHECKOUT_URL` | PayFast production host | Production base URLs. |
| **Raast** | — | Scaffolded — `RAAST_*` keys reserved, driver not implemented yet (aggregator only). |

### JazzCash

Credentials come from your JazzCash merchant portal (Integration → API keys).

```env
JAZZCASH_MERCHANT_ID=
JAZZCASH_PASSWORD=
JAZZCASH_INTEGRITY_SALT=
JAZZCASH_RETURN_URL=https://your-app.test/payments/jazzcash/return
```

### EasyPaisa

Credentials come from your EasyPaisa (Telenor Microfinance Bank) merchant onboarding pack.

```env
EASYPAISA_STORE_ID=
EASYPAISA_HASH_KEY=          # 16-byte AES key
EASYPAISA_ACCOUNT_NUM=
EASYPAISA_RETURN_URL=https://your-app.test/payments/easypaisa/return
```

### Safepay

Keys come from the Safepay dashboard (Developers → API keys; Webhooks for the signing secret).

```env
SAFEPAY_CLIENT_KEY=          # public key (safe for the browser / Smart Button)
SAFEPAY_SECRET_KEY=          # secret API key (server-side only)
SAFEPAY_WEBHOOK_SECRET=      # webhook signing secret
SAFEPAY_RETURN_URL=https://your-app.test/payments/safepay/return
SAFEPAY_CANCEL_URL=https://your-app.test/payments/safepay/cancel
```

### NayaPay

Credentials come from your NayaPay (Arc) merchant onboarding pack.

```env
NAYAPAY_MERCHANT_ID=
NAYAPAY_API_KEY=
NAYAPAY_HASH_KEY=
NAYAPAY_RETURN_URL=https://your-app.test/payments/nayapay/return
```

### PayFast

Credentials come from PayFast merchant onboarding (Merchant ID, Merchant
Name, Secured Key). Base URLs are issued with your account.

```env
PAYFAST_MERCHANT_ID=
PAYFAST_MERCHANT_NAME=
PAYFAST_SECURED_KEY=
PAYFAST_RETURN_URL=https://your-app.test/payments/payfast/return
PAYFAST_CANCEL_URL=https://your-app.test/payments/payfast/cancel
PAYFAST_IPN_URL=https://your-app.test/payments/payfast/ipn
PAYFAST_SANDBOX_API_URL=        # from your merchant account; no default
PAYFAST_SANDBOX_CHECKOUT_URL=   # sandbox must not point at the live host
```

### Raast

Roadmap only — Raast is reached through an aggregator; env keys exist but
the driver throws `UnsupportedFlowException` rather than faking a result.

## Usage

Amounts are always integers in **paisa** (1 PKR = 100).

### Read this first — you MUST import the classes ⚠️

PakPay's classes live in the `PakPay\PakPay\...` namespace. In **every** file
where you write `PaymentRequest`, `Customer`, or `PakPay`, you must add the
matching `use` line at the top of the file (right under `namespace App\Http\...`).

If you forget, PHP looks for the class in **your** namespace and you get:

```
Class "App\Http\Controllers\PaymentRequest" not found
```

That is **not** a bug — it just means the `use` import is missing. Fix = add:

```php
use PakPay\PakPay\Facades\PakPay;
use PakPay\PakPay\DTOs\PaymentRequest;
use PakPay\PakPay\DTOs\Customer;
```

### Complete copy-paste example (controller + routes)

A full, working controller. Copy it as-is, then change the gateway/credentials.

```php
<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use PakPay\PakPay\Facades\PakPay;          // the facade
use PakPay\PakPay\DTOs\PaymentRequest;     // the payment you build
use PakPay\PakPay\DTOs\Customer;           // the paying customer
use PakPay\PakPay\Exceptions\PakPayException;

class CheckoutController extends Controller
{
    // 1) Start a payment → send the customer to the gateway's hosted page.
    public function pay()
    {
        $request = new PaymentRequest(
            amount: 150_00,            // PKR 150.00 (always in paisa)
            orderId: 'ORDER-' . uniqid(),
            description: 'Order payment',
        );

        return PakPay::gateway('jazzcash')->checkout($request); // returns a redirect
    }

    // 2) The gateway sends the customer back here (set this as your RETURN_URL).
    public function callback(Request $request)
    {
        try {
            // Verifies the signature first; throws if tampered/unsigned.
            $result = PakPay::gateway('jazzcash')->verifyCallback($request);
        } catch (PakPayException $e) {
            return redirect('/payment-failed')->withErrors($e->getMessage());
        }

        // A valid signature is not enough: the callback must pay THIS order,
        // for exactly this amount, before anything is fulfilled.
        $order = Order::where('reference', $result->orderId)->firstOrFail();
        $result->assertMatches($order->reference, $order->amount_in_paisa);

        if ($result->isPaid() && $order->isUnpaid()) {
            // Mark paid once (idempotent). Store $result->transactionId.
            $order->markPaid($result->transactionId);
            return redirect('/thank-you');
        }

        return redirect('/payment-failed');
    }
}
```

Routes (`routes/web.php`):

```php
use App\Http\Controllers\CheckoutController;

Route::get('/pay', [CheckoutController::class, 'pay']);
Route::post('/payments/jazzcash/return', [CheckoutController::class, 'callback']);
```

> The return route must match your `JAZZCASH_RETURN_URL` in `.env`.
>
> ⚠️ **CSRF:** the gateway POSTs back without your CSRF token, so a plain
> `web` route answers `419 Page Expired`. Exempt the return route from CSRF
> verification — Laravel 11+: `->validateCsrfTokens(except: ['payments/*/return'])`
> in `bootstrap/app.php`; Laravel 10 and below: add `'payments/*/return'` to
> the `$except` array in `app/Http/Middleware/VerifyCsrfToken.php`. This is
> safe because `verifyCallback()` verifies the gateway signature instead.

### Hosted checkout (redirect)

```php
use PakPay\PakPay\Facades\PakPay;
use PakPay\PakPay\DTOs\PaymentRequest;

$request = new PaymentRequest(
    amount: 150_00,            // PKR 150.00
    orderId: 'ORDER-1001',
    description: 'Order #1001',
);

return PakPay::gateway('jazzcash')->checkout($request);
// 302 → /pakpay/redirect/{token} → auto-submitting POST form → gateway
```

### Direct wallet charge (JazzCash Mobile Wallet)

```php
use PakPay\PakPay\DTOs\Customer;

$request = new PaymentRequest(
    amount: 150_00,
    orderId: 'ORDER-1002',
    customer: new Customer(
        mobile: '03001234567',
        cnicLast6: '123456',   // last 6 digits of CNIC (pp_CNIC)
    ),
);

$result = PakPay::gateway('jazzcash')->charge($request);

if ($result->isPaid()) {
    // $result->transactionId, $result->amount, $result->raw
}
```

### Verifying a callback / return

```php
use Illuminate\Http\Request;

Route::post('/payments/jazzcash/return', function (Request $request) {
    // Throws SignatureVerificationException on a tampered / unsigned payload.
    $result = PakPay::gateway('jazzcash')->verifyCallback($request);

    return $result->isPaid()
        ? redirect('/thank-you')
        : redirect('/payment-failed');
});
```

### Status & refund

```php
$status = PakPay::gateway('jazzcash')->status('T20260101120000ABCDEF');
$refund = PakPay::gateway('jazzcash')->refund('T20260101120000ABCDEF', 50_00);
```

A refund first reconciles against the gateway's own `status()`: if the
IPN never arrived but the gateway confirms the transaction paid, the
refund proceeds; if the gateway reports anything else (pending, failed,
unknown, already refunded), reports no captured amount to check against,
or the refund exceeds the captured amount, it is refused before any
money-moving call. Multi-merchant profiles must
carry their own credentials — profile secrets are never inherited from
the base merchant — and idempotency/callback-replay guards are isolated
per merchant, so two shops may reuse the same order/transaction ids.

### Duplicate protection (idempotency)

A double-click, a retried job or a refreshed page must never charge or
refund twice. Every charge, refund and hosted checkout claims an
idempotency key — `PaymentRequest(idempotencyKey: 'attempt-1')`, or the
order id when no key is given — and a repeat inside the window throws
`DuplicatePaymentException` before reaching the gateway. A definitive
decline releases the claim, so a failed payment can be retried.

For a second partial refund of the same amount, give it its own key:
`PakPay::gateway('jazzcash')->refund($txnId, 50_00, 'refund-2')`.
Guard the total with
`PakPay::assertPartialRefundAllowed($paidAmount, $alreadyRefunded, $amount)`
so partial refunds never exceed what was captured.

The cache claim is a guard, not a guarantee (a flushed cache forgets it):
keep a unique constraint on the order in your own database as the durable
protection, and reconcile an unknown outcome with `status()` instead of
retrying blindly.

### Payment states

Every gateway's own status codes are normalised into one vocabulary exposed on
`$result->state` and `$status->state`. To keep the package running on PHP 8.0,
these are **plain lowercase strings** held as constants on `PakPay\PakPay\Enums\PaymentState`
(not a native `enum`):

```php
use PakPay\PakPay\Enums\PaymentState;

$result = PakPay::gateway('jazzcash')->verifyCallback($request);

// Compare directly with === (the constant is just the string 'paid'):
if ($result->state === PaymentState::PAID) { /* ... */ }

// Or use the convenience helpers:
$result->isPaid();                              // success && state === PAID
PaymentState::isSuccessful($result->state);     // true only for PAID
PaymentState::isFinal($result->state);          // PAID | FAILED | CANCELLED | REFUNDED
```

| Constant | Value | Meaning |
|----------|-------|---------|
| `PaymentState::PENDING`    | `pending`    | Created, no money moved yet |
| `PaymentState::PROCESSING` | `processing` | Redirected / OTP issued, awaiting completion |
| `PaymentState::PAID`       | `paid`       | Funds captured |
| `PaymentState::FAILED`     | `failed`     | Declined or abandoned |
| `PaymentState::CANCELLED`  | `cancelled`  | Cancelled before completion |
| `PaymentState::REFUNDED`   | `refunded`   | Funds returned |
| `PaymentState::UNKNOWN`    | `unknown`    | Gateway state PakPay could not map |

### EasyPaisa

```php
PakPay::gateway('easypaisa')->checkout($request);   // hosted redirect
PakPay::gateway('easypaisa')->charge($request);     // Mobile Account (OTP) — returns PROCESSING, not paid
PakPay::gateway('easypaisa')->verifyCallback($req); // signed return
```

### Safepay

```php
// Hosted Advanced Checkout (obtains a passport token + inits an order).
return PakPay::gateway('safepay')->checkout($request);

// Or hand the tracker to the drop-in Smart Payment Button (JS) on the frontend:
$data = PakPay::gateway('safepay')->smartButtonData($request);
// $data = ['environment', 'clientKey', 'tracker', 'orderId', 'amount', 'currency']

// Webhook (raw body + X-SFPY-Signature header verified with hash_equals):
$result = PakPay::gateway('safepay')->verifyCallback($request);
```

Safepay does not accept raw card data on your server, so `charge()` throws
`UnsupportedFlowException`. The passport token is cached (~55 min) and
regenerated automatically on a `401`.

### NayaPay

```php
return PakPay::gateway('nayapay')->checkout($request);   // hosted redirect (embed)
$result = PakPay::gateway('nayapay')->verifyCallback($request); // signed return
```

NayaPay's direct card API needs PCI compliance and is intentionally not built —
`charge()` throws `UnsupportedFlowException`.

If a gateway does not support a flow, a `UnsupportedFlowException` is thrown — the
package never fakes a result (e.g. EasyPaisa `refund()`, Safepay `charge()`).

## Class & variable reference

Every public class, what each variable means, **where** you use it and **how**.
All DTO properties are public, so you read them directly (`$result->state`).

### File-by-file map — which variable lives in which file

A quick "where is everything" table. Each **file** holds some **variables**, and
you use them in the listed place. (Detailed tables for each one follow below.)

| File | Variables it defines | Where you use them |
|------|----------------------|--------------------|
| `src/DTOs/PaymentRequest.php` | `amount`, `orderId`, `currency`, `description`, `customer`, `returnUrl`, `meta` | You **build** this and pass it to `checkout()` / `charge()`. |
| `src/DTOs/Customer.php` | `name`, `email`, `mobile`, `cnicLast6` | You **build** this and put it inside `PaymentRequest->customer` (needed for `charge()`). |
| `src/DTOs/PaymentResult.php` | `success`, `state`, `transactionId`, `orderId`, `amount`, `gatewayCode`, `message`, `raw` | You **read** these from what `charge()` / `verifyCallback()` returns. |
| `src/DTOs/PaymentStatus.php` | `state`, `transactionId`, `amount`, `gatewayCode`, `message`, `raw` | You **read** these from what `status()` returns. |
| `src/DTOs/RefundResult.php` | `success`, `transactionId`, `refundId`, `amount`, `gatewayCode`, `message`, `raw` | You **read** these from what `refund()` returns. |
| `src/Enums/PaymentState.php` | `PENDING`, `PROCESSING`, `PAID`, `FAILED`, `CANCELLED`, `REFUNDED`, `UNKNOWN` | You **compare** `$result->state === PaymentState::PAID`. |
| `src/Facades/PakPay.php` | the `PakPay` facade | Entry point: `PakPay::gateway('jazzcash')->...`. |
| `src/PakPayManager.php` | `gateway($name)` resolver | `PakPay::gateway('easypaisa')` picks the driver. |
| `src/Drivers/AbstractGatewayDriver.php` | `config`, `mode` + the shared `endpoint()`, `signableString()`, `hmac()`, `decode()`, `hostedRedirect()` helpers | Only when **writing a driver** — every gateway extends this. |
| `src/Support/AutoSubmitForm.php` | `render($action, $fields, $label)` | Renders the self-submitting POST form (used by the redirect route and `JazzCashDriver::checkoutForm()`). |
| `config/pakpay.php` | `default`, `mode`, `route.prefix`, `route.middleware`, `redirect_ttl`, `gateways.*` | You **set** these via `.env` (see [env settings](#all-environment-settings-at-a-glance)). |

### Config/env variable — which gateway file reads it

When you fill a key in `.env`, this is the **driver file** that actually uses it:

| `.env` key | Config path | Read by (driver file) |
|------------|-------------|------------------------|
| `JAZZCASH_MERCHANT_ID`, `JAZZCASH_PASSWORD`, `JAZZCASH_INTEGRITY_SALT`, `JAZZCASH_RETURN_URL`, `JAZZCASH_CURRENCY`, `JAZZCASH_LANGUAGE`, `JAZZCASH_HOSTED_SEND_PASSWORD` | `pakpay.gateways.jazzcash.*` | `src/Drivers/JazzCashDriver.php` |
| `EASYPAISA_STORE_ID`, `EASYPAISA_HASH_KEY`, `EASYPAISA_ACCOUNT_NUM`, `EASYPAISA_RETURN_URL` | `pakpay.gateways.easypaisa.*` | `src/Drivers/EasyPaisaDriver.php` |
| `SAFEPAY_CLIENT_KEY`, `SAFEPAY_SECRET_KEY`, `SAFEPAY_WEBHOOK_SECRET`, `SAFEPAY_RETURN_URL`, `SAFEPAY_CANCEL_URL`, `SAFEPAY_CURRENCY` | `pakpay.gateways.safepay.*` | `src/Drivers/SafepayDriver.php` |
| `NAYAPAY_MERCHANT_ID`, `NAYAPAY_API_KEY`, `NAYAPAY_HASH_KEY`, `NAYAPAY_RETURN_URL`, `NAYAPAY_CURRENCY` | `pakpay.gateways.nayapay.*` | `src/Drivers/NayaPayDriver.php` |
| `PAYFAST_*` | `pakpay.gateways.payfast.*` | `src/Drivers/PayFastDriver.php` (implemented) |
| `RAAST_*` | `pakpay.gateways.raast.*` | `src/Drivers/RaastDriver.php` (scaffold) |
| `PAKPAY_MODE`, `PAKPAY_GATEWAY`, `PAKPAY_ROUTE_PREFIX` | `pakpay.mode`, `pakpay.default`, `pakpay.route.prefix` | `src/PakPayManager.php`, `src/PakPayServiceProvider.php` |

### `PaymentRequest` — what you build and pass in

`PakPay\PakPay\DTOs\PaymentRequest` — describes the payment you want to collect.
Pass it to `checkout()` and `charge()`.

| Variable | Type | Required | Default | Where/how to use |
|----------|------|:--------:|---------|------------------|
| `amount` | `int` | ✅ | — | Amount in **paisa** (1 PKR = 100). `150_00` = PKR 150. Must be > 0 or it throws `InvalidArgumentException`. |
| `orderId` | `string` | ✅ | — | Your unique order/reference id. Must not be empty. Echoed back in `$result->orderId`. |
| `currency` | `string` | ❌ | `'PKR'` | ISO currency code. Pakistani gateways use `PKR`. |
| `description` | `?string` | ❌ | `null` | Shown to the customer on the hosted page. |
| `customer` | `?Customer` | ❌ | `null` | A `Customer` object — **required for `charge()`** (wallet needs a mobile). |
| `returnUrl` | `?string` | ❌ | `null` | Per-request override of the gateway's configured return URL. |
| `meta` | `array` | ❌ | `[]` | Arbitrary data echoed back where the gateway supports it. |

```php
use PakPay\PakPay\DTOs\PaymentRequest;

$request = new PaymentRequest(
    amount: 150_00,          // PKR 150.00
    orderId: 'ORDER-1001',
    description: 'Order #1001',
);

$request->amountAsDecimal();                 // "150.00" (paisa → major-unit string)
PaymentRequest::fromArray(['amount' => 15000, 'order_id' => 'ORDER-1']); // from an array
```

### `Customer` — who is paying

`PakPay\PakPay\DTOs\Customer`. Attach it to a `PaymentRequest`. No card data is
ever stored here.

| Variable | Type | Where/how to use |
|----------|------|------------------|
| `name` | `?string` | Customer full name (optional). |
| `email` | `?string` | Customer email (optional; some gateways email a receipt). |
| `mobile` | `?string` | MSISDN, e.g. `03001234567`. **Required for JazzCash/EasyPaisa wallet `charge()`.** |
| `cnicLast6` | `?string` | Last 6 digits of CNIC — required by some wallet APIs (JazzCash `pp_CNIC`). |

```php
use PakPay\PakPay\DTOs\Customer;

$customer = new Customer(mobile: '03001234567', cnicLast6: '123456');
Customer::fromArray(['mobile' => '03001234567', 'cnic_last6' => '123456']);
```

### `PaymentResult` — what `charge()` and `verifyCallback()` return

`PakPay\PakPay\DTOs\PaymentResult`.

| Variable | Type | Where/how to use |
|----------|------|------------------|
| `success` | `bool` | `true` **only** when funds were captured (state `paid`). An issued OTP is `processing` with `success=false`. |
| `state` | `string` | Normalised state — a `PaymentState::*` constant (e.g. `'paid'`). |
| `transactionId` | `?string` | Gateway transaction id (store this for `status()` / `refund()`). |
| `orderId` | `?string` | Your order id, echoed back. |
| `amount` | `?int` | Captured amount in paisa, if reported. |
| `gatewayCode` | `?string` | Raw gateway response code. |
| `message` | `?string` | Human-readable gateway message. |
| `raw` | `array` | The **full** raw gateway payload — log this for auditing/disputes. |
| `isPaid()` | `bool` (method) | `true` only when `success && state === PaymentState::PAID`. Use this for your branch. |

```php
$result = PakPay::gateway('jazzcash')->charge($request);

if ($result->isPaid()) {
    Order::find($result->orderId)?->markPaid($result->transactionId);
} else {
    Log::warning('Payment failed', $result->raw);
}
```

### `PaymentStatus` — what `status()` returns

`PakPay\PakPay\DTOs\PaymentStatus`.

| Variable | Type | Where/how to use |
|----------|------|------------------|
| `state` | `string` | Normalised `PaymentState::*` constant. |
| `transactionId` | `string` | The transaction you queried. |
| `amount` | `?int` | Amount in paisa, if reported. |
| `gatewayCode` | `?string` | Raw gateway status code. |
| `message` | `?string` | Human-readable message. |
| `raw` | `array` | Full raw payload. |
| `isPaid()` | `bool` (method) | `true` if the queried transaction is in the PAID state. |

### `RefundResult` — what `refund()` returns

`PakPay\PakPay\DTOs\RefundResult`.

| Variable | Type | Where/how to use |
|----------|------|------------------|
| `success` | `bool` | Was the refund accepted? |
| `transactionId` | `string` | The original transaction that was refunded. |
| `refundId` | `?string` | Gateway refund reference, if issued. |
| `amount` | `?int` | Refunded amount in paisa. |
| `gatewayCode` | `?string` | Raw gateway code. |
| `message` | `?string` | Human-readable message. |
| `raw` | `array` | Full raw payload. |

### `PaymentState` — the normalised states

`PakPay\PakPay\Enums\PaymentState` — string constants (see [Payment states](#payment-states)
for the full table and helpers `isSuccessful()` / `isFinal()` / `all()`).

### `GatewayDriver` — the five methods every gateway exposes

You reach these via `PakPay::gateway('name')->method(...)`.

| Method | Returns | Where/how to use | Throws |
|--------|---------|------------------|--------|
| `checkout(PaymentRequest)` | `RedirectResponse` | `return` it from a controller to send the customer to the hosted page. | `UnsupportedFlowException`, `GatewayException` |
| `charge(PaymentRequest)` | `PaymentResult` | Direct wallet/OTP charge (needs `customer->mobile`). | `UnsupportedFlowException`, `GatewayException` |
| `verifyCallback(Request)` | `PaymentResult` | Call in your return/webhook route — verifies the signature first. | `SignatureVerificationException`, `GatewayException` |
| `status(string $txnId)` | `PaymentStatus` | Query a transaction's current state. | `UnsupportedFlowException`, `GatewayException` |
| `refund(string $txnId, int $amount)` | `RefundResult` | Refund (full/partial), `$amount` in paisa. | `UnsupportedFlowException`, `GatewayException` |

> Safepay also exposes `smartButtonData(PaymentRequest): array` for the drop-in JS button.

### Exceptions — what to catch

| Exception (`PakPay\PakPay\Exceptions\…`) | When it is thrown |
|------------------------------------------|-------------------|
| `PakPayException` | Base class — catch this to handle any PakPay error. |
| `SignatureVerificationException` | A callback/webhook signature is missing, wrong, or replayed. **Never trust the payload when this throws.** |
| `UnsupportedFlowException` | The gateway does not support that flow (e.g. Safepay `charge()`). |
| `GatewayException` | Config missing or the gateway returned an error. |

### Config keys (`config/pakpay.php`)

Set via `.env` — see [All environment settings](#all-environment-settings-at-a-glance)
for the env names. Read at runtime with `config('pakpay.<key>')`:

| Config key | Env | Use |
|------------|-----|-----|
| `pakpay.default` | `PAKPAY_GATEWAY` | Gateway used when you don't pass one to `gateway()`. |
| `pakpay.mode` | `PAKPAY_MODE` | `sandbox` or `production` — flips every gateway's endpoints. |
| `pakpay.route.enabled` | `PAKPAY_ROUTE_ENABLED` | Register the hosted-redirect route (default `true`). |
| `pakpay.route.prefix` | `PAKPAY_ROUTE_PREFIX` | URL prefix for the hosted-redirect route. |
| `pakpay.route.name` | `PAKPAY_ROUTE_NAME` | Name of the hosted-redirect route (default `pakpay.redirect`). |
| `pakpay.route.rate_limit` | `PAKPAY_ROUTE_RATE_LIMIT` | Requests per minute per IP on the redirect route. |
| `pakpay.logging.enabled` | `PAKPAY_LOGGING` | Opt-in redacted result logging. |
| `pakpay.logging.channel` | `PAKPAY_LOG_CHANNEL` | Log channel for package logging. |
| `pakpay.route.middleware` | — | Middleware array for that route (default `['web']`). |
| `pakpay.redirect_ttl` | `PAKPAY_REDIRECT_TTL` | Minutes a stashed hosted-checkout payload stays valid (default `10`). |
| `pakpay.gateways.<name>.*` | per-gateway `*` | Credentials + endpoints for each gateway. |

## Gateway capability matrix

| Gateway   | Hosted redirect | Direct charge        | PCI scope | Refund | Status | Webhook/return verify |
|-----------|:---------------:|----------------------|:---------:|:------:|:------:|:---------------------:|
| JazzCash  | ✅              | ✅ Mobile Wallet      | No        | ✅     | ✅     | ✅ HMAC-SHA256         |
| EasyPaisa | ✅              | ✅ Mobile Account/OTP | No        | ❌     | ✅     | ✅ HMAC-SHA256         |
| Safepay   | ✅              | ❌ (hosted/PCI)       | No        | ✅     | ✅     | ✅ HMAC-SHA512 webhook |
| NayaPay   | ✅              | ❌ (needs PCI)        | No        | ❌     | ✅     | ✅ HMAC-SHA256         |
| PayFast   | ✅              | ❌ (hosted)           | No        | ✅ (+ void) | ✅ | ✅ IPN signature      |
| Raast     | 🚧 scaffold     | 🚧                    | No        | 🚧     | 🚧     | 🚧                    |

No raw card data ever touches your server — only hosted-redirect and
gateway-tokenized flows are supported.

### Validation and network behaviour

Bad input fails before any gateway call, with a clear message: refund amount
must be positive, transaction id must not be empty, customer mobile is
normalised to `03XXXXXXXXX` (`+92...`/`92...` accepted) and checked, CNIC must
be exactly 6 digits, email must be valid, and the currency must be in the
supported list (`supported_currencies`, default `['PKR']`). Gateway names are
forgiving (`JazzCash`, `jazz-cash`, `Easy Paisa` all work), but a
`PAKPAY_MODE` typo fails loudly instead of silently using the sandbox, and
gateway/return URLs must be https (http only for localhost in sandbox).

Every gateway call has a timeout (`PAKPAY_HTTP_TIMEOUT`). A network failure
throws a `network_error` `GatewayException`: the outcome of a timed-out charge
is **unknown**, so reconcile with `status()` before retrying. An HTTP
401/500 is reported as a gateway error with its status code, never as a
failed payment. Read-only status inquiries retry with backoff and honour
`429 Retry-After`.

### Checkout session, capabilities, fake and doctor

`beginCheckout()` returns the redirect **and** the transaction id/tracker, so
you can store it against the order and reconcile with `status()` later:

```php
$session = PakPay::beginCheckout($request);
$order->update(['gateway_txn' => $session->transactionId]);
return $session->redirect;
```

Check what a gateway can do with `PakPay::gateway('easypaisa')->supports('refund')`
instead of catching exceptions. DTOs are immutable and JSON-serializable;
results carry `gateway` and `createdAt`. Validation errors are
`ValidationException` (part of the `PakPayException` family), and gateway
errors expose `gateway()`, `errorCode()` and `httpStatus()`.

Money never touches floats: `PaymentRequest::fromRupees('499.99', 'ORDER-1')`
is 49999 paisa. Per-request `cancelUrl` (Safepay) and `expiryMinutes`
(EasyPaisa) are supported.

For your app tests, `PakPay::fake()` swaps every gateway for an in-memory
fake that records calls. `php artisan pakpay:doctor` checks mode, keys,
return URLs, endpoints and cache in plain words. `PaymentPaid`,
`PaymentFailed` and `PaymentRefunded` events fire through the facade, and
opt-in logging (`PAKPAY_LOGGING=true`) redacts secrets and personal data.
`PakPay::callbackRoute('jazzcash', $handler)` registers a CSRF-exempt
callback route that hands your handler the verified result.

Order state guidance: keep orders `pending` until a verified callback or
`status()` says `paid`/`failed`; a duplicate callback for an already-paid
order should be acknowledged without fulfilling twice. Sandbox status per
gateway: JazzCash/EasyPaisa/Safepay/NayaPay/PayFast are implemented; Safepay and PayFast follow their public developer docs, the rest are **not yet sandbox-verified** — verify against your own sandbox account before going
live. Custom gateways: `PakPay::extend('mygateway', fn () => new MyDriver(...))`
with a driver implementing the `GatewayDriver` contract. Support policy:
PHP 8.0+ and Laravel 8-13 are tested in CI on every push.

Roman Urdu quick-start: pehle `composer require pak-pay/pak-pay`, phir
`.env` mein gateway ki keys aur `PAKPAY_MODE=sandbox` rakho,
`php artisan pakpay:doctor` chala kar check karo, phir
`PakPay::beginCheckout($request)` se customer ko gateway par bhejo aur
callback mein `$result->assertMatches($orderId, $amount)` ke baad hi order
paid karo.

### PayFast, multi-merchant, payment links

PayFast hosted checkout, status, refund and void are implemented from the
PayFast developer docs; the secured key stays server-side and IPN signatures
are verified with `hash_equals`. Multi-merchant: define
`gateways.jazzcash.profiles.shop2` overrides and call
`PakPay::gateway('jazzcash', profile: 'shop2')`; a per-gateway `mode`
overrides the global mode. `PakPay::paymentLink($request)` returns a
shareable checkout URL with its transaction id, `PakPay::void($txnId)`
voids where supported, and `PakPay::reconcile($results)` summarises
settlement counts, amounts, fees and net.

## Sandbox + demo (har gateway)

Demo keys se bina real paisay ke sab chalao:

```bash
php examples/demo-all-gateways.php   # JazzCash, EasyPaisa, Safepay, NayaPay, PayFast sign/verify + tamper reject
php examples/demo.php                # JazzCash security demo
vendor/bin/pest                      # poora test suite (demo keys, Http::fake)
php artisan pakpay:doctor            # apni config check karo
```

Sandbox setup har gateway ka:

| Gateway | Sandbox keys kahan se | Mode |
|---|---|---|
| JazzCash | sandbox.jazzcash.com.pk merchant portal: Merchant ID, Password, Integrity Salt | `PAKPAY_MODE=sandbox` |
| EasyPaisa | Telenor Microfinance merchant onboarding: Store ID, 16-byte Hash Key, Account No | `PAKPAY_MODE=sandbox` |
| Safepay | Dashboard Developers → API keys (test account `sandbox.api.getsafepay.com`), webhook secret | `PAKPAY_MODE=sandbox` |
| NayaPay | Arc merchant onboarding pack: Merchant ID, API Key, Hash Key | `PAKPAY_MODE=sandbox` |
| PayFast | Merchant onboarding: Merchant ID, Merchant Name, Secured Key, sandbox base URLs | `PAKPAY_MODE=sandbox` |

Har gateway ka demo flow ek jaisa hai: `beginCheckout()` se customer ko
bhejo, callback route par `verifyCallback()` + `assertMatches()` ke baad hi
order paid karo, shak ho to `status()` se confirm karo. Apni app ke tests
mein `PakPay::fake()` lagao — koi network nahi, koi real paisa nahi. Keys
kabhi chat, git ya browser mein mat rakho; sirf `.env` mein, server par.

## Har test kya check karta hai (test documentation)

Poora suite (test count har release ke sath badalta hai, current count CI dekho) — PHP 8.0–8.5, Laravel 8–13
matrix par CI mein chalta hai. Demo keys + `Http::fake()` use hote hain:
koi real paisa, koi live gateway call nahi.

| Test file | Kya check karta hai | Is se kya hota hai |
|---|---|---|
| `BatchOneMoneySafetyTest` | EasyPaisa OTP = processing (paid nahi), duplicate charge/refund/checkout refusal, callback replay reject, amount/order match, partial refund limit | Double charge aur jhooti "paid" kabhi nahi hoti |
| `BatchTwoValidationNetworkTest` | Mobile/email/CNIC/URL validation, currency check, gateway naam ki ghalti par clear error, mode typo, HTTP timeout/429/network error, array-field callback reject | Ghalat input gateway tak jata hi nahi; network fail = unknown, failed nahi |
| `BatchThreeApiDxTest` | Immutable DTO, float-free money, structured errors, beginCheckout tracker, supports(), fake(), events, redactor, doctor command | Developer experience aur security dono pakke |
| `BatchFourQualityTest` | Callback fuzz (tamper/malformed kabhi verify nahi), duplicate in-flight charge, Karachi timezone, redirect token one-time + prefetch | Attacker payload se order paid nahi kar sakta |
| `BatchFiveSixDemoTest` | PayFast demo checkout/status/refund/IPN tamper, multi-merchant profile, per-gateway mode, payment link, reconciliation | Naye features demo keys se chalte hain |
| `JazzCashDriverTest` / `EasyPaisaDriverTest` / `SafepayDriverTest` / `NayaPayDriverTest` | Har gateway ka checkout, charge, callback, status, refund flow | Har gateway ka asal flow kaam karta hai |
| `*SignatureTest` (Unit) | Har gateway ki signature known vector se match, tamper par alag | Signing algorithm sahi hai, badla payload pakra jata hai |
| `StateMappingTest` | Gateway codes sahi state mein badalte hain, non-JSON par HTTP status error | Pending/failed/paid kabhi mix nahi hote |
| `ManagerTest` / `CustomDriverTest` / `ScaffoldDriverTest` | Gateway resolve, custom driver extend(), Raast scaffold sach bolta hai | Galat gateway par clear error, jhoota result nahi |
| `RedirectRouteTest` / `RedirectTtlTest` | One-time redirect token, expiry 410, no-store headers | Credentials URL mein nahi jate, token dobara nahi chalta |
| `PaymentRequestTest` / `DtoSerialisationTest` / `PaymentStateTest` / `AutoSubmitFormTest` | DTO validation, toArray/fromArray, states, hosted form escaping | Amount paisa mein rehta hai, XSS form se nahi hota |

Test chalana: `vendor/bin/pest` — sab pass hon to samjho sign, verify,
duplicate protection, validation, network handling aur har gateway ka flow
theek chal raha hai. Apni app mein `PakPay::fake()` se bina network ke
apne checkout tests likho.

## Results — jo jo result aya (demo run, 21 Dec 2026)

Demo keys ke sath `php examples/demo-all-gateways.php` chalaya, ye result aya:

| Gateway | Result aya | Is se kya sabit hua |
|---|---|---|
| Money / Customer | Rs 499.99 = 49999 paisa, mobile `+923001234567` → `03001234567` | Amount float ke baghair paisa mein, number khud theek ho jata hai |
| Redactor | `pp_Password` → `[redacted]` | Log mein secret kabhi nahi jata |
| JazzCash | callback `paid=yes amount=49999`, tamper `rejected OK` | Sahi signature paid, badla amount reject |
| EasyPaisa | `merchantHashedReq` bana `8BFVY6zz...` | Hosted checkout ki AES signing chalti hai |
| Safepay | webhook `paid=yes tracker=track_demo` | SHA512 webhook verify hota hai |
| NayaPay | callback `paid=yes amount=49999` | Signed return verify hota hai |
| PayFast | IPN `paid=yes amount=49999 paisa` | IPN signature verify, amount paisa mein |
| Laravel 8 / PHP 8.0 | **174 passed** (pichla run, local reproduce karke fix kiya) | Purani Laravel par bhi sab chalta hai |
| Laravel 12 / PHP 8.3 | **174 passed** (pichla run) | Nayi Laravel par bhi sab chalta hai |

Matlab: har gateway ka sign/verify chal raha hai, tamper reject hota hai,
duplicate charge rukta hai, aur koi result fake nahi banta. Asal sandbox
verification har gateway ke apne sandbox account se hogi — keys sirf apni
machine ki `.env` mein rakho.

## Durable payment links, simulator, fraud guard

`paymentLink()` returns a short-lived (10-minute) redirect link. For a link
you share on WhatsApp/email and the customer may open hours later, use the
durable signed link — the payload is encrypted with your app key, carries an
expiry, can be revoked, and checkout only starts when clicked:

```php
$link = PakPay::createPaymentLink($request, 'jazzcash', expiryMinutes: 1440);
// ['url' => ..., 'token' => ..., 'expires_at' => ..., 'order_id' => ..., 'amount' => ...]
PakPay::revokePaymentLink($link['token']); // cancel before expiry
```

Test your callback handler locally without a gateway account — correctly
signed simulated callbacks (JazzCash, EasyPaisa, NayaPay, Safepay):

```php
$sim = PakPay::simulateCallback('jazzcash', orderId: 'ORDER-1', amount: 15000);
$result = PakPay::gateway('jazzcash')->verifyCallback(
    Request::create('/cb', 'POST', $sim['payload']));
```

Optional fraud/velocity guard (off by default, `PAKPAY_FRAUD_ENABLED=true`):
per-mobile and per-order hourly attempt caps, an amount ceiling, and a
blocked-mobile list (`config('pakpay.fraud')`). Attempts over a cap are
refused before any gateway call.

Events (`PaymentPaid`/`PaymentFailed`/`PaymentRefunded`), opt-in logging and
WhatsApp receipts fire on every path — facade, `PakPay::gateway('x')->...`,
profiles and `callbackRoute()`. Pass expected order/amount to
`verifyCallback($request, $orderId, $amountPaisa)` (or `callbackRoute`'s
`$expected`) so a paid callback for the wrong amount/order is refused
before the event fires; without expected values, check
`$result->matches($orderId, $amount)` yourself before fulfilling, and make
your order fulfilment idempotent — duplicate IPN deliveries are flagged
`$result->isDuplicate()`.

## Security model

- Outgoing payloads are signed (JazzCash: HMAC-SHA256 over sorted `pp_*` fields
  with the Integrity Salt; EasyPaisa: AES-128-ECB `merchantHashedReq`).
- Incoming callbacks are verified with `hash_equals` (constant-time) before any
  field is trusted; failure throws `SignatureVerificationException`.
- Hosted-redirect payloads are stashed behind a one-time token (TTL from
  `PAKPAY_REDIRECT_TTL`, default 10 min) and consumed once, so a redirect URL
  cannot be replayed. The rendered form is served `no-store`, `no-referrer` and
  `X-Frame-Options: DENY`.
- Callback signatures over form fields are computed over **`key=value` pairs**
  (EasyPaisa, NayaPay), not values alone, so field boundaries are unambiguous:
  values-only concatenation lets `{a:"x", b:"y&z"}` and `{a:"x&y", b:"z"}` hash
  identically.
- Every signed callback is **single-use**: JazzCash, EasyPaisa, NayaPay and
  PayFast returns are recorded by signature (like Safepay webhooks,
  `PAKPAY_CALLBACK_REPLAY_TTL`, default 7 days). A duplicate delivery returns a
  result flagged `duplicate` / `isDuplicate()` so you acknowledge it with 200
  **without fulfilling twice** (no paid/failed event fires again); set
  `PAKPAY_CALLBACK_DUPLICATE_ACK=false` for strict rejection instead.
- Charge, refund and hosted checkout are **idempotent**: a repeat with the
  same idempotency key (or order id) is refused with
  `DuplicatePaymentException` before it can move money twice
  (`PAKPAY_IDEMPOTENCY_TTL`). A definitive gateway decline releases the
  claim so the customer can retry. The cache guard is best-effort — the
  durable protection is a unique constraint on the order in your database.
- Safepay webhooks are replay-protected two ways: each valid signature is
  **single-use** (recorded with an atomic `Cache::add`; a re-delivery is
  acknowledged flagged `duplicate`, even when no timestamp header is sent),
  and a timestamp, when the gateway sends one, must fall inside a 5-minute
  freshness window (a stale timestamp is always rejected).
- For JazzCash hosted checkout the merchant password (`pp_Password`) is **not**
  rendered into the browser form by default. Only set
  `JAZZCASH_HOSTED_SEND_PASSWORD=true` if your integration genuinely requires it.

> ⚠️ **A valid signature proves the payload is authentic — not that the right
> amount was paid for the right order.** After `verifyCallback()` returns, you
> **must** reconcile against the order you stored before fulfilling:
>
> ```php
> $result = PakPay::gateway('jazzcash')->verifyCallback($request); // signature verified
>
> $order = Order::where('id', $result->orderId)->firstOrFail();
>
> // Reject a mismatched amount/currency/order, and only ever fulfil once.
> abort_if(! $result->success, 422, 'Payment not successful');
> abort_if($result->amount !== $order->amount_in_paisa, 422, 'Amount mismatch');
>
> if ($order->isUnpaid()) {
>     $order->markPaid($result->transactionId); // idempotent
> }
> ```
>
> Skipping this lets an attacker with a signed low-value callback (or a replayed
> one) mark a higher-value order as paid. The library verifies the signature; the
> amount/order/idempotency check is the integrator's responsibility.

> **Idempotent reconciliation.** Gateways re-deliver callbacks; a duplicate
> comes back flagged `duplicate` / `isDuplicate()` — acknowledge it with 200
> and never fulfil twice. Make the handler idempotent
> (`if ($order->isUnpaid())`), and reconcile anything you may have missed with
> `PakPay::gateway(...)->status($txnId)` on a schedule rather than waiting
> for the gateway to try again.

## Developer questions (FAQ)

These are the questions developers actually asked about PakPay — answered
plainly, with links to the detail above.

### How is the webhook / callback signature verified?

Every driver verifies its own signature **before any field is trusted**,
using a constant-time comparison (`hash_equals`). A missing, wrong or
tampered signature throws `SignatureVerificationException` — never fulfil
an order when that throws.

| Gateway | What is verified |
|---------|------------------|
| JazzCash | HMAC-SHA256 over the sorted `pp_*` fields with your Integrity Salt |
| EasyPaisa | Return signature over `key=value` pairs (outgoing requests use AES-128-ECB `merchantHashedReq`) |
| Safepay | Webhook HMAC over the raw request body with your webhook secret, plus replay protection (below) |
| NayaPay | HMAC-SHA256 over the sorted non-empty fields |
| PayFast | IPN signature, compared with `hash_equals`; the secured key never leaves your server |

```php
$result = PakPay::gateway('safepay')->verifyCallback($request); // throws if tampered
$result->assertMatches($order->id, $order->amount_in_paisa);     // right order + amount?
```

A valid signature proves the payload is authentic — it does **not** prove
the right amount was paid for the right order, so always reconcile with
`assertMatches()` (or the amount/order check in [Security model](#security-model))
before fulfilling.

### Where are the integration docs?

This README is the documentation — one file, start to finish:
[install](#install) → [configuration / every env setting](#all-environment-settings-at-a-glance)
→ [copy-paste controller example](#complete-copy-paste-example-controller--routes)
→ [class & variable reference](#class--variable-reference) →
[capability matrix](#gateway-capability-matrix) →
[troubleshooting](#troubleshooting-common-errors).
Run `php artisan pakpay:doctor` after configuring `.env` — it checks mode,
keys, return URLs, endpoints and cache in plain words.

### What happens on duplicate or out-of-order IPN / callbacks?

Gateways re-deliver callbacks, and deliveries can arrive out of order.
PakPay protects you in layers, and your handler should stay idempotent:

1. **Single-use signatures:** a delivered callback/webhook signature is
   remembered (`PAKPAY_CALLBACK_REPLAY_TTL`, Safepay:
   `SAFEPAY_WEBHOOK_DEDUP_TTL`, both default 24h). A re-delivery returns a
   `PaymentResult` flagged `duplicate` / `isDuplicate()` — acknowledge it
   with 200 so the gateway stops retrying, but **never fulfil twice** and no
   `PaymentPaid` event fires again. Prefer strict rejection? Set
   `PAKPAY_CALLBACK_DUPLICATE_ACK=false`. Full pattern:
   [`examples/callback-handler.php`](examples/callback-handler.php).
2. **Idempotent money movement:** charge, refund and hosted checkout claim
   an idempotency key, so a repeat throws `DuplicatePaymentException`
   before it can move money twice.
3. **Your order state is the durable guard:** keep orders `pending` until a
   verified callback or `status()` says `paid`/`failed`; acknowledge a
   duplicate for an already-paid order without fulfilling twice
   (`if ($order->isUnpaid()) { ... }`), and put a unique constraint on the
   order in your database.
4. **Out-of-order / missed delivery:** do not depend on gateway retries.
   Reconcile on a schedule with `PakPay::gateway(...)->status($txnId)` —
   `status()` is the source of truth when a callback was missed, duplicated
   or arrived before the return redirect.

### Can I get the raw gateway payload for reconciliation / auditing?

Yes. Every result carries the full raw payload:

```php
$result->rawPayload();              // PaymentResult — full raw gateway payload
$result->rawValue('data.tracker');  // one value, dot notation
$status->rawPayload();              // PaymentStatus
$refund->rawPayload();              // RefundResult
$result->raw;                       // property access still works
```

Store `$result->raw` with the order for reconciliation, disputes and
auditing. (Opt-in package logging, `PAKPAY_LOGGING=true`, redacts secrets
and personal data — your own audit log is yours to protect.)

### Refunds and void — what is supported?

| Gateway | Refund | Void |
|---------|:------:|:----:|
| JazzCash | ✅ | — |
| EasyPaisa | ❌ throws `UnsupportedFlowException` | — |
| Safepay | ✅ | — |
| NayaPay | ❌ throws `UnsupportedFlowException` | — |
| PayFast | ✅ | ✅ `PakPay::void($txnId)` |

Amounts are always in **paisa**. Partial refunds are supported where the
gateway supports refunds; give each partial refund its own idempotency key
(`refund($txnId, 50_00, 'refund-2')`) and guard the total with
`PakPay::assertPartialRefundAllowed($paid, $alreadyRefunded, $amount)` so
refunds never exceed what was captured. Check support first with
`PakPay::gateway('easypaisa')->supports('refund')`. Unsupported flows throw
— PakPay never fakes a refund result.

### How does replay protection work?

- Every signed callback is **single-use**: JazzCash, EasyPaisa, NayaPay and
  PayFast returns are recorded by signature
  (`PAKPAY_CALLBACK_REPLAY_TTL`, default 7 days; `0` disables). A duplicate
  delivery is acknowledged flagged `duplicate` (gateway stops retrying,
  handler must not fulfil twice); `PAKPAY_CALLBACK_DUPLICATE_ACK=false`
  rejects it instead.
- Safepay webhooks are protected two ways: each valid signature is recorded
  atomically (`Cache::add`) with the same duplicate acknowledgement, and a
  timestamp header, when sent, must fall inside a 5-minute freshness window
  (stale timestamps are always rejected).
- Hosted-redirect payloads sit behind a **one-time token**
  (`PAKPAY_REDIRECT_TTL`, default 10 min) that is consumed once, so a
  redirect URL cannot be replayed.
- Make the handler idempotent anyway (order-state guard + unique
  constraint), use a **persistent cache store** — `array`/`null` cache forgets
  between requests and silently disables these guards (`pakpay:doctor` warns
  about it) — and reconcile missed deliveries with `status()`.

### Does it really support Laravel 8?

Yes — **Laravel 8 → 13 on PHP 8.0 → 8.4**. The package source deliberately
avoids PHP 8.1-only syntax (native `enum`, `readonly` properties), so it
installs cleanly on PHP 8.0 / Laravel 8; `$result->state` is a plain string
constant (`PaymentState::PAID === 'paid'`). CI runs the 10-combination
PHP 8.0–8.5 / Laravel 8–13 matrix (see `.github/workflows/tests.yml`).
On Laravel 13, Guzzle 8 is allowed (`guzzlehttp/guzzle ^7.2 || ^8.0`) —
that fix shipped in v2.5.2 after real Safepay sandbox testing.


## Troubleshooting (common errors)

| Error you see | Why | Fix |
|---------------|-----|-----|
| `Class "App\Http\Controllers\PaymentRequest" not found` | You wrote `new PaymentRequest(...)` but forgot the import, so PHP looked in your own namespace. | Add `use PakPay\PakPay\DTOs\PaymentRequest;` at the top of the file. Same for `Customer`, `PakPay`. |
| `Class "App\Http\Controllers\PakPay" not found` | Missing facade import. | Add `use PakPay\PakPay\Facades\PakPay;`. |
| `Target class [pakpay] does not exist` / facade is null | Package not discovered (rare). | Run `php artisan package:discover`, or register the provider/alias manually (see [Install](#install)). |
| `SignatureVerificationException` on a real callback | The signature didn't match — wrong secret, or the field/URL the gateway signs differs from what's configured. | Double-check the gateway's `*_INTEGRITY_SALT` / `*_HASH_KEY` / `*_WEBHOOK_SECRET` and the `// VERIFY` endpoint notes in `config/pakpay.php`. |
| `UnsupportedFlowException` | That gateway doesn't support that flow (e.g. Safepay `charge()`, EasyPaisa `refund()`). | Use a supported flow — see the [capability matrix](#gateway-capability-matrix). |
| `GuzzleHttp\... not found` on charge/status | Guzzle missing on older Laravel. | `composer require guzzlehttp/guzzle` (already a hard dependency of this package). |
| `PaymentRequest amount must be a positive integer (in paisa)` | You passed `0`, a negative, or rupees instead of paisa. | Pass paisa: PKR 150 → `150_00`. |
| Config values are `null` | `.env` not loaded / config cached. | Set the keys in `.env`, then `php artisan config:clear`. |

**Golden rule:** every PakPay class needs its `use` line. The imports you'll
need almost every time:

```php
use PakPay\PakPay\Facades\PakPay;
use PakPay\PakPay\DTOs\PaymentRequest;
use PakPay\PakPay\DTOs\Customer;
use PakPay\PakPay\Exceptions\PakPayException; // base exception to catch
```

## Money-safety guards (audit fixes)

- **Match before announce:** `PakPay::charge()` and
  `PakPay::verifyCallback($request, $orderId, $amountPaisa, 'PKR')` throw
  `PaymentMismatchException` on order/amount/currency mismatch **before**
  `PaymentPaid` (and the WhatsApp receipt) fires. `callbackRoute()` takes an
  `$expected` resolver returning `[orderId, amountPaisa, currency?]`.
- **Cumulative refund cap:** confirmed partial refunds are ledgered per
  merchant+transaction; together they can never exceed the captured amount
  reported by `status()`. Facade: `PakPay::refund($txn,$amt,$key,paidAmount:$p,alreadyRefunded:$r)`.
- **IPN-miss recovery:** `php artisan pakpay:reconcile jazzcash --txn=T123 --order=O-1 --amount=10000`
  (or `--file=txns.txt`) confirms via `status()` and fires `PaymentPaid` once.
- **Unknown is not failed:** unmapped gateway codes stay `unknown` and keep
  their idempotency claim, so a retry cannot double-debit. Reconcile first.
- **Profile events:** `PakPay::gateway('jazzcash', profile:'shop2')` fires
  paid/failed/refunded events, logging and WhatsApp receipts like the facade.
- **Durable idempotency:** set `PAKPAY_IDEMPOTENCY_STORE=database`, publish
  `pakpay-migrations` and migrate — claims/replay/refund ledger survive cache
  flush and work across servers. Replay window default is now 7 days;
  `PAKPAY_CALLBACK_MAX_AGE` optionally rejects stale signed timestamps.
- **No checkoutFields bypass:** direct `checkoutFields()`/`checkoutForm()`
  calls claim checkout idempotency exactly like `checkout()`.
- **Safepay token:** the passport token no longer travels in the redirect URL
  PakPay hands out; it stays in the one-time server-side stash.

## Testing

The suite is written in [Pest](https://pestphp.com). Every gateway HTTP call is
stubbed with `Http::fake()` — tests **never** hit a real endpoint and need **no
credentials**. Signing and verification are asserted against fixed
known-input → known-hash vectors.

### 1. Run the test suite

```bash
composer install        # installs dev deps (Pest, Testbench)
composer test           # or: vendor/bin/pest
```

Expected result: **all tests passing** — all green. ✅ (Exact count grows per release; CI shows the current one.)

> **Note on the dev toolchain.** The package *runtime* supports PHP `^8.0`, but
> the *test* dependencies do not all go that low: Pest 3 / Testbench 11 need PHP
> 8.2+. On PHP 8.0/8.1 Composer automatically resolves the older, compatible dev
> deps (Pest 1.x / Testbench 6.x) declared in `require-dev`, and the same suite
> runs. The library code itself ships **zero** PHP 8.1+ syntax, so it installs and
> runs on a bare PHP 8.0 app.

Useful variations:

```bash
vendor/bin/pest --filter="tampered"          # run only tests matching a name
vendor/bin/pest tests/Unit                    # run one directory
vendor/bin/pest tests/Feature/SafepayDriverTest.php   # run one file
vendor/bin/pest --coverage                    # coverage report (needs Xdebug/PCOV)
```

### 2. Run the standalone security demo

No Laravel app required — proves signing + verification end to end:

```bash
php examples/demo.php
```

It signs a JazzCash payload, accepts a genuine callback, and **rejects a
tampered one** (amount changed after signing).

### 3. What is covered

| Area | File |
|------|------|
| JazzCash signing/verify (vector, tamper, missing) | `tests/Unit/JazzCashSignatureTest.php` |
| EasyPaisa AES + return signature (vector, tamper) | `tests/Unit/EasyPaisaSignatureTest.php` |
| Safepay webhook signature (vector) | `tests/Unit/SafepaySignatureTest.php` |
| NayaPay signature (vector, verify, tamper) | `tests/Unit/NayaPaySignatureTest.php` |
| JazzCash flows: checkout/charge/status/refund/CNIC | `tests/Feature/JazzCashDriverTest.php` |
| EasyPaisa flows + unsupported refund | `tests/Feature/EasyPaisaDriverTest.php` |
| Safepay: order init, **401 token regen**, smart button, webhook, replay | `tests/Feature/SafepayDriverTest.php` |
| NayaPay: hosted checkout, unsupported charge, status | `tests/Feature/NayaPayDriverTest.php` |
| PayFast checkout/status/refund/void/IPN + Raast scaffold throws `UnsupportedFlowException` | `tests/Feature/ScaffoldDriverTest.php` |
| Manager/factory resolution | `tests/Feature/ManagerTest.php` |
| One-time redirect token (no replay) | `tests/Feature/RedirectRouteTest.php` |
| Redirect payload TTL + no-store headers | `tests/Feature/RedirectTtlTest.php` |
| Shared gateway→`PaymentState` mapping, non-JSON responses | `tests/Feature/StateMappingTest.php` |
| Registering your own gateway with `extend()` | `tests/Feature/CustomDriverTest.php` |
| DTO `toArray()` round-trips | `tests/Unit/DtoSerialisationTest.php` |
| Auto-submit form rendering + HTML escaping | `tests/Unit/AutoSubmitFormTest.php` |
| `PaymentRequest` validation + paisa/decimal conversion | `tests/Unit/PaymentRequestTest.php` |
| `PaymentState` successful/final/vocabulary | `tests/Unit/PaymentStateTest.php` |

Each flow is tested for **success, failure, tampered signature (must throw),
unsupported flow (must throw)**, and — for Safepay — **expired token (401 →
regenerate)** and **replayed webhook**.

### 4. Test against multiple Laravel versions

The package targets Laravel 8 → 13. To test a specific version locally (use a
PHP version that the target Laravel supports — e.g. PHP 8.0 for Laravel 8):

```bash
composer require "laravel/framework:11.*" "orchestra/testbench:9.*" --dev --no-update
composer update --prefer-stable
vendor/bin/pest

# restore the broad constraint afterwards
composer require "orchestra/testbench:^6.0 || ^7.0 || ^8.0 || ^9.0 || ^10.0 || ^11.0" --dev
```

Testbench → Laravel map: `6.*`→8, `7.*`→9, `8.*`→10, `9.*`→11, `10.*`→12, `11.*`→13.
CI (`.github/workflows/tests.yml`) runs the 10-combination PHP 8.0–8.5 / Laravel 8–13 matrix
automatically on every push/PR.

**Verified locally** — the v2.0.0 suite (121 tests) was run against every
supported Laravel line; v2.1.0 adds 14 money-safety tests (135 total, verified
on PHP 8.3 / Laravel 12; CI re-runs the full matrix on push):

| Laravel | Testbench | PHP | Pest | Result |
|:-------:|:---------:|:---:|:----:|:------:|
| 8       | 6.x       | 8.2 | 1.23 | ✅ 121 passed |
| 9       | 7.x       | 8.2 | 3.x  | ✅ 121 passed |
| 10      | 8.x       | 8.2 | 3.x  | ✅ 121 passed |
| 11      | 9.x       | 8.2 | 3.x  | ✅ 121 passed |
| 12      | 10.x      | 8.3 | 3.x  | ✅ 121 passed |
| 13 (`v13.15.0`) | 11.x | 8.4 | 3.x¹ | ✅ 121 passed |

¹ **Laravel 13 note.** The package itself runs fine on Laravel 13. The
test-only `pestphp/pest-plugin-laravel` dependency that used to block the
Laravel 13 test toolchain was removed in v2.6.2 (the tests never used it),
so a plain install resolves cleanly.

PHP **8.0** and **8.1** aren't installed on the dev machine above, but the
library code contains zero 8.1+ syntax (see [§5](#5-php-version-compatibility)),
so it runs there unchanged — the CI matrix exercises 8.0 and 8.1 explicitly.

### 5. PHP-version compatibility

The library is written to the **PHP 8.0** baseline so it runs unchanged on every
PHP 8 release:

| Feature avoided | Why | Used instead |
|-----------------|-----|--------------|
| Native `enum` (8.1) | Not available on 8.0 | `PaymentState` class with `string` constants + static helpers |
| `readonly` properties (8.1) | Not available on 8.0 | Plain promoted constructor properties |

Everything else the package relies on — constructor property promotion, named
arguments, `match`, the nullsafe `?->` operator — is already valid PHP 8.0.
Verified by linting every `src/` file (`php -l`) and running the full Pest suite
(**135 passed** on PHP 8.3 / Laravel 12).

### 6. How the fakes work (writing your own test)

```php
use Illuminate\Support\Facades\Http;
use PakPay\PakPay\Facades\PakPay;
use PakPay\PakPay\DTOs\{PaymentRequest, Customer};

Http::fake([
    '*jazzcash*/wallet' => Http::response(['pp_ResponseCode' => '000'], 200),
]);

$result = PakPay::gateway('jazzcash')->charge(new PaymentRequest(
    amount: 10000,
    orderId: 'ORDER-1',
    customer: new Customer(mobile: '03001234567', cnicLast6: '123456'),
));

expect($result->isPaid())->toBeTrue();
```

To verify a callback in a test, sign the payload with the same driver, then
re-submit it (and assert that altering any field makes `verifyCallback()` throw).

### 7. Testing with real sandbox credentials

The unit/feature tests need nothing, but the **exact endpoint URLs and a few
field/hash details are marked `// VERIFY against official docs`** in the drivers
and `config/pakpay.php`. To validate against a live sandbox:

1. Put real sandbox credentials in `.env` and set `PAKPAY_MODE=sandbox`.
2. Run one transaction per flow and confirm the gateway accepts the signature
   and that `verifyCallback()` validates the real return/webhook payload.
3. Resolve every `// VERIFY` comment for that gateway against its docs.
4. When all flows pass in sandbox, switch `PAKPAY_MODE=production`.

## Developer

**Abbas Aslam**

- 💻 GitHub: [github.com/imabbas8](https://github.com/imabbas8)
- ✉️ Email: [imabbasaslam8@gmail.com](mailto:imabbasaslam8@gmail.com)
- 📦 Repository: [github.com/imabbas8/pak-pay](https://github.com/imabbas8/pak-pay)

## Company

**Debug Flow**

- ✉️ Support: [imabbasaslam8@gmail.com](mailto:imabbasaslam8@gmail.com)

## Contributing

Issues and pull requests are welcome at
[github.com/imabbas8/pak-pay](https://github.com/imabbas8/pak-pay/issues).
See [CONTRIBUTING.md](CONTRIBUTING.md) for the workflow, and
[SECURITY.md](SECURITY.md) before reporting anything security-related —
**never** open a public issue for a vulnerability.

```bash
git clone https://github.com/imabbas8/pak-pay.git
cd pak-pay
composer install
composer test
```

Every push and pull request runs the suite on **PHP 8.0–8.5 × Laravel 8–13**
via [GitHub Actions](.github/workflows/tests.yml).

## License

PakPay is open-source software licensed under the **MIT license**.

© 2026 Abbas Aslam — Debug Flow.
## Sandbox verified (21 Dec 2026)

Safepay sandbox was tested end to end on a real Laravel 13.1 app with a real
Safepay sandbox account: tracker created, hosted checkout opened, status
returned `pending` / `TRACKER_STARTED` before payment. Fixes from that test
ship in v2.5.2: Safepay sandbox checkout path `/embedded/`, status amount
parsing from the real response, and Guzzle 8 support for Laravel 13.

JazzCash and EasyPaisa sandbox keys are issued through merchant/developer
onboarding; their portals were not issuing keys at test time, so those two
remain demo-key verified only until onboarding keys arrive.
### What was tested with a real Safepay sandbox account

Tested by the maintainer on Laravel 13.1 (PHP 8.3) with a real Safepay
sandbox account, keys kept only in the local `.env`:

| Step | Result |
| --- | --- |
| Install on Laravel 13.1 | Needed Guzzle 8 allowance, fixed in v2.5.2 |
| `php artisan pakpay:doctor` | Ran, reported missing keys per gateway |
| `beginCheckout()` Safepay | Tracker created (`track_...`) |
| Hosted checkout URL | Opened after fixing sandbox path to `/embedded/` |
| `status(tracker)` | `pending`, gateway code `TRACKER_STARTED` |
| Amount in status | Rs 150.00 (15000 paisa), parsing fixed in v2.5.2 |
| Webhook secret | Not set during this test, checkout still worked |

JazzCash and EasyPaisa sandbox portals were not issuing keys at test time;
their keys come from merchant/developer onboarding. Until those arrive,
JazzCash, EasyPaisa, NayaPay and PayFast are verified with demo keys and
the test suite, and Safepay is verified on a real sandbox
account.
## PakPay user guide

PakPay is a local payment gateway integration for Laravel. One unified API
for five Pakistani gateways: JazzCash, EasyPaisa, Safepay, NayaPay and
PayFast. Laravel native, secure by default, with payment links and
multi-merchant support.

### Quick start

```bash
composer require pak-pay/pak-pay
php artisan vendor:publish --tag=pakpay-config
php artisan pakpay:doctor
```

### What you get

- **Unified API** — one API for all gateways: checkout, charge, refund,
  status and signed callback verification through the same contract.
- **5 Gateways** — JazzCash, EasyPaisa, Safepay, NayaPay, PayFast.
- **Payment Links** — create and share payment links on WhatsApp or email.
- **Multi-Merchant** — multiple merchants, one dashboard: per-shop
  credentials through profiles, per-gateway sandbox/production mode.
- **Secure** — built with security in mind: duplicate charge protection,
  callback replay protection, amount and order verification on every
  callback, secrets redacted from logs.
- **Laravel Native** — seamless installation, facade, events
  (PaymentPaid, PaymentFailed, PaymentRefunded), a fake driver for your
  own tests, and `php artisan pakpay:doctor` to check your config.

### Sandbox tested

Safepay sandbox was tested clearly on a real Laravel 13.1 app with a real
Safepay sandbox account. The fixes from that test are clean:
checkout path fixed, status amount fixed, Guzzle 8 support for Laravel 13.

GitHub: https://github.com/imabbas8/pak-pay
## Growth features (v2.6.0)

- **COD to online** — `PakPay::codToOnline($request, 'My Shop')` returns a
  checkout link plus a ready WhatsApp message link for the customer.
- **Payment recovery** — `PakPay::recoverPayment($request)` new link +
  WhatsApp retry message for a failed payment.
- **Subscriptions** — `PakPay::subscriptionSchedule(49900, 'monthly', 12, '2026-01-01')`
  due dates and amounts for recurring billing.
- **Qist / installments** — `PakPay::installments(100000, 3)` exact split.
- **Split payments** — `PakPay::splitPayment(100001, ['seller'=>90,'platform'=>10])`
  marketplace split, paisa-exact.
- **Urdu labels** — `PakPay::urduLabels()` paid/pending/failed in Urdu for
  shop dashboards.


## WhatsApp receipts, payment links and bot (optional)

PakPay can send payment receipts and payment links through the **official
WhatsApp Cloud API** (Meta Graph API), and can run a small command bot your
customers message on WhatsApp. It is **off by default** and stays a silent
no-op until you switch it on with your own Meta credentials — a WhatsApp
failure never blocks or fails a payment.

### 1. Meta setup (one time)

1. Go to [developers.facebook.com](https://developers.facebook.com) and
   create an app (type: Business).
2. In the app dashboard, add the **WhatsApp** product.
3. Open **WhatsApp → API Setup**. There you will see a test phone number,
   its **Phone number ID** (a numeric id — not the number itself), and a
   temporary access token. For production, add your real business number
   and create a **permanent token** via a System User in Meta Business
   Settings (WhatsApp permissions: `whatsapp_business_messaging`).
4. Note your **App Secret** under **App settings → Basic** (used to verify
   webhook signatures).
5. Invent a **verify token** yourself — any random string; you will paste
   the same value into Meta's webhook form below.

### 2. Environment

```dotenv
PAKPAY_WHATSAPP_ENABLED=true
WHATSAPP_API_TOKEN=your-permanent-token
WHATSAPP_PHONE_NUMBER_ID=1234567890
WHATSAPP_LANGUAGE=ur
# Optional, recommended (see the 24-hour rule below):
WHATSAPP_RECEIPT_TEMPLATE=payment_receipt
# Optional tuning (defaults shown in config/pakpay.php):
# WHATSAPP_API_VERSION=v21.0
# WHATSAPP_SHOP_NAME="My Shop"
# PAKPAY_WHATSAPP_QUEUE=default
# WHATSAPP_TIMEOUT=15
# Bot only:
PAKPAY_WHATSAPP_BOT_ENABLED=true
WHATSAPP_VERIFY_TOKEN=the-random-string-you-invented
WHATSAPP_APP_SECRET=your-meta-app-secret
# Optional bot tuning:
# WHATSAPP_WEBHOOK_PATH=pakpay/whatsapp/webhook
# WHATSAPP_WEBHOOK_RATE_LIMIT=60
# WHATSAPP_BOT_MIN_AMOUNT=100
# WHATSAPP_BOT_MAX_AMOUNT=100000000
```

Keep the token and app secret in `.env` only — never in code or git.

### 3. Receipts

If your payment meta carries the customer's mobile, a receipt is queued
automatically on every `PaymentPaid` event (on your queue, with retries,
so checkout never waits on WhatsApp):

```php
new PaymentRequest(
    amount: 150000,
    orderId: 'ORDER-1',
    customer: new Customer(mobile: '03001234567'),
    meta: ['customer_mobile' => '03001234567'],
);
```

A `PaymentResult` does not itself carry the mobile (gateways do not
reliably return it), so when you know the number yourself you can also
send explicitly — it returns `false`, never throws, when WhatsApp is off
or the send fails:

```php
PakPay::sendWhatsAppReceipt($result, '03001234567');        // Roman Urdu
PakPay::sendWhatsAppReceipt($result, '03001234567', 'en');  // English
```

> **The 24-hour rule:** WhatsApp only allows free-form text within
> 24 hours of the customer's last message to you. Outside that window,
> Meta requires a **pre-approved template**. Create a template in Meta
> Business Manager (e.g. `payment_receipt`) with body
> `Payment mil gayi hai. Order {{1}}, Amount {{2}}, Gateway {{3}}. Shukriya!`,
> wait for approval, and set `WHATSAPP_RECEIPT_TEMPLATE=payment_receipt` —
> receipts then use the template with parameters order id, amount, gateway.

### 4. Payment links on WhatsApp

```php
$link = PakPay::sendWhatsAppPaymentLink($request, null, 'My Shop');
// $link['url'] — the checkout link (always created)
// $link['whatsapp_sent'] — true if the WhatsApp message went out
```

The mobile comes from the second argument, else the request's customer.
Numbers may be `0301...`, `+92301...` or `92301...`.

### 5. Command bot (webhook)

With `PAKPAY_WHATSAPP_BOT_ENABLED=true`, PakPay registers
`GET|POST /pakpay/whatsapp/webhook` (change with `WHATSAPP_WEBHOOK_PATH`;
rate-limited per IP). In the Meta dashboard under
**WhatsApp → Configuration → Webhook**, set:

- **Callback URL:** `https://your-app.example/pakpay/whatsapp/webhook`
- **Verify token:** the same string as `WHATSAPP_VERIFY_TOKEN`
- Subscribe to the **messages** field.

Customers can then message your WhatsApp number:

| Command | What happens |
|---|---|
| `help` | Menu of commands |
| `pay 500` | A payment link for Rs 500 (bounds: `WHATSAPP_BOT_MIN_AMOUNT` / `WHATSAPP_BOT_MAX_AMOUNT`, in paisa) |
| `status TXN123` | Payment state for that transaction/order id |
| anything else | The help menu |

### Security notes

- `WHATSAPP_APP_SECRET` is required for the bot: every webhook POST is
  verified with the `X-Hub-Signature-256` HMAC before any command runs,
  and the webhook fails closed (403) when the secret is not set.
- The webhook runs without session/CSRF middleware (Meta sends neither);
  the signature check is the authentication. Do not add `web` middleware.
- `status <id>` answers anyone who knows an id — use unguessable order /
  transaction ids, or leave the bot off if that does not suit your shop.
- Duplicate webhook deliveries are ignored by message id, so a retried
  `pay` never mints a second link.
- Tokens are never logged; send failures log a redacted warning only.
