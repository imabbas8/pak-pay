<?php

declare(strict_types=1);

namespace PakPay\PakPay\Facades;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Facade;
use PakPay\PakPay\Contracts\GatewayDriver;
use PakPay\PakPay\DTOs\PaymentRequest;
use PakPay\PakPay\DTOs\PaymentResult;
use PakPay\PakPay\DTOs\PaymentStatus;
use PakPay\PakPay\DTOs\RefundResult;
use PakPay\PakPay\PakPayManager;

/**
 * @method static GatewayDriver gateway(string|null $name = null, string|null $profile = null)
 * @method static RedirectResponse checkout(PaymentRequest $request)
 * @method static \PakPay\PakPay\DTOs\CheckoutSession beginCheckout(PaymentRequest $request)
 * @method static bool supports(string $capability)
 * @method static array smartButtonData(PaymentRequest $request)
 * @method static string checkoutForm(PaymentRequest $request)
 * @method static \PakPay\PakPay\Testing\FakeGatewayDriver fake()
 * @method static \Illuminate\Routing\Route callbackRoute(string $gateway, callable $handler, string|null $uri = null, callable|null $expected = null)
 * @method static PaymentResult charge(PaymentRequest $request)
 * @method static PaymentResult verifyCallback(Request $request, string|null $expectedOrderId = null, int|null $expectedAmount = null, string|null $expectedCurrency = null)
 * @method static RefundResult refund(string $txnId, int $amount, string|null $idempotencyKey = null, int|null $paidAmount = null, int|null $alreadyRefunded = null)
 * @method static int remainingRefundable(int $paidAmount, int $alreadyRefunded)
 * @method static void assertPartialRefundAllowed(int $paidAmount, int $alreadyRefunded, int $refundAmount)
 * @method static PaymentStatus void(string $txnId, string|null $idempotencyKey = null)
 * @method static array codToOnline(\PakPay\PakPay\DTOs\PaymentRequest $request, string $shop = '')
 * @method static array recoverPayment(\PakPay\PakPay\DTOs\PaymentRequest $request)
 * @method static array subscriptionSchedule(int $amount, string $every, int $count, string $start)
 * @method static array installments(int $total, int $months)
 * @method static array splitPayment(int $total, array $percents)
 * @method static array urduLabels()
 * @method static array paymentLink(PaymentRequest $request)
 * @method static array createPaymentLink(PaymentRequest $request, string|null $gateway = null, int|null $expiryMinutes = null)
 * @method static void revokePaymentLink(string $token)
 * @method static array simulateCallback(string $gateway, string $orderId, int $amount, string $state = 'paid', string|null $transactionId = null)
 * @method static PaymentResult reconcileTransaction(string|null $gateway, string $txnId, string|null $expectedOrderId = null, int|null $expectedAmount = null, string|null $expectedCurrency = null)
 * @method static \PakPay\PakPay\WhatsApp\WhatsAppClient whatsapp()
 * @method static bool sendWhatsAppReceipt(PaymentResult $result, string $mobile, string|null $language = null)
 * @method static array sendWhatsAppPaymentLink(PaymentRequest $request, string|null $mobile = null, string $shop = '')
 * @method static array reconcile(iterable $results)
 * @method static PaymentStatus status(string $txnId)
 *
 * @see PakPayManager
 */
final class PakPay extends Facade
{
    /**
     * Get the registered name of the component.
     */
    protected static function getFacadeAccessor(): string
    {
        return PakPayManager::class;
    }
}
