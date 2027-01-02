OpenTelemetry Bridge
====================

This experimental bridge connects Symfony to the [OpenTelemetry PHP API](https://opentelemetry.io/docs/languages/php/instrumentation/).
The application supplies a tracer and an optional meter. It owns the SDK, sampling, exporters and shutdown.
Each integration is opt-in. Avoid wrapping an operation that your application already instruments.

## Integrations

* `HttpKernel\TracingHttpKernel` wraps the main request until `handle()` returns. The server span excludes response streaming and termination. Pass `true` as the fourth argument only at a trusted boundary to extract an incoming W3C `traceparent`.
* `Messenger\TracingSender` wraps an individual asynchronous sender. It replaces stale trace stamps before serialization. Keep the receiver separate. This prototype does not implement the batch sender interface.
* `Messenger\TracingMiddleware` belongs before the handler middleware on a trusted worker bus. It scopes one consumer span to processing a received message and restores the previous context on return or exception. It skips batch flush calls. Processing time does not include deferred acknowledgement.
* `HttpClient\TracingHttpClient` starts one client span per request. Wrap the retry client to observe one logical operation. A timeout chunk that can be resumed keeps the span open. Consumption, cancellation or failure ends it. Set buffering options on the decorator or the request.
* `Monolog\TraceContextProcessor` adds `trace_id` and `span_id` to a Monolog 3 record inside a trace.

For HTTP propagation, pass an explicit list of trusted origins to the client decorator and set `max_redirects` to zero. Use absolute URLs and a dedicated client that does not rewrite destinations or fail over to unrelated hosts. Put application trace headers on the outer decorator or the request so it can see them. Only `traceparent` is forwarded. The bridge does not propagate baggage or trace state.

## Measurements

The four duration histograms use seconds. `http.server.request.duration` and `http.client.request.duration` carry the normalized method and available status code. `symfony.messenger.send.duration` and `symfony.messenger.process.duration` cover transport send and middleware execution. Each has a bounded `symfony.outcome` attribute. The bridge omits URLs, bodies, header values, message contents and exception text. The application remains responsible for the contents of its own logs.

Install the relevant Symfony components and Monolog separately. This prototype uses manual wiring and has no FrameworkBundle extension. The integration tests in `Tests/BridgeTest.php` use SDK in-memory exporters.
