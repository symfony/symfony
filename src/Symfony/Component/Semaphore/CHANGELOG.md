CHANGELOG
=========

8.3
---

 * Add `Bulkhead` to limit concurrent synchronous operations and fail fast when all slots are busy

8.2
---

 * Add `SemaphoreBundle`, which provides the `semaphore` configuration and the services previously provided by `FrameworkBundle` under `framework.semaphore`
 * Add `RedisStore::close()`, called when the kernel shuts down

8.1
---

 * Add `LockStore` to use the Lock component as a semaphore store backend
 * Add `SemaphoreKeyNormalizer` for cross-process `Key` transfer

7.4
---

 * RedisStore uses `EVALSHA` over `EVAL` when evaluating LUA scripts

7.3
---

 * Add support for `valkey:` / `valkeys:` schemes

6.3
---

 * Add support for Relay PHP extension for Redis

5.3
---

 * The component is not marked as `@experimental` anymore

5.2.0
-----

 * Introduced the component as experimental
