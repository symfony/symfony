Kafka Messenger
===============

Provides Apache Kafka integration for Symfony Messenger through `ext-rdkafka`.

Use a DSN such as `kafka://localhost:9092/orders`. A comma-separated broker list is supported. Set `group_id` for consumers. Configure librdkafka properties such as `security.protocol`, `sasl.mechanism` and `ssl.ca.location` in `kafka_options`.
Use `producer` and `consumer` to override properties for each client.

The transport supports batches and passes the serialized body and headers to Kafka. A `KafkaStamp` can select the key, partition and additional headers.
Serializer headers take precedence.

Each consumer processes one record at a time. Both acknowledgement and final rejection commit the next offset. Closing the consumer leaves an unsettled record available to the group. Set `max.poll.interval.ms` above the longest handling time.

Retries
-------

Kafka does not support delayed delivery. For immediate retries, override Messenger's default delay of 1000 ms.

```yaml
messenger:
    transports:
        orders:
            dsn: 'kafka://localhost:9092/orders'
            options:
                group_id: order-workers
            retry_strategy:
                delay: 0
```

To disable ordinary retries, set `retry_strategy.max_retries` to `0` instead.
Messenger checks the built-in strategy when it creates a Kafka consumer transport.
Producer-only transports and custom retry strategies skip this check.
A positive delay requested by a custom strategy, a recoverable exception or a `DelayStamp` still fails at send time.

When retrying on the same topic, Messenger keeps the record key and partition and commits the original offset only after Kafka confirms publication.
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
