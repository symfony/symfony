AhaSend Bridge
==============

Provides AhaSend integration for Symfony Mailer.

Configuration example:

```env
# SMTP
MAILER_DSN=ahasend+smtp://USERNAME:PASSWORD@default

# API
MAILER_DSN=ahasend+api://API_KEY:ACCOUNT_ID@default

# API (legacy v1, deprecated)
MAILER_DSN=ahasend+api://API_KEY@default
```

where:
 - `USERNAME` is your AhaSend SMTP Credentials username
 - `PASSWORD` is your AhaSend SMTP Credentials password
 - `API_KEY` is your AhaSend API key
 - `ACCOUNT_ID` is your AhaSend account ID; without it, the key is used with the legacy v1 API

Sending emails through the AhaSend v1 API is deprecated since Symfony 8.2. An
`ahasend+api://` DSN without an account ID still selects that legacy API, but
only for the API keys created before v2: a v2 API key (prefixed with `aha-sk-`)
without an account ID is rejected. Use a v2 API key and add your account ID to
the DSN instead.

> [!NOTE]
> Since Symfony 8.2, the ID of the [remote events][webhook] received from
> AhaSend is the `Message-ID` header of the message, without angle brackets.
> For a message sent through the v2 API or over SMTP, it is the ID that
> `SentMessage::getTransportMessageId()` returns. This lets you match the events with the
> messages you sent. Before Symfony 8.2, the ID was the `data.id` field of the
> payload. This field is now AhaSend's own ID for the message, the `id` that the
> v2 API returns when sending it.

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
[webhook]: https://symfony.com/doc/current/webhook.html
