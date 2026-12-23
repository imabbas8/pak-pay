<?php

namespace PakPay\PakPay\Support;

use PakPay\PakPay\DTOs\Customer;
use PakPay\PakPay\Exceptions\ValidationException;

/** Growth helpers: COD-to-online, recovery, subscriptions, qist, split, Urdu. */
class Growth
{
    public static function whatsAppLink(Customer $c, string $url, string $shop = ''): string
    {
        if (!$c->mobile) {
            throw new ValidationException('pakpay', 'Customer mobile is required for WhatsApp link.');
        }
        $m = preg_replace('/\D/', '', $c->mobile);
        if (str_starts_with($m, '0')) {
            $m = '92'.substr($m, 1);
        }
        $t = "Assalam o Alaikum".($c->name ? ", {$c->name}" : "")."! ".($shop ? "{$shop} se " : "")."aap ka order tayyar hai. Cash on delivery ki jagah online pay kar dein, asan hai: {$url}";
        return "https://wa.me/{$m}?text=".rawurlencode($t);
    }
    public static function recoveryMessage(Customer $c, string $url): string
    {
        if (!$c->mobile) {
            throw new ValidationException('pakpay', 'Customer mobile is required for WhatsApp link.');
        }
        $m = preg_replace('/\D/', '', $c->mobile);
        if (str_starts_with($m, '0')) {
            $m = '92'.substr($m, 1);
        }
        return "https://wa.me/{$m}?text=".rawurlencode("Aap ki payment mukammal nahi hui. Dobara try karein, link ye hai: {$url}");
    }
    public static function subscriptionSchedule(int $amount, string $every, int $count, string $start): array
    {
        if ($amount <= 0 || $count < 1) {
            throw new ValidationException('pakpay', 'Subscription amount/count invalid.');
        }
        $step = ['weekly' => '+1 week','monthly' => '+1 month','yearly' => '+1 year'][$every] ?? null;
        if (!$step) {
            throw new ValidationException('pakpay', 'every must be weekly, monthly or yearly.');
        }
        $d = new \DateTimeImmutable($start);
        $out = [];
        $day = (int)$d->format('d');
        for ($i = 0;$i < $count;$i++) {
            $cur = $d;
            if ($every !== 'weekly') {
                $last = (int)$cur->format('t');
                $cur = $cur->setDate((int)$cur->format('Y'), (int)$cur->format('m'), min($day, $last));
            }$out[] = ['due' => $cur->format('Y-m-d'),'amount' => $amount];
            $d = $every === 'weekly' ? $d->modify($step) : $d->modify('first day of '.$step);
        }return $out;
    }
    public static function installments(int $total, int $months): array
    {
        if ($total <= 0 || $months < 1 || $months > $total) {
            throw new ValidationException('pakpay', 'Qist total/months invalid.');
        }
        $base = intdiv($total, $months);
        $rem = $total - $base * $months;
        $out = [];
        for ($i = 1;$i <= $months;$i++) {
            $out[] = ['qist' => $i,'amount' => $base + ($i <= $rem ? 1 : 0)];
        }return $out;
    }
    public static function split(int $total, array $percents): array
    {
        if ($total <= 0 || !$percents || min($percents) < 0 || abs(array_sum($percents) - 100) > 0.001) {
            throw new ValidationException('pakpay', 'Split percents must total 100.');
        }
        $out = [];
        $left = $total;
        $keys = array_keys($percents);
        foreach ($keys as $i => $k) {
            $v = $i === count($keys) - 1 ? $left : (int)floor($total * $percents[$k] / 100);
            $out[$k] = $v;
            $left -= $v;
        }return $out;
    }
    public static function urduLabels(): array
    {
        return ['paid' => 'ادا شدہ','pending' => 'زیر التوا','failed' => 'ناکام','refunded' => 'واپس','amount' => 'رقم','order' => 'آرڈر','pay_now' => 'ابھی ادا کریں'];
    }
}
