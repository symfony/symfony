CHANGELOG
=========

8.3
---

 * Show the number of delayed jobs in `messenger:stats`

8.2
---

 * Add `BeanstalkdTubeStamp` to put a message in another tube than the one of the transport
 * Implement the `CloseableTransportInterface` to allow closing the Beanstalkd connection
 * Add the `body_only` option to send and receive jobs that hold only the body of the message, without its headers

7.3
---

 * Add `BeanstalkdPriorityStamp` option to allow setting the message priority
 * Add `bury_on_reject` option to bury failed messages instead of deleting them

7.2
---

 * Implement the `KeepaliveReceiverInterface` to enable asynchronously notifying Beanstalkd that the job is still being processed, in order to avoid timeouts

5.2.0
-----

 * Introduced the Beanstalkd bridge.
