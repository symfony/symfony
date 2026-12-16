Fake Chat Notifier
==================

Provides Fake Chat (as email or log during development) integration for Symfony Notifier.

This bridge is deprecated since Symfony 8.3.

| Legacy scheme | Replacement scheme | Package |
|---------------|--------------------|---------|
| `fakechat+email://` | `mailer://` | `symfony/mailer-chat-notifier` |
| `fakechat+logger://` | `logger://` | `symfony/logger-chat-notifier` |

Keep the existing DSN host and query options when changing the scheme.

#### DSN example for email

```
FAKE_CHAT_DSN=fakechat+email://default?to=TO&from=FROM
```

where:
 - `TO` is email who receive Chat message during development
 - `FROM` is email who send Chat message during development

To use a custom mailer transport:
```
FAKE_CHAT_DSN=fakechat+email://mailchimp?to=TO&from=FROM
```

#### DSN example for logger

```
 FAKE_CHAT_DSN=fakechat+logger://default
 ```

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
