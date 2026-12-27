Trello Notifier
===============

Provides Trello [Cards](https://developer.atlassian.com/cloud/trello/rest/api-group-cards/#api-cards-post) integration for Symfony Notifier.

DSN example
-----------

```bash
# Default.
TRELLO_DSN=trello://API_KEY:TOKEN@default

# With a list ID.
TRELLO_DSN=trello://API_KEY:TOKEN@default?id_list=ID_LIST
```

where:
- `API_KEY` is the [API key](https://developer.atlassian.com/cloud/trello/guides/rest-api/api-introduction/#managing-your-api-key) of your Trello Power-Up,
- `TOKEN` is a [token](https://developer.atlassian.com/cloud/trello/guides/rest-api/authorization/) generated for this API key with the `write` scope,
- `ID_LIST` is the ID of the list where the card is created (optional when set with the message options).

Each message creates a card. A notification sent to the `chat/trello` channel creates a card with its subject as the name and its content as the description.

Adding Options to a Chat Message
--------------------------------

With a Trello message, you can use the `TrelloOptions` class to set the fields of the card:

```php
use Symfony\Component\Notifier\Bridge\Trello\TrelloOptions;
use Symfony\Component\Notifier\Message\ChatMessage;

$chatMessage = new ChatMessage('Payment service unavailable');

$options = new TrelloOptions()
    ->idList('a1b2c3')
    ->name('[Stripe] Payment service unavailable')
    ->desc('The payment webhook failed three times in a row.')
    ->pos(1)
    ->start('2026-12-24')
    ->due('2026-12-25')
    ->idMembers(['x4y5z6']);
    // The following setters are also available depending on your use case:
    // ->dueComplete(true)
    // ->idLabels(['d4e5f6'])
    // ->urlSource('https://status.example.com/incidents/42')
    // ->idCardSource('g7h8i9')
    // ->keepFromSource('checklists,labels')
    // ->address('1 Rue de Rivoli, Paris')
    // ->locationName('Paris office')
    // ->coordinates('48.8566,2.3522')
    // ->cardRole('separator')

$chatMessage->options($options);

$chatter->send($chatMessage);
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
