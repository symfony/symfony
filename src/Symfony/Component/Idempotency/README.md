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

Recovery
--------

    use Symfony\Component\Idempotency\Idempotency;
    use Symfony\Component\Idempotency\IdempotencyKey;
    use Symfony\Component\Idempotency\Storage\PdoStorage;

    $guard = new Idempotency(new PdoStorage($connection));
    $key = new IdempotencyKey('tenant-42:charge', $attemptId);
    $receipt = $guard->execute($key, fn () => [
        'id' => $provider->charge($amount, idempotencyKey: $attemptId)->id,
    ], fingerprint: $canonicalPaymentInput);

Concurrent calls report OperationInProgressException. A different fingerprint
conflicts while the key is retained. A lost result or an abandoned claim
requires reconciliation. The execution deadline is checked on access and
does not cancel the original operation.

On UnknownOutcomeException, an authorized application can use the exception's
version to confirm a verified result with confirmResult($key, $version, $result).
Call allowRetry($key, $version) only after establishing that the previous
attempt had no effect and cannot still succeed. Keep unresolved records and
audit these decisions. A version guards against races and conveys no authority.

The manual begin() API returns a Replay or an ExecutionPermit. Call complete()
or fail() only for a permit. The synchronous executor treats exceptions as
uncertain. Use FailureDisposition::SafeToRetry only for known safe failures.

HTTP
----

Register Bridge\HttpKernel\IdempotencyListener after authorization. Use
#[Idempotent('charge')] on a main controller returning an array. The listener
requires an Idempotency-Key header and creates a fresh JSON response (200)
on every success. Conflicting inputs, active claims and unknown outcomes
produce HTTP 409. The application supplies two closures to derive a scoped
key from the request, operation and header, and a fingerprint from all
relevant request inputs. Check access on every request outside the controller
because a replay skips its body. Keep response headers and cookies out of
the stored result.

Messenger
---------

Register Bridge\Messenger\IdempotentHandler for one explicit message class
and pass a single handler closure, a key resolver and a fingerprint resolver.
Use the same business scope, attempt ID, canonical input and result shape
as the HTTP endpoint when both entry points represent the same operation.
A redelivery can replay a stored result. A conflict, an unknown outcome or
a failure to persist the outcome stops retries via Messenger's
UnrecoverableMessageHandlingException. An active claim leaves the normal
retry policy in place. The decorator does not acknowledge messages.
