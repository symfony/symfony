GitHub Notifier
===============

Provides [GitHub Issues](https://docs.github.com/en/rest/issues/issues#create-an-issue) integration for Symfony Notifier.

DSN example
-----------

```bash
# Default host.
GITHUB_DSN=github://ACCESS_TOKEN@default?repository=OWNER/NAME&api_version=API_VERSION

# Custom host.
GITHUB_DSN=github://ACCESS_TOKEN@api.custom.ghe.com?repository=OWNER/NAME&api_version=API_VERSION
```

where:
 - `ACCESS_TOKEN` is a fine-grained personal access token, or a GitHub App user or installation access token
 - `OWNER/NAME` is the repository to create the issues in (optional when the message options set it)
 - `API_VERSION` is the [REST API version](https://docs.github.com/en/rest/about-the-rest-api/api-versions) to use (optional)

Each message creates an issue. A notification sent to the `chat/github` channel creates an issue with its subject as the title and its content as the body.

Adding Options to a Chat Message
--------------------------------

With a GitHub message, you can use the `GithubOptions` class to set the fields of the issue:

```php
use Symfony\Component\Notifier\Bridge\Github\GithubOptions;
use Symfony\Component\Notifier\Message\ChatMessage;

$chatMessage = new ChatMessage('Payment service unavailable');

$options = (new GithubOptions())
    ->setRepository('acme/e-commerce')
    ->setBody('Logs')
    ->setStatus('Todo')
    ->setMilestone('2.0')
    ->setLabels(['Payment'])
    ->setAssignees(['foo'])
    ->setIssueFieldValues([['field_id' => 1, 'value' => 'Bar']])
    ->setType('Incident')
    ->setParentIssueId(2);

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
