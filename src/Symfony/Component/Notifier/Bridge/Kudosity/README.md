Kudosity Notifier
=================

Provides [Kudosity](https://kudosity.com) integration for Symfony Notifier.

DSN example
-----------

```
KUDOSITY_DSN=kudosity://API_KEY@default?from=FROM
```

where:

 - `API_KEY` is your Kudosity V2 API key (Kudosity app > Settings > API Settings)
 - `FROM` is a sender on your account: a virtual number or mobile number in
   international format (e.g. `61400000000`) or an alphanumeric sender ID

Phone numbers are sent in international format; a leading `+` is removed.

Adding a message reference
--------------------------

Kudosity returns the reference in its delivery and reply webhooks:

```php
use Symfony\Component\Notifier\Bridge\Kudosity\KudosityOptions;
use Symfony\Component\Notifier\Message\SmsMessage;

$sms = new SmsMessage('+61400000000', 'Your order has shipped');
$sms->options((new KudosityOptions())->messageRef('order-42'));

$texter->send($sms);
```

See the Kudosity API documentation at https://developers.kudosity.com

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
