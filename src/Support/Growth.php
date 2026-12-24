<?php

declare(strict_types=1);

namespace PakPay\PakPay\Support;

use PakPay\PakPay\DTOs\Customer;
use PakPay\PakPay\Exceptions\ValidationException;

/** Growth helpers: COD-to-online, recovery, subscriptions, qist, split, Urdu. */
final class Growth
{
    public static function whatsAppLink(Customer $c, string $url, string $shop = ''): string
    {
        $mobile = self::mobile($c);
        self::assertHttpsUrl($url);
        // Shop name goes inside the message text: strip newlines/control
        // characters so it cannot inject extra lines, and cap its length.
        $shop = trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $shop));
        $shop = trim((string) preg_replace('/\s+/u', ' ', $shop));
        if (mb_strlen($shop) > 80) {
            $shop = rtrim(mb_substr($shop, 0, 80));
        }
        $t = 'Assalam o Alaikum' . ($c->name ? ", {$c->name}" : '') . '! '
            . ($shop !== '' ? "{$shop} se " : '')
            . "aap ka order tayyar hai. Cash on delivery ki jagah online pay kar dein, asan hai: {$url}";

        return "https://wa.me/{$mobile}?text=" . rawurlencode($t);
    }

    public static function recoveryMessage(Customer $c, string $url): string
    {
        $mobile = self::mobile($c);
        self::assertHttpsUrl($url);

        return "https://wa.me/{$mobile}?text=" . rawurlencode(
            "Aap ki payment mukammal nahi hui. Dobara try karein, link ye hai: {$url}"
        );
    }

    private static function mobile(Customer $c): string
    {
        if (! $c->mobile) {
            throw new ValidationException('Customer mobile is required for WhatsApp link.', 'pakpay');
        }
        $m = (string) preg_replace('/\D/', '', $c->mobile);
        if (str_starts_with($m, '0')) {
            $m = '92' . substr($m, 1);
        }

        return $m;
    }

    private static function assertHttpsUrl(string $url): void
    {
        $scheme = strtolower((string) parse_url(trim($url), PHP_URL_SCHEME));
        $host = (string) parse_url(trim($url), PHP_URL_HOST);
        if ($scheme !== 'https' || $host === '') {
            throw new ValidationException('Payment link URL must be an https URL.', 'pakpay');
        }
    }

    /**
     * @return list<array{due: string, amount: int}>
     */
    public static function subscriptionSchedule(int $amount, string $every, int $count, string $start): array
    {
        if ($amount <= 0 || $count < 1 || $count > 600) {
            throw new ValidationException('Subscription amount/count invalid (count max 600).', 'pakpay');
        }
        $every = strtolower(trim($every));
        $step = ['weekly' => '+1 week', 'monthly' => '+1 month', 'yearly' => '+1 year'][$every] ?? null;
        if ($step === null) {
            throw new ValidationException('every must be weekly, monthly or yearly.', 'pakpay');
        }
        $start = trim($start);
        $d = \DateTimeImmutable::createFromFormat('!Y-m-d', $start);
        $errors = \DateTimeImmutable::getLastErrors();
        if ($d === false || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))
            || $d->format('Y-m-d') !== $start) {
            throw new ValidationException('Subscription start date must be a valid Y-m-d date.', 'pakpay');
        }
        $out = [];
        $day = (int) $d->format('d');
        for ($i = 0; $i < $count; $i++) {
            $cur = $d;
            if ($every !== 'weekly') {
                $last = (int) $cur->format('t');
                $cur = $cur->setDate((int) $cur->format('Y'), (int) $cur->format('m'), min($day, $last));
            }
            $out[] = ['due' => $cur->format('Y-m-d'), 'amount' => $amount];
            $d = $every === 'weekly' ? $d->modify($step) : $d->modify('first day of ' . $step);
        }

        return $out;
    }

    /**
     * @return list<array{qist: int, amount: int}>
     */
    public static function installments(int $total, int $months): array
    {
        if ($total <= 0 || $months < 1 || $months > 600 || $months > $total) {
            throw new ValidationException('Qist total/months invalid (months max 600).', 'pakpay');
        }
        $base = intdiv($total, $months);
        $rem = $total - $base * $months;
        $out = [];
        for ($i = 1; $i <= $months; $i++) {
            $out[] = ['qist' => $i, 'amount' => $base + ($i <= $rem ? 1 : 0)];
        }

        return $out;
    }

    /**
     * Split by percent with largest-remainder rounding: the leftover paisa
     * go to the shares with the largest fractional remainder (ties keep the
     * given order), a 0% share always gets exactly 0, and the parts always
     * sum to the total.
     *
     * @param array<string|int, int|float|string> $percents
     * @return array<string|int, int>
     */
    public static function split(int $total, array $percents): array
    {
        if ($total <= 0 || $percents === []) {
            throw new ValidationException('Split percents must total 100.', 'pakpay');
        }
        $clean = [];
        foreach ($percents as $key => $percent) {
            if (! is_numeric($percent) || ! is_finite((float) $percent)
                || (float) $percent < 0 || (float) $percent > 100) {
                throw new ValidationException('Split percents must each be a number between 0 and 100.', 'pakpay');
            }
            $clean[$key] = (float) $percent;
        }
        if (abs(array_sum($clean) - 100) > 0.001) {
            throw new ValidationException('Split percents must total 100.', 'pakpay');
        }
        $out = [];
        $remainders = [];
        $allocated = 0;
        $position = 0;
        foreach ($clean as $key => $percent) {
            $exact = $total * $percent / 100;
            $floor = (int) floor($exact);
            $out[$key] = $floor;
            $allocated += $floor;
            $remainders[] = ['key' => $key, 'fraction' => $exact - $floor, 'percent' => $percent, 'position' => $position++];
        }
        usort($remainders, static function (array $a, array $b): int {
            $byFraction = $b['fraction'] <=> $a['fraction'];

            return $byFraction !== 0 ? $byFraction : $a['position'] <=> $b['position'];
        });
        $leftover = $total - $allocated;
        foreach ($remainders as $entry) {
            if ($leftover <= 0) {
                break;
            }
            if ($entry['percent'] <= 0) {
                continue;
            }
            $out[$entry['key']]++;
            $leftover--;
        }

        return $out;
    }

    /** @return array<string, string> */
    public static function urduLabels(): array
    {
        return [
            'pending' => 'زیر التوا',
            'processing' => 'جاری ہے',
            'paid' => 'ادا شدہ',
            'failed' => 'ناکام',
            'cancelled' => 'منسوخ',
            'refunded' => 'واپس شدہ',
            'unknown' => 'نامعلوم',
            'amount' => 'رقم',
            'order' => 'آرڈر',
            'pay_now' => 'ابھی ادا کریں',
        ];
    }
}
