GitHub Notifier
===============

Provides GitHub [Issues](https://docs.github.com/en/rest/issues/issues#create-an-issue) and [Discussions](https://docs.github.com/en/graphql/reference/discussions#mutation-creatediscussion) integration for Symfony Notifier.

Issues: DSN example
-------------------

```bash
# Default host.
GITHUB_DSN=github://ACCESS_TOKEN@default?repository=OWNER/NAME&api_version=API_VERSION

# Custom host.
GITHUB_DSN=github://ACCESS_TOKEN@api.custom.ghe.com?repository=OWNER/NAME&api_version=API_VERSION
```

where:
 - `ACCESS_TOKEN` is a fine-grained personal access token, or a GitHub App user or installation access token,
 - `OWNER/NAME` is the repository to create the issues in (optional when the message options set it),
 - `API_VERSION` is the [REST API version](https://docs.github.com/en/rest/about-the-rest-api/api-versions) to use (optional).

Each message creates an issue. A notification sent to the `chat/github` channel creates an issue with its subject as the title and its content as the body.

Issues: Adding Options to a Chat Message
----------------------------------------

With a GitHub Issues message, you can use the `GithubIssueOptions` class to set the fields of the issue:

```php
use Symfony\Component\Notifier\Bridge\Github\GithubIssueOptions;
use Symfony\Component\Notifier\Message\ChatMessage;

$chatMessage = new ChatMessage('Payment service unavailable');

$options = new GithubIssueOptions()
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

Discussions: DSN example
------------------------

```bash
# Default host.
GITHUB_DSN=github://ACCESS_TOKEN@default?type=discussion&repository_id=REPOSITORY_ID&category_id=CATEGORY_ID

# Custom host.
GITHUB_DSN=github://ACCESS_TOKEN@api.custom.ghe.com?type=discussion&repository_id=REPOSITORY_ID&category_id=CATEGORY_ID
```

where:
 - `ACCESS_TOKEN` is a fine-grained personal access token, or a GitHub App user or installation access token,
 - `TYPE=discussion` is required to create a discussion instead of an issue (default),
 - `REPOSITORY_ID` is the node id of the repository where to create the discussion (optional when set with the message options),
 - `CATEGORY_ID` is the node id of the category to associate the discussion with (optional when set with the message options).

Each message creates a discussion. A notification sent to the `chat/github` channel creates a discussion with its subject as the title and its content as the body.

Discussions: Adding Options to a Chat Message
---------------------------------------------

With a GitHub Discussions message, you can use the `GithubDiscussionOptions` class to set the fields of the discussion:

```php
use Symfony\Component\Notifier\Bridge\Github\GithubDiscussionOptions;
use Symfony\Component\Notifier\Message\ChatMessage;

$chatMessage = new ChatMessage('Payment service unavailable');

$options = (new GithubDiscussionOptions())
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
