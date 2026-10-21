SendPulse Bridge
================

Provides SendPulse integration for Symfony Mailer.

DSN examples
------------

```dotenv
# SMTP credentials from the SMTP service settings
MAILER_DSN=sendpulse+smtp://USERNAME:PASSWORD@default

# Static API key from the account API settings
MAILER_DSN=sendpulse+api://API_KEY@default
```

URL-encode credentials containing reserved URI characters.
The `sendpulse://` alias selects SMTP.
The API transport uses a static API key as a Bearer credential.

The API transport supports HTML/text, envelope sender and recipients, Cc, Bcc, one Reply-To address, and binary file attachments with distinct filenames.
It requires at least one To recipient.
Inline attachments and multiple Reply-To addresses are rejected before HTTP requests; use SMTP for these messages or for custom MIME headers, signed/encrypted messages and full MIME fidelity.

Resources
---------

 * [SendPulse SMTP API](https://sendpulse.com/integrations/api/smtp)
 * [Contributing](https://symfony.com/doc/current/contributing/index.html)
 * [Report issues](https://github.com/symfony/symfony/issues) and
   [send Pull Requests](https://github.com/symfony/symfony/pulls)
   in the [main Symfony repository](https://github.com/symfony/symfony)
