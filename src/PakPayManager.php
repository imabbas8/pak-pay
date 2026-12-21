<?php

declare(strict_types=1);

namespace PakPay\PakPay;

use PakPay\PakPay\Contracts\GatewayDriver;
use PakPay\PakPay\Drivers\EasyPaisaDriver;
use PakPay\PakPay\Drivers\JazzCashDriver;
use PakPay\PakPay\Drivers\NayaPayDriver;
use PakPay\PakPay\Drivers\PayFastDriver;
use PakPay\PakPay\Drivers\RaastDriver;
use PakPay\PakPay\Drivers\SafepayDriver;
use PakPay\PakPay\DTOs\PaymentRequest;
use PakPay\PakPay\DTOs\PaymentResult;
use PakPay\PakPay\DTOs\PaymentStatus;
use PakPay\PakPay\DTOs\RefundResult;
use PakPay\PakPay\Exceptions\GatewayException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Manager;

/**
 * Factory + facade root for PakPay.
 *
 * Resolves and caches gateway drivers via Laravel's Manager pattern, and
 * proxies the contract methods to the default gateway so callers can write
 * either `PakPay::gateway('jazzcash')->checkout($r)` or just
 * `PakPay::checkout($r)` (using the configured default).
 *
 * @mixin GatewayDriver
 */
class PakPayManager extends Manager
{
    /**
     * The default gateway key, from config('pakpay.default').
     */
    public function getDefaultDriver(): string
    {
        $default = $this->config->get('pakpay.default', 'jazzcash');

        if (! is_string($default) || trim($default) === '') {
            throw GatewayException::fromResponse(
                'pakpay',
                'No default gateway configured. Set PAKPAY_GATEWAY to one of: '
                . 'jazzcash, easypaisa, safepay, nayapay, payfast, raast.'
            );
        }

        return self::normaliseGatewayName($default);
    }

    /**
     * Accept the spellings merchants actually type: JazzCash, jazz-cash,
     * Easy Paisa, naya_pay — all resolve to the canonical driver key.
     * Unknown names are returned as-is so custom drivers keep working.
     */
    public static function normaliseGatewayName(string $name): string
    {
        $key = strtolower(str_replace(['-', '_', ' '], '', trim($name)));

        return [
            'jazzcash' => 'jazzcash',
            'easypaisa' => 'easypaisa',
            'safepay' => 'safepay',
            'nayapay' => 'nayapay',
            'payfast' => 'payfast',
            'raast' => 'raast',
        ][$key] ?? trim($name);
    }

    /**
     * Resolve a gateway driver by key (alias of driver()).
     *
     * @param string|null $name e.g. "jazzcash", "easypaisa". Null = default.
     */
    public function gateway(?string $name = null): GatewayDriver
    {
        $resolved = $name === null ? null : self::normaliseGatewayName($name);

        try {
            /** @var GatewayDriver $driver */
            $driver = $this->driver($resolved);
        } catch (\InvalidArgumentException $e) {
            throw GatewayException::fromResponse(
                'pakpay',
                'Unknown gateway [' . ($name ?? $this->getDefaultDriver()) . ']. Known gateways: '
                . 'jazzcash, easypaisa, safepay, nayapay, payfast, raast.'
            );
        }

        return $driver;
    }

    /**
     * Build the JazzCash driver instance.
     */
    protected function createJazzcashDriver(): GatewayDriver
    {
        return new JazzCashDriver($this->gatewayConfig('jazzcash'), $this->mode());
    }

    /**
     * Build the EasyPaisa driver instance.
     */
    protected function createEasypaisaDriver(): GatewayDriver
    {
        return new EasyPaisaDriver($this->gatewayConfig('easypaisa'), $this->mode());
    }

    /**
     * Build the Safepay driver instance.
     */
    protected function createSafepayDriver(): GatewayDriver
    {
        return new SafepayDriver($this->gatewayConfig('safepay'), $this->mode());
    }

    /**
     * Build the NayaPay driver instance.
     */
    protected function createNayapayDriver(): GatewayDriver
    {
        return new NayaPayDriver($this->gatewayConfig('nayapay'), $this->mode());
    }

