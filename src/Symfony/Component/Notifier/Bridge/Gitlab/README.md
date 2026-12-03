GitLab Notifier
===============

Provides GitLab [Issues](https://docs.gitlab.com/api/issues/#create-an-issue) integration for Symfony Notifier.

DSN example
-----------

```bash
# Default host with a project ID.
GITLAB_DSN=gitlab://ACCESS_TOKEN@default?project_id=PROJECT_ID

# Default host with a project path.
GITLAB_DSN=gitlab://ACCESS_TOKEN@default?project_id=NAMESPACE/PROJECT_PATH

# Custom host.
GITLAB_DSN=gitlab://ACCESS_TOKEN@gitlab.example.com?project_id=PROJECT_ID
```

where:
- `ACCESS_TOKEN` is a [personal, project, or group access token](https://docs.gitlab.com/api/rest/authentication/#personal-project-and-group-access-tokens) with the `api` scope, or an [OAuth 2.0 token](https://docs.gitlab.com/api/rest/authentication/#oauth-20-tokens),
- `PROJECT_ID` is the ID of the project where the issue is created (optional when set with the message options),
- `NAMESPACE/PROJECT_PATH` is the full path of the project where the issue is created, for example `acme/e-commerce` (optional when set with the message options).

Each message creates an issue. A notification sent to the `chat/gitlab` channel creates an issue with its subject as the title and its content as the description.

Adding Options to a Chat Message
--------------------------------

With a GitLab message, you can use the `GitlabOptions` class to set the fields of the issue:

```php
use Symfony\Component\Notifier\Bridge\Gitlab\GitlabOptions;
use Symfony\Component\Notifier\Message\ChatMessage;

$chatMessage = new ChatMessage('Payment service unavailable');

$options = new GitlabOptions()
    ->setProjectId('acme/e-commerce')
    ->setTitle('[Stripe] Payment service unavailable')
    ->setDescription('The payment webhook failed three times in a row.')
    ->setIssueType('incident')
    ->setSeverity('critical')
    ->setLabels('payment,stripe')
    ->setAssigneeIds([456])
    ->setConfidential(true)
    ->setDueDate('2026-12-25');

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
