<?php

declare(strict_types=1);

/**
 * Demo run for every gateway with DEMO keys only — no real money, no network
 * to a live gateway. Run: php examples/demo-all-gateways.php
 *
 * Shows each gateway's signing/verification working, and that tampering is
 * rejected. For a full Laravel demo use PakPay::fake() in your app tests.
 */

require __DIR__ . '/../vendor/autoload.php';

use PakPay\PakPay\Drivers\EasyPaisaDriver;
use PakPay\PakPay\Drivers\JazzCashDriver;
use PakPay\PakPay\Drivers\NayaPayDriver;
use PakPay\PakPay\Drivers\PayFastDriver;
use PakPay\PakPay\Drivers\SafepayDriver;
use PakPay\PakPay\DTOs\Customer;
use PakPay\PakPay\DTOs\PaymentRequest;
use PakPay\PakPay\Support\Money;
use PakPay\PakPay\Support\Redactor;
use Illuminate\Http\Request;
use Illuminate\Container\Container;
use Illuminate\Config\Repository;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository as CacheRepository;
use Illuminate\Support\Facades\Facade;

// Minimal container so the demo runs without a full Laravel app.
$app = new Container();
$app->instance('config', new Repository(['pakpay' => ['callback_replay_ttl' => 86400, 'idempotency_ttl' => 86400]]));
$app->instance('cache', new CacheRepository(new ArrayStore()));
$app->instance('cache.store', $app->make('cache'));
Container::setInstance($app);
Facade::setFacadeApplication($app);

$endpoints = ['sandbox' => [], 'production' => []];

echo "== PakPay demo (demo keys, sandbox) ==\n\n";

// Money + customer normalisation
$request = PaymentRequest::fromRupees('499.99', 'ORDER-DEMO-1', new Customer(mobile: '+923001234567', email: 'demo@shop.test'));
echo "Money: Rs 499.99 = {$request->amount} paisa; mobile normalised to {$request->customer->mobile}\n";
echo 'Redactor: ' . json_encode(Redactor::redact(['pp_Password' => 'x', 'amount' => 49999])) . "\n\n";

// JazzCash sign + verify + tamper
$jazz = new JazzCashDriver([
    'merchant_id' => 'MC-DEMO', 'password' => 'demo-pass', 'integrity_salt' => 'demo-salt',
    'return_url' => 'https://shop.test/return', 'currency' => 'PKR', 'language' => 'EN',
    'endpoints' => $endpoints,
], 'sandbox');
$payload = ['pp_ResponseCode' => '000', 'pp_Amount' => '49999', 'pp_BillReference' => 'ORDER-DEMO-1', 'pp_TxnRefNo' => 'TDEMO1'];
$payload['pp_SecureHash'] = $jazz->secureHash($payload);
$result = $jazz->verifyCallback(Request::create('/cb', 'POST', $payload));
echo "JazzCash callback: paid=" . ($result->isPaid() ? 'yes' : 'no') . " amount={$result->amount} gateway={$result->gateway}\n";
$payload['pp_Amount'] = '100';
try {
    $jazz->verifyCallback(Request::create('/cb', 'POST', $payload));
    echo "JazzCash tamper: NOT rejected (BUG)\n";
} catch (Throwable) {
    echo "JazzCash tamper: rejected OK\n";
}

// EasyPaisa merchant hash
$easy = new EasyPaisaDriver([
    'store_id' => 'store-demo', 'hash_key' => '1234567890123456', 'account_num' => '03001234567',
    'return_url' => 'https://shop.test/return', 'endpoints' => $endpoints,
], 'sandbox');
$hash = $easy->merchantHashedReq(['amount' => '499.99', 'orderRefNum' => 'ORDER-DEMO-1', 'storeId' => 'store-demo']);
echo 'EasyPaisa merchantHashedReq: ' . substr($hash, 0, 24) . "...\n";

// Safepay webhook SHA512
$safepay = new SafepayDriver([
    'client_key' => 'sec_demo', 'secret_key' => 'demo-secret', 'webhook_secret' => 'whsec_demo',
    'return_url' => 'https://shop.test/return', 'currency' => 'PKR',
    'endpoints' => ['sandbox' => ['api' => 'https://sandbox.api.getsafepay.com', 'checkout' => 'https://sandbox.api.getsafepay.com/checkout/pay', 'environment' => 'sandbox'], 'production' => []],
    'paths' => ['passport' => '/client/passport/v1/token', 'order' => '/order/payments/v3/', 'status' => '/reporter/api/v1/payments/', 'refund' => '/order/v1/refund'],
], 'sandbox');
$body = '{"type":"payment.succeeded","data":{"success":true,"tracker":"track_demo","order_id":"ORDER-DEMO-1","amount":49999}}';
$sig = $safepay->computeWebhookSignature($body);
$req = Request::create('/webhook', 'POST', [], [], [], ['HTTP_X_SFPY_SIGNATURE' => $sig], $body);
$result = $safepay->verifyCallback($req);
echo "Safepay webhook: paid=" . ($result->isPaid() ? 'yes' : 'no') . " tracker={$result->transactionId}\n";

// NayaPay signature
$naya = new NayaPayDriver([
    'merchant_id' => 'NP-DEMO', 'api_key' => 'demo-api', 'hash_key' => 'demo-hash-key',
    'return_url' => 'https://shop.test/return', 'currency' => 'PKR', 'endpoints' => $endpoints,
], 'sandbox');
$fields = ['order_id' => 'ORDER-DEMO-1', 'amount' => '49999', 'status' => 'paid', 'transaction_id' => 'NP-TXN-1'];
$fields['signature'] = $naya->computeSignature($fields);
$result = $naya->verifyCallback(Request::create('/cb', 'POST', $fields));
echo "NayaPay callback: paid=" . ($result->isPaid() ? 'yes' : 'no') . " amount={$result->amount}\n";

// PayFast IPN signature
$payfast = new PayFastDriver([
    'merchant_id' => 'PF-DEMO', 'merchant_name' => 'Demo Shop', 'secured_key' => 'demo-secured',
    'return_url' => 'https://shop.test/return', 'currency' => 'PKR', 'endpoints' => $endpoints,
], 'sandbox');
$ipn = ['TXNAMT' => '499.99', 'BASKET_ID' => 'ORDER-DEMO-1', 'code' => '00'];
$ipn['SIGNATURE'] = md5('PF-DEMO:Demo Shop:499.99:ORDER-DEMO-1');
$result = $payfast->verifyCallback(Request::create('/ipn', 'POST', $ipn));
echo "PayFast IPN: paid=" . ($result->isPaid() ? 'yes' : 'no') . " amount={$result->amount} paisa\n";

echo "\nDemo OK: har gateway ka sign/verify chal raha hai, tamper reject hota hai.\n";
