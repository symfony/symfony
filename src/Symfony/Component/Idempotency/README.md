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

Storage
-------

Use InMemoryStorage for tests in a single process. For independent workers
on one host, give each worker a dedicated PDO SQLite connection to the same
file. Call PdoStorage::setup() once before accepting work. The database must
support SQLite UPSERT. Use a common clock and protect the file as application
data. Results are stored in plaintext.

A unique insert claims a new key. Conditional updates compare the previous
version. No database lock is held across the callback. A separate connection
cannot commit an external effect or a business transaction atomically with
the result. Propagate the same stable key to providers that support it.

The result must be JSON-compatible scalar data, null or arrays (up to 32
levels and 64 KiB encoded). Completed results expire relative to completion.
Expired keys are replaced on reuse. This prototype does not prune unused
records. Bound key creation at the application boundary.
