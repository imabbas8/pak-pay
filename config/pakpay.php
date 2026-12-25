<?php

declare(strict_types=1);

return [

    /*
    |--------------------------------------------------------------------------
    | Default Gateway
    |--------------------------------------------------------------------------
    |
    | The gateway used when you call PakPay methods without specifying one,
    | e.g. PakPay::checkout($request). Override per-call with
    | PakPay::gateway('easypaisa').
    |
    */

    'default' => env('PAKPAY_GATEWAY', 'jazzcash'),

    /*
    |--------------------------------------------------------------------------
    | Mode
    |--------------------------------------------------------------------------
    |
    | A single switch that flips EVERY gateway between its sandbox and
    | production endpoints. Accepted values: "sandbox", "production".
    |
    */

    'mode' => env('PAKPAY_MODE', 'sandbox'),

    /*
    |--------------------------------------------------------------------------
    | Hosted-redirect Route
    |--------------------------------------------------------------------------
    |
    | The package registers a single GET route that renders the self-submitting
    | POST form used by hosted-redirect gateways. Customise its URL prefix and
    | the middleware applied to it here.
    |
    */

    'route' => [
        'enabled' => filter_var(env('PAKPAY_ROUTE_ENABLED', true), FILTER_VALIDATE_BOOLEAN),
        'prefix' => env('PAKPAY_ROUTE_PREFIX', 'pakpay'),
        'middleware' => ['web'],
        'name' => env('PAKPAY_ROUTE_NAME', 'pakpay.redirect'),
        // Requests per minute per IP on the one-time redirect route.
        'rate_limit' => max(0, (int) env('PAKPAY_ROUTE_RATE_LIMIT', 30)),
    ],

    /*
    |--------------------------------------------------------------------------
    | Logging (opt-in)
    |--------------------------------------------------------------------------
    |
    | When enabled, charge/callback/refund results through the facade are
    | logged with secrets and personal data redacted, plus a correlation id
    | (order id / transaction id). Off by default.
    |
    */

    'logging' => [
        'enabled' => filter_var(env('PAKPAY_LOGGING', false), FILTER_VALIDATE_BOOLEAN),
        'channel' => env('PAKPAY_LOG_CHANNEL'),
    ],

    /*
    |--------------------------------------------------------------------------
    | WhatsApp (optional, OFF by default)
    |--------------------------------------------------------------------------
    |
    | Send payment receipts and payment links through the official WhatsApp
    | Cloud API (Meta Graph API), and optionally run a small command bot
    | (help / pay <amount> / status <id>) on a webhook. Nothing here runs
    | until you switch it on AND provide your own Meta credentials — see
    | the "WhatsApp receipts, payment links and bot" README section for
    | the full Meta setup. Keep the token/secret in .env only, never in
    | code or git.
    |
    | Note the WhatsApp 24-hour rule: free-form text can only be sent
    | within 24 hours of the customer's last message to you. Outside that
    | window Meta only allows a pre-approved template message, so set
    | WHATSAPP_RECEIPT_TEMPLATE to your approved receipt template name
    | (body parameters: {{1}} order id, {{2}} amount, {{3}} gateway).
    |
    */

    'whatsapp' => [
        'enabled' => filter_var(env('PAKPAY_WHATSAPP_ENABLED', false), FILTER_VALIDATE_BOOLEAN),

        // Permanent access token + phone number id from your Meta app
        // (WhatsApp > API Setup). The phone number id is NOT the number
        // itself; it is the numeric id shown next to it.
        'api_token' => env('WHATSAPP_API_TOKEN'),
        'phone_number_id' => env('WHATSAPP_PHONE_NUMBER_ID'),
        'api_version' => env('WHATSAPP_API_VERSION', 'v21.0'),

        // Webhook verification: you invent verify_token and paste the same
        // value into the Meta dashboard. app_secret is your Meta app's
        // secret (App settings > Basic) and is used to verify the
        // X-Hub-Signature-256 header on every incoming webhook POST.
        'verify_token' => env('WHATSAPP_VERIFY_TOKEN'),
        'app_secret' => env('WHATSAPP_APP_SECRET'),

        // Approved template used for receipts when set (recommended for
        // messages outside the 24-hour window). Empty = plain text receipt.
        'receipt_template' => env('WHATSAPP_RECEIPT_TEMPLATE'),

        // Receipt/bot language: 'ur' (Roman Urdu, default) or 'en'.
        'language' => env('WHATSAPP_LANGUAGE', 'ur'),

        // Shop name shown in payment-link messages (optional).
        'shop_name' => env('WHATSAPP_SHOP_NAME'),

        // Queue receipts are dispatched to (null = your default queue).
        'queue' => env('PAKPAY_WHATSAPP_QUEUE'),

        // Seconds to wait on the Graph API before giving up (a WhatsApp
        // failure never blocks or fails a payment).
        'timeout' => (int) env('WHATSAPP_TIMEOUT', 15),

        // Command bot webhook. The route is only registered when
        // bot_enabled is true. Point Meta's webhook at
        // https://your-app.example/<webhook_path>.
        'bot_enabled' => filter_var(env('PAKPAY_WHATSAPP_BOT_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
        'webhook_path' => env('WHATSAPP_WEBHOOK_PATH', 'pakpay/whatsapp/webhook'),
        // Requests per minute per IP on the webhook route (throttle).
        'webhook_rate_limit' => (int) env('WHATSAPP_WEBHOOK_RATE_LIMIT', 60),

        // Bounds for the bot's `pay <amount>` command, in paisa
        // (default: Rs 1 to Rs 1,000,000). Amounts outside are refused.
        'bot_min_amount' => (int) env('WHATSAPP_BOT_MIN_AMOUNT', 100),
        'bot_max_amount' => (int) env('WHATSAPP_BOT_MAX_AMOUNT', 100000000),
        // Max bot commands per sender per hour (per-IP throttle is not enough).
        'bot_sender_limit_per_hour' => (int) env('WHATSAPP_BOT_SENDER_LIMIT', 20),
    ],

    /*
    |--------------------------------------------------------------------------
    | Hosted-redirect Payload Lifetime
    |--------------------------------------------------------------------------
    |
    | How many minutes a signed hosted-checkout payload stays in the cache
    | before its one-time token expires. Keep it short: it only has to survive
    | the browser hop between your checkout controller and the render route.
    | The token is consumed on first use regardless.
    |
    */

    'redirect_ttl' => max(0, (int) env('PAKPAY_REDIRECT_TTL', 10)),

    // Durable payment links (PakPay::createPaymentLink): default expiry.
    'payment_link_expiry_minutes' => max(1, (int) env('PAKPAY_PAYMENT_LINK_EXPIRY_MINUTES', 1440)),

    // Optional fraud/velocity guard (off by default). Caps are per hour.
    'fraud' => [
        'enabled' => filter_var(env('PAKPAY_FRAUD_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
        'max_attempts_per_mobile_per_hour' => (int) env('PAKPAY_FRAUD_MAX_PER_MOBILE', 0),
        'max_attempts_per_order_per_hour' => (int) env('PAKPAY_FRAUD_MAX_PER_ORDER', 0),
        'max_amount' => (int) env('PAKPAY_FRAUD_MAX_AMOUNT', 0),
        'blocked_mobiles' => [],
    ],

    /*
    |--------------------------------------------------------------------------
    | Idempotency + Callback Replay Windows
    |--------------------------------------------------------------------------
    |
    | How many seconds a charge/refund idempotency claim and a delivered
    | callback signature are remembered. A repeat inside the window is
    | refused instead of moving money twice or accepting a replayed
    | callback. Hosted checkout claims use the redirect TTL instead, so an
    | abandoned checkout can be restarted once its redirect has expired.
    |
    | These guards use the cache and are best-effort: the durable duplicate
    | protection is a unique constraint on the order in your own database.
    | Set either value to 0 to disable that guard.
    |
    */

    'idempotency_ttl' => max(0, (int) env('PAKPAY_IDEMPOTENCY_TTL', 86400)),

    'callback_replay_ttl' => max(0, (int) env('PAKPAY_CALLBACK_REPLAY_TTL', 604800)),

    // Durable idempotency/replay/refund-ledger store: 'cache' (default) or
    // 'database' (publish + run the PakPay migration; survives cache flush
    // and is shared across servers).
    'idempotency_store' => env('PAKPAY_IDEMPOTENCY_STORE', 'cache'),
    'idempotency_table' => env('PAKPAY_IDEMPOTENCY_TABLE', 'pakpay_idempotency_keys'),

    // Reject callbacks whose signed timestamp is older than this many
    // seconds (0 = off, because some gateways retry IPNs for hours and
    // their timestamp is payment time, not delivery time).
    'callback_max_age' => max(0, (int) env('PAKPAY_CALLBACK_MAX_AGE', 0)),

    // How long the cumulative refund ledger remembers a transaction.
    'refund_ledger_ttl' => max(0, (int) env('PAKPAY_REFUND_LEDGER_TTL', 31536000)),

    // Gateways re-deliver IPN/webhooks until they get a 200. When true
    // (default) a duplicate delivery returns a PaymentResult flagged
    // duplicate=true / isDuplicate() so your handler can acknowledge it
    // WITHOUT fulfilling twice, and no paid/failed event fires again.
    // Set false for strict rejection (SignatureVerificationException).
    'callback_duplicate_ack' => filter_var(env('PAKPAY_CALLBACK_DUPLICATE_ACK', true), FILTER_VALIDATE_BOOLEAN),

    /*
    |--------------------------------------------------------------------------
    | HTTP Timeouts + Retries
    |--------------------------------------------------------------------------
    |
    | Every gateway call gets these timeouts (seconds) instead of hanging a
    | checkout forever. A timed-out money-moving call has an UNKNOWN outcome:
    | reconcile with status() before retrying. Read-only status inquiries
    | retry up to http_retries times with backoff, honouring 429 Retry-After.
    |
    */

    'http_timeout' => max(0, (int) env('PAKPAY_HTTP_TIMEOUT', 30)),

    'http_connect_timeout' => max(0, (int) env('PAKPAY_HTTP_CONNECT_TIMEOUT', 10)),

    'http_retries' => max(0, (int) env('PAKPAY_HTTP_RETRIES', 2)),

    /*
    |--------------------------------------------------------------------------
    | Supported Currencies
    |--------------------------------------------------------------------------
    |
    | Currencies a payment request may use. Pakistani gateways settle in PKR;
    | add a code here (or per-gateway with 'supported_currencies') only when
    | your gateway account really supports it.
    |
    */

    'supported_currencies' => ['PKR'],

    /*
    |--------------------------------------------------------------------------
    | Gateways
    |--------------------------------------------------------------------------
    |
    | Per-gateway credentials and endpoints. Never hardcode secrets here —
    | always read from env. Endpoint URLs marked "// VERIFY" must be checked
    | against the gateway's official integration documentation before use.
    |
    */

    'gateways' => [

        'jazzcash' => [
            'merchant_id' => env('JAZZCASH_MERCHANT_ID'),
            'password' => env('JAZZCASH_PASSWORD'),
            'integrity_salt' => env('JAZZCASH_INTEGRITY_SALT'),
            'return_url' => env('JAZZCASH_RETURN_URL'),

            // Currency + language defaults required by the JazzCash payload.
            'currency' => env('JAZZCASH_CURRENCY', 'PKR'),
            'language' => env('JAZZCASH_LANGUAGE', 'EN'),

            // SECURITY: when true, pp_Password is included in the *hosted* form,
            // which exposes the merchant password in the browser page source.
            // Defaults to FALSE so the secret is never sent to the client. Only
            // set this true if your JazzCash Hosted Checkout integration truly
            // requires pp_Password in the form. The direct wallet charge()
            // always sends it server-to-server (safe) regardless of this flag.
            'hosted_send_password' => filter_var(env('JAZZCASH_HOSTED_SEND_PASSWORD', false), FILTER_VALIDATE_BOOLEAN),

            // How long the customer has to complete a transaction
            // (pp_TxnExpiryDateTime). // VERIFY the window JazzCash allows.
            'txn_expiry_minutes' => max(0, (int) env('JAZZCASH_TXN_EXPIRY_MINUTES', 60)),

            'endpoints' => [
                // VERIFY against official JazzCash docs (Sandbox / Live portals).
                'sandbox' => [
                    'checkout' => 'https://sandbox.jazzcash.com.pk/CustomerPortal/transactionmanagement/merchantform/',
                    'wallet' => 'https://sandbox.jazzcash.com.pk/ApplicationAPI/API/Purchase/DoMWalletTransaction',
                    'status' => 'https://sandbox.jazzcash.com.pk/ApplicationAPI/API/PaymentInquiry/Inquire',
                    'refund' => 'https://sandbox.jazzcash.com.pk/ApplicationAPI/API/Refund/DoRefund',
                ],
                'production' => [
                    'checkout' => 'https://payments.jazzcash.com.pk/CustomerPortal/transactionmanagement/merchantform/',
                    'wallet' => 'https://payments.jazzcash.com.pk/ApplicationAPI/API/Purchase/DoMWalletTransaction',
                    'status' => 'https://payments.jazzcash.com.pk/ApplicationAPI/API/PaymentInquiry/Inquire',
                    'refund' => 'https://payments.jazzcash.com.pk/ApplicationAPI/API/Refund/DoRefund',
                ],
            ],
        ],

        'easypaisa' => [
            'store_id' => env('EASYPAISA_STORE_ID'),
            'hash_key' => env('EASYPAISA_HASH_KEY'),
            'account_num' => env('EASYPAISA_ACCOUNT_NUM'),
            'return_url' => env('EASYPAISA_RETURN_URL'),

            'endpoints' => [
                // VERIFY against official EasyPaisa (Telenor Microfinance) docs.
                'sandbox' => [
                    'checkout' => 'https://easypaystg.easypaisa.com.pk/easypay/Index.jsf',
                    'confirm' => 'https://easypaystg.easypaisa.com.pk/easypay/Confirm.jsf',
                    'mobile_account' => 'https://easypaystg.easypaisa.com.pk/easypay-service/rest/v4/initiate-transaction',
                    'status' => 'https://easypaystg.easypaisa.com.pk/easypay-service/rest/v4/inquire-transaction',
                ],
                'production' => [
                    'checkout' => 'https://easypay.easypaisa.com.pk/easypay/Index.jsf',
                    'confirm' => 'https://easypay.easypaisa.com.pk/easypay/Confirm.jsf',
                    'mobile_account' => 'https://easypay.easypaisa.com.pk/easypay-service/rest/v4/initiate-transaction',
                    'status' => 'https://easypay.easypaisa.com.pk/easypay-service/rest/v4/inquire-transaction',
                ],
            ],
        ],

        'safepay' => [
            // Public client key (safe to expose to the browser / Smart Button).
            'client_key' => env('SAFEPAY_CLIENT_KEY'),
            // Secret API key (server-side only; used for passport token + webhooks).
            'secret_key' => env('SAFEPAY_SECRET_KEY'),
            // Webhook signing secret from the Safepay dashboard.
            'webhook_secret' => env('SAFEPAY_WEBHOOK_SECRET'),

            // How long (seconds) a delivered webhook signature is remembered so
            // a re-delivery is rejected as a replay. Lower it if you depend on
            // Safepay retrying a webhook your app failed to process.
            'webhook_dedup_ttl' => max(0, (int) env('SAFEPAY_WEBHOOK_DEDUP_TTL', 86400)),
            'return_url' => env('SAFEPAY_RETURN_URL'),
            'cancel_url' => env('SAFEPAY_CANCEL_URL'),
            'currency' => env('SAFEPAY_CURRENCY', 'PKR'),

            'endpoints' => [
                // Hosts and paths per the Safepay docs.
                'sandbox' => [
                    'api' => 'https://sandbox.api.getsafepay.com',
                    'checkout' => 'https://sandbox.api.getsafepay.com/embedded/',
                    'environment' => 'sandbox',
                ],
                'production' => [
                    'api' => 'https://api.getsafepay.com',
                    'checkout' => 'https://getsafepay.com/checkout/pay', // VERIFY
                    'environment' => 'production',
                ],
            ],

            'paths' => [
                'passport' => '/client/passport/v1/token',
                'order' => '/order/payments/v3/',
                'status' => '/reporter/api/v1/payments/',
                'refund' => '/order/v1/refund', // VERIFY
            ],
        ],

        'nayapay' => [
            'merchant_id' => env('NAYAPAY_MERCHANT_ID'),
            'api_key' => env('NAYAPAY_API_KEY'),
            'hash_key' => env('NAYAPAY_HASH_KEY'),
            'return_url' => env('NAYAPAY_RETURN_URL'),
            'currency' => env('NAYAPAY_CURRENCY', 'PKR'),

            'endpoints' => [
                // VERIFY all NayaPay (Arc) endpoints against your onboarding docs.
                'sandbox' => [
                    'checkout' => 'https://sandbox.nayapay.com/arc/checkout', // VERIFY
                    'status' => 'https://sandbox.nayapay.com/arc/order/status', // VERIFY
                ],
                'production' => [
                    'checkout' => 'https://api.nayapay.com/arc/checkout', // VERIFY
                    'status' => 'https://api.nayapay.com/arc/order/status', // VERIFY
                ],
            ],
        ],

        'payfast' => [
            'merchant_id' => env('PAYFAST_MERCHANT_ID'),
            'merchant_name' => env('PAYFAST_MERCHANT_NAME'),
            'secured_key' => env('PAYFAST_SECURED_KEY'),
            'return_url' => env('PAYFAST_RETURN_URL'),
            'cancel_url' => env('PAYFAST_CANCEL_URL'),
            'ipn_url' => env('PAYFAST_IPN_URL'),
            'currency' => env('PAYFAST_CURRENCY', 'PKR'),
            // The PayFast callback signature does not authenticate the
            // status code, so callbacks are confirmed through the
            // authenticated status API before a state is reported. Only
            // disable this if your merchant account has no status API
            // access, and understand that callback states are then
            // unauthenticated.
            'callback_confirm_status' => filter_var(env('PAYFAST_CALLBACK_CONFIRM_STATUS', true), FILTER_VALIDATE_BOOLEAN),
            // Base URLs issued at onboarding; demo/sandbox values come from
            // your PayFast merchant account, never hardcode real keys here.
            // Sandbox deliberately has NO default: defaulting it to the
            // production host would send "sandbox" test payments to the
            // live gateway. Set PAYFAST_SANDBOX_*_URL from your account.
            'endpoints' => [
                'sandbox' => [
                    'api' => env('PAYFAST_SANDBOX_API_URL'),
                    'checkout' => env('PAYFAST_SANDBOX_CHECKOUT_URL'),
                ],
                'production' => [
                    'api' => env('PAYFAST_API_URL', 'https://ipg1.apps.net.pk/Ecommerce/api/Transaction'),
                    'checkout' => env('PAYFAST_CHECKOUT_URL', 'https://ipg1.apps.net.pk/Ecommerce/api/Transaction/PostTransaction'),
                ],
            ],
        ],

        'raast' => [
            // Raast is typically reached via an aggregator (e.g. PayFast SBP).
            'merchant_id' => env('RAAST_MERCHANT_ID'),
            'secret' => env('RAAST_SECRET'),
            'return_url' => env('RAAST_RETURN_URL'),
            'currency' => env('RAAST_CURRENCY', 'PKR'),
            'endpoints' => [
                'sandbox' => [], // TODO
                'production' => [], // TODO
            ],
        ],

    ],

];
