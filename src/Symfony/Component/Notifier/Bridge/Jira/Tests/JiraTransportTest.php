<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Notifier\Bridge\Jira\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpClient\Exception\TransportException as HttpClientTransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Mime\Part\File;
use Symfony\Component\Notifier\Bridge\Jira\JiraOptions;
use Symfony\Component\Notifier\Bridge\Jira\JiraTransport;
use Symfony\Component\Notifier\Exception\InvalidArgumentException;
use Symfony\Component\Notifier\Exception\TransportException;
use Symfony\Component\Notifier\Exception\UnsupportedOptionsException;
use Symfony\Component\Notifier\Message\ChatMessage;
use Symfony\Component\Notifier\Message\DesktopMessage;
use Symfony\Component\Notifier\Message\NullMessage;
use Symfony\Component\Notifier\Message\PushMessage;
use Symfony\Component\Notifier\Message\SmsMessage;
use Symfony\Component\Notifier\Notification\Notification;
use Symfony\Component\Notifier\Test\TransportTestCase;
use Symfony\Component\Notifier\Tests\Fixtures\TestOptions;
use Symfony\Component\Notifier\Tests\Transport\DummyMessage;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * @author https://github.com/kevinonthebit
 */
final class JiraTransportTest extends TransportTestCase
{
    public static function createTransport(
        ?HttpClientInterface $client = new MockHttpClient(),
        ?LoggerInterface $logger = null,
        ?string $projectId = null,
        ?string $projectKey = null,
        ?string $issueTypeId = null,
        ?string $issueTypeName = null,
        ?string $host = null,
    ): JiraTransport {
        return new JiraTransport(
            'cloud_id',
            'token',
            null,
            $projectId,
            $projectKey,
            $issueTypeId,
            $issueTypeName,
            $logger,
            $client,
        )->setHost($host);
    }

    public static function toStringProvider(): iterable
    {
        yield 'Default.' => [
            'jira://api.atlassian.com',
            self::createTransport(new MockHttpClient(), null),
        ];

        yield 'Provided host and port.' => [
            'jira://example.com:8080',
            self::createTransport(new MockHttpClient(), null, null, null, null, null, 'example.com:8080'),
        ];

        yield 'Provided project ID and key.' => [
            'jira://api.atlassian.com?project_id=10000&project_key=KAN',
            self::createTransport(new MockHttpClient(), null, '10000', 'KAN'),
        ];

        yield 'Provided issue type ID and name.' => [
            'jira://api.atlassian.com?issue_type_id=20000&issue_type_name=Task',
            self::createTransport(new MockHttpClient(), null, null, null, '20000', 'Task'),
        ];
    }

    public static function supportedMessagesProvider(): iterable
    {
        yield [new ChatMessage('Foo')];
        yield [new ChatMessage('Foo', new JiraOptions())];
    }

    public static function unsupportedMessagesProvider(): iterable
    {
        yield [new DesktopMessage('Foo', 'Bar')];
        yield [new DummyMessage()];
        yield [new NullMessage(new DummyMessage())];
        yield [new PushMessage('Foo', 'Bar')];
        yield [new SmsMessage('Foo', 'Bar')];
    }

    #[DataProvider('messageWithoutAttachmentProvider')]
    public function testSend(ChatMessage $message, array $expected)
    {
        $client = new MockHttpClient(function (string $method, string $url, array $options) use ($message, $expected): MockResponse {
            $this->assertSame('POST', $method);

            $query = $message->getOptions()?->getUpdateHistory() ? '?updateHistory=1' : '';
            $this->assertSame('https://api.atlassian.com/ex/jira/cloud_id/rest/api/3/issue'.$query, $url);

            $headers = $options['headers'];
            $this->assertContains('Authorization: Bearer token', $headers);
            $this->assertContains('Accept: application/json', $headers);
            $this->assertContains('Content-Type: application/json', $headers);

            $actualBody = json_decode($options['body'], true);
            $keys = ['fields', 'properties', 'transition', 'update'];

            foreach ($keys as $key) {
                \array_key_exists($key, $expected)
                    ? $this->assertSame($expected[$key], $actualBody[$key])
                    : $this->assertArrayNotHasKey($key, $actualBody);
            }

            return new MockResponse('{"id":"30000"}', ['http_code' => 201]);
        });

        $transport = $this->createTransport($client, null, '10000', 'KAN', '20000', 'Task');
        $sentMessage = $transport->send($message);

        $this->assertSame('30000', $sentMessage->getMessageId());
    }

