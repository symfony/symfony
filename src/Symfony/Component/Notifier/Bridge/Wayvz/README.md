WAYVZ Notifier
==============

Provides [WAYVZ](https://api.wayvzgroup.com) SMS integration for Symfony Notifier.

DSN example
-----------

```
WAYVZ_DSN=wayvz://API_KEY@default?from=FROM
```

where:
 - `API_KEY` is your WAYVZ API key. Keys that start with `sk_test_` are a free
   sandbox: messages are simulated and never charged. Keys that start with
   `sk_live_` send real messages.
 - `FROM` is your sender ID: up to 11 letters, digits, spaces or punctuation
   (URL-encoded in the DSN), or a number of up to 15 digits. It must be registered on your WAYVZ account where the
   destination country requires it.

Phone numbers are sent in international format; any `+`, space or other
separator is removed before the request is made.

Adding Options to a Message
---------------------------

With a WAYVZ SMS message, you can use the `WayvzOptions` class to add
[message options](https://api.wayvzgroup.com/docs).

```php
use Symfony\Component\Notifier\Bridge\Wayvz\WayvzOptions;
use Symfony\Component\Notifier\Message\SmsMessage;

$sms = new SmsMessage('+971501234567', 'Your order has shipped.');

$options = (new WayvzOptions())
    ->type('transactional')
    ->clientReference('order-1234')
    ->callbackData('any text you want back')
    ->notifyUrl('https://example.com/wayvz/delivery-reports')
    // ...
    ;

// Add the custom options to the SMS message and send the message
$sms->options($options);

$texter->send($sms);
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
