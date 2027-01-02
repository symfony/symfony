Galantis Bridge
===============

Provides [Galantis Engine](https://www.galantis.com/engine) integration for Symfony Mailer.

Configuration example:

```env
MAILER_DSN=galantis+api://KEY@default?category=transactional
```

where:
 - `KEY` is your Galantis Engine API key
 - `category` says what the emails are for: `transactional`, `authentication` or `marketing`

`galantis://` is a shortcut for `galantis+api://`. The `X-Galantis-Category` header of an email wins over the category of the DSN:

```php
$email->getHeaders()->addTextHeader('X-Galantis-Category', 'authentication');
```

The address in `From` is on a sending domain you verified with Galantis.

API
---

Everything one email can hold in the API:

| In Symfony                 | In the API                                                             |
|----------------------------|------------------------------------------------------------------------|
| `to()`                     | The first address is `to`, the others go in front of `cc`              |
| `cc()`, `bcc()`            | 10 addresses together, with those others. Each counts as a message     |
| `from()`, `replyTo()`      | One address each, with a name if you like                              |
| `attach()`, `embed()`      | 20 files, 10 MB together                                               |
| `html()`, `text()`         | 256 KB (75 KB for marketing) and 90 KB, sent in UTF-8                  |
| Custom headers             | 10 that start with `X-`, or `In-Reply-To`, `References`, `Auto-Submitted`, `Importance` |
| `TagHeader`, `MetadataHeader` | 10 together, in letters, digits, `_` and `-`                        |

The envelope decides who gets the email, so a redirect with `mailer.envelope.recipients` works. The API takes `To`, `Cc` and `Bcc` addresses without a name. It writes the `Message-ID`, `Date`, `Sender`, `Return-Path` and DKIM headers itself.

The transport throws an `InvalidArgumentException` before sending when an email has something the API does not take: a second `From` or `Reply-To` address, more than 11 recipients, nobody in `To`, another custom header, the same header twice, or a `TrackingHeader` that turns tracking on. It does the same for an envelope with several recipients that the email does not name in `To` or `Cc`, because the API would show the first one to the others.

Galantis tracks opens and clicks per sending domain, and only when you turned it on there. A `TrackingHeader` does not change that: send an email that must not be tracked from a domain that has it off.

### Not twice

A worker can stop after the email left. Give the email a key of your own, and the next attempt within 24 hours sends nothing new:

```php
$email->getHeaders()->addTextHeader('X-Galantis-Idempotency-Key', 'order-1001-packed');
```

The key has 8 to 128 characters and is not sent to the recipient. Without it, each attempt of the Messenger component is a new email.

### Refusals and failover

Galantis checks before every send whether the recipient may be written to, and whether your plan has room. When a check says no, nobody gets the email, and the transport throws a `Symfony\Component\Mailer\Exception\RuntimeException` with the reason, such as `recipient_suppressed`. This exception is not a `TransportExceptionInterface`: a `failover()` or `roundrobin()` transport stops there. It does not mark the transport as dead, and it does not give the email to a provider that does not know that this person said no. The transport throws the same exception when somebody has to accept the email first and cannot be asked now.

With the Messenger component, the exception comes inside a `Symfony\Component\Messenger\Exception\HandlerFailedException`: `getWrappedExceptions()` holds it.

When an earlier request with the same key is still running, or was for a different email, Galantis may already have the email. The transport then throws a `Symfony\Component\Mailer\Exception\UnconfirmedDeliveryException`. Add `?retry_unconfirmed=0` after `failover(...)` or `roundrobin(...)` to not try the next transport.

Every other error is an `HttpTransportException`, as in the other bridges.

Resources
---------

 * [What an email can hold](https://www.galantis.com/engine/messaging/guides/email-options) in the Galantis documentation
 * [Contributing](https://symfony.com/doc/current/contributing/index.html)
 * [Report issues](https://github.com/symfony/symfony/issues) and [send Pull Requests](https://github.com/symfony/symfony/pulls) in the [main Symfony repository](https://github.com/symfony/symfony)
