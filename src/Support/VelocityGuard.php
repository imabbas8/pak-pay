<?php

declare(strict_types=1);

namespace PakPay\PakPay\Support;

use Illuminate\Support\Facades\Cache;
use PakPay\PakPay\DTOs\PaymentRequest;
use PakPay\PakPay\Exceptions\GatewayException;

/**
 * Optional fraud/velocity guard (off by default).
 *
 * config pakpay.fraud: max_attempts_per_mobile_per_hour,
 * max_attempts_per_order_per_hour, max_amount (paisa ceiling),
 * blocked_mobiles (list). Counts payment attempts (checkout/charge)
 * before money moves; exceeding a cap throws before the gateway call.
 */
final class VelocityGuard
{
    public static function check(PaymentRequest $request): void
    {
        $fraud = (array) config('pakpay.fraud', []);
        if (! ($fraud['enabled'] ?? false)) {
            return;
        }

        $maxAmount = (int) ($fraud['max_amount'] ?? 0);
        if ($maxAmount > 0 && $request->amount > $maxAmount) {
            throw GatewayException::fromResponse('pakpay',
                "Amount {$request->amount} paisa exceeds the configured fraud ceiling of {$maxAmount} paisa.");
        }

        $mobile = $request->customer?->mobile;
        $blocked = array_map('strval', (array) ($fraud['blocked_mobiles'] ?? []));
        if ($mobile !== null && in_array($mobile, $blocked, true)) {
            throw GatewayException::fromResponse('pakpay', 'This mobile number is blocked from payments.');
        }

        self::hit('order:'.hash('sha256', $request->orderId),
            (int) ($fraud['max_attempts_per_order_per_hour'] ?? 0), 'order');
        if ($mobile !== null) {
            self::hit('mobile:'.hash('sha256', $mobile),
                (int) ($fraud['max_attempts_per_mobile_per_hour'] ?? 0), 'mobile number');
        }
    }

    private static function hit(string $key, int $limit, string $label): void
    {
        if ($limit <= 0) {
            return;
        }
        $cacheKey = 'pakpay:velocity:'.$key;
        Cache::add($cacheKey, 0, 3600);
        if ((int) Cache::increment($cacheKey) > $limit) {
            throw GatewayException::fromResponse('pakpay',
                "Too many payment attempts for this {$label} in the last hour. Please try again later.");
        }
    }
}
