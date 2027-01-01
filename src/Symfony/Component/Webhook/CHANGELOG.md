CHANGELOG
=========

8.3
---

 * Add `OutboundWebhookDataCollector` to show outgoing webhook attempts in the profiler
 * Add `WebhookReceivedEvent` and `WebhookRejectedEvent`, dispatched by the webhook controller when a delivery is accepted or rejected by its request parser
 * Add `WebhookDeliveryStamp` to the `ConsumeRemoteEventMessage` messages dispatched by the webhook controller, to identify the delivery they come from
 * Add `InboundWebhookDataCollector` to show inbound webhook deliveries in the profiler
 * Deprecate `RequestParserInterface::createRejectedResponse()`, throw a `RejectWebhookException` from `parse()` instead
 * Add `routing.<type>.message_bus` to select the message bus for each incoming webhook

8.2
---

 * Resolve env vars at compile time in bundle options used to build the container
 * Add `TraceableTransport` to record the webhooks sent through a transport
 * Add `Test\RequestFactory` to create the requests that the generic request parser accepts
 * Deprecate the `RequestParser` autowiring alias, use the `webhook.request_parser` service or `#[Target('webhook')]` with `RequestParserInterface` instead
 * Add `WebhookBundle`, which provides the `webhook` configuration and the services previously provided by `FrameworkBundle` under `framework.webhook`
 * Add the `webhook.no_private_network` and `webhook.http_client` options
 * Add a `Webhook-Timestamp` header to webhook requests, and the `webhook.timestamp_header_name` option to name it
 * Add support for the [Standard Webhooks](https://www.standardwebhooks.com/) signature scheme with the `SignatureFormat` enum and the `webhook.signature_format` and `webhook.timestamp_tolerance` options
 * Make the `webhook.routing.*.service` option default to `webhook.request_parser`

8.0
---

 * Add argument `$request` to `RequestParserInterface::createSuccessfulResponse()` and `RequestParserInterface::createRejectedResponse()`

7.2
---

 * Make `AbstractRequestParserTestCase` compatible with PHPUnit 10+
 * Add `PayloadSerializerInterface` with implementations to decouple the remote event handling from the Serializer component
 * Add optional `$request` argument to `RequestParserInterface::createSuccessfulResponse()` and `RequestParserInterface::createRejectedResponse()`
 * [BC BREAK] Change return type of `RequestParserInterface::parse()` from `RemoteEvent|null` to `RemoteEvent|array<RemoteEvent>|null`

6.4
---

 * Mark the component as non experimental

6.3
---

 * Add the component (experimental)
