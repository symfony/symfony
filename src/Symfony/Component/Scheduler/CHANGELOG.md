CHANGELOG
=========

8.3
---

 * Add `--next` and `--until` to `debug:scheduler` to preview upcoming runs in chronological order
 * Add `--format=json` to `debug:scheduler`
 * Add `isolated` and `timeout` options to `#[AsCronTask]` and `#[AsPeriodicTask]` to run a console command in a separate PHP process
 * Add `#[AsOneTimeTask]`, the `scheduler:run-one-time-tasks` and `debug:one-time-tasks` commands and the `scheduler.one_time_tasks` option, to run a command or a service once per environment after it is deployed

8.2
---

 * Resolve env vars at compile time in bundle options used to build the container
 * Use the global clock to resolve relative dates in the `$from` and `$until` arguments of `PeriodicalTrigger`
 * Add a `$clock` argument to `DebugCommand` to resolve relative dates in the `--date` option of `debug:scheduler`
 * Yield the message of a `RedispatchMessage` with a `RedispatchStamp`, and with a `TransportNamesStamp` when it names transports, instead of the `RedispatchMessage` itself
 * Register the listeners of `before()`, `after()` and `onFailure()` on the schedule itself, and deprecate the `$dispatcher` argument of `Schedule::__construct()`
 * Add `SchedulerBundle`, which provides the `scheduler` configuration and the services previously provided by `FrameworkBundle` under `framework.scheduler`
 * Add a "Next Run In" column to `debug:scheduler` showing the time until the next run
 * Add `env` option to `#[AsCronTask]` and `#[AsPeriodicTask]` to restrict a task to one or more environments
 * Add `stamps` option to `#[AsCronTask]` and `#[AsPeriodicTask]` to add Messenger stamps to the message scheduling the task
 * Add `ExcludeTimeOfDayTrigger` to exclude the same time window on every day
 * Deprecate `Schedule::with()`, use `add()` on a new `Schedule` instead
 * Add the `scheduler.use_messenger_routing` option and the `$useMessengerRouting` argument of `SchedulerTransport` and `SchedulerTransportFactory`, to send scheduled messages through the Messenger senders configured for their class
 * Deprecate not setting the `scheduler.use_messenger_routing` option, it will default to `true` in 9.0
 * Add `SerializedTrigger`, the trigger a `MessageContext` carries once its message has crossed a transport
 * Dispatch the scheduled message instead of its `RedispatchMessage` wrapper in `PreRunEvent`, `PostRunEvent` and `FailureEvent`
 * Add the `schedules` configuration option to make a schedule stateful or locked, and to process only its last missed run

8.1
---

 * Add `--sort` option to `debug:scheduler` to order recurring messages by next run date; with `--all`, rows with no next run date appear first

7.3
---

 * Add `TriggerNormalizer`
 * Throw exception when multiple schedule provider services are registered under the same scheduler name

7.2
---

 * Add capability to skip missed periodic tasks, only the last schedule will be called
 * Add MessageHandler returned result to `PostRunEvent`

6.4
---

 * Mark the component as non experimental
 * [BC BREAK] Add `from()` to `CheckpointInterface`
 * Add `--date` and `--all` options to the `schedule:debug` command
 * Allow setting timezone of next run date in CronExpressionTrigger
 * Add `AbstractTriggerDecorator`
 * Make `ScheduledStamp` "send-able"
 * Add `ScheduledStamp` to `RedispatchMessage`
 * Allow modifying Schedule instances at runtime
 * Add `MessageProviderInterface` to trigger unique messages at runtime
 * Add `PreRunEvent` and `PostRunEvent` events
 * Add `DispatchSchedulerEventListener`
 * Add `FailureEvent` event

6.3
---

 * Add the component as experimental
