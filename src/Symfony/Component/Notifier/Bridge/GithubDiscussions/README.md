GitHub Discussions Notifier
==============

Provides [GitHub Discussions](https://docs.github.com/en/graphql/reference/discussions#mutation-creatediscussion) integration for Symfony Notifier.

DSN example
-----------

```bash
# Default host.
GITHUB_DSN=github-discussions://ACCESS_TOKEN@default?repositoryId=REPOSITORY_ID&categoryId=CATEGORY_ID

# Custom host.
GITHUB_DSN=github-discussions://ACCESS_TOKEN@api.custom.ghe.com?repositoryId=REPOSITORY_ID&categoryId=CATEGORY_ID
```

where:
 - `ACCESS_TOKEN` is a fine-grained personal access token, or a GitHub App user or installation access token,
 - `REPOSITORY_ID` is the node id of the repository where to create the discussion (optional when set with the message options),
 - `CATEGORY_ID` is the node id of the category to associate the discussion with (optional when set with the message options).

Each message creates a discussion. A notification sent to the `chat/github-discussion` channel creates a discussion with its subject as the title and its content as the body.

Adding Options to a Chat Message
--------------------------------

With a GitHub Discussions message, you can use the `GithubDiscussionsOptions` class to set the fields of the discussion:

```php
use Symfony\Component\Notifier\Bridge\GithubDiscussions\GithubDiscussionsOptions;
use Symfony\Component\Notifier\Message\ChatMessage;

$chatMessage = new ChatMessage('Payment service unavailable');

$options = (new GithubDiscussionsOptions())
    ->setRepositoryId('MDEwOlJlcG9zaXRvcnk0NTgwNTg=') // For example, the "symfony/symfony" repository node id.
    ->setCategoryId('DIC_kwDOAAb9Ss4B-jSg') // For example, a "symfony/symfony" repository discussion category node id.
    ->setBody('Logs')
    ->setClientMutationId('Incident');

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
