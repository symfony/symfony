Idempotency Component
=====================

Idempotency lets a caller recover the result of a previous operation
when its response was lost. The application supplies a stable key and
decides which inputs to fingerprint.

**This component is experimental**.
[Experimental features](https://symfony.com/doc/current/contributing/code/bc.html#experimental-features)
are outside Symfony's backward compatibility promise.

Authorize each attempt before looking up a result. Scope keys by tenant,
principal and operation as appropriate. Never put credentials in keys.
