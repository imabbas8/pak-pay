<?php

use PakPay\PakPay\DTOs\{Customer};
use PakPay\PakPay\Facades\PakPay;
use PakPay\PakPay\Support\Growth;

it('builds COD WhatsApp link', function () {
    $u = Growth::whatsAppLink(new Customer('Ali', null, '03019680302'), 'https://pay.test/x', 'MyShop');
    expect($u)->toStartWith('https://wa.me/923019680302?text=')->toContain(rawurlencode('https://pay.test/x'));
});
it('subscription schedule monthly', function () {
    $s = Growth::subscriptionSchedule(49900, 'monthly', 3, '2026-01-31');
    expect($s)->toHaveCount(3)->and($s[0])->toBe(['due' => '2026-01-31','amount' => 49900]);
});
it('qist splits exactly', function () {
    $q = Growth::installments(100000, 3);
    expect(array_sum(array_column($q, 'amount')))->toBe(100000);
});
it('split payment exact', function () {
    expect(Growth::split(100001, ['seller' => 90,'platform' => 10]))->toBe(['seller' => 90000,'platform' => 10001]);
});
it('urdu labels + manager proxies', function () {
    expect(PakPay::urduLabels()['paid'])->toBe('ادا شدہ')
     ->and(PakPay::installments(300, 3)[0]['amount'])->toBe(100);
});
it('deep edge cases', function () {
    expect(Growth::subscriptionSchedule(100, 'monthly', 3, '2026-01-31')[1]['due'])->toBe('2026-02-28');
    expect(fn () => Growth::whatsAppLink(new Customer('Ali'), 'https://x'))->toThrow(\PakPay\PakPay\Exceptions\ValidationException::class);
    expect(fn () => Growth::split(1000, ['a' => 110,'b' => -10]))->toThrow(\PakPay\PakPay\Exceptions\ValidationException::class);
    expect(fn () => Growth::installments(100, 200))->toThrow(\PakPay\PakPay\Exceptions\ValidationException::class);
});
