CHANGELOG
=========

8.3
---

 * [BC BREAK] Send AAD as Vault's `associated_data` parameter instead of `context`, which requires Vault 1.13 or later
 * Add the `derived` DSN option and the `$derivedKeys` argument of `TransitKms` for keys created with `derived=true`

8.2
---

 * Add the bridge as experimental
