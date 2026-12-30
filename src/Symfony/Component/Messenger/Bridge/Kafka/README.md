Kafka Messenger
===============

Provides Apache Kafka integration for Symfony Messenger through `ext-rdkafka`.

Use a DSN such as `kafka://localhost:9092/orders`. A comma-separated broker list is supported. Set `group_id` for consumers. Configure librdkafka properties such as `security.protocol`, `sasl.mechanism` and `ssl.ca.location` in `kafka_options`.
Use `producer` and `consumer` to override properties for each client.

The transport supports batches and passes the serialized body and headers to Kafka. A `KafkaStamp` can select the key, partition and additional headers.
Serializer headers take precedence.

Each consumer processes one record at a time. Both acknowledgement and final rejection commit the next offset. Closing the consumer leaves an unsettled record available to the group. Set `max.poll.interval.ms` above the longest handling time. Kafka does not support delayed delivery. Set the Messenger retry delay to zero or disable retries.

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
