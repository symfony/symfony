<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Messenger\Bridge\AmazonSqs\Tests\Transport;

use AsyncAws\Core\Exception\Http\HttpException;
use AsyncAws\Core\Exception\Http\NetworkException;
use AsyncAws\Core\Result;
use AsyncAws\Core\Sts\Result\GetCallerIdentityResponse;
use AsyncAws\Core\Sts\StsClient;
use AsyncAws\Core\Test\ResultMockFactory;
use AsyncAws\Sqs\Enum\MessageSystemAttributeName;
use AsyncAws\Sqs\Enum\QueueAttributeName;
use AsyncAws\Sqs\Result\GetQueueAttributesResult;
use AsyncAws\Sqs\Result\GetQueueUrlResult;
use AsyncAws\Sqs\Result\QueueExistsWaiter;
use AsyncAws\Sqs\Result\ReceiveMessageResult;
use AsyncAws\Sqs\Result\SendMessageBatchResult;
use AsyncAws\Sqs\Result\SendMessageResult;
use AsyncAws\Sqs\SqsClient;
use AsyncAws\Sqs\ValueObject\BatchResultErrorEntry;
use AsyncAws\Sqs\ValueObject\Message;
use AsyncAws\Sqs\ValueObject\MessageAttributeValue;
use Composer\InstalledVersions;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Bridge\PhpUnit\ClockMock;
use Symfony\Component\HttpClient\Chunk\ErrorChunk;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpClient\Response\ResponseStream;
use Symfony\Component\Messenger\Bridge\AmazonSqs\Transport\Connection;
use Symfony\Component\Messenger\Exception\InvalidArgumentException;
use Symfony\Component\Messenger\Exception\TransportException;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;
use Symfony\Contracts\HttpClient\ResponseStreamInterface;

class ConnectionTest extends TestCase
{
    #[TestWith([[], ['count' => 3]])]
    #[TestWith([['ApproximateNumberOfMessagesDelayed' => '0'], ['count' => 3, 'delayed' => 0]])]
    #[TestWith([['ApproximateNumberOfMessagesDelayed' => '2'], ['count' => 3, 'delayed' => 2]])]
    public function testQueueStats(array $attributes, array $expected)
    {
        $client = $this->createMock(SqsClient::class);
        $client->expects($this->once())->method('getQueueAttributes')
            ->with([
                'QueueUrl' => 'https://sqs.us-east-2.amazonaws.com/123456789012/orders',
                'AttributeNames' => [QueueAttributeName::APPROXIMATE_NUMBER_OF_MESSAGES, QueueAttributeName::APPROXIMATE_NUMBER_OF_MESSAGES_DELAYED],
            ])
            ->willReturn(ResultMockFactory::create(GetQueueAttributesResult::class, [
                'Attributes' => ['ApproximateNumberOfMessages' => '3'] + $attributes,
            ]))
        ;

        $connection = new Connection([], $client, 'https://sqs.us-east-2.amazonaws.com/123456789012/orders');
        $this->assertSame($expected, $connection->getQueueStats());
    }

    public function testExtraOptions()
    {
        $this->expectException(\InvalidArgumentException::class);
        Connection::fromDsn('sqs://default/queue', [
            'extra_key',
        ]);
    }

    public function testExtraParamsInQuery()
    {
        $this->expectException(\InvalidArgumentException::class);
        Connection::fromDsn('sqs://default/queue?extra_param=some_value');
    }

    public function testConfigureWithCredentials()
    {
        $awsKey = 'some_aws_access_key_value';
        $awsSecret = 'some_aws_secret_value';
        $region = 'eu-west-1';
        $httpClient = new MockHttpClient();
        $this->assertEquals(
            new Connection(['queue_name' => 'queue'], new SqsClient(['region' => $region, 'accessKeyId' => $awsKey, 'accessKeySecret' => $awsSecret], null, $httpClient)),
            Connection::fromDsn('sqs://default/queue', [
                'access_key' => $awsKey,
                'secret_key' => $awsSecret,
                'region' => $region,
            ], $httpClient)
        );
    }

    public function testConfigureWithTemporaryCredentials()
    {
        $awsKey = 'some_aws_access_key_value';
        $awsSecret = 'some_aws_secret_value';
        $sessionToken = 'some_aws_sessionToken';
        $region = 'eu-west-1';
        $httpClient = new MockHttpClient();
        $this->assertEquals(
            new Connection(['queue_name' => 'queue'], new SqsClient(['region' => $region, 'accessKeyId' => $awsKey, 'accessKeySecret' => $awsSecret, 'sessionToken' => $sessionToken], null, $httpClient)),
            Connection::fromDsn('sqs://default/queue', [
                'access_key' => $awsKey,
                'secret_key' => $awsSecret,
                'session_token' => $sessionToken,
                'region' => $region,
            ], $httpClient)
        );
    }

    public function testFromInvalidDsn()
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('The given Amazon SQS DSN is invalid.');

