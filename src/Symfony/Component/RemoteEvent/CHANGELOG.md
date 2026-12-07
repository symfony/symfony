CHANGELOG
=========

8.3
---

 * Add `UnhandledRemoteEventException` for consumers to report that they do not handle a remote event; the message is then not retried
 * Add `RemoteEventConsumedEvent` and `RemoteEventUnhandledEvent`, dispatched by `ConsumeRemoteEventHandler` after a consumer ran

8.2
---

 * Add `RemoteEventBundle`, which provides the `remote_event` configuration and the services previously provided by `FrameworkBundle` under `framework.remote_event`
 * Add `clicked` and `unsubscribed` SMS event names
 * Make the `#[AsRemoteEventConsumer]` attribute repeatable

6.4
---

 * Mark the component as non experimental

6.3
---

 * Add the component (experimental)