    /**
     * Build the PayFast driver instance (scaffold).
     */
    protected function createPayfastDriver(): GatewayDriver
    {
        return new PayFastDriver($this->gatewayConfig('payfast'), $this->mode());
    }

    /**
     * Build the Raast driver instance (scaffold).
     */
    protected function createRaastDriver(): GatewayDriver
    {
        return new RaastDriver($this->gatewayConfig('raast'), $this->mode());
    }

    /**
     * Resolve the per-gateway config array.
     *
     * @return array<string, mixed>
     *
     * @throws GatewayException If the gateway is not configured.
     */
    protected function gatewayConfig(string $gateway): array
    {
        /** @var array<string, mixed>|null $config */
        $config = $this->config->get("pakpay.gateways.{$gateway}");

        if (! is_array($config)) {
            throw GatewayException::fromResponse($gateway, "No configuration found for gateway [{$gateway}] in config/pakpay.php.");
        }

        return $config;
    }

    /**
     * The global sandbox/production mode.
     */
    protected function mode(): string
    {
        $mode = $this->config->get('pakpay.mode', 'sandbox');
        $mode = is_string($mode) ? strtolower(trim($mode)) : '';

        if (! in_array($mode, ['sandbox', 'production'], true)) {
            throw GatewayException::fromResponse(
                'pakpay',
                "Invalid PAKPAY_MODE [{$mode}]: use 'sandbox' or 'production'. "
                . 'Refusing to guess, because a typo must never silently send real payments to a sandbox.'
            );
        }

        return $mode;
    }

    /**
     * Proxy: start a hosted checkout on the default gateway.
     */
    public function checkout(PaymentRequest $request): RedirectResponse
    {
        return $this->gateway()->checkout($request);
    }

    /**
     * Proxy: direct charge on the default gateway.
     */
    public function charge(PaymentRequest $request): PaymentResult
    {
        return $this->gateway()->charge($request);
    }

    /**
     * Proxy: verify a callback on the default gateway.
     */
    public function verifyCallback(Request $request): PaymentResult
    {
        return $this->gateway()->verifyCallback($request);
    }

    /**
     * Proxy: refund on the default gateway.
     *
     * Pass an idempotency key for a partial refund you may legitimately
     * repeat at the same amount; without one, the transaction id + amount
     * pair is the key and an identical repeat is refused.
     */
    public function refund(string $txnId, int $amount, ?string $idempotencyKey = null): RefundResult
    {
        return $this->gateway()->refund($txnId, $amount, $idempotencyKey);
    }

    /**
     * How much of a captured payment can still be refunded, in paisa.
     */
    public function remainingRefundable(int $paidAmount, int $alreadyRefunded): int
    {
        return max(0, $paidAmount - $alreadyRefunded);
    }

    /**
     * Guard a partial refund against refunding more than was captured.
     *
     * The package cannot know your order's refund history, so pass the
     * captured amount and the total already refunded from your own records.
     *
     * @throws GatewayException When the refund would exceed the captured amount.
     */
    public function assertPartialRefundAllowed(int $paidAmount, int $alreadyRefunded, int $refundAmount): void
    {
        if ($refundAmount <= 0) {
            throw GatewayException::fromResponse('pakpay', 'Refund amount must be a positive amount in paisa.');
        }

        if ($alreadyRefunded < 0 || $paidAmount < 0) {
            throw GatewayException::fromResponse('pakpay', 'Paid and already-refunded amounts must not be negative.');
        }

        if ($alreadyRefunded + $refundAmount > $paidAmount) {
            throw GatewayException::fromResponse(
                'pakpay',
                "Refund of {$refundAmount} paisa would exceed the captured amount: "
                . "{$alreadyRefunded} of {$paidAmount} paisa already refunded."
            );
        }
    }

    /**
     * Proxy: status inquiry on the default gateway.
     */
    public function status(string $txnId): PaymentStatus
    {
        return $this->gateway()->status($txnId);
    }
}
