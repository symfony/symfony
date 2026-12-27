CHANGELOG
=========

8.3
---

 * Make `DoctrineDbalStore` and `PdoStore` create the expiration column as a 64-bit integer, so that it can store timestamps after January 2038
 * Make `DoctrineDbalStore` and `PdoStore` index the expiration column, so that pruning expired keys no longer scans the whole table, which locks every row on MySQL

8.2
---

 * Add `LockBundle`, which provides the `lock` configuration and the services previously provided by `FrameworkBundle` under `framework.lock`
 * Make an empty `lock.resources` list use the default lock store
 * Add the `service_id` and `advisory` options of lock stores and the `$advisory` argument of `StoreFactory::createStore()` to use advisory locks on an existing `\PDO` or Doctrine DBAL connection
 * Add `MysqlStore` and `DoctrineDbalMysqlStore`, based on MySQL `GET_LOCK()` and usable with the `mysql+advisory:` DSN
 * Add argument `$removeOnRelease` to `FlockStore` and the `flock+remove` DSN to remove the lock file when an exclusive lock is released
 * Add `close()` to `DoctrineDbalMysqlStore`, `DoctrineDbalPostgreSqlStore`, `DoctrineDbalStore`, `MysqlStore`, `PdoStore`, `PostgreSqlStore` and `RedisStore`, called when the kernel shuts down
 * Make the lock stores skip the backend in `exists()`, `delete()` and `putOffExpiration()` when the key has no lock state; `putOffExpiration()` now throws a `LockConflictedException` instead of creating or taking over the lock

8.1
---

 * Add support for scoping semaphore stores by project ID (e.g. `semaphore://<project-id>`)

7.4
---

 * Add `LockKeyNormalizer`

7.3
---

 * Add support for `valkey:` / `valkeys:` schemes

7.2
---

 * RedisStore uses `EVALSHA` over `EVAL` when evaluating LUA scripts
 * Add `NullStore`

7.0
---

 * Add parameter `$isSameDatabase` to `DoctrineDbalStore::configureSchema()`
 * Remove the `gcProbablity` (notice the typo) option, use `gcProbability` instead

6.4
---

 * Make `MongoDbStore` instantiable with the mongodb extension directly

6.3
---

 * Create migration for lock table when DoctrineDbalStore is used
 * Add optional parameter `$isSameDatabase` to `DoctrineDbalStore::configureSchema()`
 * Add support for Relay PHP extension for Redis
 * Renamed the `gcProbablity` option to `gcProbability` to fix a typo in its name

6.0
---

* Remove the `NotSupportedException`. It shouldn't be thrown anymore
* Remove the `RetryTillSaveStore`. Logic has been moved in `Lock` and is not needed anymore
* Remove support of Doctrine DBAL in `PdoStore` and `PostgreSqlStore`

5.4
---

* Add `DoctrineDbalStore` identical to `PdoStore` for `Doctrine\DBAL\Connection` or DBAL url
* Deprecate usage of `PdoStore` with `Doctrine\DBAL\Connection` or DBAL url
* Add `DoctrineDbalPostgreSqlStore` identical to `PdoPostgreSqlStore` for `Doctrine\DBAL\Connection` or DBAL url
* Deprecate usage of `PdoPostgreSqlStore` with `Doctrine\DBAL\Connection` or DBAL url

5.2.0
-----

 * `MongoDbStore` does not implement `BlockingStoreInterface` anymore, typehint against `PersistingStoreInterface` instead.
 * added support for shared locks
 * added `NoLock`
 * deprecated `NotSupportedException`, it shouldn't be thrown anymore.
 * deprecated `RetryTillSaveStore`, logic has been moved in `Lock` and is not needed anymore.
 * added `InMemoryStore`
 * added `PostgreSqlStore`
 * added the `LockFactory::CreateLockFromKey()` method.

5.1.0
-----

 * added the MongoDbStore supporting MongoDB servers >=2.2

5.0.0
-----

 * `Factory` has been removed, use `LockFactory` instead.
 * `StoreInterface` has been removed, use `BlockingStoreInterface` and `PersistingStoreInterface` instead.
 * removed the `waitAndSave()` method from `CombinedStore`, `MemcachedStore`, `RedisStore`, and `ZookeeperStore`

4.4.0
-----

 * added InvalidTtlException
 * deprecated `StoreInterface` in favor of `BlockingStoreInterface` and `PersistingStoreInterface`
 * `Factory` is deprecated, use `LockFactory` instead
 * `StoreFactory::createStore` allows PDO and Zookeeper DSN.
 * deprecated services `lock.store.flock`, `lock.store.semaphore`, `lock.store.memcached.abstract` and `lock.store.redis.abstract`,
   use `StoreFactory::createStore` instead.

4.2.0
-----

 * added the PDO Store
 * added a new Zookeeper Data Store for Lock Component

3.4.0
-----

 * added the component
