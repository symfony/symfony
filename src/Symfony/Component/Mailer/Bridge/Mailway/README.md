Mailway Bridge
==============

Provides [Mailway](https://mailway.net) integration for Symfony Mailer.

Mailway sends the emails of an application through the providers connected to its project, and can try the next one if a provider fails.

Configuration example:

```env
# HTTPS
MAILER_DSN=mailway+https://API_KEY@default

# SMTP, port 465 with implicit TLS
MAILER_DSN=mailway+smtp://USERNAME:PASSWORD@default

# SMTP, port 587 with STARTTLS
MAILER_DSN=mailway+smtp://USERNAME:PASSWORD@default:587
```

where:
 - `API_KEY` is an API key of your Mailway project
 - `USERNAME` and `PASSWORD` are the SMTP credentials of your Mailway project

`mailway://` is a shortcut for `mailway+https://`.

Both transports send the complete MIME message to the envelope recipients, so signed and encrypted emails work.
`SentMessage::getMessageId()` returns the ID of the email in Mailway, which its webhooks use as well.

When a rule of your project rejects an email, Mailway still stores it. The `mailway+https` transport then logs a warning and doesn't throw an exception, so a failover transport doesn't send the email again.

Sandbox
-------

The Mailway sandbox captures emails without delivering them.
You can inspect each one and then release the same message to its real recipients.
To use it, set the `sandbox` option:

```env
MAILER_DSN=mailway+https://TEST_API_KEY@default?sandbox=true
MAILER_DSN=mailway+smtp://USERNAME:PASSWORD@default?sandbox=true
```

Over HTTPS, the sandbox requires a test API key (`mw_test_...`). With the `default` host, such a key selects the sandbox even without the option.
Over SMTP, the credentials are the same as for real emails.

Region
------

If Mailway must always receive your emails in the European Union, set the `region` option:

```env
MAILER_DSN=mailway+https://API_KEY@default?region=eu
MAILER_DSN=mailway+smtp://USERNAME:PASSWORD@default?region=eu
```

The provider that delivers the email can still be outside the EU.

You can combine `region=eu` and `sandbox=true`. Both require the `default` host.

Tags, metadata and options
--------------------------

Both schemes support `TagHeader`, `MetadataHeader` and `X-Mailway-Category`.
The `mailway+smtp` scheme also supports `X-Mailway-Scheduled-At`. The `mailway+https` scheme supports all the headers in this table:

| Header                      | Value                                                                        |
|-----------------------------|------------------------------------------------------------------------------|
| `X-Mailway-Category`        | The category of the email                                                    |
| `X-Mailway-Idempotency-Key` | A key that prevents a repeated send from creating a second email             |
| `X-Mailway-Paused`          | `true` to hold the email until someone releases it                           |
| `X-Mailway-Provider`        | The providers to use, separated by commas                                    |
| `X-Mailway-Scheduled-At`    | When to send the email, in RFC 3339 format                                   |
| `X-Mailway-Strategy`        | How Mailway chooses between the providers, such as `fallback`                |

```php
use Symfony\Component\Mailer\Header\TagHeader;

$email->getHeaders()
    ->add(new TagHeader('invoice'))
    ->addTextHeader('X-Mailway-Idempotency-Key', 'invoice-2041-receipt');
```

A tag can contain letters, digits, `-` and `_`. An idempotency key accepts the same characters and must be 12 to 40 characters long.
Without an idempotency key, sending an email again after a timeout can deliver it twice.

Recipients don't see these headers, unless the email has a DKIM signature:
 - over HTTPS, the headers covered by the signature stay in the message; to exclude a header from the signature that Symfony adds, list its name in the `headers_to_ignore` option of the signer
 - over SMTP, all of them stay in the message

The `mailway+smtp` scheme rejects an email with an option that it doesn't support.
It converts tags and metadata before the `MessageEvent` listeners run, so a listener must add `X-Mailway-Tag` and `X-Mailway-Metadata-<key>` headers instead.

The headers of a `RawMessage` are not read.

Both schemes support `TrackingHeader`. Mailway applies it when the provider that sends the email can control tracking for a single email.
Otherwise, the settings of the provider account apply.

Webhook
-------

Create a webhook endpoint in Mailway with the URL of your route, such as `https://example.com/webhook/mailway`, and configure its signing secret:

```yaml
webhook:
    routing:
        mailway:
            service: mailer.webhook.request_parser.mailway
            secret: '%env(MAILWAY_WEBHOOK_SECRET)%'
```

And a consumer:

```php
use Symfony\Component\RemoteEvent\Attribute\AsRemoteEventConsumer;
use Symfony\Component\RemoteEvent\Consumer\ConsumerInterface;
use Symfony\Component\RemoteEvent\Event\Mailer\MailerDeliveryEvent;
use Symfony\Component\RemoteEvent\Event\Mailer\MailerEngagementEvent;
use Symfony\Component\RemoteEvent\RemoteEvent;

#[AsRemoteEventConsumer(name: 'mailway')]
class MailwayConsumer implements ConsumerInterface
{
    public function consume(RemoteEvent $event): void
    {
        if ($event instanceof MailerDeliveryEvent) {
            // handle received, delivered, deferred, bounced and dropped emails
        } elseif ($event instanceof MailerEngagementEvent) {
            // handle spam complaints
        }
    }
}
```

| Mailway event                                         | Symfony event                    |
|-------------------------------------------------------|----------------------------------|
| `mail.accepted`                                       | `MailerDeliveryEvent::RECEIVED`  |
| `mail.delivered`                                      | `MailerDeliveryEvent::DELIVERED` |
| `mail.delayed`                                        | `MailerDeliveryEvent::DEFERRED`  |
| `mail.bounced`, temporarily                           | `MailerDeliveryEvent::DEFERRED`  |
| `mail.bounced`, permanently                           | `MailerDeliveryEvent::BOUNCE`    |
| `mail.failed`, because a provider refused the address | `MailerDeliveryEvent::BOUNCE`    |
| `mail.failed`, for another reason                     | `MailerDeliveryEvent::DROPPED`   |
| `mail.suppressed`                                     | `MailerDeliveryEvent::DROPPED`   |
| `mail.complained`                                     | `MailerEngagementEvent::SPAM`    |

When Mailway reports several recipients at once, the consumer gets one event for each of them.
The recipient is empty when Mailway doesn't report one, for example when a provider refuses an email that only has a Bcc recipient.

Any other event, such as `mail.sent` or `webhook.test`, is a `RemoteEvent` with the name of the Mailway event.

Mailway can deliver an event more than once.
To skip duplicates, use the `data.event_id` of the payload together with the recipient, as all the recipients of a report share the same ID.

Resources
---------

 * [Contributing](https://symfony.com/doc/current/contributing/index.html)
 * [Report issues](https://github.com/symfony/symfony/issues) and
   [send Pull Requests](https://github.com/symfony/symfony/pulls)
   in the [main Symfony repository](https://github.com/symfony/symfony)
