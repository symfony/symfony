Mailer Chat Notifier
====================

Sends Symfony Notifier chat messages as emails through Symfony Mailer.

Use a DSN like this in `notifier.chatter_transports`.

```
MAILER_CHAT_DSN=mailer://default?to=recipient@example.com&from=sender@example.com
```

Set `to` and `from` to the recipient and sender email addresses. The host
selects a configured Mailer transport. Use `default` for the default transport.

```
MAILER_CHAT_DSN=mailer://mailchimp?to=recipient@example.com&from=sender@example.com
```

Resources
---------

 * [Contributing](https://symfony.com/doc/current/contributing/index.html)
 * [Report issues](https://github.com/symfony/symfony/issues) and
   [send Pull Requests](https://github.com/symfony/symfony/pulls)
   in the [main Symfony repository](https://github.com/symfony/symfony)
