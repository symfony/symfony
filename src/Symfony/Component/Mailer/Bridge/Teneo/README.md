Teneo Bridge
============

Provides [Teneo](https://www.teneo.be) integration for Symfony Mailer.

Configuration example:

```env
# SMTP
MAILER_DSN=teneo+smtp://RELAY_ACCOUNT:PASSWORD@default

# HTTPS
MAILER_DSN=teneo+https://RELAY_ACCOUNT:PASSWORD@default
```

where:
 - `RELAY_ACCOUNT` is the name of the relay account, for example `orders`
 - `PASSWORD` is the password of that relay account

The full relay login works as well. It contains an `@`, which must be URL-encoded
in a DSN:

```env
MAILER_DSN=teneo+smtp://mailclass-orders%40tlsrelay.teneo.be:PASSWORD@default
```

`teneo://` is a shortcut for `teneo+smtp://`.

SMTP
----

The SMTP transport connects to `tlsrelay.teneo.be` on port 587 and requires
STARTTLS. The application's own `Message-ID` header is kept as the message id,
which is the value Teneo returns in its webhook events.

HTTPS
-----

The HTTPS transport posts the complete MIME message to the Teneo Submission API
(`https://tlsrelay.teneo.be/api/v1/send.json`). Headers, attachments and inline
images reach the relay exactly as Symfony built them, and the envelope
recipients of the message decide who receives it, so `Bcc` and a redirected
envelope work as expected.

The API expects the credentials in the JSON body, so the transport only talks
to the relay over HTTPS.

Every message sent over HTTPS needs a mail class, which is the name of the relay
account. It is taken from the DSN user, either the short name or the part between
`mailclass-` and `@` of the full login.

Templates and batches of messages of the Submission API are not used by this
bridge.

Tags and metadata
-----------------

Teneo returns two fixed headers in every webhook event, `X-Tag` and
`X-Metadata`, so both transports send the tags and the metadata of a message
in exactly those two headers:

 * all `TagHeader`s become one `X-Tag` header, joined by a comma. A tag cannot
   contain a comma, and the joined list can be at most 986 bytes: the transport
   throws a `TransportException` before sending. Non-ASCII tags are sent as
   encoded words and count with their encoded length.
 * all `MetadataHeader`s become one `X-Metadata` header that holds a JSON
   object (ASCII only). The per-key `X-Metadata-<key>` headers are not sent.
   The JSON can be at most 986 bytes as well, so that each header fits on
   one line: the transport throws a `TransportException` before sending when
   it is longer.

A message without tags and metadata is sent as it is, and the `Email` you pass
is never changed, so it can be sent again.

In the events, the comma-separated `X-Tag` header becomes the tags of the event
and the JSON object of `X-Metadata` is merged into its metadata. Teneo returns
both headers as they were sent, so their folded lines are joined and the encoded
words of `X-Tag` are decoded. The header names are matched without regard to
case. Neither header is repeated in the metadata.
A value that is not a JSON object is ignored: the event is still delivered and the
raw header stays in the metadata. When a key of the sender has the same name as an
entry of the bridge (`event_id`, `relay_account`, `bounce_category`,
`bounce_permanent`, `bounce_suppress`), the key of the sender wins.

Webhook
-------

Teneo posts signed batches of events (Standard Webhooks) to an HTTPS address
chosen in the console. Create a routing configuration entry for the `teneo`
type and use the signing secret shown in the console, with or without its
`whsec_` prefix:

```yaml
framework:
    webhook:
        routing:
            teneo:
                service: mailer.webhook.request_parser.teneo
                secret: '%env(TENEO_WEBHOOK_SECRET)%'
```

| Teneo event          | Symfony event                                   |
|----------------------|-------------------------------------------------|
| `message.delivered`  | `MailerDeliveryEvent::DELIVERED`                |
| `message.bounced`    | `MailerDeliveryEvent::BOUNCE`                   |
| `message.expired`    | `MailerDeliveryEvent::BOUNCE`                   |
| `message.dropped`    | `MailerDeliveryEvent::DROPPED`                  |
| `message.complained` | `MailerEngagementEvent::SPAM`                   |
| `message.opened`     | `MailerEngagementEvent::OPEN`                   |
| `message.clicked`    | `MailerEngagementEvent::CLICK`                  |

`message.dropped` means the message was refused by a rule set by the customer,
before any receiving server was contacted. A complaint has no recipient
address, because the report does not give one.

Teneo sends opens and clicks only when tracking is switched on for the relay
account and the two events are selected on the endpoint. Teneo does not copy
any header for these two events, so they have no tags and no metadata of the
sender.

The test event of the console and any event type added by Teneo later reach the
application as a plain `RemoteEvent`, so a signed request is never rejected
because of its content. A request with a missing, wrong or stale signature is
rejected.

Resources
---------

 * [Contributing](https://symfony.com/doc/current/contributing/index.html)
 * [Report issues](https://github.com/symfony/symfony/issues) and
   [send Pull Requests](https://github.com/symfony/symfony/pulls)
   in the [main Symfony repository](https://github.com/symfony/symfony)
