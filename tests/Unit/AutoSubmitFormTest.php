<?php

declare(strict_types=1);

use PakPay\PakPay\Support\AutoSubmitForm;

it('renders a form that posts every field to the gateway', function (): void {
    $html = AutoSubmitForm::render('https://gateway.test/pay', [
        'pp_Amount' => '10000',
        'pp_SecureHash' => 'ABCDEF',
    ]);

    expect($html)->toContain('action="https://gateway.test/pay"')
        ->and($html)->toContain('method="POST"')
        ->and($html)->toContain('name="pp_Amount" value="10000"')
        ->and($html)->toContain('name="pp_SecureHash" value="ABCDEF"')
        ->and($html)->toContain('form.requestSubmit()');
});

it('escapes field names, values and the action URL', function (): void {
    $html = AutoSubmitForm::render(
        'https://gateway.test/pay?a="><script>alert(1)</script>',
        ['"><script>x</script>' => '"><img src=x onerror=alert(1)>']
    );

    expect($html)->not->toContain('<script>alert(1)</script>')
        ->and($html)->not->toContain('<script>x</script>')
        ->and($html)->not->toContain('<img src=x')
        ->and($html)->toContain('&lt;script&gt;')
        ->and($html)->toContain('&quot;&gt;');
});

it('offers a no-JavaScript fallback button with the given label', function (): void {
    $html = AutoSubmitForm::render('https://gateway.test/pay', [], 'Continue to JazzCash');

    expect($html)->toContain('<noscript>')
        ->and($html)->toContain('Continue to JazzCash');
});

it('shows the fallback button even when JavaScript is enabled but the script is blocked', function (): void {
    $html = AutoSubmitForm::render('https://gateway.test/pay', [], 'Continue to JazzCash');

    // A Content Security Policy can block the inline script while JavaScript
    // stays enabled, which keeps <noscript> hidden. The button and the
    // redirecting message must therefore live outside <noscript>.
    expect(preg_match('/<noscript>(?:(?!<\/noscript>).)*<button/s', $html))->toBe(0)
        ->and($html)->toContain('<button id="pakpay-redirect-button" type="submit">Continue to JazzCash</button>')
        ->and($html)->toContain('<p role="status">Redirecting to payment.')
        ->and($html)->not->toContain('onload=');
});

it('guards against submitting the payment form twice', function (): void {
    $html = AutoSubmitForm::render('https://gateway.test/pay', []);

    expect($html)->toContain("form.addEventListener('submit'")
        ->and($html)->toContain('if (submitted) { event.preventDefault(); return; }')
        ->and($html)->toContain('button.disabled = true');
});

it('escapes the fallback button label', function (): void {
    $html = AutoSubmitForm::render('https://gateway.test/pay', [], '"><script>alert(1)</script>');

    expect($html)->not->toContain('<script>alert(1)</script>')
        ->and($html)->toContain('&lt;script&gt;alert(1)&lt;/script&gt;');
});
