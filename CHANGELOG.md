# Changelog

## v2.6.2 - 2026-12-27

- Stable release of everything that landed on main after v2.6.1, so
  `composer require pak-pay/pak-pay` installers finally get it: durable
  signed payment links, callback simulator, optional fraud/velocity guard,
  complete fake testing, and the deep security fixes (forged PayFast callback
  cannot burn the genuine IPN, match-before-announce, cumulative refund cap
  ledger, `pakpay:reconcile`, unknown gateway codes stay unknown, optional
  database idempotency store, Safepay token out of handed-out URL). The
  v2.6.1 tag move never reached Packagist, which is why this release exists.
- `php artisan pakpay:doctor --json`: machine-readable config checks
  (`ok`, `problems`, `mode`, `default_gateway`, `checks[]`) for CI/scripts;
  exit code unchanged.
- `PaymentResult::fromArray()`, `PaymentStatus::fromArray()` and
  `RefundResult::fromArray()` rebuild DTOs from their `toArray()` arrays
  (queue payloads, stored logs) with constructor-grade validation.
- Capability snake_case aliases: `supports('verify_callback')` and
  `supports('smart_button')` work alongside the canonical names; nothing
  renamed. Fake driver now reports Safepay `smartButton` like the real driver.
- Removed unused `pestphp/pest-plugin-laravel` dev dependency (Laravel 13
  test toolchain no longer needs the remove-plugin workaround).
- 285 tests passing.

## v2.6.1 - 2026-12-24

- Durable signed payment links: `PakPay::createPaymentLink()` (encrypted
  payload, expiry, revoke) — checkout starts at click time, so WhatsApp/email
  links opened hours later still work; `paymentLink()` remains the short
  10-minute redirect link
- Callback simulator: `PakPay::simulateCallback()` builds correctly signed
  JazzCash/EasyPaisa/NayaPay/Safepay callbacks for local handler testing
- Optional fraud/velocity guard (off by default): per-mobile/per-order hourly
  caps, amount ceiling, blocked mobiles (`PAKPAY_FRAUD_*`)
- Events/logging/WhatsApp now fire on the `gateway('x')->...` path too
- Security: PayFast forged/pending callback can no longer burn the genuine
  paid IPN; confirmed-paid requires basket+amount proof; confirm-off refused
  in production; per-transaction refund lock + atomic refund ledger; refund
  claim kept on unknown outcomes; JazzCash merchant-id callback check;
  negative decimal amounts rejected; log redactor covers tbt/bearer/private
  keys and credential values; WhatsApp bot per-sender limit, status amount
  no longer disclosed, 7-day message dedup; atomic one-time redirect token
- Fake: per-gateway capabilities, queued status/refund/callback results,
  assertCheckoutStarted/assertRefunded/assertNothingCharged

- Match-before-announce (order/amount/currency) before PaymentPaid/WhatsApp receipt
- Cumulative refund cap ledger; pakpay:reconcile IPN-miss recovery command
- Refund refused before the gateway call when status confirms paid but reports no captured amount (caps cannot be checked)
- Unknown gateway codes stay unknown (no double-debit retry); profile events
- Optional database idempotency store + migration; 7-day replay window; callback max-age option
- checkoutFields/checkoutForm idempotency claim; Safepay token out of handed-out URL
- CI workflow files prepared (quality gates + PHP matrix) — enable via GitHub
- SECURITY/support email corrected; Raast removed from composer keywords

- Refund reconciles first: gateway `status()` must confirm PAID (and the
  captured amount) before a refund is sent, so a missing IPN no longer
  blocks a legitimate refund and an unpaid transaction cannot be refunded.
- Multi-merchant profiles never inherit base credentials/secrets; missing
  profile credentials fail loudly. Idempotency and callback-replay cache
  guards are isolated per merchant.
- PayFast access-token call now retries after a timeout (same retry
  settings as the status call), so one slow token response no longer
  fails a status check or refund outright.
