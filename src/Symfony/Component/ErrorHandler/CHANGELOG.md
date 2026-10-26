CHANGELOG
=========

8.3
---

 * Add `ErrorHandler::configure()` to configure loggers, debug mode, error conversion and logging levels, and log each deprecation message only once when not in debug mode
 * Deprecate `ErrorHandler::setDefaultLogger()`, `setLoggers()`, `throwAt()`, `scopeAt()`, `traceAt()` and `screamAt()` in favor of `configure()`
 * Add argument `$log` to `ErrorHandler::setExceptionHandler()` to let a custom handler take care of exception logging

8.2
---

 * Make `DebugClassLoader` report the attributes that resolve to a missing class in or below the namespace they are used in
 * Add `HtmlErrorRenderer::setNonce()` to configure CSP nonces for error pages
 * Serve the problem documents of `SerializerErrorRenderer` as `application/problem+json`, and render them as JSON when the `problem` format is requested

8.1
---

 * Add argument `$deprecationsNamespacesMapping` to `DebugClassLoader::enable()` to configure namespace-to-vendor remapping for deprecation checks
 * Trigger `@method` deprecation notices on abstract classes
 * Add `MaxExecutionTimeError` and skip `http_response_code()` / `header()` calls in the default exception renderer for `OutOfMemoryError` and `MaxExecutionTimeError` to avoid PHP 8.5+ warnings

7.3
---

 * Add `error:dump` command

7.1
---

 * Increase log level to "error" at least for all PHP errors

6.4
---

 * `FlattenExceptionNormalizer` no longer implements `ContextAwareNormalizerInterface`

6.3
---

 * Display exception properties in the HTML error page

6.1
---

 * Report overridden `@final` constants and properties
 * Read environment variable `SYMFONY_IDE` to configure file link format

5.4
---

 * Make `DebugClassLoader` trigger deprecation notices on missing return types
 * Add `SYMFONY_PATCH_TYPE_DECLARATIONS='force=2'` mode to `DebugClassLoader` to turn annotations into native return types

5.2.0
-----

 * added the ability to set `HtmlErrorRenderer::$template` to a custom template to render when not in debug mode.

5.1.0
-----

 * The `HtmlErrorRenderer` and `SerializerErrorRenderer` add `X-Debug-Exception` and `X-Debug-Exception-File` headers in debug mode.

4.4.0
-----

 * added the component
 * added `ErrorHandler::call()` method utility to turn any PHP error into `\ErrorException`
