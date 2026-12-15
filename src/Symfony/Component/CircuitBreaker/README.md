CircuitBreaker Component
========================

CircuitBreaker temporarily rejects calls to a failing dependency. Use one
breaker per logical dependency and keep it alive across calls. The caller
decides what to do when a call is rejected.

Use `execute()` for synchronous calls. For deferred work, call `acquire()`
before starting the operation and `complete()` when its outcome is known.
A success resets the consecutive failure count. An ignored outcome leaves
the count unchanged. The breaker never retries an operation.
