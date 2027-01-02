CHANGELOG
=========

8.3
---

 * Add `UnhandledRemoteEventException` for consumers to report a remote event they do not handle
 * Add `RemoteEventConsumedEvent` and `RemoteEventUnhandledEvent`, dispatched by `ConsumeRemoteEventHandler` after a consumer ran
 * Allow several consumers to handle the same remote event name; they must be idempotent, as a failing one makes Messenger retry the whole message
 * Add the `$priority` argument to `#[AsRemoteEventConsumer]`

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
