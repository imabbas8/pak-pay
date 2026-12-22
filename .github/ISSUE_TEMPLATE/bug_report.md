---
name: Bug report
about: Something in PakPay does not work as documented
title: "[Bug] "
labels: bug
---

<!--
Never share secrets in an issue. Do not paste merchant passwords, integrity
salts, hash keys, API keys, secret keys, webhook secrets, secured keys,
signatures computed with real keys, CNIC numbers, or customer names, phone
numbers and email addresses. Redact every payload before posting: replace
secret and personal values with REDACTED and keep only the field names and
the shape of the data. If you already posted a real secret, rotate it with
the gateway first, then edit the issue.
-->

**Gateway:** jazzcash / easypaisa / safepay / nayapay / payfast / raast / custom driver
**Mode:** sandbox / production
**PakPay version:**
**PHP version:**
**Laravel version:**

**What happened:**

**What you expected:**

**Steps or code to reproduce:**
<!-- Demo values only. No real keys or customer data. -->

```php
// Minimal reproduction here
```

**Redacted payload or error output (if relevant):**
<!-- Field names and shape only. Secret and personal values replaced with REDACTED. -->

```text

```

**Anything else:**
<!-- For example: does `php artisan pakpay:doctor` report a problem? -->
