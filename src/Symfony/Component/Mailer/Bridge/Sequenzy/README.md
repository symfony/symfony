Sequenzy Bridge
===============

Provides [Sequenzy](https://www.sequenzy.com) integration for Symfony Mailer.

Configuration example:

```env
# API
MAILER_DSN=sequenzy+api://API_KEY@default

# same thing, shorter
MAILER_DSN=sequenzy://API_KEY@default

# SMTP, port 587 with STARTTLS
MAILER_DSN=sequenzy+smtp://API_KEY@default

# SMTP, port 465 with implicit TLS
MAILER_DSN=sequenzy+smtps://API_KEY@default
```

where:
 - `API_KEY` is your Sequenzy API key (for SMTP, the bridge uses the fixed `api` username automatically)
 - `default` stands for `api.sequenzy.com` (API) and `smtp.sequenzy.com` (SMTP)

The scheme decides the SMTP port: `sequenzy+smtp` uses port 587 with STARTTLS and
`sequenzy+smtps` uses port 465 with implicit TLS. A custom port in the DSN replaces the default.
`sequenzy+smtps` always uses implicit TLS; with `sequenzy+smtp`, port 465 uses implicit TLS and
any other port (such as 587 or 2525) uses STARTTLS.

The API transport posts to `/api/v1/transactional/send` with `Authorization: Bearer <API_KEY>`.
It carries the sender, recipients (`to`, `cc`, `bcc`), reply-to address, subject, HTML body
(or an HTML-escaped `<pre>` fallback for text-only messages), attachments, inline images
(referenced by `cid`), custom headers, and `TrackingHeader` open/click opt-outs (`trackingSettings`).

Resources
---------

 * [Contributing](https://symfony.com/doc/current/contributing/index.html)
 * [Report issues](https://github.com/symfony/symfony/issues) and
   [send Pull Requests](https://github.com/symfony/symfony/pulls)
   in the [main Symfony repository](https://github.com/symfony/symfony)
