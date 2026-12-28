Faraz SMS Notifier
==================

Provides [Faraz SMS](https://farazsms.com) integration for Symfony Notifier.

DSN example
-----------

```
FARAZSMS_DSN=farazsms://API_KEY@default?from=LINE_NUMBER
```

where:

 - `API_KEY` is your Faraz SMS access key
 - `LINE_NUMBER` is the sender line number from your Faraz SMS panel

Phone numbers are sent in local format (`09120000000`). The country code (`+98`,
`0098` or `98`) is converted to that format.

Sending a pattern message
-------------------------

Use `FarazSmsOptions` to send a pattern (OTP) message. The text of the pattern is
sent, not the subject of the message:

```php
use Symfony\Component\Notifier\Bridge\FarazSms\FarazSmsOptions;
use Symfony\Component\Notifier\Message\SmsMessage;

$sms = new SmsMessage('09120000000', 'Your verification code');
$sms->options((new FarazSmsOptions())
    ->patternCode('YOUR_PATTERN_CODE')
    ->attributes(['code' => '123456'])
);

$texter->send($sms);
```

See the Faraz SMS API documentation at https://docs.farazsms.com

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
