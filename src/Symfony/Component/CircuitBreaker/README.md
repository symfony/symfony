CircuitBreaker Component
========================

CircuitBreaker temporarily rejects calls to a failing dependency. Use one
breaker per logical dependency and keep it alive across calls. The caller
decides what to do when a call is rejected.

**This Component is experimental**.
[Experimental features](https://symfony.com/doc/current/contributing/code/experimental.html)
are not covered by Symfony's
[Backward Compatibility Promise](https://symfony.com/doc/current/contributing/code/bc.html).

Use `execute()` for synchronous calls. For deferred work, call `acquire()`
before starting the operation and `complete()` when its outcome is known.
A success resets the consecutive failure count. An ignored outcome leaves
the count unchanged. The breaker never retries an operation.

    use Symfony\Component\CircuitBreaker\CircuitBreaker;
    use Symfony\Component\CircuitBreaker\Exception\CircuitOpenException;
    use Symfony\Component\CircuitBreaker\Storage\InMemoryStateStore;

    $shipping = new CircuitBreaker(new InMemoryStateStore(
        failureThreshold: 5,
        recoveryTimeout: 30,
        probeLease: 10,
    ));

    try {
        return $shipping->execute(fn () => $provider->quote($order));
    } catch (CircuitOpenException) {
        return $this->cachedQuoteFor($order);
    }

After five consecutive failures the next call is rejected for 30 seconds.
The first call after the cooldown is a recovery probe. If it does not finish
within ten seconds, another caller may probe. The lease cannot stop network
I/O. Expired and duplicate results are ignored.

The in-memory store only coordinates callers sharing that instance, such as
jobs in a long-running worker. It cannot coordinate separate workers or
PHP-FPM requests. All thrown exceptions count by default. Supply a
FailureClassifierInterface to exclude application errors.

HTTP requests
-------------

    use Symfony\Component\CircuitBreaker\Bridge\HttpClient\CircuitBreakerHttpClient;
    use Symfony\Component\HttpClient\RetryableHttpClient;

    $client = new CircuitBreakerHttpClient(new RetryableHttpClient($scopedClient), $shipping);
    $response = $client->request('GET', '/quote');
    $content = $response->getContent(false);

Use a dedicated client for the protected operation. The breaker counts a
5xx response as a failure as soon as the final headers arrive, even if you
skip the body. It also counts terminal transport errors. Other responses
remain pending until the last chunk. Cancellation of a pending request and
4xx responses leave the failure count unchanged. You can resume streaming
after an idle timeout.

Messenger
---------

    use Symfony\Component\CircuitBreaker\Bridge\Messenger\CircuitBreakerSender;

    $sender = new CircuitBreakerSender($brokerSender, $brokerBreaker);
    $sentEnvelope = $sender->send($envelope);

Wrap only the sender. A rejected publish throws a Messenger transport
exception before the broker is contacted. The receiver and the worker
retain responsibility for acknowledgements and retries.

Mailer
------

    use Symfony\Component\CircuitBreaker\Bridge\Mailer\CircuitBreakerTransport;
    use Symfony\Component\Mailer\Transport\FailoverTransport;

    $transport = new FailoverTransport([
        new CircuitBreakerTransport($primary, $primaryBreaker),
        new CircuitBreakerTransport($backup, $backupBreaker),
    ]);

Each provider has its own breaker. An open circuit raises a Mailer transport
exception so failover can select another provider. A recovery attempt can
only happen when the failover policy selects that provider again.
