Jira Notifier
=============

Provides Jira [issues](https://developer.atlassian.com/cloud/jira/platform/rest/v3/api-group-issues/#api-rest-api-3-issue-post) integration for Symfony Notifier.

DSN example
-----------

```bash
# Default.
JIRA_DSN=jira://CLOUD_ID:TOKEN@default?api_version=API_VERSION

# With a custom host and port.
JIRA_DSN=jira://CLOUD_ID:TOKEN@example.com:8080?api_version=API_VERSION

# With a project ID and key.
JIRA_DSN=jira://CLOUD_ID:TOKEN@default?api_version=API_VERSION&project_id=PROJECT_ID&project_key=PROJECT_KEY

# With an issue type ID and name.
JIRA_DSN=jira://CLOUD_ID:TOKEN@default?api_version=API_VERSION&issue_type_id=ISSUE_TYPE_ID&issue_type_name=ISSUE_TYPE_NAME
```

where:
- `CLOUD_ID` is the [unique identifier](https://support.atlassian.com/jira/kb/retrieve-my-atlassian-sites-cloud-id/) of your Jira site,
- `TOKEN` is an [API token](https://support.atlassian.com/atlassian-account/docs/manage-api-tokens-for-your-atlassian-account/) with the following [OAuth 2.0 scopes](https://developer.atlassian.com/cloud/jira/platform/scopes-for-oauth-2-3LO-and-forge-apps/):
  - `write:jira-work` for a classic one,
  - `write:issue:jira`, `write:comment:jira`, `write:comment.property:jira`, `write:attachment:jira` and `read:issue:jira` for a granular one,
- `API_VERSION` is the [REST API version](https://developer.atlassian.com/cloud/jira/platform/rest/v3/intro/#version) to use,
- `PROJECT_ID` is the ID of the project where the issue is created (optional when set with the message options or if its key is set),
- `PROJECT_KEY` is the key of the project where the issue is created (optional when set with the message options or if its ID is set),
- `ISSUE_TYPE_ID` is the type ID of the issue created (optional when set with the message options or if its name is set),
- `ISSUE_TYPE_NAME` is the type name of the issue created (optional when set with the message options or if its name is set).

Each message creates a card. A notification sent to the `chat/jira` channel creates a card with its subject as the summary and its content as the description.

The description, unless set with the message options, defaults to an [Atlassian Document Format](https://developer.atlassian.com/cloud/jira/platform/apis/document/structure/#atlassian-document-format) paragraph.

Adding Options to a Chat Message
--------------------------------

With a Jira message, you can use the `JiraOptions` class to set the fields of the issue:

```php
use Symfony\Component\Notifier\Bridge\Jira\JiraOptions;
use Symfony\Component\Notifier\Message\ChatMessage;

$chatMessage = new ChatMessage('Payment service unavailable');

$options = new JiraOptions()
    ->project(['id' => '10000', 'key' => 'KAN'])
    ->issueType(['id' => '20000', 'key' => 'Task'])
    ->priority(['id' => 1, 'name' => 'Highest'])
    ->labels(['Payment', 'Stripe'])
    ->dueDate('2026-12-25')
    ->summary('[Stripe] Payment service unavailable')
    ->reporter(['accountId' => 'a1b2c3-d4e5f6'])
    ->assignee(['accountId' => 'g7h8i9-j1k2l3'])
    ->attachment([new File('/var/log/prod.log')])
    ->description([
        'version' => 1,
        'type' => 'doc',
        'content' => [
            [
                'type' => 'paragraph',
                'content' => [
                    [
                        'type' => 'text',
                        'text' => 'The payment webhook failed three times in a row.',
                    ],
                ],
            ],
        ],
    ]);
    // The following setters are also available depending on your use case:
    // ->issueRestriction(['projectrole' => [['restrictionValue' => '']])
    // ->parent(['id' => '', 'key' => ''])
    // ->customField('customfield_10000', '2026-12-24')
    // ->properties(['key' => 'version', 'value' => '8.3')
    // ->transition(['id' => 2])
    // ->update(['issuelinks' => [['add' => ['type' => ['name' => 'Relates'], 'inwardIssue' => ['id' => '30000']]]])
    // ->updateHistory(true)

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