    public static function messageWithoutAttachmentProvider(): iterable
    {
        yield 'Message options: all with the project ID and key, issue type ID and name, and the update history.' => [
            new ChatMessage('Foo', new JiraOptions()
                ->assignee(['A'])
                ->description(['B'])
                ->dueDate('C')
                ->issueRestriction(['D'])
                ->issueType(['id' => 'E', 'name' => 'F'])
                ->labels(['G'])
                ->parent(['H'])
                ->priority(['I'])
                ->project(['id' => 'J', 'key' => 'K'])
                ->reporter(['L'])
                ->summary('M')
                ->customField('customfield_10000', 'N')
                ->properties(['O'])
                ->transition(['P'])
                ->update(['Q'])
                ->updateHistory(true),
            ),
            [
                'fields' => [
                    'assignee' => ['A'],
                    'description' => ['B'],
                    'duedate' => 'C',
                    'issuerestriction' => ['D'],
                    'issuetype' => ['id' => 'E', 'name' => 'F'],
                    'labels' => ['G'],
                    'parent' => ['H'],
                    'priority' => ['I'],
                    'project' => ['id' => 'J', 'key' => 'K'],
                    'reporter' => ['L'],
                    'summary' => 'M',
                    'customfield_10000' => 'N',
                ],
                'properties' => ['O'],
                'transition' => ['P'],
                'update' => ['Q'],
            ],
        ];

        yield 'DSN query parameters: project ID and key, issue type ID and name. Message: summary. Message options: empty.' => [
            new ChatMessage('Foo', new JiraOptions()),
            [
                'fields' => [
                    'project' => ['id' => '10000', 'key' => 'KAN'],
                    'issuetype' => ['id' => '20000', 'name' => 'Task'],
                    'summary' => 'Foo',
                ],
                'updateHistory' => null,
            ],
        ];

        yield 'DSN query parameters: project ID and key, issue type ID and name. Message: summary. Message options: none.' => [
            new ChatMessage('Foo'),
            [
                'fields' => [
                    'project' => ['id' => '10000', 'key' => 'KAN'],
                    'issuetype' => ['id' => '20000', 'name' => 'Task'],
                    'summary' => 'Foo',
                ],
                'updateHistory' => null,
            ],
        ];

        yield 'DSN query parameters: project ID and key, issue type ID and name. Notification: summary and description.' => [
            ChatMessage::fromNotification(new Notification('Bar', ['chat/jira'])->content('Baz')),
            [
                'fields' => [
                    'project' => ['id' => '10000', 'key' => 'KAN'],
                    'issuetype' => ['id' => '20000', 'name' => 'Task'],
                    'summary' => 'Bar',
                    'description' => [
                        'version' => 1,
                        'type' => 'doc',
                        'content' => [
                            [
                                'type' => 'paragraph',
                                'content' => [
                                    [
                                        'type' => 'text',
                                        'text' => 'Baz',
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
                'updateHistory' => null,
            ],
        ];

        yield 'DSN query parameters: project ID and key, issue type ID and name. Notification: summary and description. Message options: labels.' => [
            ChatMessage::fromNotification(new Notification('Bar', ['chat/jira'])->content('Baz'))->options(new JiraOptions()->labels(['Qux'])),
            [
                'fields' => [
                    'labels' => ['Qux'],
                    'project' => ['id' => '10000', 'key' => 'KAN'],
                    'issuetype' => ['id' => '20000', 'name' => 'Task'],
                    'summary' => 'Bar',
                    'description' => [
                        'version' => 1,
                        'type' => 'doc',
                        'content' => [
                            [
                                'type' => 'paragraph',
                                'content' => [
                                    [
                                        'type' => 'text',
                                        'text' => 'Baz',
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
                'updateHistory' => null,
            ],
        ];
    }

    #[DataProvider('partialTargetProvider')]
    public function testSendWithPartialTarget(array $defaults, ChatMessage $message, array $expectedFields)
    {
        $client = new MockHttpClient(function (string $method, string $url, array $options) use ($expectedFields): MockResponse {
            $this->assertSame($expectedFields, json_decode($options['body'], true)['fields']);

            return new MockResponse('{"id":"30000"}', ['http_code' => 201]);
        });

        $transport = $this->createTransport($client, null, $defaults['project_id'] ?? null, $defaults['project_key'] ?? null, $defaults['issue_type_id'] ?? null, $defaults['issue_type_name'] ?? null);

        $this->assertSame('30000', $transport->send($message)->getMessageId());
    }

    public static function partialTargetProvider(): iterable
    {
        yield 'DSN project key and issue type name.' => [
            ['project_key' => 'KAN', 'issue_type_name' => 'Task'],
            new ChatMessage('Foo'),
            ['project' => ['key' => 'KAN'], 'issuetype' => ['name' => 'Task'], 'summary' => 'Foo'],
        ];

        yield 'DSN project ID and issue type ID.' => [
            ['project_id' => '10000', 'issue_type_id' => '20000'],
            new ChatMessage('Foo'),
            ['project' => ['id' => '10000'], 'issuetype' => ['id' => '20000'], 'summary' => 'Foo'],
        ];

        yield 'DSN empty project ID and project key.' => [
            ['project_id' => '', 'project_key' => 'KAN', 'issue_type_id' => '20000'],
            new ChatMessage('Foo'),
            ['project' => ['key' => 'KAN'], 'issuetype' => ['id' => '20000'], 'summary' => 'Foo'],
        ];

        yield 'Message options issue type name.' => [
            ['project_id' => '10000'],
            new ChatMessage('Foo', new JiraOptions()->issueType(['name' => 'Bug'])),
            ['issuetype' => ['name' => 'Bug'], 'project' => ['id' => '10000'], 'summary' => 'Foo'],
        ];
    }

    public function testSendWithAttachment()
    {
        $attachment = new File(__DIR__.'/attachment.txt', 'report.log');

        $client = new MockHttpClient((function () {
            yield function (string $method, string $url, array $options): MockResponse {
                $this->assertSame('POST', $method);
                $this->assertSame('https://api.atlassian.com/ex/jira/cloud_id/rest/api/3/issue', $url);

                $actualBody = json_decode($options['body'], true);
                $this->assertArrayNotHasKey('attachment', $actualBody['fields']);

                return new MockResponse('{"id":"30000"}', ['http_code' => 201]);
            };

            yield function (string $method, string $url, array $options): MockResponse {
                $this->assertSame('POST', $method);
                $this->assertSame('https://api.atlassian.com/ex/jira/cloud_id/rest/api/3/issue/30000/attachments', $url);

                $headers = $options['normalized_headers'];
                $this->assertSame('Authorization: Bearer token', $headers['authorization'][0]);
                $this->assertSame('Accept: application/json', $headers['accept'][0]);
                $this->assertStringStartsWith('Content-Type: multipart/form-data; boundary=', $headers['content-type'][0]);
                $this->assertSame('X-Atlassian-Token: no-check', $headers['x-atlassian-token'][0]);

                $body = '';
                while ('' !== $chunk = $options['body']()) {
                    $body .= $chunk;
                }

                $this->assertStringContainsString('name="file"; filename="report.log"', $body);
                $this->assertStringContainsString('Content-Type: text/plain', $body);

                return new MockResponse('{"id":"40000"}', ['http_code' => 200]);
            };
        })());

        $transport = $this->createTransport($client, null, '10000', null, '20000');

        $message = new ChatMessage('Foo', new JiraOptions()->attachment([$attachment]));
        $sentMessage = $transport->send($message);

        $this->assertSame('30000', $sentMessage->getMessageId());
    }

    public function testSendWithAttachmentAndEmailUsesBasicAuth()
    {
        $client = new MockHttpClient((function () {
            yield function (string $method, string $url, array $options): MockResponse {
                $this->assertSame('https://api.atlassian.com/ex/jira/cloud_id/rest/api/3/issue', $url);
                $this->assertSame('Authorization: Basic '.base64_encode('me@example.com:token'), $options['normalized_headers']['authorization'][0]);

                return new MockResponse('{"id":"30000"}', ['http_code' => 201]);
            };

            yield function (string $method, string $url, array $options): MockResponse {
                $this->assertSame('https://api.atlassian.com/ex/jira/cloud_id/rest/api/3/issue/30000/attachments', $url);
                $this->assertSame('Authorization: Basic '.base64_encode('me@example.com:token'), $options['normalized_headers']['authorization'][0]);

                return new MockResponse('{}', ['http_code' => 200]);
            };
        })());

        $transport = new JiraTransport('cloud_id', 'token', 'me@example.com', '10000', null, '20000', null, null, $client);
        $sentMessage = $transport->send(new ChatMessage('Foo', new JiraOptions()->attachment([new File(__DIR__.'/attachment.txt')])));

        $this->assertSame('30000', $sentMessage->getMessageId());
    }

    #[DataProvider('errorProvider')]
    public function testSendWithErrorResponseThrowsTransportException(int $statusCode, string $errorMessage, string $body)
    {
        $client = new MockHttpClient(new MockResponse($body, ['http_code' => $statusCode]));
        $transport = $this->createTransport($client, null, '10000', null, '20000');

        $this->expectException(TransportException::class);
        $this->expectExceptionMessageIs($errorMessage);

        $transport->send(new ChatMessage('Foo'));
    }

    public static function errorProvider(): iterable
    {
        yield 'No issue ID received from the server.' => [201, 'Unable to create the Jira issue: the response contains no issue ID.', '{}'];
        yield 'Error present in "errors" key (one).' => [400, 'Unable to create the Jira issue (status code: 400): "issuetype" (error: "Foo").', '{"errorMessages":[],"errors":{"issuetype":"Foo"}}'];
        yield 'Error present in "errors" key (many).' => [400, 'Unable to create the Jira issue (status code: 400): "issuetype" (error: "Foo"), "parent" (error: "Bar").', '{"errorMessages":[],"errors":{"issuetype":"Foo","parent":"Bar"}}'];
        yield 'Error present in "detail" key.' => [400, 'Unable to create the Jira issue (status code: 400): "Foo".', '{"type":"about:blank","title":"Bad Request","status":400,"detail":"Foo","instance":"/rest/api/ISSUE_ID/issue"}'];
        yield 'Error not readable.' => [403, 'Unable to create the Jira issue (status code: 403).', '<html>403 Forbidden</html>'];
        yield 'Error present in "errorMessages" key (one).' => [404, 'Unable to create the Jira issue (status code: 404): "Foo".', '{"errorMessages":["Foo"],"errors":{}}'];
        yield 'Error present in "errorMessages" key (many).' => [404, 'Unable to create the Jira issue (status code: 404): "Foo", "Bar".', '{"errorMessages":["Foo","Bar"],"errors":{}}'];
        yield 'Error present in "message" key.' => [404, 'Unable to create the Jira issue (status code: 404): "Foo".', '{"timestamp":"2026-12-09T17:52:31.513516113Z","status":404,"error":"Not Found","message":"Foo","path":"/ex/jira/INVALID-CLOUD-ID/rest/api/3/issue"}'];
    }

    #[DataProvider('sideEffectErrorProvider')]
    public function testSendSideEffectWithErrorResponseLogsError(string $errorMessage, string $body)
    {
        $client = new MockHttpClient(new MockResponse($body, ['http_code' => 201]));

        $logger = new TestLogger();
        $transport = $this->createTransport($client, $logger, '10000', null, '20000');

        $transport->send(new ChatMessage('Foo'));
        $this->assertSame(['error', $errorMessage], $logger->logs[0]);
    }

    public static function sideEffectErrorProvider(): iterable
    {
        yield 'Transition error present in "errors" key (one).' => ['Unable to apply transition to the created Jira issue (status code: 400): "foo" (error: "Bar").', '{"id":"30000","transition":{"status":400,"errorCollection":{"errorMessages":[],"errors":{"foo":"Bar"}}}}'];
        yield 'Transition error present in "errors" key (many).' => ['Unable to apply transition to the created Jira issue (status code: 400): "foo" (error: "Bar"), "baz" (error: "Qux").', '{"id":"30000","transition":{"status":400,"errorCollection":{"errorMessages":[],"errors":{"foo":"Bar","baz":"Qux"}}}}'];
        yield 'Transition error present in "errorMessages" key (one).' => ['Unable to apply transition to the created Jira issue (status code: 400): "Foo".', '{"id":"30000","transition":{"status":400,"errorCollection":{"errorMessages":["Foo"],"errors":{}}}}'];
        yield 'Transition error present in "errorMessages" key (many).' => ['Unable to apply transition to the created Jira issue (status code: 400): "Foo", "Bar".', '{"id":"30000","transition":{"status":400,"errorCollection":{"errorMessages":["Foo","Bar"],"errors":{}}}}'];
        yield 'Transition error without "errorCollection" key.' => ['Unable to apply transition to the created Jira issue (status code: 400).', '{"id":"30000","transition":{"status":400}}'];

        yield 'Watchers error present in "errors" key (one).' => ['Unable to add watchers to the created Jira issue (status code: 400): "foo" (error: "Bar").', '{"id":"30000","watchers":{"status":400,"errorCollection":{"errorMessages":[],"errors":{"foo":"Bar"}}}}'];
        yield 'Watchers error present in "errors" key (many).' => ['Unable to add watchers to the created Jira issue (status code: 400): "foo" (error: "Bar"), "baz" (error: "Qux").', '{"id":"30000","watchers":{"status":400,"errorCollection":{"errorMessages":[],"errors":{"foo":"Bar","baz":"Qux"}}}}'];
        yield 'Watchers error present in "errorMessages" key (one).' => ['Unable to add watchers to the created Jira issue (status code: 400): "Foo".', '{"id":"30000","watchers":{"status":400,"errorCollection":{"errorMessages":["Foo"],"errors":{}}}}'];
        yield 'Watchers error present in "errorMessages" key (many).' => ['Unable to add watchers to the created Jira issue (status code: 400): "Foo", "Bar".', '{"id":"30000","watchers":{"status":400,"errorCollection":{"errorMessages":["Foo","Bar"],"errors":{}}}}'];
        yield 'Watchers error without "errorCollection" key.' => ['Unable to add watchers to the created Jira issue (status code: 400).', '{"id":"30000","watchers":{"status":400}}'];
    }

    #[DataProvider('sideEffectSuccessProvider')]
    public function testSendSideEffectWithSuccessResponseDoesNotLog(string $body)
    {
        $client = new MockHttpClient(new MockResponse($body, ['http_code' => 201]));

        $logger = new TestLogger();
        $transport = $this->createTransport($client, $logger, '10000', null, '20000');

        $this->assertSame('30000', $transport->send(new ChatMessage('Foo'))->getMessageId());
        $this->assertSame([], $logger->logs);
    }

    public static function sideEffectSuccessProvider(): iterable
    {
        yield 'Status 200.' => ['{"id":"30000","transition":{"status":200,"errorCollection":{"errorMessages":[],"errors":{}}},"watchers":{"status":200,"errorCollection":{"errorMessages":[],"errors":{}}}}'];
        yield 'No status.' => ['{"id":"30000","transition":{},"watchers":{}}'];
    }

    public function testSendSideEffectWithErrorResponseWithoutLogger()
    {
        $client = new MockHttpClient(new MockResponse('{"id":"30000","transition":{"status":400,"errorCollection":{"errorMessages":["Foo"],"errors":{}}},"watchers":{"status":400,"errorCollection":{"errorMessages":["Bar"],"errors":{}}}}', ['http_code' => 201]));

        $transport = $this->createTransport($client, null, '10000', null, '20000');

        $this->assertSame('30000', $transport->send(new ChatMessage('Foo'))->getMessageId());
    }

    #[DataProvider('attachmentErrorProvider')]
    public function testSendAttachmentWithErrorResponseLogsError(int $statusCode, string $errorMessage, string $body)
    {
        $client = new MockHttpClient((static function () use ($statusCode, $body) {
            yield new MockResponse('{"id":"30000"}', ['http_code' => 201]);

            yield new MockResponse($body, ['http_code' => $statusCode]);
        })());

        $logger = new TestLogger();
        $transport = $this->createTransport($client, $logger, '10000', null, '20000');

        $attachment = new File(__DIR__.'/attachment.txt');
        $transport->send(new ChatMessage('Foo', new JiraOptions()->attachment([$attachment])));

        $this->assertSame(['error', $errorMessage], $logger->logs[0]);
    }

    public static function attachmentErrorProvider(): iterable
    {
        yield 'Error present in "detail" key.' => [400, 'Unable to add attachment to the created Jira issue (status code: 400): "Foo".', '{"type":"about:blank","title":"Bad Request","status":400,"detail":"Foo","instance":"/rest/api/3/issue/20000/attachments"}'];
        yield 'Error not readable.' => [403, 'Unable to add attachment to the created Jira issue (status code: 403).', '<html>403 Forbidden</html>'];
    }

    public function testSendWithUnreachableServerThrowsTransportException()
    {
        $client = new MockHttpClient(new MockResponse('', ['error' => 'Connection refused']));
        $transport = $this->createTransport($client, null, '10000', null, '20000');

        $this->expectException(TransportException::class);
        $this->expectExceptionMessageIs('Could not reach the remote Jira server.');

        $transport->send(new ChatMessage('Foo'));
    }

    public function testSendAttachmentWithUnreachableServerLogsError()
    {
        $client = new MockHttpClient((static function () {
            yield new MockResponse('{"id":"30000"}', ['http_code' => 201]);

            yield new MockResponse('', ['error' => 'Connection refused']);
        })());

        $logger = new TestLogger();
        $transport = $this->createTransport($client, $logger, '10000', null, '20000');

        $attachment = new File(__DIR__.'/attachment.txt');
        $transport->send(new ChatMessage('Foo', new JiraOptions()->attachment([$attachment])));

        $this->assertSame(['error', 'Could not reach the remote Jira server. Tried to add attachment.'], $logger->logs[0]);
    }

    public function testSendAttachmentWithUnreadableErrorBodyLogsError()
    {
        $client = new MockHttpClient((static function () {
            yield new MockResponse('{"id":"30000"}', ['http_code' => 201]);

            yield new MockResponse(['{"detail":', new HttpClientTransportException('Connection reset')], ['http_code' => 400]);
        })());

        $logger = new TestLogger();
        $transport = $this->createTransport($client, $logger, '10000', null, '20000');

        $attachment = [new File(__DIR__.'/attachment.txt')];
        $transport->send(new ChatMessage('Foo', new JiraOptions()->attachment($attachment)));

        $this->assertSame(['error', 'Unable to add attachment to the created Jira issue (status code: 400).'], $logger->logs[0]);
    }

    public function testSendAttachmentWithErrorResponseWithoutLogger()
    {
        $client = new MockHttpClient([
            new MockResponse('{"id":"30000"}', ['http_code' => 201]),
            new MockResponse('', ['http_code' => 500]),
        ]);

        $transport = $this->createTransport($client, null, '10000', null, '20000');
        $sentMessage = $transport->send(new ChatMessage('Foo', new JiraOptions()->attachment([new File(__DIR__.'/attachment.txt')])));

        $this->assertSame('30000', $sentMessage->getMessageId());
    }

    public function testSendWithAttachmentPathContainingConsecutiveDots()
    {
        $client = new MockHttpClient([
            new MockResponse('{"id":"30000"}', ['http_code' => 201]),
            new MockResponse('{}', ['http_code' => 200]),
        ]);

        $transport = $this->createTransport($client, null, '10000', null, '20000');
        $sentMessage = $transport->send(new ChatMessage('Foo', new JiraOptions()->attachment([new File(__DIR__.'/../Tests/attachment.txt')])));

        $this->assertSame('30000', $sentMessage->getMessageId());
    }

    public function testSendWithUnreadableBodyThrowsTransportException()
    {
        $client = new MockHttpClient(new MockResponse(['{"id":', new HttpClientTransportException('Connection reset')], ['http_code' => 201]));
        $transport = $this->createTransport($client, null, '10000', null, '20000');

        $this->expectException(TransportException::class);
        $this->expectExceptionMessageIs('Could not reach the remote Jira server.');

        $transport->send(new ChatMessage('Foo'));
    }

    public function testSendWithForeignOptionsThrows()
    {
        $transport = $this->createTransport(new MockHttpClient(), null, '10000', null, '20000');

        $this->expectException(UnsupportedOptionsException::class);

        $transport->send(new ChatMessage('Foo', new TestOptions(['icon_emoji' => ':fire:'])));
    }

    #[DataProvider('invalidMessageProvider')]
    public function testSendThrows(string $errorMessage, array $defaults, ChatMessage $message)
    {
        $transport = $this->createTransport(new MockHttpClient(), null, $defaults['project_id'] ?? null, $defaults['project_key'] ?? null, $defaults['issue_type_id'] ?? null, $defaults['issue_type_name'] ?? null);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs($errorMessage);

        $transport->send($message);
    }

    public static function invalidMessageProvider(): iterable
    {
        $errorMessage = \sprintf('The "%s" transport requires the DSN "project_id" and/or "project_key" query parameter, or the "%s" message options "fields[\'project\'][\'id\']" and/or "fields[\'project\'][\'key\']" to be a non-empty string.', JiraTransport::class, JiraOptions::class);
        yield [$errorMessage, ['project_id' => '', 'project_key' => ''], new ChatMessage('Foo')];
        yield [$errorMessage, [], new ChatMessage('Foo')];
        yield [$errorMessage, [], new ChatMessage('Foo', new JiraOptions())];
        yield [$errorMessage, [], new ChatMessage('Foo', new JiraOptions()->project(['id' => '', 'key' => '']))];
        yield [$errorMessage, [], ChatMessage::fromNotification(new Notification('Bar'))];

        $errorMessage = \sprintf('The "%s" transport requires the DSN "issue_type_id" and/or "issue_type_name" query parameter, or the "%s" message options "fields[\'issuetype\'][\'id\']" and/or "fields[\'issuetype\'][\'name\']" to be a non-empty string.', JiraTransport::class, JiraOptions::class);
        yield [$errorMessage, ['project_id' => '10000', 'issue_type_id' => '', 'issue_type_name' => ''], new ChatMessage('Foo')];
        yield [$errorMessage, ['project_id' => '10000'], new ChatMessage('Foo')];
        yield [$errorMessage, ['project_id' => '10000'], new ChatMessage('Foo', new JiraOptions())];
        yield [$errorMessage, ['project_id' => '10000'], new ChatMessage('Foo', new JiraOptions()->issueType(['id' => '', 'name' => '']))];
        yield [$errorMessage, ['project_id' => '10000'], ChatMessage::fromNotification(new Notification('Bar'))];

        $errorMessage = \sprintf('The "%s" transport requires either the "%s" message "subject" or the "%s" message options "fields[\'summary\']" to be a non-empty string.', JiraTransport::class, ChatMessage::class, JiraOptions::class);
        yield [$errorMessage, ['project_id' => '10000', 'issue_type_id' => '20000'], new ChatMessage('')];
        yield [$errorMessage, ['project_id' => '10000', 'issue_type_id' => '20000'], new ChatMessage('', new JiraOptions())];
        yield [$errorMessage, ['project_id' => '10000', 'issue_type_id' => '20000'], new ChatMessage('', new JiraOptions()->summary(''))];
        yield [$errorMessage, ['project_id' => '10000', 'issue_type_id' => '20000'], ChatMessage::fromNotification(new Notification())];
    }
}