- Security fix: PayFast callbacks are confirmed through the authenticated
  status API before a state is reported, so a forged callback cannot mark
  an order paid (thanks to Ahsan Ali).
- Production audit fixes: replay protection, stricter amount checks, safer
  test mode, better `pakpay:doctor` checks, docs corrected.
- New optional WhatsApp feature (off by default): payment receipts, payment
  links and a command bot (`help` / `pay <amount>` / `status <id>`) through
  the official WhatsApp Cloud API, with a fail-closed webhook signature check.

## v2.6.0 - 2026-12-22

- Growth features: COD-to-online WhatsApp link, payment recovery, subscription schedule, qist/installments, split payments, Urdu labels.
- Merged community fixes: Raast capabilities, doctor default-gateway validation, redirect page fallback.

All notable changes to `pak-pay/pak-pay` are documented here. The format follows
[Keep a Changelog](https://keepachangelog.com/en/1.0.0/) and the project adheres
to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

Developer-comment fixes — the questions asked on the v2.5.2 post, fixed in
code, not only answered:

### Changed
- Duplicate IPN/webhook delivery is now acknowledged instead of thrown:
  `verifyCallback()` returns the result flagged `duplicate` /
  `isDuplicate()` so the handler can return 200 (gateway stops retrying)
  without fulfilling twice, and `PaymentPaid`/`PaymentFailed` do not fire
  again. Set `PAKPAY_CALLBACK_DUPLICATE_ACK=false` for the old strict
  rejection. A stale Safepay timestamp is still always rejected.
- PayFast `void()` is idempotent like refund: a duplicate void is refused
  with `DuplicatePaymentException` (optional idempotency key supported).
- `pakpay:doctor` now also checks PayFast keys, warns when the cache store
  (`array`/`null`) would silently disable replay/idempotency guards, and
  reports PHP/Laravel versions plus the replay/duplicate settings.

### Added
- `rawPayload()` and `rawValue('data.tracker')` on `PaymentResult`,
  `PaymentStatus` and `RefundResult` for reconciliation/auditing.
- `examples/callback-handler.php` — copy-paste IPN handler: signature,
  duplicate acknowledgement, raw-payload audit log, order/amount guard,
  refund/void notes.
- Facade docblock now lists `void()`, `paymentLink()` and `reconcile()`;
  manager `refund()`/`void()` stay compatible with custom drivers that
  implement only the contract signature.

## [2.5.0] - 2026-12-21

Batch 3 (API + developer experience), Batch 4 (tests/quality), documented
Safepay corrections and the PayFast driver together.

### Added
- `beginCheckout()` returns a `CheckoutSession` with the redirect plus the
  transaction id/tracker for storing against the order and `status()` checks.
- `supports('refund')` capability checks per gateway; `smartButtonData()` and
  `checkoutForm()` are reachable through the facade.
- Results carry `gateway` and `createdAt`. DTOs are truly immutable and
  `JsonSerializable`. Validation errors are `ValidationException` in the
  `PakPayException` family; gateway errors expose `gateway()`, `errorCode()`
  and `httpStatus()`.
- Float-free money: `Money` helper and `PaymentRequest::fromRupees()`.
  Per-request `cancelUrl` (Safepay) and `expiryMinutes` (EasyPaisa).
- `php artisan pakpay:doctor`, `PakPay::fake()` for app tests,
  `PakPay::callbackRoute()` with CSRF exemption, `PaymentPaid` /
  `PaymentFailed` / `PaymentRefunded` events, opt-in redacted logging with
  correlation ids, and a `Redactor` helper for raw payloads.
- Redirect route hardening: rate limit, enable/disable and rename options,
  prefetch/link-scanner requests no longer burn the one-time token.
- Quality: callback fuzz, duplicate-charge, UTC-server timezone and redirect
  token tests; Pint/PHPStan/coverage/audit CI workflow; Dependabot; issue
  templates. `composer.json` drops the version field (tags drive releases)
  and declares `ext-openssl`, `ext-json` and the Illuminate components used.

- Safepay corrected to its public docs: order session
  `POST /order/payments/v3/` with merchant-secret header and paisa amounts,
  tracker token, passport `tbt` checkout URL, reporter status endpoint with
  `TRACKER_ENDED`, and HMAC-SHA512 webhooks.
- PayFast driver implemented from its developer docs: hosted checkout with
  access token + signed form, IPN signature verification, status, refund
  and void. Secured key never leaves the server.
- Multi-merchant profiles, per-gateway mode override, JazzCash `ppmpf_`
  meta fields, Safepay metadata, payment links, void and reconciliation
  summary.

### Notes
- JazzCash/EasyPaisa/NayaPay sandbox verification still needs each
  gateway's sandbox account and onboarding docs; Raast and other new
  gateways are not faked without documentation.

## [2.2.0] - 2026-12-21

Validation and network hardening: bad input fails clearly before any gateway
call, and a network problem is never reported as a payment result.

### Added
- Customer validation: Pakistani mobile numbers are normalised to
  `03XXXXXXXXX` (`+92...`, `92...`, `0092...` accepted) and checked; email
  format and exactly-6-digit CNIC are validated.
- Refund amount must be positive and transaction ids non-empty, checked
  before any gateway call.
- Currency is checked against the supported list
  (`pakpay.supported_currencies`, default `['PKR']`, overridable per gateway).
- Gateway names are forgiving: `JazzCash`, `jazz-cash`, `Easy Paisa` and
  `naya_pay` all resolve. An unknown gateway or default gives a clear error
  listing the known gateways.
- `PaymentRequest::fromArray()` / `Customer::fromArray()` reject wrong types
  with a named-field error instead of crashing or silently casting.
- HTTP timeouts on every gateway call (`PAKPAY_HTTP_TIMEOUT`,
  `PAKPAY_HTTP_CONNECT_TIMEOUT`). Status inquiries retry with backoff
  (`PAKPAY_HTTP_RETRIES`) and honour `429 Retry-After`.

### Changed
- A `PAKPAY_MODE` typo now fails loudly instead of silently falling back to
  sandbox.
- Gateway endpoint and return URLs must be https (http only for localhost in
  sandbox).
- A network failure throws a `network_error` `GatewayException` warning that
  the outcome is unknown; an HTTP 401/500 is a gateway error with its status
  code, never a "payment failed" result. Array/object fields in a gateway
  response or callback are rejected cleanly instead of crashing.
- Safepay passport tokens are fetched under a lock (no stampede), and token /
  webhook-dedup cache keys are scoped per merchant account.
  `safepay.webhook_dedup_ttl = 0` now disables webhook dedup for merchants who
  prefer gateway retries and handle fulfilment idempotently themselves.

### Notes
- Per-gateway order-id / description / amount limits still need each
  gateway's official documentation before they can be enforced safely.

## [2.1.0] - 2026-12-21

A money-safety release: duplicates and replays are refused before they can
move money twice, and an unfinished payment is never reported as paid.

### Changed
- **EasyPaisa Mobile Account `charge()` now returns `processing`, not
  `paid`.** A successful initiate only issues the OTP; the customer has not
  paid yet. `success` is now documented (and true) only when funds were
  captured. A refused EasyPaisa charge is `failed` (retryable), not
  `pending`; an empty response code is `unknown`.
- Result amounts come from the gateway's own response. Where the gateway
  reports no amount, `amount` is `null` instead of echoing the requested
  amount back as if it had been confirmed.
- JazzCash transaction timestamps and the EasyPaisa hosted expiry are now
  computed in `Asia/Karachi`, whatever timezone the server runs in.
- The package description now says what is true: JazzCash, EasyPaisa,
  Safepay and NayaPay are implemented; PayFast and Raast are roadmap
  scaffolds.

### Added
- **Idempotency guard** on charge, refund and hosted checkout. A repeat
  with the same key (`PaymentRequest(idempotencyKey: ...)`, or the order id
  by default) throws the new `DuplicatePaymentException` before reaching
  the gateway. A definitive decline releases the claim for a safe retry.
  Window: `PAKPAY_IDEMPOTENCY_TTL` (default 24h, `0` disables). Refunds
  accept their own key for repeat partial refunds:
  `refund($txnId, $amount, 'refund-2')`.
- **Callback replay protection for JazzCash, EasyPaisa and NayaPay** (Safepay
  already had it): a delivered signed return is single-use and a replay is
  rejected. Window: `PAKPAY_CALLBACK_REPLAY_TTL` (default 24h, `0` disables).
- `PaymentResult::matches()` / `assertMatches($orderId, $amount)` — the
  amount/order check a verified callback still needs before fulfilment,
  throwing the new `PaymentMismatchException`.
- `PakPay::remainingRefundable()` and
  `PakPay::assertPartialRefundAllowed()` so partial refunds never exceed
  the captured amount.
- README: CSRF exemption for gateway return routes (a plain `web` route
  answers 419), a secure callback example with the amount/order check, and
  Packagist badges.

### Notes
- The idempotency and replay guards use the cache and are best-effort; the
  durable duplicate protection remains a unique constraint on the order in
  your own database, with `status()` reconciliation for unknown outcomes.
- Gateway endpoints and signature schemes marked `// VERIFY` still need
  confirmation against each gateway's official sandbox/docs.

## [2.0.0] - 2026-09-04

A security release. It is a **major** version because two signature
constructions and one default changed — the code you call is unchanged, but the
bytes on the wire are not.

### Breaking
- **EasyPaisa and NayaPay callback signatures now sign `key=value` pairs**
  instead of concatenated values. Values-only concatenation cannot tell field
  boundaries apart — `{a:"x", b:"y&z"}` and `{a:"x&y", b:"z"}` hash identically,
  so a value could be shifted across fields without breaking the signature. If
  you matched a gateway or a stub to the old construction, re-align it (both
  schemes remain `// VERIFY` against the official guides).
- **`JAZZCASH_HOSTED_SEND_PASSWORD` now defaults to `false`**, so `pp_Password`
  is no longer rendered into the browser-visible hosted form. Set it to `true`
  explicitly if your JazzCash Hosted Checkout requires it.
- **Safepay webhook signatures are single-use.** A re-delivered webhook — a
  genuine gateway retry included — is rejected as a replay while its signature
  is remembered (`SAFEPAY_WEBHOOK_DEDUP_TTL`, default 24h). Make your handler
  idempotent and reconcile with `status()` instead of relying on retries.
- `PaymentRequest` now trims `orderId` and requires `currency` to be a 3-letter
  ISO code, which it upper-cases. A malformed currency throws
  `InvalidArgumentException` at construction instead of reaching the gateway.

### Added
- Safepay replay protection that does not depend on the timestamp header: each
  valid signature is recorded with an atomic `Cache::add`, so a captured webhook
  cannot be replayed even when no timestamp is sent or the timestamp is
  rewritten. The 5-minute freshness window still applies when one is present.
- `JAZZCASH_TXN_EXPIRY_MINUTES` (default 60) for `pp_TxnExpiryDateTime`.
- `SAFEPAY_WEBHOOK_DEDUP_TTL` (default 86400) for the dedup window.
- `toArray()` on `PaymentRequest`, `Customer`, `PaymentResult`, `PaymentStatus`
  and `RefundResult`, plus `PaymentStatus::isFinal()` — what you persist against
  an order or write to a payment log.
- `AbstractGatewayDriver::signablePairs()`, `mapCommonState()` and
  `decodeResponse()`; a non-JSON gateway reply now reports its HTTP status.
- README: an explicit warning that a valid signature proves authenticity, **not**
  the amount or the order, with idempotent reconciliation guidance.
- 40 further tests (**121 total / 232 assertions**), covering webhook dedup,
  the `key=value` signing vectors, the JazzCash secure default and expiry
  window, state mapping, custom drivers via `extend()`, and DTO serialisation.

### Changed
- Safepay no longer reports a refund as successful when the gateway accepted the
  request (HTTP 2xx) but the payload says it was rejected or cancelled.
- NayaPay, Safepay and JazzCash share one status vocabulary via
  `mapCommonState()`; JazzCash still treats an unmappable status carrying a
  response code as `failed`.


## [1.1.0] - 2026-09-04

A maintenance release: no breaking changes, no new gateways. Every public API
from 1.0.0 behaves identically — the signing vectors are unchanged.

### Added
- **Continuous integration**: a GitHub Actions matrix running the suite on
  **PHP 8.0–8.4 × Laravel 8–13** (`.github/workflows/tests.yml`).
- `pakpay.redirect_ttl` (`PAKPAY_REDIRECT_TTL`, default `10` minutes) to control
  how long a stashed hosted-checkout payload stays valid. A non-positive value
  falls back to the default.
- `PakPay\PakPay\Support\AutoSubmitForm` — the single, escaped renderer for the
  self-submitting POST form, shared by the redirect route and
  `JazzCashDriver::checkoutForm()`.
- Shared driver helpers on `AbstractGatewayDriver`: `hostedRedirect()`,
  `signableString()`, `hmac()` and `decode()`.
- `CONTRIBUTING.md`, `SECURITY.md`, `.gitattributes` (a leaner Packagist dist)
  and `.editorconfig`.
- 29 further tests (**81 total / 173 assertions**) covering the redirect TTL and
  response headers, form escaping, `PaymentRequest` validation and paisa/decimal
  conversion, and the `PaymentState` vocabulary.

### Changed
- The redirect route now responds with `Cache-Control: no-store`,
  `Referrer-Policy: no-referrer` and `X-Frame-Options: DENY`, so a signed
  payment payload is never cached, framed, or leaked through a Referer header.
- JazzCash, EasyPaisa and NayaPay drivers now use the shared base-class
  plumbing instead of each carrying their own copy of the redirect stash, JSON
  decoding and HMAC signing.

## [1.0.0] - 2026-06-16

First **stable** release.

### Added
- Unified `GatewayDriver` contract: `checkout`, `charge`, `verifyCallback`, `refund`, `status`.
- Drivers: **JazzCash** (hosted + Mobile Wallet), **EasyPaisa** (hosted + Mobile Account/OTP),
  **Safepay** (Advanced Checkout + Smart Button + webhooks), **NayaPay** (hosted redirect).
- **PayFast** and **Raast** scaffolds (throw `UnsupportedFlowException` until implemented).
- Immutable DTOs (`PaymentRequest`, `PaymentResult`, `RefundResult`, `PaymentStatus`, `Customer`)
  and a `PaymentState` value object (string constants + `isSuccessful()` / `isFinal()` helpers).
- Constant-time (`hash_equals`) signature verification for every gateway, plus a timestamp
  replay window for Safepay webhooks.
- One-time, short-lived token + render route for hosted POST redirects.
- Configurable route prefix/middleware via `config('pakpay.route')`.
- `JAZZCASH_HOSTED_SEND_PASSWORD` toggle to keep the merchant password out of the
  browser-rendered hosted form.
- Pest test suite (52 tests / 98 assertions — signing vectors, tamper/replay/unsupported-flow)
  and a GitHub Actions matrix for **PHP 8.0–8.4 × Laravel 8–13**.

### Compatibility
- Runs on **PHP 8.0 → 8.4** and **Laravel 8 → 13**. The source avoids PHP 8.1-only
  syntax (native `enum`, `readonly`), so `$result->state` / `$status->state` are
  lowercase **strings** (`PaymentState::*` constants), compared with `===`.

### Security
- Callback/webhook signatures are verified before any field is trusted; mismatches throw
  `SignatureVerificationException`.
- No raw card data is captured anywhere (hosted/tokenized flows only).
