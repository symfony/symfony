UPGRADE FROM 8.2 to 8.3
=======================

Symfony 8.3 is a minor release. According to the Symfony release process, there should be no significant
backward compatibility breaks. Minor backward compatibility breaks are prefixed in this document with
`[BC BREAK]`. Make sure your code is compatible with these entries before upgrading.
Read more about this in the [Symfony documentation](https://symfony.com/doc/8.3/setup/upgrade_minor.html).

If you're upgrading from a version below 8.2, follow the [8.2 upgrade guide](UPGRADE-8.2.md) first.

AssetMapper
-----------

 * Passing no `--target` option to `importmap:update` is deprecated.
   Pass `--target=latest` to keep updating to the latest version, including major releases, or `--target=compatible` to adopt the Symfony 9.0 default.
   The `compatible` target uses a Composer-style caret constraint based on each installed version: `1.2.3` is treated as `^1.2.3`, `0.2.3` as `^0.2.3`, and `0.0.3` as `^0.0.3`.
   Use `--target=patch` to stay within the installed minor version, or `--target=minor` to stay within the installed major version.
   The configured minimum release age applies to every target.

BrowserKit
----------

 * `AbstractBrowser::setMaxRedirects()` now allows the given number of redirects. Before, `setMaxRedirects(1)` followed two redirects.
   If a test fails with "The maximum number (1) of redirections was reached.", increase the limit by one.
 * `CookieJar::updateFromSetCookie()` and `CookieJar::updateFromResponse()` no longer split comma-separated cookies. Send each cookie in a separate `Set-Cookie` header.
 * `Cookie::fromString()` converts cookie domains to lowercase and removes their leading dot. `CookieJar` handles these spellings as the same domain.
   If you store serialized `CookieJar` objects, discard them when you upgrade. They can contain domains with a leading dot, and responses don't update these cookies anymore.
 * `Cookie::fromString()` treats a header without `=` as a nameless cookie, and `HttpBrowser` sends nameless cookies as their value only. Cookies whose name and value are both empty are rejected.
 * `Cookie::fromString()` rejects control bytes other than tabs, and cookies whose name and value exceed 4096 bytes. Attribute values longer than 1024 bytes are ignored.
 * `Cookie::fromString()` reads the `Expires` attribute as browsers do. Dates are always in UTC, even when they have another time zone.
   Dates with a numeric month like `31-07-2020`, dates without a time and relative dates like `tomorrow` are ignored.
 * `Cookie::fromString()` limits the lifetime of cookies to 400 days.
   If a test checks that a cookie expires later than that, check the `Set-Cookie` header of the response instead of the cookie jar.

Cache
-----

 * `DoctrineDbalAdapter`, `PdoAdapter` and `PdoTagAwareAdapter` now create the lifetime and time columns as 64-bit integers.
   Existing tables are not changed.
   On PostgreSQL and SQL Server, their `INT` columns overflow on 2038-01-19, and saving an item fails after that date.
   If you use `DoctrineDbalAdapter` and the table is managed by Doctrine Migrations or `doctrine:schema:update`, they generate the change for you.
   Otherwise, change the columns yourself (adapt `cache_items`, `item_lifetime` and `item_time` if you configured other names):

   ```sql
   -- PostgreSQL
   ALTER TABLE cache_items ALTER COLUMN item_lifetime TYPE BIGINT, ALTER COLUMN item_time TYPE BIGINT;

   -- SQL Server
   ALTER TABLE cache_items ALTER COLUMN item_lifetime BIGINT;
   ALTER TABLE cache_items ALTER COLUMN item_time BIGINT NOT NULL;
   ```

   Since the table only contains cached data, you can also drop it: the adapter creates it again on the next save.
   Tables on MySQL, Oracle and SQLite can be kept as they are, since their columns can store timestamps until 2106 at least.
 * Deprecate nesting `DeflateMarshaller` decorators. Use a single decorator and clear the affected cache pool.
 * Add argument `$key` to `MarshallerInterface::unmarshall()`.
   Adapters must pass the key that they gave to `marshall()` for the value, and decorators must forward it.
   When an adapter doesn't pass it, the values signed by `SigningMarshaller` are cache misses.
 * `EarlyExpirationHandler` now requires signed messages.
   If you route `EarlyExpirationMessage` to a transport, set the `sign` option of this transport to `true`.
   Do it only when its queue contains no unsigned message, or route these messages to a new transport:

   ```yaml
   messenger:
       transports:
           async_signed:
               dsn: '%env(MESSENGER_SIGNED_TRANSPORT_DSN)%'
               sign: true
       routing:
           Symfony\Component\Cache\Messenger\EarlyExpirationMessage: async_signed
   ```

DependencyInjection
-------------------

 * Deprecate registering bundles that have constructor parameters, use the configuration of the bundle or container parameters instead.
   The kernel caches the list of its bundles, and creates them by itself on the next boots.

DoctrineBridge
--------------

 * Deprecate the `getName()` methods of `UuidType`, `UlidType`, `DatePointType`, `DayPointType` and `TimePointType`,
   use their `NAME` constants instead

   *Before*
   ```php
   use Symfony\Bridge\Doctrine\Types\UuidType;

   $name = (new UuidType())->getName();
   ```

   *After*
   ```php
   $name = UuidType::NAME;
   ```

 * Deprecate `AbstractUidType::requiresSQLCommentHint()` without replacement, as it is not used by Doctrine DBAL 4;
   remove overrides of and calls to this method from your `AbstractUidType` subclasses

ErrorHandler
------------

 * Deprecate `ErrorHandler::setDefaultLogger()`, `setLoggers()`, `throwAt()`, `scopeAt()`, `traceAt()` and `screamAt()`.
   These methods keep their current behavior in 8.x and will be removed in 9.0.
   Use `configure()` to set your PHP logger, deprecation logger and debug mode:

   ```php
   use Symfony\Component\ErrorHandler\ErrorHandler;

   $handler = ErrorHandler::register(new ErrorHandler(null, $debug));
   $handler->configure($logger, $deprecationLogger, $debug);
   ```

   Passing `null` as the deprecation logger sends deprecations to your PHP logger.
   Pass a `Psr\Log\NullLogger` instead to discard deprecation logs.
   Remove your old setter calls when switching to `configure()`.
   Loggers explicitly assigned with the old methods keep priority in 8.x.

   Pass `false` as the fourth argument to log warnings and notices instead of throwing:

   ```php
   $handler->configure($logger, $deprecationLogger, $debug, false);
   ```

   Pass `true` to convert reported PHP errors to `\ErrorException`, or `null` to keep the current conversion policy.
   Deprecations never throw; `E_USER_ERROR` and `E_RECOVERABLE_ERROR` always throw.
   To select PHP severities to log, pass a severity mask as the fifth argument.
   You can also pass a severity-to-log-level map:

   ```php
   use Psr\Log\LogLevel;

   $handler->configure($logger, $deprecationLogger, $debug, null, [
       E_WARNING => LogLevel::ERROR,
       E_USER_WARNING => LogLevel::ERROR,
       E_DEPRECATED => LogLevel::INFO,
       E_USER_DEPRECATED => LogLevel::INFO,
   ]);
   ```

   Replace custom per-severity logger assignments with a PSR-3 logger that delegates to your chosen loggers.
   PHP error records contain the error under `$context['exception']`.
   Call `getSeverity()` on `\ErrorException` or `SilencedErrorContext` to choose the logger.
   Handle other throwables as uncaught exceptions.

   Pass at least one logger to apply `$debug` to PHP error diagnostics.
   The constructor's `$debug` argument still controls fallback HTML rendering.
   Configure PHP's `zend.exception_ignore_args` setting to control argument collection by the engine.
   With `$debug` set to `false`, logged PHP errors omit trace arguments.
   Thrown errors keep the trace provided by PHP.
   With `$debug` set to `false`, each deprecation is logged only once.
   `configure()` keeps the default tracing policy.
   Remove old `scopeAt()`, `traceAt()` and `screamAt()` calls to use the diagnostic defaults.
   In 8.x, switching to production diagnostics preserves previously enabled silenced-error collection.
   Arbitrary severity masks for conversion, argument retention, traces and silenced errors have no replacement.
   Keep such custom policies in your own error handler if you need them.

 * Add argument `$log` to `ErrorHandler::setExceptionHandler()`.
   Pass `false` when your custom exception handler logs exceptions itself:

   ```php
   $handler->setExceptionHandler($exceptionHandler, false);
   ```

   Configure logging before installing this callback.

   In 8.x, this also disables PHP error loggers for fatal errors and severities that are converted to exceptions.

Form
----

 * Add `guessMinLength()` method to `FormTypeGuesserInterface`
 * The normalized data of `NumberType` and `MoneyType` is now a numeric string instead of a float when the `input` option is `string`, except for a `MoneyType` with a `divisor` other than 1. Listeners of the `SUBMIT` event must set a numeric string too
 * Deprecate not implementing `collectRenderingTrace()` in classes implementing `FormDataCollectorInterface`; the method will be added to the interface in 9.0

HttpClient
----------

 * Deprecate sending credentials from the default options to an origin other than the one of the default `base_uri` option.
   This covers the `auth_basic`, `auth_bearer` and `auth_ntlm` options and the `Authorization` and `Cookie` headers given to `HttpClient::create()`, to `withOptions()` or in the `http_client.default_options` configuration.
   Such credentials are sent to every URL the client requests, even when an absolute URL points to another host.
   In 9.0, they will only be sent to the origin of the default `base_uri` option.
   Set `base_uri` to the origin they belong to (absolute URLs keep working), pass them as options of the request, or use `ScopingHttpClient::forBaseUris()`.
   In the `http_client` configuration, move them to a scoped client that has a `base_uri`.

   *Before*
   ```php
   $client = HttpClient::create(['auth_bearer' => $token]);
   ```

   *After*
   ```php
   $client = HttpClient::create(['base_uri' => 'https://api.example.com/', 'auth_bearer' => $token]);
   ```

 * Deprecate setting the `Authorization` and `Cookie` headers in the `http_client.default_options` configuration, define a scoped client with a `base_uri` or a `scope` option instead

 * `DefaultRedactor` now also masks the `X-Amz-Signature`, `X-Amz-Credential`, `X-Amz-Security-Token`, `AWSAccessKeyId`, `Signature`, `sig` and `X-Goog-Signature` parameters.
   HAR files recorded by `RecorderHttpClient` with these parameters in the URL or in a form body don't match on replay anymore.
   Record them again, or list these parameters in the `http_client.recorder.redact_except` option.

HttpFoundation
--------------

 * Deprecate `Response::HTTP_PERMANENTLY_REDIRECT`, use `HTTP_PERMANENT_REDIRECT` instead
 * `PdoSessionHandler` now creates the lifetime and time columns as 64-bit integers on MySQL, PostgreSQL and SQL Server.
   Existing tables are not changed.
   On PostgreSQL and SQL Server, their `INT` columns overflow on 2038-01-19.
   Saving a session fails as soon as its expiry time is after that date.
   If the table is managed by Doctrine Migrations or `doctrine:schema:update`, they generate the change for you.
   Otherwise, change the columns yourself (adapt `sessions`, `sess_lifetime`, `sess_time` and `sess_lifetime_idx` if you configured other names):

   ```sql
   -- PostgreSQL
   ALTER TABLE sessions ALTER COLUMN sess_lifetime TYPE BIGINT, ALTER COLUMN sess_time TYPE BIGINT;

   -- SQL Server
   DROP INDEX sess_lifetime_idx ON sessions;
   ALTER TABLE sessions ALTER COLUMN sess_lifetime BIGINT NOT NULL;
   ALTER TABLE sessions ALTER COLUMN sess_time BIGINT NOT NULL;
   CREATE INDEX sess_lifetime_idx ON sessions (sess_lifetime);
   ```

   SQL Server cannot change the type of a column that has an index.
   Add the `DROP INDEX` and `CREATE INDEX` statements to migrations generated by Doctrine too.
   Tables on MySQL, Oracle and SQLite can be kept as they are, since their columns can store timestamps until 2106 at least.

HttpKernel
----------

 * Deprecate setting the `debug.error_handler.throw_at` parameter to a bit field that throws only some PHP errors.
   Values that throw all errors or none, like `E_ALL & ~E_DEPRECATED` or a mask of fatal errors, keep working.
   Use the `framework.php_errors.throw` option to turn the conversion of PHP errors into exceptions on or off.

JsonStreamer
------------

 * Reading or writing an object now throws an `InvalidArgumentException` when two of its properties have the same streamed name.
   This happens for example with a `$id` property next to a `#[StreamedName('id')]` property.
   Before, one of the two properties was ignored.
   Give each property its own streamed name, or make the property that must not be streamed non-public

KeyManagement
-------------

 * [BC BREAK] The HashiCorp Vault bridge now sends AAD as Vault's `associated_data` parameter and no longer sends a `context`.
   If your Transit keys were created with `derived=true`, add the `derived` option to the DSN to keep the previous behavior.
   This includes the keys that Vault created on their first `encrypt` call (upsert), since the bridge always sent a `context`.
   Without the option, encrypting with such a key fails with a "missing 'context' for key derivation" error and decrypting throws a `DecryptionFailedException`:

   ```diff
   -hashicorp-vault-transit://token@vault.example.com:8200/v1/
   +hashicorp-vault-transit://token@vault.example.com:8200/v1/?derived=1
   ```

   If you create `TransitKms` yourself, for example with a `KubernetesAuthTokenProvider`, set its `$derivedKeys` argument instead.
 * The HashiCorp Vault bridge needs Vault 1.13 or later to enforce a non-empty AAD on keys not created with `derived=true`.
   Before, such an AAD was refused with an `UnsupportedOperationException`.
   On Vault 1.11 and 1.12, the bridge still refuses it, but Vault 1.10 and older ignore `associated_data` without any warning: encryption succeeds, the ciphertext is not bound to the AAD and decrypts with any AAD.
   The bridge cannot detect it, so upgrade Vault before or with Symfony.

Ldap
----

 * `Query::execute()` now throws a `Symfony\Component\Ldap\Exception\LdapException` when a server size, time or administrative limit cuts a search short.
   Previously, the query could return a partial result without reporting the limit.
   If your application relies on the server's size limit, set `maxItems` to the number of entries you need or use `pageSize` to retrieve all matches in pages when the server supports pagination.

Lock
----

 * `DoctrineDbalStore` and `PdoStore` now create the expiration column as a 64-bit integer.
   Existing tables are not changed.
   On PostgreSQL and SQL Server, their `INT` column overflows on 2038-01-19, and saving a lock fails after that date.
   If you use `DoctrineDbalStore` and the table is managed by Doctrine Migrations or `doctrine:schema:update`, they generate the change for you.
   Otherwise, change the column yourself (adapt `lock_keys` and `key_expiration` if you configured other names):

   ```sql
   -- PostgreSQL
   ALTER TABLE lock_keys ALTER COLUMN key_expiration TYPE BIGINT;

   -- SQL Server, table created by DoctrineDbalStore
   ALTER TABLE lock_keys ALTER COLUMN key_expiration BIGINT NOT NULL;

   -- SQL Server, table created by PdoStore
   ALTER TABLE lock_keys ALTER COLUMN key_expiration BIGINT;
   ```

   Tables on MySQL, Oracle and SQLite can be kept as they are, since their column can store timestamps until 2106 at least.

Messenger
---------

 * Deprecate setting the `serializer` option of the Redis transport to another value than `0` (`\Redis::SERIALIZER_NONE`).
   The transport now ignores the value `1` (`\Redis::SERIALIZER_PHP`) and still consumes the messages queued with it.
   With another value, consume the queued messages before removing the option, or they will fail to decode.
 * The Redis transport now requires permission to execute `EVAL` when keeping messages alive or releasing them.
   If you restrict Redis commands using ACLs, allow `EVAL` (`+eval`) for the transport user.

Notifier
--------

 * Deprecate `symfony/fake-chat-notifier` and `symfony/fake-sms-notifier`, use `symfony/mailer-notifier` or `symfony/logger-notifier` instead.
   Replace `fakechat+email://` or `fakesms+email://` with `mailer://`, and `fakechat+logger://` or `fakesms+logger://` with `logger://`. Keep the DSN host and query options.

Process
-------

 * A process that has no input now gets the null device as standard input, instead of a pipe that is closed right away.
   Commands that check whether their standard input is a pipe can behave differently.
   Commands that wait for data on their standard input with epoll can hang, for example Python scripts that use `loop.connect_read_pipe()` from `asyncio`.
   Call `setInput('')` to keep the pipe

Security
--------

 * Deprecate denying access to a request that matches an `access_control` rule requiring only `PUBLIC_ACCESS`.
   Such requests are already granted without calling the voters on lazy firewalls; in 9.0 they will always be granted.
   Use a request listener to block them instead
 * [BC BREAK] `Voter::voteOnAttribute()` can now return `null` to abstain.
   Code that calls `voteOnAttribute()`, for example a voter that extends another one, must handle `null`
 * `LoginFailureEvent` is now also dispatched when an authenticator throws something other than an `AuthenticationException`, an HTTP exception or a `RequestExceptionInterface`, as when an LDAP server or a remote identity provider is down.
   The exception of the event is then an `AuthenticationServiceException` that wraps the error.
   Listeners that lock accounts or send alerts on this event should ignore these failures:

   ```php
   if ($event->getException() instanceof AuthenticationServiceException) {
       return;
   }
   ```
 * `RememberMeListener` keeps the remember-me cookie when the login fails with an `AuthenticationServiceException`

SecurityBundle
--------------

 * Deprecate the `roles` and `attributes` options of `access_control` rules.
   Use `is_granted` for a single role or security attribute and `request_attributes` to match request attributes.
   For multiple roles, use `allow_if` or the role hierarchy. With the `unanimous` strategy all the roles are required, so combine them with `and` instead of `or`.
   If a rule already uses `allow_if`, move the role check into the expression.

   ```diff
    # config/packages/security.yaml
    security:
        access_control:
   -        - { path: ^/admin, roles: ROLE_ADMIN }
   -        - { path: ^/reports, roles: [ROLE_ACCOUNTANT, ROLE_AUDITOR] }
   -        - { route: export, attributes: { _format: csv }, roles: ROLE_EXPORT }
   +        - { path: ^/admin, is_granted: ROLE_ADMIN }
   +        - { path: ^/reports, allow_if: "is_granted('ROLE_ACCOUNTANT') or is_granted('ROLE_AUDITOR')" }
   +        - { route: export, request_attributes: { _format: csv }, is_granted: ROLE_EXPORT }
   ```

Serializer
----------

 * The values of mapped property paths, for example `company.foundedAt`, are now denormalized to the declared type of the last property
   instead of being written as they are. Values that don't match this type throw a `NotNormalizableValueException`, unless the
   `disable_type_enforcement` context option is `true`. Callbacks that are registered for such a path now get the denormalized value

Validator
---------

 * Deprecate using `*` as a validation group name, in the `groups` option of constraints, in group sequences and in the groups passed to the validator.
   The name is reserved for future use, rename the group
 * The `Cascade` constraint now also validates the objects stored in properties typed with an interface, for example `Doctrine\Common\Collections\Collection`, or with `iterable`.
   This can add violations, and it initializes lazy Doctrine collections during validation.
   To keep the previous behavior, add these properties to the `exclude` option of the constraint:

   ```php
   #[Assert\Cascade(exclude: ['comments'])]
   ```
 * Deprecate not implementing `inLocale()` in classes implementing `ContextualValidatorInterface`; the method will be added to the interface in 9.0

Webhook
-------

 * Deprecate `RequestParserInterface::createRejectedResponse()`, throw a `RejectWebhookException` from `parse()` instead.
   Symfony doesn't call this method anymore, so overriding it has no effect.
   Pass the status code and the headers of the response to the exception. Use a listener of the `kernel.exception` event if you need a custom body:

   ```php
   throw new RejectWebhookException(401, 'Invalid signature.', null, ['X-Reason' => 'signature']);
   ```

   Classes that implement the interface without extending `AbstractRequestParser` must keep the method until 9.0.

WebProfilerBundle
-----------------

 * Profiler links in the web debug toolbar now open in an iframe overlay.
   Use Ctrl/Cmd-click or the overlay's "Open in a new tab" link to open the profiler in a separate tab.
   Profiler navigation doesn't add entries to your application's browser history.
