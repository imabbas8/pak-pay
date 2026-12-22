## Summary

<!-- What this changes and why, in a few sentences. Link the issue it fixes. -->

**Gateway(s) affected:** jazzcash / easypaisa / safepay / nayapay / payfast / raast / none
**Mode tested:** sandbox / production / test suite only

## Checklist

Mirroring [CONTRIBUTING.md](../CONTRIBUTING.md):

- [ ] `composer test` passes.
- [ ] New behaviour comes with a test.
- [ ] Signing changes come with a known vector test, not only a comparison
      of the driver against itself.
- [ ] The code stays PHP 8.0 compatible: no native `enum`, no `readonly`,
      no `never` return type.
- [ ] Public methods and properties carry docblocks in the style of the
      surrounding code.
- [ ] Nothing was added to `composer.json`'s `require` without a good
      reason stated above.
- [ ] No real keys, secrets, signatures or customer data appear in the
      code, tests, fixtures or this description. Demo values only.
- [ ] Commit messages use a short imperative subject prefixed by type,
      for example `fix: normalise EasyPaisa return codes`.

## Gateway driver changes (delete if not applicable)

- [ ] Only flows the gateway actually supports are implemented. Everything
      else still throws `UnsupportedFlowException`. No result is faked.
- [ ] Incoming signatures are verified with `hash_equals()` before any
      field of the payload is read.
- [ ] Shared helpers on `AbstractGatewayDriver` are reused instead of
      re-implemented per driver.
- [ ] A new driver is registered with a `create<Name>Driver()` method on
      `PakPayManager` and has its config block in `config/pakpay.php`.
- [ ] Anything not confirmed against official documentation is marked with
      a `// VERIFY` comment.

## Tests

<!-- Paste the exact result, for example: 189 passed (446 assertions). -->
