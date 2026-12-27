Fake SMS Notifier
=================

Provides Fake SMS (as email or log during development) integration for Symfony Notifier.

This bridge is deprecated since Symfony 8.3.

| Legacy scheme | Replacement scheme | Package |
|---------------|--------------------|---------|
| `fakesms+email://` | `mailer://` | `symfony/mailer-notifier` |
| `fakesms+logger://` | `logger://` | `symfony/logger-notifier` |

Keep the existing DSN host and query options when changing the scheme.

#### DSN example for email

```
FAKE_SMS_DSN=fakesms+email://default?to=TO&from=FROM
```

where:
 - `TO` is email who receive SMS during development
 - `FROM` is email who send SMS during development

To use a custom mailer transport:

```
FAKE_SMS_DSN=fakesms+email://mailchimp?to=TO&from=FROM
```

#### DSN example for logger

```
FAKE_SMS_DSN=fakesms+logger://default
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
