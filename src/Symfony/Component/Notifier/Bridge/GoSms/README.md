GoSMS Notifier
==============

Provides [GoSMS](https://www.gosms.eu/) integration for Symfony Notifier.

DSN example
-----------

```
GOSMS_DSN=gosms://CLIENT_ID:CLIENT_SECRET@default?channel=CHANNEL
```

where:
 - `CLIENT_ID` is your GoSMS API client ID
 - `CLIENT_SECRET` is your GoSMS API client secret
 - `CHANNEL` is the ID of the communication channel the messages are sent over

The client ID, the client secret and the IDs of the channels can be found in the
[GoSMS selfservice](https://app.gosms.eu/selfservice/api/).

Access Token
------------

The OAuth access token is requested before sending the first message and it is
renewed a minute before it expires. When the `cache.app` service is available,
the token is stored in it and shared between requests and processes; otherwise
it is kept only for the lifetime of the transport.

Adding Options to a Message
---------------------------

With a GoSMS Message, you can use the `GoSmsOptions` class to add
[message options](https://doc.gosms.eu/#operation/sendMessage).

```php
use Symfony\Component\Notifier\Bridge\GoSms\GoSmsOptions;
use Symfony\Component\Notifier\Message\SmsMessage;

$sms = new SmsMessage('+420111222333', 'My message');

$options = (new GoSmsOptions())
    ->channel(456)
    ->expectedSendStart(new \DateTimeImmutable('+1 hour'))
    // ...
;

// Add the custom options to the sms message and send the message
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
