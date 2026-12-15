CHANGELOG
=========

8.3
---

 * Ignore the `serializer` option when it is set to `1` (`\Redis::SERIALIZER_PHP`)
 * Deprecate setting the `serializer` option to another value than `0` (`\Redis::SERIALIZER_NONE`)
 * Make `RedisReceiver` and `RedisTransport` implement `ReleasableReceiverInterface`
 * Run a Lua script with `EVAL` in `keepalive()` and `release()`: a Redis ACL user needs the `@scripting` category or at least the `EVAL` command

8.2
---

 * Add support for consuming stream entries written with a raw `XADD`, using `body` and `headers` fields
 * Report stream entries that cannot be decoded through the failure transport instead of dropping them silently
 * Make `RedisSender` and `RedisTransport` implement `BatchSenderInterface`, pipelining up to 1000 messages per round trip

8.1
---

 * Add option `cluster` to force cluster mode
 * Implement the `ListableReceiverInterface` to enable listing and finding messages in Redis streams

7.4
---

 * Bump ext-redis to 6.1 and ext-relay to 0.12 minimum

7.3
---

 * Implement the `CloseableTransportInterface` to allow closing the Redis connection
 * Implement the `KeepaliveReceiverInterface` to enable asynchronously notifying Redis that the job is still being processed, in order to avoid timeouts
 * Add support for `valkey:` / `valkeys:` schemes

6.3
---

 * Add support for Relay PHP extension for Redis

6.1
---

 * Add support for Redis Sentinel

6.0
---

 * Remove option `tls`
 * Using invalid options will throw a `LogicException`
 * The `delete_after_ack` config option now defaults to `true`

5.4
---

 * Deprecate not setting the `delete_after_ack` config option (or DSN parameter),
   its default value will change to `true` in 6.0

5.3
---

 * Add `rediss://` DSN scheme support for TLS protocol
 * Deprecate TLS option, use `rediss://127.0.0.1` instead of `redis://127.0.0.1?tls=1`
 * Add support for `\RedisCluster` instance in `Connection` constructor
 * Add support for Redis Cluster in DSN

5.2.0
-----

 * Added a `delete_after_reject` option to the DSN to allow control over message
   deletion, similar to `delete_after_ack`.
 * Added option `lazy` to delay connecting to Redis server until we first use it.

5.1.0
-----

 * Introduced the Redis bridge.
 * Added TLS option in the DSN. Example: `redis://127.0.0.1?tls=1`
 * Deprecated use of invalid options
 * Added ability to receive of old pending messages with new `redeliver_timeout`
   and `claim_interval` options.
 * Added a `delete_after_ack` option to the DSN as an alternative to
   `stream_max_entries` to avoid leaking memory.
