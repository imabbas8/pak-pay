<?php

declare(strict_types=1);

namespace PakPay\PakPay\Support;

/**
 * Renders the self-submitting POST form that carries a customer to a hosted
 * payment page.
 *
 * Hosted gateways (JazzCash, EasyPaisa, NayaPay) expect a browser form POST,
 * which an HTTP 302 cannot perform. Both the package redirect route and the
 * drivers that expose their own form HTML render it through here, so the markup
 * and — more importantly — the escaping live in exactly one place.
 */
final class AutoSubmitForm
{
    /**
     * Build a complete HTML document that POSTs the given fields on load.
     *
     * Every attribute value is escaped with ENT_QUOTES; the fields come from a
     * signed gateway payload, but they are still rendered into markup and are
     * treated as untrusted here.
     *
     * @param string                $action The gateway URL to POST to.
     * @param array<string, string> $fields Hidden form fields.
     * @param string                $label  Label of the visible fallback button.
     */
    public static function render(string $action, array $fields, string $label = 'Continue to payment'): string
    {
        $inputs = '';

        foreach ($fields as $name => $value) {
            $inputs .= sprintf(
                '<input type="hidden" name="%s" value="%s">',
                htmlspecialchars((string) $name, ENT_QUOTES),
                htmlspecialchars((string) $value, ENT_QUOTES)
            );
        }

        // The message and button are always visible, not only inside
        // <noscript>: if a Content Security Policy blocks the inline script,
        // JavaScript is still enabled so <noscript> stays hidden, and the
        // customer would otherwise be left on a blank page with no way to
        // continue. The script only speeds up the normal case, and its
        // submitted guard stops a double click posting the payment twice.
        return sprintf(
            '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8">'
            . '<meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<title>Redirecting to payment…</title></head>'
            . '<body><main style="font-family:system-ui,sans-serif;text-align:center;margin-top:3rem;padding:0 1rem">'
            . '<form id="pakpay-redirect-form" method="POST" action="%s">%s'
            . '<p role="status">Redirecting to payment. If you are not redirected, use the button below.</p>'
            . '<noscript><p>JavaScript is disabled. Use the button below to continue.</p></noscript>'
            . '<button id="pakpay-redirect-button" type="submit">%s</button>'
            . '</form></main>'
            . '<script>(function () {'
            . 'var form = document.getElementById(\'pakpay-redirect-form\');'
            . 'var button = document.getElementById(\'pakpay-redirect-button\');'
            . 'var submitted = false;'
            . 'form.addEventListener(\'submit\', function (event) {'
            . 'if (submitted) { event.preventDefault(); return; }'
            . 'submitted = true;'
            . 'window.setTimeout(function () { button.disabled = true; }, 0);'
            . '});'
            . 'if (form.requestSubmit) { form.requestSubmit(); }'
            . 'else { submitted = true; button.disabled = true; form.submit(); }'
            . '})();</script>'
            . '</body></html>',
            htmlspecialchars($action, ENT_QUOTES),
            $inputs,
            htmlspecialchars($label, ENT_QUOTES)
        );
    }
}
