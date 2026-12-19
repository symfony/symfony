CHANGELOG
=========

8.3
---

 * Add `RateLimiterBuilderInterface` and its autowiring alias
 * Deprecate the `RateLimiterBuilder` autowiring alias, use `RateLimiterBuilderInterface` instead
 * Add `RateLimiterDataCollector` to integrate with the web profiler

8.2
---

 * Resolve env vars at compile time in bundle options used to build the container
 * Add `RateLimiterBundle`, which provides the `rate_limiter` configuration and the services previously provided by `FrameworkBundle` under `framework.rate_limiter`
 * Add `RateLimitExceededEvent`
 * Make `CompoundLimiter::consume()` stop at the first limiter that rejects the request
 * Add `RateLimiterBuilder` and the `rate_limiter.builder` option
 * Allow `\DateInterval` for the `interval` and `rate.interval` options of `RateLimiterFactory`
 * Add `RateLimit::getResetAt()`
 * Add a `$keys` argument to `CompoundRateLimiterFactory`, and accept a map in the `limiters` option of a compound rate limiter, to fix the key of some of its sub-limiters

8.1
---

 * Add an optional `$anchorAt` argument to `FixedWindowLimiter` to align the window to a calendar reference datetime instead of the first hit

7.3
---

 * Add `RateLimiterFactoryInterface`
 * Add `CompoundRateLimiterFactory`

6.4
---

 * Add `SlidingWindowLimiter::reserve()`

6.2
---

 * Move `symfony/lock` to dev dependency in `composer.json`

5.4
---

 * The component is not experimental anymore
 * Add support for long intervals (months and years)

5.2.0
-----

 * added the component
