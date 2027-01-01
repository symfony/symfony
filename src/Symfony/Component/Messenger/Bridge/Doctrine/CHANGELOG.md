CHANGELOG
=========

8.3
---

 * Make `DoctrineReceiver` and `DoctrineTransport` implement `BatchKeepaliveReceiverInterface` to renew several deliveries per statement on PostgreSQL
 * Report the number of messages awaiting acknowledgement in `getQueueStats()`
 * Implement `QueueStatsAwareInterface` to report queue statistics for the Doctrine transport
 * Make `DoctrineReceiver` and `DoctrineTransport` implement `ReleasableReceiverInterface`
 * Make `DoctrineReceiver` and `DoctrineTransport` implement `BatchAcknowledgingReceiverInterface` to acknowledge several messages per statement

8.2
---

 * Make `DoctrineSender` and `DoctrineTransport` implement `BatchSenderInterface`, inserting several messages per statement
 * Add `DoctrineInbox` to record the handled messages in a database table
 * Make the Doctrine transport reconnect on the next poll after losing its database connection, and replay `ack()` and `reject()` when the connection comes back within 5 seconds

8.1
---

 * Add `PostgreSqlNotifyOnIdleListener` to properly support LISTEN/NOTIFY with multi-queue workers

7.3
---

 * Add "keepalive" support

7.1
---

 * Use `SKIP LOCKED` in the doctrine transport for MySQL, PostgreSQL and MSSQL

5.1.0
-----

 * Introduced the Doctrine bridge.
 * Added support for PostgreSQL `LISTEN`/`NOTIFY`.
