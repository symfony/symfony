Gotify Notifier
===============

Provides [Gotify](https://gotify.net) integration for Symfony Notifier.

DSN example
-----------

```
GOTIFY_DSN=gotify://TOKEN@HOST
GOTIFY_DSN=gotify://TOKEN@HOST:PORT/PATH?ssl=false
```

where:
 - `TOKEN` is the token of your Gotify [application](https://gotify.net/docs/pushmsg)
 - `HOST` is the host of your Gotify server
 - `PORT` is the port of your Gotify server (optional)
 - `PATH` is the sub-path of your Gotify server (optional)

Requests are sent over HTTPS. Set `ssl=false` to use plain HTTP, for example with a local [Gotify Docker image](https://hub.docker.com/r/gotify/server) during development or testing.

Usage
-----

The subject of a push message is sent as the title and its content as the message. When the content is empty, the subject is sent as the message and Gotify shows the name of the application as the title.

With a Gotify message, you can use the `GotifyOptions` class to set the [priority](https://gotify.net/docs/priority) and the [extras](https://gotify.net/docs/msgextras) of the message:

```php
use Symfony\Component\Notifier\Bridge\Gotify\GotifyOptions;
use Symfony\Component\Notifier\Message\PushMessage;

$options = new GotifyOptions()
    ->priority(8)
    ->contentType('text/markdown')
    ->clickUrl('https://example.com/orders/42')
    ->bigImageUrl('https://example.com/orders/42.png')
    // opened on Android when the message is received, without a click
    ->intentUrl('https://example.com/orders/42')
    // any other extra, with its namespace as the key
    ->extra('home::appliances::lighting::on', ['brightness' => 15]);

$pushMessage = new PushMessage('New order', 'Order **#42** was paid.', $options);

$texter->send($pushMessage);
```

A push message without a priority gets the default priority of the Gotify application. A notification sent to the `push` channel gets a priority from its importance instead:

 - `urgent`: 10
 - `high` (the default importance): 8
 - `medium`: 5
 - `low`: 2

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
