Kafka Messenger
===============

Provides Apache Kafka integration for Symfony Messenger through `ext-rdkafka`.

Use a DSN such as `kafka://localhost:9092/orders`. A comma-separated broker list is supported. Set `group_id` for consumers. Configure librdkafka properties such as `security.protocol`, `sasl.mechanism` and `ssl.ca.location` in `kafka_options`.
Use `producer` and `consumer` to override properties for each client.

The transport supports batches and passes the serialized body and headers to Kafka. A `KafkaStamp` can select the key, partition and additional headers.
The transport rejects a `KafkaStamp` that sets a header reserved for the serializer, even when the message fits inline.
Reserved headers are `type`, `Content-Type`, `Body-Sign`, `Sign-Algo`, `Sign-Trust`, `Sign-Headers` and names starting with `X-Message-Stamp-` or `X-Symfony-Messenger-Claim-Check`.
For other headers, the serializer takes precedence.

Each consumer processes one record at a time. Both acknowledgement and final rejection commit the next offset.
Set `max.poll.interval.ms` above the longest handling time.

When the group has no valid committed offset, the consumer starts at the earliest available record by default.
This lets a new group receive its first record again if the consumer closes before acknowledgement.
To start at the end, set `auto.offset.reset` to `latest` in the `consumer` options. This can skip unacknowledged records until the first commit.

Retries
-------

Kafka does not support delayed delivery. The transport ignores `DelayStamp` and publishes messages immediately.
This also applies to delays requested by the retry strategy or a `RecoverableMessageHandlingException`.
Messenger's default retry strategy works without extra configuration. A forced retry can repeat indefinitely without any delay.

When retrying on the same topic, Messenger keeps the record key, partition and application headers and commits the original offset only after Kafka confirms publication.
The serializer supplies fresh message type, content type, stamp, signature and claim check headers. An explicit `KafkaStamp` overrides the received routing information and headers.
If publishing the retry fails, the next consumer in the group can receive the original record again.
A retry is appended to the partition, so later records can be processed before it.

Sponsor
-------

This package is looking for a [backer][1].

Help Symfony by [sponsoring][3] its development!

Resources
---------

 * [Contributing](https://symfony.com/doc/current/contributing/index.html)
 * [Report issues](https://github.com/symfony/symfony/issues) and
   [send Pull Requests](https://github.com/symfony/symfony/pulls)
   in the [main Symfony repository](https://github.com/symfony/symfony)

[1]: https://symfony.com/backers
[3]: https://symfony.com/sponsor