        Connection::fromDsn('sqs://');
    }

    public function testFromDsn()
    {
        $httpClient = new MockHttpClient();
        $this->assertEquals(
            new Connection(['queue_name' => 'queue'], new SqsClient(['region' => 'eu-west-1', 'accessKeyId' => null, 'accessKeySecret' => null], null, $httpClient)),
            Connection::fromDsn('sqs://default/queue', [], $httpClient)
        );
    }

    public function testZeroQueueNameInDsn()
    {
        $httpClient = new MockHttpClient();
        $this->assertEquals(
            Connection::fromDsn('sqs://default', ['queue_name' => '0'], $httpClient),
            Connection::fromDsn('sqs://default/0', [], $httpClient)
        );
    }

    public function testDsnPrecedence()
    {
        $httpClient = new MockHttpClient();
        $this->assertEquals(
            new Connection(['queue_name' => 'queue_dsn'], new SqsClient(['region' => 'us-east-2', 'accessKeyId' => 'key_dsn', 'accessKeySecret' => 'secret_dsn'], null, $httpClient)),
            Connection::fromDsn('sqs://key_dsn:secret_dsn@default/queue_dsn?region=us-east-2', ['region' => 'eu-west-3', 'queue_name' => 'queue_options', 'access_key' => 'key_option', 'secret_key' => 'secret_option'], $httpClient)
        );
    }

    public function testQueueNameDefault()
    {
        $httpClient = new MockHttpClient();
        $this->assertEquals(
            new Connection(['queue_name' => 'messages'], new SqsClient(['region' => 'us-east-2', 'accessKeyId' => 'key_dsn', 'accessKeySecret' => 'secret_dsn'], null, $httpClient)),
            Connection::fromDsn('sqs://key_dsn:secret_dsn@default/?region=us-east-2', ['region' => 'eu-west-3', 'access_key' => 'key_option', 'secret_key' => 'secret_option'], $httpClient)
        );
    }

    public function testFromDsnWithRegion()
    {
        $httpClient = new MockHttpClient();
        $this->assertEquals(
            new Connection(['queue_name' => 'queue'], new SqsClient(['region' => 'us-west-2', 'accessKeyId' => null, 'accessKeySecret' => null], null, $httpClient)),
            Connection::fromDsn('sqs://default/queue?region=us-west-2', [], $httpClient)
        );
    }

    public function testFromDsnAsQueueUrl()
    {
        $httpClient = new MockHttpClient();
        $this->assertEquals(
            new Connection(['queue_name' => 'ab1-MyQueue-A2BCDEF3GHI4', 'account' => '123456789012'], new SqsClient(['region' => 'us-east-2', 'endpoint' => 'https://sqs.us-east-2.amazonaws.com', 'accessKeyId' => null, 'accessKeySecret' => null], null, $httpClient), 'https://sqs.us-east-2.amazonaws.com/123456789012/ab1-MyQueue-A2BCDEF3GHI4'),
            Connection::fromDsn('https://sqs.us-east-2.amazonaws.com/123456789012/ab1-MyQueue-A2BCDEF3GHI4', [], $httpClient)
        );
    }

    public function testFromDsnWithNonComPartitionDetectsRegionAutomatically()
    {
        $httpClient = new MockHttpClient();
        $this->assertEquals(
            new Connection(['queue_name' => 'ab1-MyQueue-A2BCDEF3GHI4', 'account' => '123456789012'], new SqsClient(['region' => 'eusc-de-east-1', 'endpoint' => 'https://sqs.eusc-de-east-1.amazonaws.eu', 'accessKeyId' => null, 'accessKeySecret' => null], null, $httpClient), 'https://sqs.eusc-de-east-1.amazonaws.eu/123456789012/ab1-MyQueue-A2BCDEF3GHI4'),
            Connection::fromDsn('https://sqs.eusc-de-east-1.amazonaws.eu/123456789012/ab1-MyQueue-A2BCDEF3GHI4', [], $httpClient)
        );
    }

    public function testFromDsnWithChinaPartitionDetectsRegionAutomatically()
    {
        $httpClient = new MockHttpClient();
        $this->assertEquals(
            new Connection(['queue_name' => 'ab1-MyQueue-A2BCDEF3GHI4', 'account' => '123456789012'], new SqsClient(['region' => 'cn-north-1', 'endpoint' => 'https://sqs.cn-north-1.amazonaws.com.cn', 'accessKeyId' => null, 'accessKeySecret' => null], null, $httpClient), 'https://sqs.cn-north-1.amazonaws.com.cn/123456789012/ab1-MyQueue-A2BCDEF3GHI4'),
            Connection::fromDsn('https://sqs.cn-north-1.amazonaws.com.cn/123456789012/ab1-MyQueue-A2BCDEF3GHI4', [], $httpClient)
        );
    }

    public function testFromDsnWithCustomEndpoint()
    {
        $httpClient = new MockHttpClient();
        $this->assertEquals(
            new Connection(['queue_name' => 'queue'], new SqsClient(['region' => 'eu-west-1', 'endpoint' => 'https://localhost', 'accessKeyId' => null, 'accessKeySecret' => null], null, $httpClient)),
            Connection::fromDsn('sqs://localhost/queue', [], $httpClient)
        );
    }

    public function testFromDsnWithSslMode()
    {
        $httpClient = new MockHttpClient();
        $this->assertEquals(
            new Connection(['queue_name' => 'queue'], new SqsClient(['region' => 'eu-west-1', 'endpoint' => 'http://localhost', 'accessKeyId' => null, 'accessKeySecret' => null], null, $httpClient)),
            Connection::fromDsn('sqs://localhost/queue?sslmode=disable', [], $httpClient)
        );
    }

    public function testFromDsnWithSslModeOnDefault()
    {
        $httpClient = new MockHttpClient();
        $this->assertEquals(
            new Connection(['queue_name' => 'queue'], new SqsClient(['region' => 'eu-west-1', 'accessKeyId' => null, 'accessKeySecret' => null], null, $httpClient)),
            Connection::fromDsn('sqs://default/queue?sslmode=disable', [], $httpClient)
        );
    }

    public function testFromDsnWithSsl()
    {
        $httpClient = new MockHttpClient();
        $this->assertEquals(
            new Connection(['queue_name' => 'queue'], new SqsClient(['region' => 'eu-west-1', 'endpoint' => 'http://localhost', 'accessKeyId' => null, 'accessKeySecret' => null], null, $httpClient)),
            Connection::fromDsn('sqs://localhost/queue?ssl=false', [], $httpClient)
        );
    }

    public function testFromDsnWithSslTakingPrecedenceOverSslMode()
    {
        $httpClient = new MockHttpClient();
        $this->assertEquals(
            new Connection(['queue_name' => 'queue'], new SqsClient(['region' => 'eu-west-1', 'endpoint' => 'https://localhost', 'accessKeyId' => null, 'accessKeySecret' => null], null, $httpClient)),
            Connection::fromDsn('sqs://localhost/queue?ssl=true&sslmode=disable', [], $httpClient)
        );
    }

    public function testFromDsnWithInvalidSsl()
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid value for the "ssl" option of the "sqs" DSN, expected a boolean.');

        Connection::fromDsn('sqs://localhost/queue?ssl=nope', [], new MockHttpClient());
    }

    public function testFromDsnWithCustomEndpointAndPort()
    {
        $httpClient = new MockHttpClient();
        $this->assertEquals(
            new Connection(['queue_name' => 'queue'], new SqsClient(['region' => 'eu-west-1', 'endpoint' => 'https://localhost:1234', 'accessKeyId' => null, 'accessKeySecret' => null], null, $httpClient)),
            Connection::fromDsn('sqs://localhost:1234/queue', [], $httpClient)
        );
    }

    public function testFromDsnWithOptions()
    {
        $httpClient = new MockHttpClient();
        $this->assertEquals(
            new Connection(['account' => '213', 'queue_name' => 'queue', 'buffer_size' => 1, 'wait_time' => 5, 'auto_setup' => false], new SqsClient(['region' => 'eu-west-1', 'accessKeyId' => null, 'accessKeySecret' => null], null, $httpClient)),
            Connection::fromDsn('sqs://default/213/queue', ['buffer_size' => 1, 'wait_time' => 5, 'auto_setup' => false], $httpClient)
        );
    }

    public function testFromDsnWithQueryOptions()
    {
        $httpClient = new MockHttpClient();
        $this->assertEquals(
            new Connection(['account' => '213', 'queue_name' => 'queue', 'buffer_size' => 1, 'wait_time' => 5, 'auto_setup' => false], new SqsClient(['region' => 'eu-west-1', 'accessKeyId' => null, 'accessKeySecret' => null], null, $httpClient)),
            Connection::fromDsn('sqs://default/213/queue?buffer_size=1&wait_time=5&auto_setup=0', [], $httpClient)
        );
    }

    public function testFromDsnWithQueueNameOption()
    {
        $httpClient = new MockHttpClient();

        $this->assertEquals(
            new Connection(['queue_name' => 'queue'], new SqsClient(['region' => 'eu-west-1', 'accessKeyId' => null, 'accessKeySecret' => null], null, $httpClient)),
            Connection::fromDsn('sqs://default', ['queue_name' => 'queue'], $httpClient)
        );

        $this->assertEquals(
            new Connection(['queue_name' => 'queue'], new SqsClient(['region' => 'eu-west-1', 'accessKeyId' => null, 'accessKeySecret' => null], null, $httpClient)),
            Connection::fromDsn('sqs://default/queue', ['queue_name' => 'queue_ignored'], $httpClient)
        );
    }

    public function testFromDsnWithAccountAndEndpointOption()
    {
        $httpClient = new MockHttpClient();

        $this->assertEquals(
            new Connection(['account' => 12345], new SqsClient(['endpoint' => 'https://custom-endpoint.tld', 'region' => 'eu-west-1', 'accessKeyId' => null, 'accessKeySecret' => null], null, $httpClient)),
            Connection::fromDsn('sqs://default', ['endpoint' => 'https://custom-endpoint.tld', 'account' => 12345], $httpClient)
        );
    }

    public function testFromDsnWithInvalidQueryString()
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('|Unknown option found in DSN: \[foo\]\. Allowed options are \[buffer_size, |');

        Connection::fromDsn('sqs://default?foo=foo');
    }

    public function testFromDsnWithInvalidOption()
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('|Unknown option found: \[bar\]\. Allowed options are \[buffer_size, |');

        Connection::fromDsn('sqs://default', ['bar' => 'bar']);
    }

    public function testFromDsnWithInvalidQueryStringAndOption()
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('|Unknown option found: \[bar\]\. Allowed options are \[buffer_size, |');

        Connection::fromDsn('sqs://default?foo=foo', ['bar' => 'bar']);
    }

    public function testFromDsnWithInvalidQueryOptionValues()
    {
        $cases = [
            'visibility_timeout=abc' => 'Option "visibility_timeout" of the Amazon SQS Messenger transport must be an integer.',
            'visibility_timeout=' => 'Option "visibility_timeout" of the Amazon SQS Messenger transport must be an integer.',
            'wait_time=abc' => 'Option "wait_time" of the Amazon SQS Messenger transport must be an integer.',
            'buffer_size=abc' => 'Option "buffer_size" of the Amazon SQS Messenger transport must be an integer.',
            'retry_delay=abc' => 'Option "retry_delay" of the Amazon SQS Messenger transport must be an integer.',
            'delete_on_rejection=nope' => 'Option "delete_on_rejection" of the Amazon SQS Messenger transport must be a boolean.',
            'auto_setup=nope' => 'Option "auto_setup" of the Amazon SQS Messenger transport must be a boolean.',
        ];

        foreach ($cases as $query => $message) {
            try {
                Connection::fromDsn('sqs://default/queue?'.$query);
                $this->fail(\sprintf('"%s" should have been rejected.', $query));
            } catch (\InvalidArgumentException $e) {
                $this->assertSame($message, $e->getMessage());
            }
        }
    }

    public function testFromDsnWithInvalidOptionValues()
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Option "visibility_timeout" of the Amazon SQS Messenger transport must be an integer.');

        Connection::fromDsn('sqs://default/queue', ['visibility_timeout' => 1.5]);
    }

    public function testKeepGettingPendingMessages()
    {
        $client = $this->createMock(SqsClient::class);
        $client
            ->method('getQueueUrl')
            ->willReturnMap([
                [['QueueName' => 'queue', 'QueueOwnerAWSAccountId' => 123], ResultMockFactory::create(GetQueueUrlResult::class, ['QueueUrl' => 'https://sqs.us-east-2.amazonaws.com/123456789012/MyQueue'])],
            ]);

        $firstResult = ResultMockFactory::create(ReceiveMessageResult::class, ['Messages' => [
            new Message(['MessageId' => 1, 'Body' => 'this is a test']),
            new Message(['MessageId' => 2, 'Body' => 'this is a test']),
            new Message(['MessageId' => 3, 'Body' => 'this is a test']),
        ]]);
        $secondResult = ResultMockFactory::create(ReceiveMessageResult::class, ['Messages' => []]);

        $series = [
            [[['QueueUrl' => 'https://sqs.us-east-2.amazonaws.com/123456789012/MyQueue',
                'VisibilityTimeout' => null,
                'MaxNumberOfMessages' => 9,
                'MessageAttributeNames' => ['All'],
                'MessageSystemAttributeNames' => [MessageSystemAttributeName::ALL],
                'WaitTimeSeconds' => 20]], $firstResult],
            [[['QueueUrl' => 'https://sqs.us-east-2.amazonaws.com/123456789012/MyQueue',
                'VisibilityTimeout' => null,
                'MaxNumberOfMessages' => 9,
                'MessageAttributeNames' => ['All'],
                'MessageSystemAttributeNames' => [MessageSystemAttributeName::ALL],
                'WaitTimeSeconds' => 20]], $secondResult],
        ];

        $client->expects($this->exactly(2))
            ->method('receiveMessage')
            ->willReturnCallback(function (...$args) use (&$series) {
                [$expectedArgs, $return] = array_shift($series);
                $this->assertSame($expectedArgs, $args);

                return $return;
            })
        ;

        $connection = new Connection(['queue_name' => 'queue', 'account' => 123, 'auto_setup' => false], $client);
        $this->assertNotNull($connection->get());
        $this->assertNotNull($connection->get());
        $this->assertNotNull($connection->get());
        $this->assertNull($connection->get());
    }

    public function testGetUsesMaxOfFetchSizeAndConfiguredBufferSize()
    {
        $client = $this->createMock(SqsClient::class);
        $client
            ->method('getQueueUrl')
            ->willReturnMap([
                [['QueueName' => 'queue', 'QueueOwnerAWSAccountId' => 123], ResultMockFactory::create(GetQueueUrlResult::class, ['QueueUrl' => 'https://sqs.us-east-2.amazonaws.com/123456789012/MyQueue'])],
            ]);

        $firstResult = ResultMockFactory::create(ReceiveMessageResult::class, ['Messages' => [
            new Message(['MessageId' => 1, 'Body' => 'this is a test']),
        ]]);
        $secondResult = ResultMockFactory::create(ReceiveMessageResult::class, ['Messages' => []]);

        $series = [
            [[['QueueUrl' => 'https://sqs.us-east-2.amazonaws.com/123456789012/MyQueue',
                'VisibilityTimeout' => null,
                'MaxNumberOfMessages' => 10,
                'MessageAttributeNames' => ['All'],
                'MessageSystemAttributeNames' => [MessageSystemAttributeName::ALL],
                'WaitTimeSeconds' => 20]], $firstResult],
            [[['QueueUrl' => 'https://sqs.us-east-2.amazonaws.com/123456789012/MyQueue',
                'VisibilityTimeout' => null,
                'MaxNumberOfMessages' => 10,
                'MessageAttributeNames' => ['All'],
                'MessageSystemAttributeNames' => [MessageSystemAttributeName::ALL],
                'WaitTimeSeconds' => 20]], $secondResult],
        ];

        $client->expects($this->exactly(2))
            ->method('receiveMessage')
            ->willReturnCallback(function (...$args) use (&$series) {
                [$expectedArgs, $return] = array_shift($series);
                $this->assertSame($expectedArgs, $args);

                return $return;
            })
        ;

        $connection = new Connection(['queue_name' => 'queue', 'account' => 123, 'auto_setup' => false, 'buffer_size' => 9], $client);
        $this->assertNotNull($connection->get(12));
        $this->assertNull($connection->get(12));
    }

    public function testGetReturnsSystemAttributes()
    {
        $client = $this->createMock(SqsClient::class);
        $client
            ->method('getQueueUrl')
            ->willReturnMap([
                [['QueueName' => 'queue', 'QueueOwnerAWSAccountId' => 123], ResultMockFactory::create(GetQueueUrlResult::class, ['QueueUrl' => 'https://sqs.us-east-2.amazonaws.com/123456789012/MyQueue'])],
            ]);

        $result = ResultMockFactory::create(ReceiveMessageResult::class, ['Messages' => [
            new Message([
                'MessageId' => 1,
                'Body' => 'this is a test',
                'Attributes' => [
                    MessageSystemAttributeName::APPROXIMATE_RECEIVE_COUNT => '3',
                    MessageSystemAttributeName::SENT_TIMESTAMP => '1638000000000',
                ],
            ]),
        ]]);

        $client->expects($this->once())
            ->method('receiveMessage')
            ->with([
                'QueueUrl' => 'https://sqs.us-east-2.amazonaws.com/123456789012/MyQueue',
                'VisibilityTimeout' => null,
                'MaxNumberOfMessages' => 9,
                'MessageAttributeNames' => ['All'],
                'MessageSystemAttributeNames' => [MessageSystemAttributeName::ALL],
                'WaitTimeSeconds' => 20,
            ])
            ->willReturn($result)
        ;

        $connection = new Connection(['queue_name' => 'queue', 'account' => 123, 'auto_setup' => false], $client);

        $message = $connection->get();
        $this->assertNotNull($message);
        $this->assertSame(['ApproximateReceiveCount' => '3', 'SentTimestamp' => '1638000000000'], $message[0]['system_attributes']);
    }

    public function testSendPacksReservedAttributeNamesRegardlessOfCase()
    {
        $client = $this->createMock(SqsClient::class);
        $client->expects($this->once())->method('sendMessage')->willReturnCallback(function ($request) {
            $attributes = $request['MessageAttributes'];
            $this->assertSame(['aws.trace' => 'a', 'AmAzOn.event' => 'b'], json_decode($attributes['X-Symfony-Messenger']->getStringValue(), true));
            $this->assertSame('c', $attributes['awsx.trace']->getStringValue());
            $this->assertCount(2, $attributes);

            return ResultMockFactory::create(SendMessageResult::class);
        });

        $connection = new Connection(['auto_setup' => false], $client, 'https://sqs.us-east-2.amazonaws.com/123456789012/MyQueue');
        $connection->send('foo', ['aws.trace' => 'a', 'AmAzOn.event' => 'b', 'awsx.trace' => 'c']);
    }

    public function testSendPreservesEmptyHeadersWithoutCreatingEmptyAttributes()
    {
        $client = $this->createMock(SqsClient::class);
        $client->expects($this->once())->method('sendMessage')->willReturnCallback(function ($request) {
            $attributes = $request['MessageAttributes'];
            $this->assertArrayNotHasKey('optional', $attributes);
            $this->assertSame(['optional' => ''], json_decode($attributes['X-Symfony-Messenger']->getStringValue(), true));
            $this->assertSame('0', $attributes['count']->getStringValue());

            return ResultMockFactory::create(SendMessageResult::class);
        });

        $connection = new Connection(['auto_setup' => false], $client, 'https://sqs.us-east-2.amazonaws.com/123456789012/MyQueue');
        $connection->send('foo', ['optional' => '', 'count' => '0']);
    }

    public function testInvalidPackedHeaderStopsTheSend()
    {
        $client = $this->createMock(SqsClient::class);
        $client->expects($this->never())->method('sendMessage');
        $connection = new Connection(['auto_setup' => false], $client, 'https://sqs.us-east-2.amazonaws.com/123456789012/MyQueue');

        $this->expectException(TransportException::class);
        $connection->send('foo', ['trace:id' => "\xFF", 'message:type' => 'order']);
    }

    public function testSendPacksExcessHeadersIntoTheMessengerAttribute()
    {
        $headers = [];
        for ($i = 1; $i <= 11; ++$i) {
            $headers['header'.$i] = 'value'.$i;
        }
        $headers['AWS.reserved'] = 'extra';

        $client = $this->createMock(SqsClient::class);
        $client->expects($this->once())->method('sendMessage')->willReturnCallback(static function ($request) use (&$attributes) {
            $attributes = $request['MessageAttributes'];

            return ResultMockFactory::create(SendMessageResult::class);
        });

        $connection = new Connection(['auto_setup' => false], $client, 'https://sqs.us-east-2.amazonaws.com/123456789012/MyQueue');
        $connection->send('foo', $headers);
        $this->assertCount(10, $attributes);

        $client->method('receiveMessage')->willReturn(ResultMockFactory::create(ReceiveMessageResult::class, ['Messages' => [
            new Message(['MessageId' => '1', 'ReceiptHandle' => 'a', 'Body' => 'foo', 'MessageAttributes' => $attributes]),
        ]]));

        $this->assertEquals($headers, $connection->get()[0]['headers']);
    }

    #[Group('time-sensitive')]
    public function testGetDoesNotHandOutExpiredBufferedReceipts()
    {
        ClockMock::register(Connection::class);
        $client = $this->createMock(SqsClient::class);
        $client->expects($this->exactly(2))->method('receiveMessage')->willReturn(
            ResultMockFactory::create(ReceiveMessageResult::class, ['Messages' => [
                new Message(['ReceiptHandle' => 'first', 'Body' => 'foo']),
                new Message(['ReceiptHandle' => 'expired', 'Body' => 'bar']),
            ]]),
            ResultMockFactory::create(ReceiveMessageResult::class, ['Messages' => [
                new Message(['ReceiptHandle' => 'fresh', 'Body' => 'bar']),
            ]]),
        );
        $connection = new Connection(['auto_setup' => false, 'visibility_timeout' => 30], $client, 'https://sqs.us-east-2.amazonaws.com/123456789012/MyQueue');

        $this->assertSame('first', $connection->get()[0]['id']);
        ClockMock::sleep(31);
        $this->assertSame('fresh', $connection->get()[0]['id']);
    }

    #[Group('time-sensitive')]
    public function testExpiredReceiptsAreDroppedPerBatch()
    {
        ClockMock::register(Connection::class);
        $client = $this->createMock(SqsClient::class);
        $client->expects($this->exactly(2))->method('receiveMessage')->willReturn(
            ResultMockFactory::create(ReceiveMessageResult::class, ['Messages' => [
                new Message(['ReceiptHandle' => 'a1', 'Body' => 'foo']),
                new Message(['ReceiptHandle' => 'a2', 'Body' => 'foo']),
                new Message(['ReceiptHandle' => 'a3', 'Body' => 'foo']),
            ]]),
            ResultMockFactory::create(ReceiveMessageResult::class, ['Messages' => [
                new Message(['ReceiptHandle' => 'b1', 'Body' => 'foo']),
                new Message(['ReceiptHandle' => 'b2', 'Body' => 'foo']),
            ]]),
        );
        $connection = new Connection(['auto_setup' => false, 'visibility_timeout' => 30], $client, 'https://sqs.us-east-2.amazonaws.com/123456789012/MyQueue');

        $this->assertSame(['a1'], array_column($connection->get(), 'id'));
        ClockMock::sleep(20);
        $this->assertSame(['a2', 'a3', 'b1'], array_column($connection->get(3), 'id'));
        ClockMock::sleep(15);
        $this->assertSame(['b2'], array_column($connection->get(), 'id'));
    }

    #[Group('time-sensitive')]
    public function testFirstKeepaliveGivesTheBufferedMessagesAKnownTimeout()
    {
        ClockMock::register(Connection::class);
        $client = $this->createMock(SqsClient::class);
        $client->expects($this->exactly(2))->method('receiveMessage')->willReturn(
            ResultMockFactory::create(ReceiveMessageResult::class, ['Messages' => [
                new Message(['ReceiptHandle' => 'first', 'Body' => 'foo']),
                new Message(['ReceiptHandle' => 'second', 'Body' => 'foo']),
                new Message(['ReceiptHandle' => 'taken', 'Body' => 'foo']),
                new Message(['ReceiptHandle' => 'last', 'Body' => 'foo']),
            ]]),
            ResultMockFactory::create(ReceiveMessageResult::class, ['Messages' => [
                new Message(['ReceiptHandle' => 'next', 'Body' => 'foo']),
                new Message(['ReceiptHandle' => 'next but one', 'Body' => 'foo']),
            ]]),
        );
        $keptAlive = [];
        $client->method('changeMessageVisibility')->willReturnCallback(static function (array $params) use (&$keptAlive) {
            $keptAlive[] = $params['ReceiptHandle'].' '.$params['VisibilityTimeout'];

            return 'taken' === $params['ReceiptHandle']
                ? ResultMockFactory::createFailing(Result::class, 400, 'Message is not available for visibility timeout change.')
                : ResultMockFactory::create(Result::class);
        });
        $connection = new Connection(['auto_setup' => false], $client, 'https://sqs.us-east-2.amazonaws.com/123456789012/MyQueue');

        $this->assertSame('first', $connection->get()[0]['id']);
        ClockMock::sleep(5);
        $connection->keepalive('first', 5);
        $connection->keepalive('another message of the worker', 5);
        $this->assertSame(['first 35', 'second 35', 'taken 35', 'last 35', 'another message of the worker 35'], $keptAlive);

        $keptAlive = [];
        $this->assertSame('second', $connection->get()[0]['id']);
        ClockMock::sleep(30);
        $connection->keepalive('second', 5);
        // the last message is left to the other workers
        $this->assertSame(['second 35'], $keptAlive);

        $this->assertSame('next', $connection->get()[0]['id']);
        ClockMock::sleep(36);
        $this->assertSame('next but one', $connection->get()[0]['id']);
    }

    #[Group('time-sensitive')]
    public function testKeepaliveDoesNotExtendTheTimeoutOfTheBufferedMessages()
    {
        ClockMock::register(Connection::class);
        $client = $this->createMock(SqsClient::class);
        $client->method('receiveMessage')->willReturn(
            ResultMockFactory::create(ReceiveMessageResult::class, ['Messages' => [
                new Message(['ReceiptHandle' => 'first', 'Body' => 'foo']),
                new Message(['ReceiptHandle' => 'expired', 'Body' => 'foo']),
            ]]),
            ResultMockFactory::create(ReceiveMessageResult::class, ['Messages' => []]),
        );
        $client->expects($this->once())->method('changeMessageVisibility')->willReturn(ResultMockFactory::create(Result::class));
        $connection = new Connection(['auto_setup' => false, 'visibility_timeout' => 30], $client, 'https://sqs.us-east-2.amazonaws.com/123456789012/MyQueue');

        $this->assertSame('first', $connection->get()[0]['id']);
        ClockMock::sleep(5);
        $connection->keepalive('first', 5);
        ClockMock::sleep(26);
        $this->assertNull($connection->get());
    }

    public function testGetIgnoresMessengerHeadersThatAreNotAJsonObject()
    {
        $client = $this->createMock(SqsClient::class);
        $client->expects($this->exactly(3))->method('receiveMessage')->willReturnOnConsecutiveCalls(
            ResultMockFactory::create(ReceiveMessageResult::class, ['Messages' => [
                new Message(['MessageId' => 1, 'ReceiptHandle' => 'a', 'Body' => 'foo', 'MessageAttributes' => [
                    'X-Symfony-Messenger' => new MessageAttributeValue(['DataType' => 'String', 'StringValue' => '"bar"']),
                    'baz' => new MessageAttributeValue(['DataType' => 'String', 'StringValue' => 'qux']),
                ]]),
            ]]),
            ResultMockFactory::create(ReceiveMessageResult::class, ['Messages' => [
                new Message(['MessageId' => 2, 'ReceiptHandle' => 'b', 'Body' => 'foo', 'MessageAttributes' => [
                    'X-Symfony-Messenger' => new MessageAttributeValue(['DataType' => 'String', 'StringValue' => '123']),
                    'baz' => new MessageAttributeValue(['DataType' => 'String', 'StringValue' => 'qux']),
                ]]),
            ]]),
            ResultMockFactory::create(ReceiveMessageResult::class, ['Messages' => [
                new Message(['MessageId' => 3, 'ReceiptHandle' => 'c', 'Body' => 'foo', 'MessageAttributes' => [
                    'X-Symfony-Messenger' => new MessageAttributeValue(['DataType' => 'String', 'StringValue' => '{"type":"bar"}']),
                    'baz' => new MessageAttributeValue(['DataType' => 'String', 'StringValue' => 'qux']),
                ]]),
            ]]),
        );

        $connection = new Connection(['auto_setup' => false], $client, 'https://sqs.us-east-2.amazonaws.com/123456789012/MyQueue');

        $this->assertSame(['baz' => 'qux'], $connection->get()[0]['headers']);
        $this->assertSame(['baz' => 'qux'], $connection->get()[0]['headers']);
        $this->assertSame(['type' => 'bar', 'baz' => 'qux'], $connection->get()[0]['headers']);
    }

    public function testUnexpectedSqsError()
    {
        $this->expectException(HttpException::class);
        $this->expectExceptionMessage('SQS error happens');

        $client = $this->createMock(SqsClient::class);
        $client
            ->expects($this->once())
            ->method('getQueueUrl')
            ->with(['QueueName' => 'queue', 'QueueOwnerAWSAccountId' => 123])
            ->willReturn(ResultMockFactory::createFailing(GetQueueUrlResult::class, 400, 'SQS error happens'));

        $connection = new Connection(['queue_name' => 'queue', 'account' => 123, 'auto_setup' => false], $client);
        $connection->get();
    }

    public function testGetKeepsBufferedMessagesWhenTheReceiveFails()
    {
        $client = $this->createMock(SqsClient::class);
        $client->expects($this->exactly(2))
            ->method('receiveMessage')
            ->willReturnOnConsecutiveCalls(
                ResultMockFactory::create(ReceiveMessageResult::class, ['Messages' => [
                    new Message(['MessageId' => 1, 'ReceiptHandle' => 'handle-1', 'Body' => 'this is a test']),
                    new Message(['MessageId' => 2, 'ReceiptHandle' => 'handle-2', 'Body' => 'this is a test']),
                ]]),
                ResultMockFactory::createFailing(ReceiveMessageResult::class, 500, 'SQS is unavailable'),
            );
        $client->expects($this->once())
            ->method('changeMessageVisibility')
            ->with(['QueueUrl' => 'https://sqs.eu-west-1.amazonaws.com/123456789012/queue', 'ReceiptHandle' => 'handle-2', 'VisibilityTimeout' => 0])
            ->willReturn(ResultMockFactory::create(Result::class));

        $connection = new Connection(['queue_name' => 'queue', 'auto_setup' => false], $client, 'https://sqs.eu-west-1.amazonaws.com/123456789012/queue');

        $this->assertSame('handle-1', $connection->get()[0]['id']);

        try {
            $connection->get(2);
            $this->fail('The receive should have failed.');
        } catch (HttpException) {
        }

        $connection->reset();
    }

    public function testDestructDoesNotThrowWhenTheInFlightReceiveCannotBeResumed()
    {
        $httpClient = $this->createPollingClientThatCannotResume();
        $client = new SqsClient(['region' => 'eu-west-1', 'accessKeyId' => 'key', 'accessKeySecret' => 'secret'], null, $httpClient);
        $connection = new Connection(['queue_name' => 'queue', 'auto_setup' => false], $client, 'https://sqs.eu-west-1.amazonaws.com/123456789012/queue');

        $this->assertNull($connection->get());

        unset($connection);

        $this->assertTrue($httpClient->response->getInfo('canceled'));
    }

    public function testResetDiscardsTheInFlightReceiveThatCannotBeResumed()
    {
        $httpClient = $this->createPollingClientThatCannotResume();
        $client = new SqsClient(['region' => 'eu-west-1', 'accessKeyId' => 'key', 'accessKeySecret' => 'secret'], null, $httpClient);
        $connection = new Connection(['queue_name' => 'queue', 'auto_setup' => false], $client, 'https://sqs.eu-west-1.amazonaws.com/123456789012/queue');

        $this->assertNull($connection->get());

        $connection->reset();

        $this->assertTrue($httpClient->response->getInfo('canceled'));
    }

    public function testDestructDoesNotThrowOnNetworkFailure()
    {
        $httpClient = new MockHttpClient(new MockResponse('', ['error' => 'Connection timed out']));
        $client = new SqsClient(['region' => 'eu-west-1', 'accessKeyId' => 'key', 'accessKeySecret' => 'secret'], null, $httpClient);
        $connection = new Connection(['queue_name' => 'queue', 'auto_setup' => false], $client, 'https://sqs.eu-west-1.amazonaws.com/123456789012/queue');

        try {
            $connection->get();
            $this->fail('The receive should have failed.');
        } catch (NetworkException) {
        }

        unset($connection);

        $this->addToAssertionCount(1);
    }

    public function testResetDiscardsTheFailedResponseOnNetworkFailure()
    {
        $httpClient = new MockHttpClient(new MockResponse('', ['error' => 'Connection timed out']));
        $client = new SqsClient(['region' => 'eu-west-1', 'accessKeyId' => 'key', 'accessKeySecret' => 'secret'], null, $httpClient);
        $connection = new Connection(['queue_name' => 'queue', 'auto_setup' => false], $client, 'https://sqs.eu-west-1.amazonaws.com/123456789012/queue');

        try {
            $connection->get();
            $this->fail('The receive should have failed.');
        } catch (NetworkException) {
        }

        $connection->reset();

        $this->addToAssertionCount(1);
    }

    public function testGetSendsANewRequestAfterANetworkFailure()
    {
        $httpClient = new MockHttpClient([
            new MockResponse('', ['error' => 'Connection timed out']),
            $this->getMockedReceiveMessageResponse(),
        ]);
        $client = new SqsClient(['region' => 'eu-west-1', 'accessKeyId' => 'key', 'accessKeySecret' => 'secret'], null, $httpClient);
        $connection = new Connection(['queue_name' => 'queue', 'auto_setup' => false], $client, 'https://sqs.eu-west-1.amazonaws.com/123456789012/queue');

        try {
            $connection->get();
            $this->fail('The receive should have failed.');
        } catch (NetworkException) {
        }

        $this->assertNotNull($connection->get());
        $this->assertSame(2, $httpClient->getRequestsCount());
    }

    #[Group('time-sensitive')]
    public function testGetSendsANewRequestWhenTheLongPollIsNeverAnswered()
    {
        ClockMock::register(Connection::class);

        $httpClient = $this->createClientThatNeverAnswersTheFirstRequest();
        $client = new SqsClient(['region' => 'eu-west-1', 'accessKeyId' => 'key', 'accessKeySecret' => 'secret'], null, $httpClient);
        $connection = new Connection(['queue_name' => 'queue', 'auto_setup' => false, 'wait_time' => 20], $client, 'https://sqs.eu-west-1.amazonaws.com/123456789012/queue');

        $this->assertNull($connection->get());

        ClockMock::sleep(25);
        $this->assertNull($connection->get());
        $this->assertCount(1, $httpClient->responses);
        $this->assertFalse($httpClient->responses[0]->getInfo('canceled'));

        ClockMock::sleep(10);
        $this->assertNull($connection->get());
        $this->assertCount(1, $httpClient->responses);
        $this->assertTrue($httpClient->responses[0]->getInfo('canceled'));

        $this->assertNotNull($connection->get());
        $this->assertCount(2, $httpClient->responses);
    }

    #[Group('time-sensitive')]
    public function testGetReadsALongPollAnsweredWhileTheWorkerWasBusy()
    {
        ClockMock::register(Connection::class);

        $httpClient = $this->createClientThatNeverAnswersTheFirstRequest();
        $client = new SqsClient(['region' => 'eu-west-1', 'accessKeyId' => 'key', 'accessKeySecret' => 'secret'], null, $httpClient);
        $connection = new Connection(['queue_name' => 'queue', 'auto_setup' => false, 'wait_time' => 20], $client, 'https://sqs.eu-west-1.amazonaws.com/123456789012/queue');

        $this->assertNull($connection->get());

        ClockMock::sleep(3600);
        $httpClient->answerFirstRequest = true;

        $this->assertNotNull($connection->get());
        $this->assertCount(1, $httpClient->responses);
    }

    private function createClientThatNeverAnswersTheFirstRequest(): HttpClientInterface
    {
        return new class(new MockHttpClient(fn () => $this->getMockedReceiveMessageResponse())) implements HttpClientInterface {
            /** @var ResponseInterface[] */
            public array $responses = [];
            public bool $answerFirstRequest = false;

            public function __construct(private HttpClientInterface $client)
            {
            }

            public function request(string $method, string $url, array $options = []): ResponseInterface
            {
                return $this->responses[] = $this->client->request($method, $url, $options);
            }

            public function stream($responses, ?float $timeout = null): ResponseStreamInterface
            {
                if ($responses !== $this->responses[0] || $this->answerFirstRequest) {
                    return $this->client->stream($responses, $timeout);
                }

                return new ResponseStream((static function () use ($responses) {
                    yield $responses => new ErrorChunk(0, 'Idle timeout reached');
                })());
            }

            public function withOptions(array $options): static
            {
                return $this;
            }
        };
    }

    /**
     * Simulates an in-flight ReceiveMessage long-poll: the first stream() call times out,
     * leaving the response pending, and any later attempt to resume it throws, like
     * HttpClient decorators do when the underlying response was already consumed.
     */
    private function createPollingClientThatCannotResume(): HttpClientInterface
    {
        return new class implements HttpClientInterface {
            public ?MockResponse $response = null;
            private int $streamCalls = 0;

            public function request(string $method, string $url, array $options = []): ResponseInterface
            {
                return $this->response = new MockResponse();
            }

            public function stream($responses, ?float $timeout = null): ResponseStreamInterface
            {
                if (++$this->streamCalls > 1) {
                    throw new \LogicException('Instance of "Symfony\Component\HttpClient\Response\CurlResponse" is already consumed and cannot be managed by "Symfony\Component\HttpClient\Response\AsyncResponse". A decorated client should not call any of the response\'s methods in its "request()" method.');
                }

                $response = $this->response;
                $timeoutChunk = new ErrorChunk(0, 'Idle timeout reached');

                return new ResponseStream((static function () use ($response, $timeoutChunk) {
                    yield $response => $timeoutChunk;
                })());
            }

            public function withOptions(array $options): static
            {
                return $this;
            }
        };
    }

    #[DataProvider('provideQueueUrl')]
    public function testInjectQueueUrl(string $dsn, string $queueUrl)
    {
        $connection = Connection::fromDsn($dsn);

        $r = new \ReflectionObject($connection);
        $queueProperty = $r->getProperty('queueUrl');

        $this->assertSame($queueUrl, $queueProperty->getValue($connection));
    }

    public static function provideQueueUrl()
    {
        yield ['https://sqs.us-east-2.amazonaws.com/123456/queue', 'https://sqs.us-east-2.amazonaws.com/123456/queue'];
        yield ['https://KEY:SECRET@sqs.us-east-2.amazonaws.com/123456/queue', 'https://sqs.us-east-2.amazonaws.com/123456/queue'];
        yield ['https://sqs.us-east-2.amazonaws.com/123456/queue?auto_setup=1', 'https://sqs.us-east-2.amazonaws.com/123456/queue'];
        yield ['https://sqs.eusc-de-east-1.amazonaws.eu/123456/queue', 'https://sqs.eusc-de-east-1.amazonaws.eu/123456/queue'];
        yield ['https://sqs.cn-north-1.amazonaws.com.cn/123456/queue', 'https://sqs.cn-north-1.amazonaws.com.cn/123456/queue'];
    }

    #[DataProvider('provideNotQueueUrl')]
    public function testNotInjectQueueUrl(string $dsn)
    {
        $connection = Connection::fromDsn($dsn);

        $r = new \ReflectionObject($connection);
        $queueProperty = $r->getProperty('queueUrl');

        $this->assertNull($queueProperty->getValue($connection));
    }

    public static function provideNotQueueUrl()
    {
        yield ['https://sqs.us-east-2.amazonaws.com/queue'];
        yield ['https://us-east-2/123456/ab1-MyQueue-A2BCDEF3GHI4'];
        yield ['sqs://default/queue'];
        yield ['https://sqs.us-east-2.amazonaws.evil.com/123456/queue'];
        yield ['https://sqs.us-east-2.amazonaws.co.uk/123456/queue'];
    }

    public function testGetQueueUrlNotCalled()
    {
        $client = $this->createMock(SqsClient::class);
        $connection = new Connection(['queue_name' => 'ab1-MyQueue-A2BCDEF3GHI4', 'account' => '123456789012'], $client, 'https://sqs.us-east-2.amazonaws.com/123456789012/ab1-MyQueue-A2BCDEF3GHI4');

        $client->expects($this->never())->method('getQueueUrl');
        $client->expects($this->once())->method('deleteMessage')->willReturn(ResultMockFactory::create(Result::class));

        $connection->delete('id');
    }

    public function testLoggerWithoutDebugOption()
    {
        $client = new MockHttpClient([$this->getMockedQueueUrlResponse(), $this->getMockedReceiveMessageResponse()]);
        $logger = $this->getMockBuilder(NullLogger::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['debug'])
            ->getMock();
        $logger->expects($this->never())->method('debug');
        $connection = Connection::fromDsn('sqs://default', ['access_key' => 'foo', 'secret_key' => 'bar', 'auto_setup' => false], $client, $logger);
        $connection->get();
    }

    public function testLoggerWithDebugOption()
    {
        $client = new MockHttpClient([$this->getMockedQueueUrlResponse(), $this->getMockedReceiveMessageResponse()]);
        $logger = $this->getMockBuilder(NullLogger::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['debug'])
            ->getMock();
        $logger->expects($this->exactly(4))->method('debug');
        $connection = Connection::fromDsn('sqs://default?debug=true', ['access_key' => 'foo', 'secret_key' => 'bar', 'auto_setup' => false], $client, $logger);
        $connection->get();
    }

    public function testKeepalive()
    {
        $expectedParams = [
            'QueueUrl' => $queueUrl = 'https://sqs.us-east-2.amazonaws.com/123456789012/MyQueue',
            'ReceiptHandle' => $id = 'abc',
            'VisibilityTimeout' => $visibilityTimeout = 30,
        ];

        $client = $this->createMock(SqsClient::class);
        $client->expects($this->once())->method('changeMessageVisibility')->with($expectedParams)->willReturn(ResultMockFactory::create(Result::class));

        $connection = new Connection(['visibility_timeout' => $visibilityTimeout], $client, $queueUrl);
        $connection->keepalive($id);
    }

    public function testKeepaliveWithoutVisibilityTimeout()
    {
        $expectedParams = [
            'QueueUrl' => $queueUrl = 'https://sqs.us-east-2.amazonaws.com/123456789012/MyQueue',
            'ReceiptHandle' => $id = 'abc',
            'VisibilityTimeout' => 35,
        ];

        $client = $this->createMock(SqsClient::class);
        $client->expects($this->once())->method('changeMessageVisibility')->with($expectedParams)->willReturn(ResultMockFactory::create(Result::class));

        $connection = new Connection([], $client, $queueUrl);
        $connection->keepalive($id, 5);
    }

    public function testKeepaliveWithoutVisibilityTimeoutNorInterval()
    {
        $client = $this->createMock(SqsClient::class);
        $client->expects($this->never())->method($this->anything());

        $connection = new Connection([], $client, 'https://sqs.us-east-2.amazonaws.com/123456789012/MyQueue');

        $this->expectException(TransportException::class);
        $this->expectExceptionMessage('Cannot keep an Amazon SQS message alive without a "visibility_timeout" option on the transport.');
        $connection->keepalive('abc');
    }

    public function testDeleteOnReject()
    {
        $expectedParams = [
            'QueueUrl' => $queueUrl = 'https://sqs.us-east-2.amazonaws.com/123456789012/MyQueue',
            'ReceiptHandle' => $id = 'abc',
        ];

        $client = $this->createMock(SqsClient::class);
        $client->expects($this->once())->method('deleteMessage')->with($expectedParams)->willReturn(ResultMockFactory::create(Result::class));

        $connection = new Connection([], $client, $queueUrl);
        $connection->reject($id);
    }

    public function testDoNotDeleteOnRejection()
    {
        $expectedParams = [
            'QueueUrl' => $queueUrl = 'https://sqs.us-east-2.amazonaws.com/123456789012/MyQueue',
            'ReceiptHandle' => $id = 'abc',
            'VisibilityTimeout' => 0,
        ];

        $client = $this->createMock(SqsClient::class);
        $client->expects($this->once())->method('changeMessageVisibility')->with($expectedParams)->willReturn(ResultMockFactory::create(Result::class));

        $connection = new Connection(['delete_on_rejection' => false, 'visibility_timeout' => 30], $client, $queueUrl);
        $connection->reject($id);
    }

    public function testDoNotDeleteOnRejectionWithRetryDelay()
    {
        $expectedParams = [
            'QueueUrl' => $queueUrl = 'https://sqs.us-east-2.amazonaws.com/123456789012/MyQueue',
            'ReceiptHandle' => $id = 'abc',
            'VisibilityTimeout' => $retryDelay = 5,
        ];

        $client = $this->createMock(SqsClient::class);
        $client->expects($this->once())->method('changeMessageVisibility')->with($expectedParams)->willReturn(ResultMockFactory::create(Result::class));

        $connection = new Connection(['delete_on_rejection' => false, 'retry_delay' => $retryDelay], $client, $queueUrl);
        $connection->reject($id);
    }

    public function testKeepaliveWithTooSmallTtl()
    {
        $client = $this->createMock(SqsClient::class);
        $client->expects($this->never())->method($this->anything());

        $connection = new Connection(['visibility_timeout' => 1], $client, 'https://sqs.us-east-2.amazonaws.com/123456789012/MyQueue');

        $this->expectException(TransportException::class);
        $this->expectExceptionMessage('SQS visibility_timeout (1s) cannot be smaller than the keepalive interval (2s).');
        $connection->keepalive('123', 2);
    }

    #[TestWith([['visibility_timeout' => 30]])]
    #[TestWith([[]])]
    public function testRelease(array $options)
    {
        $client = $this->createMock(SqsClient::class);
        $client->expects($this->once())->method('changeMessageVisibility')->with([
            'QueueUrl' => 'https://sqs.us-east-2.amazonaws.com/123456789012/MyQueue.fifo',
            'ReceiptHandle' => '123',
            'VisibilityTimeout' => 0,
        ])->willReturn(ResultMockFactory::create(Result::class));

        $connection = new Connection(['queue_name' => 'MyQueue.fifo'] + $options, $client, 'https://sqs.us-east-2.amazonaws.com/123456789012/MyQueue.fifo');
        $connection->release('123');
    }

    public function testReleaseDoesNothingOnAStandardQueue()
    {
        $client = $this->createMock(SqsClient::class);
        $client->expects($this->never())->method($this->anything());

        $connection = new Connection(['queue_name' => 'queue', 'visibility_timeout' => 30], $client, 'https://sqs.us-east-2.amazonaws.com/123456789012/queue');
        $connection->release('123');
    }

    public function testSetupDoesNotAskStsWhenNoAccountIsConfigured()
    {
        $client = $this->createMock(SqsClient::class);
        $client->method('queueExists')->willReturn(ResultMockFactory::waiter(QueueExistsWaiter::class, QueueExistsWaiter::STATE_FAILURE));
        $client->expects($this->once())->method('createQueue');

        $stsClient = $this->createMock(StsClient::class);
        $stsClient->expects($this->never())->method('getCallerIdentity');

        $connection = new Connection(['queue_name' => 'queue'], $client, null, $stsClient);

        $this->expectException(TransportException::class);
        $connection->setup();
    }

    public function testSetupCreatesTheQueueWhenTheConfiguredAccountIsTheCallerOne()
    {
        $client = $this->createMock(SqsClient::class);
        $client->method('queueExists')->willReturn(ResultMockFactory::waiter(QueueExistsWaiter::class, QueueExistsWaiter::STATE_FAILURE));
        $client->expects($this->once())->method('createQueue');

        $stsClient = $this->createMock(StsClient::class);
        $stsClient->expects($this->once())->method('getCallerIdentity')
            ->willReturn(ResultMockFactory::create(GetCallerIdentityResponse::class, ['Account' => '123']));

        $connection = new Connection(['queue_name' => 'queue', 'account' => '123'], $client, null, $stsClient);

        $this->expectException(TransportException::class);
        $connection->setup();
    }

    public function testSetupThrowsWhenTheConfiguredAccountIsAnotherOne()
    {
        $client = $this->createMock(SqsClient::class);
        $client->method('queueExists')->willReturn(ResultMockFactory::waiter(QueueExistsWaiter::class, QueueExistsWaiter::STATE_FAILURE));
        $client->expects($this->never())->method('createQueue');

        $stsClient = $this->createMock(StsClient::class);
        $stsClient->expects($this->once())->method('getCallerIdentity')
            ->willReturn(ResultMockFactory::create(GetCallerIdentityResponse::class, ['Account' => '999']));

        $connection = new Connection(['queue_name' => 'queue', 'account' => '123'], $client, null, $stsClient);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('can\'t be created when another account is provided');
        $connection->setup();
    }

    public function testSendOnFifoQueueUsesAUniqueDeduplicationIdByDefault()
    {
        $sent = [];
        $client = $this->createMock(SqsClient::class);
        $client->method('getQueueUrl')->willReturn(ResultMockFactory::create(GetQueueUrlResult::class, ['QueueUrl' => 'https://sqs.us-east-2.amazonaws.com/123456789012/MyQueue.fifo']));
        $client->expects($this->exactly(3))->method('sendMessage')->willReturnCallback(static function (array $parameters) use (&$sent) {
            $sent[] = $parameters;

            return ResultMockFactory::create(SendMessageResult::class);
        });

        $connection = new Connection(['queue_name' => 'queue.fifo', 'auto_setup' => false], $client);

        // the same message dispatched twice must not be deduplicated by the queue
        $connection->send('body', ['type' => 'foo']);
        $connection->send('body', ['type' => 'foo']);
        $connection->send('body', ['type' => 'foo'], messageDeduplicationId: 'explicit-id');

        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $sent[0]['MessageDeduplicationId']);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $sent[1]['MessageDeduplicationId']);
        $this->assertNotSame($sent[0]['MessageDeduplicationId'], $sent[1]['MessageDeduplicationId']);
        $this->assertSame('explicit-id', $sent[2]['MessageDeduplicationId']);
        $this->assertSame([Connection::class.'::send', Connection::class.'::send', Connection::class.'::send'], array_column($sent, 'MessageGroupId'));
    }

    public function testSendBatchSendsUpToTenMessagesPerRequest()
    {
        $requests = [];
        $client = $this->createMock(SqsClient::class);
        $client->method('getQueueUrl')->willReturn(ResultMockFactory::create(GetQueueUrlResult::class, ['QueueUrl' => 'https://sqs.us-east-2.amazonaws.com/123456789012/MyQueue']));
        $client->expects($this->exactly(2))->method('sendMessageBatch')->willReturnCallback(static function (array $input) use (&$requests) {
            $requests[] = $input;

            return ResultMockFactory::create(SendMessageBatchResult::class, ['Successful' => [], 'Failed' => []]);
        });

        $messages = [];
        for ($i = 0; $i < 12; ++$i) {
            $messages['m'.$i] = ['body '.$i, ['type' => 'foo'], 0 === $i ? 10 : null];
        }

        $connection = new Connection(['queue_name' => 'queue', 'auto_setup' => false], $client);

        $this->assertSame([], $connection->sendBatch($messages));
        $this->assertSame('https://sqs.us-east-2.amazonaws.com/123456789012/MyQueue', $requests[0]['QueueUrl']);
        $this->assertSame(['0', '1', '2', '3', '4', '5', '6', '7', '8', '9'], array_column($requests[0]['Entries'], 'Id'));
        $this->assertSame(['0', '1'], array_column($requests[1]['Entries'], 'Id'));
        $this->assertSame(['body 10', 'body 11'], array_column($requests[1]['Entries'], 'MessageBody'));
        $this->assertSame(10, $requests[0]['Entries'][0]['DelaySeconds']);
        $this->assertArrayNotHasKey('DelaySeconds', $requests[0]['Entries'][1]);
        $this->assertEquals(['type' => new MessageAttributeValue(['DataType' => 'String', 'StringValue' => 'foo'])], $requests[0]['Entries'][0]['MessageAttributes']);
    }

    public function testSendBatchSplitsTheMessagesThatExceedThePayloadLimit()
    {
        $requests = [];
        $client = $this->createMock(SqsClient::class);
        $client->method('getQueueUrl')->willReturn(ResultMockFactory::create(GetQueueUrlResult::class, ['QueueUrl' => 'https://sqs.us-east-2.amazonaws.com/123456789012/MyQueue']));
        $client->expects($this->exactly(3))->method('sendMessageBatch')->willReturnCallback(static function (array $input) use (&$requests) {
            $requests[] = array_column($input['Entries'], 'MessageBody');

            return ResultMockFactory::create(SendMessageBatchResult::class, ['Successful' => [], 'Failed' => []]);
        });

        $connection = new Connection(['queue_name' => 'queue', 'auto_setup' => false], $client);

        $this->assertSame([], $connection->sendBatch([
            [$a = str_repeat('a', 100000), []],
            [$b = str_repeat('b', 100000), []],
            [$c = str_repeat('c', 100000), []],
            [$d = str_repeat('d', 300000), []],
        ]));
        $this->assertSame([[$a, $b], [$c], [$d]], $requests);
    }

    public function testSendBatchReportsTheMessagesSqsRefused()
    {
        $client = $this->createMock(SqsClient::class);
        $client->method('getQueueUrl')->willReturn(ResultMockFactory::create(GetQueueUrlResult::class, ['QueueUrl' => 'https://sqs.us-east-2.amazonaws.com/123456789012/MyQueue']));
        $client->expects($this->once())->method('sendMessageBatch')->willReturn(ResultMockFactory::create(SendMessageBatchResult::class, [
            'Successful' => [],
            'Failed' => [new BatchResultErrorEntry(['Id' => '1', 'SenderFault' => true, 'Code' => 'InvalidParameterValue', 'Message' => 'Invalid body.'])],
        ]));

        $connection = new Connection(['queue_name' => 'queue', 'auto_setup' => false], $client);
        $exceptions = $connection->sendBatch(['a' => ['body a', []], 'b' => ['body b', []], 'c' => ['body c', []]]);

        $this->assertSame(['b'], array_keys($exceptions));
        $this->assertInstanceOf(TransportException::class, $exceptions['b']);
        $this->assertSame('InvalidParameterValue: Invalid body.', $exceptions['b']->getMessage());
    }

    public function testSendBatchStopsAtTheFirstFailedRequest()
    {
        $client = $this->createMock(SqsClient::class);
        $client->method('getQueueUrl')->willReturn(ResultMockFactory::create(GetQueueUrlResult::class, ['QueueUrl' => 'https://sqs.us-east-2.amazonaws.com/123456789012/MyQueue']));
        $client->expects($this->exactly(2))->method('sendMessageBatch')->willReturnOnConsecutiveCalls(ResultMockFactory::create(SendMessageBatchResult::class, ['Successful' => [], 'Failed' => []]), ResultMockFactory::createFailing(SendMessageBatchResult::class, 500, 'SQS is down.'));

        $messages = [];
        for ($i = 0; $i < 25; ++$i) {
            $messages[] = ['body '.$i, []];
        }

        $connection = new Connection(['queue_name' => 'queue', 'auto_setup' => false], $client);
        $exceptions = $connection->sendBatch($messages);

        $this->assertSame(range(10, 24), array_keys($exceptions));
        $this->assertInstanceOf(TransportException::class, $exceptions[10]);
        $this->assertInstanceOf(HttpException::class, $exceptions[10]->getPrevious());
        $this->assertSame($exceptions[10], $exceptions[24]);
    }

    public function testSendBatchOnFifoQueue()
    {
        $entries = [];
        $client = $this->createMock(SqsClient::class);
        $client->method('getQueueUrl')->willReturn(ResultMockFactory::create(GetQueueUrlResult::class, ['QueueUrl' => 'https://sqs.us-east-2.amazonaws.com/123456789012/MyQueue.fifo']));
        $client->expects($this->once())->method('sendMessageBatch')->willReturnCallback(static function (array $input) use (&$entries) {
            $entries = $input['Entries'];

            return ResultMockFactory::create(SendMessageBatchResult::class, ['Successful' => [], 'Failed' => []]);
        });

        $connection = new Connection(['queue_name' => 'queue.fifo', 'auto_setup' => false], $client);
        $connection->sendBatch([['body', [], 10], ['body', []], ['body', [], null, 'group', 'explicit-id']]);

        $this->assertSame([Connection::class.'::send', Connection::class.'::send', 'group'], array_column($entries, 'MessageGroupId'));
        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $entries[0]['MessageDeduplicationId']);
        $this->assertNotSame($entries[0]['MessageDeduplicationId'], $entries[1]['MessageDeduplicationId']);
        $this->assertSame('explicit-id', $entries[2]['MessageDeduplicationId']);
        $this->assertArrayNotHasKey('DelaySeconds', $entries[0]);
    }

    #[RequiresPhpExtension('pcntl')]
    #[RequiresPhpExtension('posix')]
    public function testItDispatchesTheSignalsRaisedWhileTalkingToSqs()
    {
        $received = false;
        $previousHandler = pcntl_signal_get_handler(\SIGUSR1);
        $previousAsync = pcntl_async_signals(true);
        pcntl_signal(\SIGUSR1, static function () use (&$received) { $received = true; });

        try {
            $responses = [$this->getMockedQueueUrlResponse(), $this->getMockedReceiveMessageResponse()];
            $client = new MockHttpClient(function () use (&$responses, &$received) {
                posix_kill(posix_getpid(), \SIGUSR1);

                // the transport holds the signal back until it is done talking to SQS
                $this->assertFalse($received);

                return array_shift($responses);
            });

            $connection = Connection::fromDsn('sqs://default', ['access_key' => 'foo', 'secret_key' => 'bar', 'auto_setup' => false], $client);

            $this->assertNotNull($connection->get());
            $this->assertTrue($received);
            $this->assertTrue(pcntl_async_signals());
        } finally {
            pcntl_signal(\SIGUSR1, $previousHandler);
            pcntl_async_signals($previousAsync);
        }
    }

    #[DataProvider('provideCallsThatIgnoreTheirResult')]
    #[RequiresPhpExtension('pcntl')]
    #[RequiresPhpExtension('posix')]
    public function testItHoldsTheSignalsUntilTheRequestIsSent(callable $call)
    {
        $received = false;
        $receivedWhileSending = null;
        $previousHandler = pcntl_signal_get_handler(\SIGUSR1);
        $previousAsync = pcntl_async_signals(true);
        pcntl_signal(\SIGUSR1, static function () use (&$received) { $received = true; });

        try {
            // async-aws sends the request when its result is resolved or freed, not when the client returns it
            $body = (static function () use (&$received, &$receivedWhileSending) {
                posix_kill(posix_getpid(), \SIGUSR1);
                $receivedWhileSending = $received;

                yield '{}';
            })();

            $httpClient = new MockHttpClient(new MockResponse($body));
            $client = new SqsClient(['region' => 'eu-west-1', 'accessKeyId' => 'key', 'accessKeySecret' => 'secret'], null, $httpClient);
            $connection = new Connection(['queue_name' => 'queue.fifo', 'auto_setup' => false, 'visibility_timeout' => 30, 'delete_on_rejection' => false], $client, 'https://sqs.eu-west-1.amazonaws.com/123456789012/queue.fifo');

            $call($connection);

            // the transport holds the signal back until it is done talking to SQS
            $this->assertFalse($receivedWhileSending);
            $this->assertTrue($received);
            $this->assertTrue(pcntl_async_signals());
        } finally {
            pcntl_signal(\SIGUSR1, $previousHandler);
            pcntl_async_signals($previousAsync);
        }
    }

    public static function provideCallsThatIgnoreTheirResult(): iterable
    {
        yield 'delete' => [static fn (Connection $connection) => $connection->delete('receipt-handle')];
        yield 'reject' => [static fn (Connection $connection) => $connection->reject('receipt-handle')];
        yield 'keepalive' => [static fn (Connection $connection) => $connection->keepalive('receipt-handle', 10)];
        yield 'send' => [static fn (Connection $connection) => $connection->send('body', ['type' => 'foo'])];
        yield 'release' => [static fn (Connection $connection) => $connection->release('receipt-handle')];
    }

    #[RequiresPhpExtension('pcntl')]
    public function testItRestoresSignalDispatchingWhenTalkingToSqsThrows()
    {
        $previousAsync = pcntl_async_signals(true);

        try {
            $httpClient = new MockHttpClient(new MockResponse('', ['error' => 'Connection timed out']));
            $client = new SqsClient(['region' => 'eu-west-1', 'accessKeyId' => 'key', 'accessKeySecret' => 'secret'], null, $httpClient);
            $connection = new Connection(['queue_name' => 'queue', 'auto_setup' => false], $client, 'https://sqs.eu-west-1.amazonaws.com/123456789012/queue');

            try {
                $connection->get();
                $this->fail('The receive should have failed.');
            } catch (NetworkException) {
            }

            $this->assertTrue(pcntl_async_signals());
        } finally {
            pcntl_async_signals($previousAsync);
        }
    }

    public function testQueueAttributesAndTags()
    {
        $queueName = 'queueName.fifo';
        $queueAttributes = [
            QueueAttributeName::MESSAGE_RETENTION_PERIOD => '900',
            QueueAttributeName::MAXIMUM_MESSAGE_SIZE => '1024',
        ];
        $queueTags = ['tag1' => 'value1', 'tag2' => 'value2'];

        $queueExistsWaiter = ResultMockFactory::waiter(QueueExistsWaiter::class, QueueExistsWaiter::STATE_FAILURE);
        $client = $this->createMock(SqsClient::class);
        $client->method('queueExists')->willReturn($queueExistsWaiter);
        $client->expects($this->once())->method('createQueue')->with(['QueueName' => $queueName, 'Attributes' => array_merge($queueAttributes, [QueueAttributeName::FIFO_QUEUE => 'true']), 'tags' => $queueTags]);

        $connection = new Connection(['queue_name' => $queueName, 'queue_attributes' => $queueAttributes, 'queue_tags' => $queueTags], $client);

        $this->expectException(TransportException::class);
        $connection->setup();
    }

    public function testQueueAttributesAndTagsFromDsn()
    {
        $httpClient = new MockHttpClient();

        $queueName = 'queueName';
        $queueAttributes = [
            QueueAttributeName::MESSAGE_RETENTION_PERIOD => '900',
            QueueAttributeName::MAXIMUM_MESSAGE_SIZE => '1024',
        ];
        $queueTags = ['tag1' => 'value1', 'tag2' => 'value2'];

        $this->assertEquals(
            new Connection(['queue_name' => $queueName, 'queue_attributes' => $queueAttributes, 'queue_tags' => $queueTags], new SqsClient(['region' => 'eu-west-1', 'accessKeyId' => null, 'accessKeySecret' => null], null, $httpClient)),
            Connection::fromDsn('sqs://default/'.$queueName, ['queue_attributes' => $queueAttributes, 'queue_tags' => $queueTags], $httpClient)
        );
    }

    private function getMockedQueueUrlResponse(): MockResponse
    {
        if ($this->isAsyncAwsSqsVersion2Installed()) {
            return new MockResponse(
                <<<JSON
                    {
                        "QueueUrl": "https://sqs.us-east-2.amazonaws.com/123456789012/MyQueue"
                    }
                    JSON
            );
        }

        return new MockResponse(<<<XML
            <GetQueueUrlResponse>
                <GetQueueUrlResult>
                    <QueueUrl>https://sqs.us-east-2.amazonaws.com/123456789012/MyQueue</QueueUrl>
                </GetQueueUrlResult>
                <ResponseMetadata>
                    <RequestId>470a6f13-2ed9-4181-ad8a-2fdea142988e</RequestId>
                </ResponseMetadata>
            </GetQueueUrlResponse>
            XML
        );
    }

    private function getMockedReceiveMessageResponse(): MockResponse
    {
        if ($this->isAsyncAwsSqsVersion2Installed()) {
            return new MockResponse(<<<JSON
                {
                    "Messages": [
                        {
                            "Attributes": {
                                "SenderId": "195004372649",
                                "ApproximateFirstReceiveTimestamp": "1250700979248",
                                "ApproximateReceiveCount": "5",
                                "SentTimestamp": "1238099229000"
                            },
                            "Body": "This is a test message",
                            "MD5OfBody": "fafb00f5732ab283681e124bf8747ed1",
                            "MessageId": "5fea7756-0ea4-451a-a703-a558b933e274",
                            "ReceiptHandle": "MbZj6wDWli+JvwwJaBV+3dcjk2YW2vA3+STFFljTM8tJJg6HRG6PYSasuWXPJB+CwLj1FjgXUv1uSj1gUPAWV66FU/WeR4mq2OKpEGYWbnLmpRCJVAyeMjeU5ZBdtcQ+QEauMZc8ZRv37sIW2iJKq3M9MFx1YvV11A2x/KSbkJ0="
                        }
                    ]
                }
                JSON
            );
        }

        return new MockResponse(<<<XML
            <ReceiveMessageResponse>
              <ReceiveMessageResult>
                <Message>
                  <MessageId>5fea7756-0ea4-451a-a703-a558b933e274</MessageId>
                  <ReceiptHandle>
                    MbZj6wDWli+JvwwJaBV+3dcjk2YW2vA3+STFFljTM8tJJg6HRG6PYSasuWXPJB+Cw
                    Lj1FjgXUv1uSj1gUPAWV66FU/WeR4mq2OKpEGYWbnLmpRCJVAyeMjeU5ZBdtcQ+QE
                    auMZc8ZRv37sIW2iJKq3M9MFx1YvV11A2x/KSbkJ0=
                  </ReceiptHandle>
                  <MD5OfBody>fafb00f5732ab283681e124bf8747ed1</MD5OfBody>
                  <Body>This is a test message</Body>
                  <Attribute>
                    <Name>SenderId</Name>
                    <Value>195004372649</Value>
                  </Attribute>
                  <Attribute>
                    <Name>SentTimestamp</Name>
                    <Value>1238099229000</Value>
                  </Attribute>
                  <Attribute>
                    <Name>ApproximateReceiveCount</Name>
                    <Value>5</Value>
                  </Attribute>
                  <Attribute>
                    <Name>ApproximateFirstReceiveTimestamp</Name>
                    <Value>1250700979248</Value>
                  </Attribute>
                </Message>
              </ReceiveMessageResult>
              <ResponseMetadata>
                <RequestId>b6633655-283d-45b4-aee4-4e84e0ae6afa</RequestId>
              </ResponseMetadata>
            </ReceiveMessageResponse>
            XML
        );
    }

    private function isAsyncAwsSqsVersion2Installed(): bool
    {
        $version = InstalledVersions::getVersion('async-aws/sqs');

        return 'dev-master' === $version || version_compare($version, '2.0.0') >= 0;
    }
}
