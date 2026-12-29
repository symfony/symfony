<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Messenger\Bridge\Beanstalkd\Tests\Transport;

use Pheanstalk\Contract\PheanstalkManagerInterface;
use Pheanstalk\Contract\PheanstalkPublisherInterface;
use Pheanstalk\Contract\PheanstalkSubscriberInterface;
use Pheanstalk\Exception;
use Pheanstalk\Exception\ClientException;
use Pheanstalk\Exception\ConnectionException;
use Pheanstalk\Exception\DeadlineSoonException;
use Pheanstalk\Exception\JobNotFoundException;
use Pheanstalk\Exception\ServerException;
use Pheanstalk\Pheanstalk;
use Pheanstalk\Values\Job;
use Pheanstalk\Values\JobId;
use Pheanstalk\Values\JobState;
use Pheanstalk\Values\JobStats;
use Pheanstalk\Values\TubeList;
use Pheanstalk\Values\TubeName;
use Pheanstalk\Values\TubeStats;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Messenger\Bridge\Beanstalkd\Transport\Connection;
use Symfony\Component\Messenger\Exception\InvalidArgumentException as MessengerInvalidArgumentException;
use Symfony\Component\Messenger\Exception\TransportException;

final class ConnectionTest extends TestCase
{
    public function testFromInvalidDsn()
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('The given Beanstalkd DSN is invalid.');

        Connection::fromDsn('beanstalkd://');
    }

    public function testFromDsn()
    {
        $this->assertEquals(
            $connection = new Connection([], Pheanstalk::create('127.0.0.1', 11300)),
            Connection::fromDsn('beanstalkd://127.0.0.1')
        );

        $configuration = $connection->getConfiguration();

        $this->assertSame('default', $configuration['tube_name']);
        $this->assertSame(0, $configuration['timeout']);
        $this->assertSame(90, $configuration['ttr']);
        $this->assertFalse($configuration['bury_on_reject']);
        $this->assertFalse($configuration['body_only']);

        $this->assertEquals(
            $connection = new Connection([], Pheanstalk::create('foobar', 15555)),
            Connection::fromDsn('beanstalkd://foobar:15555')
        );

        $configuration = $connection->getConfiguration();

        $this->assertSame('default', $configuration['tube_name']);
        $this->assertSame(0, $configuration['timeout']);
        $this->assertSame(90, $configuration['ttr']);
        $this->assertFalse($configuration['bury_on_reject']);
        $this->assertFalse($configuration['body_only']);
        $this->assertSame('default', $connection->getTube());
    }

    public function testFromDsnWithOptions()
    {
        $this->assertEquals(
            $connectionWithOptions = Connection::fromDsn('beanstalkd://localhost', ['tube_name' => 'foo', 'timeout' => 10, 'ttr' => 5000, 'bury_on_reject' => true, 'body_only' => true]),
            $connectionWithQuery = Connection::fromDsn('beanstalkd://localhost?tube_name=foo&timeout=10&ttr=5000&bury_on_reject=true&body_only=true')
        );

        $configuration = $connectionWithOptions->getConfiguration();

        $this->assertSame('foo', $configuration['tube_name']);
        $this->assertSame(10, $configuration['timeout']);
        $this->assertSame(5000, $configuration['ttr']);
        $this->assertTrue($configuration['bury_on_reject']);
        $this->assertTrue($configuration['body_only']);
        $this->assertSame('foo', $connectionWithOptions->getTube());

        $configuration = $connectionWithQuery->getConfiguration();

        $this->assertSame('foo', $configuration['tube_name']);
        $this->assertSame(10, $configuration['timeout']);
        $this->assertSame(5000, $configuration['ttr']);
        $this->assertTrue($configuration['bury_on_reject']);
        $this->assertTrue($configuration['body_only']);
        $this->assertSame('foo', $connectionWithOptions->getTube());
    }

    public function testFromDsnOptionsArrayWinsOverOptionsFromDsn()
    {
        $options = [
            'tube_name' => 'bar',
            'timeout' => 20,
            'ttr' => 6000,
            'bury_on_reject' => false,
            'body_only' => false,
        ];

        $this->assertEquals(
            $connection = new Connection($options, Pheanstalk::create('localhost', 11333)),
            Connection::fromDsn('beanstalkd://localhost:11333?tube_name=foo&timeout=10&ttr=5000&bury_on_reject=true&body_only=true', $options)
        );

        $configuration = $connection->getConfiguration();

        $this->assertSame($options['tube_name'], $configuration['tube_name']);
        $this->assertSame($options['timeout'], $configuration['timeout']);
        $this->assertSame($options['ttr'], $configuration['ttr']);
        $this->assertSame($options['bury_on_reject'], $configuration['bury_on_reject']);
        $this->assertSame($options['body_only'], $configuration['body_only']);
        $this->assertSame($options['tube_name'], $connection->getTube());
    }

    public function testItThrowsAnExceptionIfAnExtraOptionIsDefined()
    {
        $this->expectException(MessengerInvalidArgumentException::class);
        Connection::fromDsn('beanstalkd://127.0.0.1', ['new_option' => 'woops']);
    }

    public function testItThrowsAnExceptionIfAnExtraOptionIsDefinedInDSN()
    {
        $this->expectException(MessengerInvalidArgumentException::class);
        Connection::fromDsn('beanstalkd://127.0.0.1?new_option=woops');
    }

    public function testFromDsnWithInvalidQueryOptions()
    {
        $cases = [
            'ttr=1.5' => 'Option "ttr" of the Beanstalkd Messenger transport must be an integer.',
            'ttr=' => 'Option "ttr" of the Beanstalkd Messenger transport must be an integer.',
            'timeout=10s' => 'Option "timeout" of the Beanstalkd Messenger transport must be an integer.',
            'bury_on_reject=nope' => 'Option "bury_on_reject" of the Beanstalkd Messenger transport must be a boolean.',
        ];

        foreach ($cases as $query => $message) {
            try {
                Connection::fromDsn('beanstalkd://127.0.0.1?'.$query);
                $this->fail(\sprintf('"%s" should have been rejected.', $query));
            } catch (MessengerInvalidArgumentException $e) {
                $this->assertSame($message, $e->getMessage());
            }
        }
    }

    public function testFromDsnWithInvalidOptions()
    {
        $this->expectException(MessengerInvalidArgumentException::class);
        $this->expectExceptionMessage('Option "ttr" of the Beanstalkd Messenger transport must be an integer.');

        Connection::fromDsn('beanstalkd://127.0.0.1', ['ttr' => 'abc']);
    }

    public function testGet()
    {
        $id = '1234';
        $id2 = '1235';
        $beanstalkdEnvelope = [
            'body' => 'foo',
            'headers' => ['type' => 'bar'],
        ];

        $tube = 'baz';
        $timeout = 44;

        $tubeList = new TubeList($tubeName = new TubeName($tube), $tubeNameDefault = new TubeName('default'));

        $client = $this->createMock(PheanstalkInterface::class);
        $client->expects($this->once())->method('watch')->with($tubeName)->willReturn(2);
        $client->expects($this->once())->method('listTubesWatched')->willReturn($tubeList);
        $client->expects($this->once())->method('ignore')->with($tubeNameDefault)->willReturn(1);
        $client->expects($this->exactly(2))->method('reserveWithTimeout')->with($timeout)->willReturnOnConsecutiveCalls(
            new Job(new JobId($id), json_encode($beanstalkdEnvelope)),
            new Job(new JobId($id2), json_encode($beanstalkdEnvelope)),
        );

        $connection = new Connection(['tube_name' => $tube, 'timeout' => $timeout], $client);

        $envelope = $connection->get();

        $this->assertSame($id, $envelope['id']);
        $this->assertSame($beanstalkdEnvelope['body'], $envelope['body']);
        $this->assertSame($beanstalkdEnvelope['headers'], $envelope['headers']);

        $envelope = $connection->get();

        $this->assertSame($id2, $envelope['id']);
        $this->assertSame($beanstalkdEnvelope['body'], $envelope['body']);
        $this->assertSame($beanstalkdEnvelope['headers'], $envelope['headers']);
    }

    #[TestWith(['foo'])]
    #[TestWith(['"foo"'])]
    #[TestWith(['{"name":"Ime"}'])]
    #[TestWith(['{"body":"foo","headers":{"type":"bar"}}'])]
    #[TestWith(['{"body":"foo"}'])]
    #[TestWith(['{"body":"foo","symfony_headers":{},"name":"Ime"}'])]
    #[TestWith(['{"body":{"name":"Ime"},"symfony_headers":{}}'])]
    #[TestWith(['{"body":"foo","symfony_headers":"bar"}'])]
    public function testGetWithBodyOnlyReturnsTheJobAsTheBodyOfTheMessage(string $data)
    {
        $client = $this->createMock(PheanstalkInterface::class);
        $client->expects($this->once())->method('reserveWithTimeout')->willReturn(new Job(new JobId('1234'), $data));

        $connection = new Connection(['body_only' => true], $client);

        $this->assertSame(['id' => '1234', 'body' => $data, 'headers' => []], $connection->get());
    }

    #[TestWith(['{"body":"foo","symfony_headers":{"type":"bar"}}', ['type' => 'bar']])]
    #[TestWith(['{"symfony_headers":{"type":"bar"},"body":"foo"}', ['type' => 'bar']])]
    #[TestWith(['{"body":"foo","symfony_headers":[]}', []])]
    public function testGetWithBodyOnlyReadsTheHeadersOfRetries(string $data, array $headers)
    {
        $client = $this->createMock(PheanstalkInterface::class);
        $client->expects($this->once())->method('reserveWithTimeout')->willReturn(new Job(new JobId('1234'), $data));

        $connection = new Connection(['body_only' => true], $client);

        $this->assertSame(['id' => '1234', 'body' => 'foo', 'headers' => $headers], $connection->get());
    }

    public function testGetOnReconnect()
    {
        $id = '1234';
        $beanstalkdEnvelope = [
            'body' => 'foo',
            'headers' => ['type' => 'bar'],
        ];

        $tube = 'baz';
        $timeout = 44;

        $tubeList = new TubeList($tubeName = new TubeName($tube), $tubeNameDefault = new TubeName('default'));

        $client = $this->createMock(PheanstalkInterface::class);
        $client->expects($this->exactly(2))->method('watch')->with($tubeName)->willReturn(2);
        $client->expects($this->exactly(2))->method('listTubesWatched')->willReturn($tubeList);
        $client->expects($this->exactly(2))->method('ignore')->with($tubeNameDefault)->willReturn(1);
        $client->expects($this->exactly(2))->method('reserveWithTimeout')->with($timeout)->willReturnOnConsecutiveCalls(
            $this->throwException(new ConnectionException('123', 'foobar')),
            new Job(new JobId($id), json_encode($beanstalkdEnvelope)),
        );

        $connection = new Connection(['tube_name' => $tube, 'timeout' => $timeout], $client);

        $envelope = $connection->get();

        $this->assertSame($id, $envelope['id']);
        $this->assertSame($beanstalkdEnvelope['body'], $envelope['body']);
        $this->assertSame($beanstalkdEnvelope['headers'], $envelope['headers']);
    }

    public function testGetAfterAFailedReconnect()
    {
        $tube = new TubeName('baz');

        $client = $this->createMock(PheanstalkInterface::class);
        $client->expects($this->exactly(3))->method('watch')->with($tube)->willReturn(1);
        $client->expects($this->exactly(3))->method('reserveWithTimeout')->willReturnOnConsecutiveCalls(
            $this->throwException(new ConnectionException('123', 'foobar')),
            $this->throwException(new ConnectionException('123', 'foobar')),
            new Job(new JobId('1234'), json_encode(['body' => 'foo', 'headers' => []])),
        );

        $connection = new Connection(['tube_name' => 'baz'], $client);

        try {
            $connection->get();
            $this->fail('The second connection failure should not be retried.');
        } catch (TransportException) {
        }

        $this->assertSame('1234', $connection->get()['id']);
    }

    public function testCloseDisconnectsAndTheNextCommandsUseAndWatchTheTubeAgain()
    {
        $tube = new TubeName('baz');

        $client = $this->createMock(PheanstalkInterface::class);
        $client->expects($this->once())->method('disconnect');
        $client->expects($this->exactly(2))->method('useTube')->with($tube);
        $client->expects($this->exactly(2))->method('put')->willReturn(new Job(new JobId('1234'), 'foo'));
        $client->expects($this->exactly(2))->method('watch')->with($tube)->willReturn(1);
        $client->expects($this->exactly(2))->method('reserveWithTimeout')->willReturn(null);

        $connection = new Connection(['tube_name' => 'baz'], $client);
        $connection->send('foo', []);
        $connection->get();

        $connection->close();

        $connection->send('foo', []);
        $connection->get();
    }

    public function testGetWhenThereIsNoJobInTheTube()
    {
        $tube = 'baz';
        $timeout = 44;

        $client = $this->createMock(PheanstalkInterface::class);
        $client->expects($this->once())->method('watch')->with(new TubeName($tube))->willReturn(1);
        $client->expects($this->never())->method('listTubesWatched');
        $client->expects($this->never())->method('ignore');
        $client->expects($this->once())->method('reserveWithTimeout')->with($timeout)->willReturn(null);

        $connection = new Connection(['tube_name' => $tube, 'timeout' => $timeout], $client);

        $this->assertNull($connection->get());
    }

    public function testGetWhenTheJobIsNotAMessengerEnvelope()
    {
        $client = $this->createMock(PheanstalkInterface::class);
        $client->expects($this->exactly(5))->method('reserveWithTimeout')->willReturnOnConsecutiveCalls(
            new Job(new JobId('1'), 'foo'),
            new Job(new JobId('2'), '"foo"'),
            new Job(new JobId('3'), '{"foo":"bar"}'),
            new Job(new JobId('4'), '{"body":["foo"],"headers":{"type":"bar"}}'),
            new Job(new JobId('5'), '{"body":"foo","headers":"bar"}'),
        );

        $connection = new Connection([], $client);

        $this->assertSame(['id' => '1', 'body' => null, 'headers' => null], $connection->get());
        $this->assertSame(['id' => '2', 'body' => null, 'headers' => null], $connection->get());
        $this->assertSame(['id' => '3', 'body' => null, 'headers' => null], $connection->get());
        $this->assertSame(['id' => '4', 'body' => null, 'headers' => ['type' => 'bar']], $connection->get());
        $this->assertSame(['id' => '5', 'body' => 'foo', 'headers' => null], $connection->get());
    }

    public function testGetWhenABeanstalkdExceptionOccurs()
    {
        $tube = 'baz';
        $timeout = 44;

        $exception = new DeadlineSoonException('foo error');

        $client = $this->createMock(PheanstalkInterface::class);
        $client->expects($this->once())->method('watch')->with(new TubeName($tube))->willReturn(1);
        $client->expects($this->never())->method('listTubesWatched');
        $client->expects($this->never())->method('ignore');
        $client->expects($this->once())->method('reserveWithTimeout')->with($timeout)->willThrowException($exception);

        $connection = new Connection(['tube_name' => $tube, 'timeout' => $timeout], $client);

        $this->expectExceptionObject(new TransportException($exception->getMessage(), 0, $exception));
        $connection->get();
    }

    public function testAck()
    {
        $id = '123456';

        $tube = 'xyz';

        $client = $this->createMock(PheanstalkInterface::class);
        $client->expects($this->once())->method('useTube')->with(new TubeName($tube));
        $client->expects($this->once())->method('delete')->with($this->callback(static fn (JobId $jobId): bool => $jobId->getId() === $id));

        $connection = new Connection(['tube_name' => $tube], $client);

        $connection->ack($id);
    }

    public function testAckWhenABeanstalkdExceptionOccurs()
    {
        $id = '123456';

        $tube = 'xyzw';

        $exception = new ServerException('baz error');

        $client = $this->createMock(PheanstalkInterface::class);
        $client->expects($this->once())->method('useTube')->with(new TubeName($tube));
        $client->expects($this->once())->method('delete')->with($this->callback(static fn (JobId $jobId): bool => $jobId->getId() === $id))->willThrowException($exception);

        $connection = new Connection(['tube_name' => $tube], $client);

        $this->expectExceptionObject(new TransportException($exception->getMessage(), 0, $exception));
        $connection->ack($id);
    }

    public function testAckOnReconnect()
    {
        $id = '123456';

        $tube = 'xyz';

        $calls = 0;

        $client = $this->createMock(PheanstalkInterface::class);
        $client->expects($this->exactly(2))->method('useTube')->with(new TubeName($tube));
        $client->expects($this->once())->method('reserveJob')->with($this->callback(static fn (JobId $jobId): bool => $jobId->getId() === $id))->willReturn(new Job(new JobId($id), 'foobar'));
        $client->expects($this->exactly(2))->method('delete')->with($this->callback(static fn (JobId $jobId): bool => $jobId->getId() === $id))->willReturnCallback(static function () use (&$calls): void {
            if (1 === ++$calls) {
                throw new ConnectionException('123', 'foobar');
            }
        });

        $connection = new Connection(['tube_name' => $tube], $client);

        $connection->ack($id);
    }

    public function testAckOnReconnectWhenTheJobHasBeenReservedByAnotherConsumer()
    {
        $id = '123456';

        $tube = 'xyz';

        $exception = new JobNotFoundException();

        $client = $this->createMock(PheanstalkInterface::class);
        $client->expects($this->once())->method('useTube')->with(new TubeName($tube));
        $client->expects($this->once())->method('delete')->with($this->callback(static fn (JobId $jobId): bool => $jobId->getId() === $id))->willThrowException(new ConnectionException('123', 'foobar'));
        $client->expects($this->once())->method('reserveJob')->with($this->callback(static fn (JobId $jobId): bool => $jobId->getId() === $id))->willThrowException($exception);

        $connection = new Connection(['tube_name' => $tube], $client);

        $this->expectExceptionObject(new TransportException(\sprintf('Failed to reacquire the reservation for the Beanstalkd job "%s": the job no longer exists or was reserved by another consumer.', $id), 0, $exception));
        $connection->ack($id);
    }

    #[TestWith([false, false])]
    #[TestWith([false, true])]
    #[TestWith([true, true])]
    public function testReject(bool $buryOnReject, bool $forceDelete)
    {
        $id = '123456';

        $tube = 'baz';

        $client = $this->createMock(PheanstalkInterface::class);
        $client->expects($this->once())->method('useTube')->with(new TubeName($tube));
        $client->expects($this->once())->method('delete')->with($this->callback(static fn (JobId $jobId): bool => $jobId->getId() === $id));

        $connection = new Connection(['tube_name' => $tube, 'bury_on_reject' => $buryOnReject], $client);

        $connection->reject($id, null, $forceDelete);
    }

    public function testRejectWithBury()
    {
        $id = '123456';

        $tube = 'baz';

        $client = $this->createMock(PheanstalkInterface::class);
        $client->expects($this->once())->method('useTube')->with(new TubeName($tube));
        $client->expects($this->once())->method('bury')->with($this->callback(static fn (JobId $jobId): bool => $jobId->getId() === $id), 1024);

        $connection = new Connection(['tube_name' => $tube, 'bury_on_reject' => true], $client);

        $connection->reject($id);
    }

    public function testRejectWithBuryAndPriority()
    {
        $id = '123456';
        $priority = 2;

        $tube = 'baz';

        $client = $this->createMock(PheanstalkInterface::class);
        $client->expects($this->once())->method('useTube')->with(new TubeName($tube));
        $client->expects($this->once())->method('bury')->with($this->callback(static fn (JobId $jobId): bool => $jobId->getId() === $id), $priority);

        $connection = new Connection(['tube_name' => $tube, 'bury_on_reject' => true], $client);

        $connection->reject($id, $priority);
    }

    public function testRejectOnReconnect()
    {
        $id = '123456';

        $tube = 'baz';

        $calls = 0;

        $client = $this->createMock(PheanstalkInterface::class);
        $client->expects($this->exactly(2))->method('useTube')->with(new TubeName($tube));
        $client->expects($this->once())->method('reserveJob')->with($this->callback(static fn (JobId $jobId): bool => $jobId->getId() === $id))->willReturn(new Job(new JobId($id), 'foobar'));
        $client->expects($this->exactly(2))->method('delete')->with($this->callback(static fn (JobId $jobId): bool => $jobId->getId() === $id))->willReturnCallback(static function () use (&$calls): void {
            if (1 === ++$calls) {
                throw new ConnectionException('123', 'foobar');
            }
        });

        $connection = new Connection(['tube_name' => $tube, 'bury_on_reject' => true], $client);

        $connection->reject($id, null, true);
    }

    public function testRejectWithBuryOnReconnect()
    {
        $id = '123456';

        $tube = 'baz';

        $calls = 0;

        $client = $this->createMock(PheanstalkInterface::class);
        $client->expects($this->exactly(2))->method('useTube')->with(new TubeName($tube));
        $client->expects($this->once())->method('reserveJob')->with($this->callback(static fn (JobId $jobId): bool => $jobId->getId() === $id))->willReturn(new Job(new JobId($id), 'foobar'));
        $client->expects($this->exactly(2))->method('bury')->with($this->callback(static fn (JobId $jobId): bool => $jobId->getId() === $id), 1024)->willReturnCallback(static function () use (&$calls): void {
            if (1 === ++$calls) {
                throw new ConnectionException('123', 'foobar');
            }
        });

        $connection = new Connection(['tube_name' => $tube, 'bury_on_reject' => true], $client);

        $connection->reject($id);
    }

    public function testRejectWithBuryOnReconnectWhenTheJobHasBeenReservedByAnotherConsumer()
    {
        $id = '123456';

        $tube = 'baz';

        $exception = new JobNotFoundException();

        $client = $this->createMock(PheanstalkInterface::class);
        $client->expects($this->once())->method('useTube')->with(new TubeName($tube));
        $client->expects($this->once())->method('bury')->with($this->callback(static fn (JobId $jobId): bool => $jobId->getId() === $id), 1024)->willThrowException(new ConnectionException('123', 'foobar'));
        $client->expects($this->once())->method('reserveJob')->with($this->callback(static fn (JobId $jobId): bool => $jobId->getId() === $id))->willThrowException($exception);

        $connection = new Connection(['tube_name' => $tube, 'bury_on_reject' => true], $client);

        $this->expectExceptionObject(new TransportException(\sprintf('Failed to reacquire the reservation for the Beanstalkd job "%s": the job no longer exists or was reserved by another consumer.', $id), 0, $exception));
        $connection->reject($id);
    }

    public function testRejectWhenABeanstalkdExceptionOccurs()
    {
        $id = '123456';

        $tube = 'baz123';

        $exception = new ServerException('baz error');

        $client = $this->createMock(PheanstalkInterface::class);
        $client->expects($this->once())->method('useTube')->with(new TubeName($tube));
        $client->expects($this->once())->method('delete')->with($this->callback(static fn (JobId $jobId): bool => $jobId->getId() === $id))->willThrowException($exception);

        $connection = new Connection(['tube_name' => $tube], $client);

        $this->expectExceptionObject(new TransportException($exception->getMessage(), 0, $exception));
        $connection->reject($id);
    }

    public function testQueueStats()
    {
        $tube = new TubeName('orders');
        $client = $this->createMock(PheanstalkInterface::class);
        $client->expects($this->once())->method('useTube')->with($tube);
        $client->expects($this->once())->method('statsTube')->with($tube)->willReturn(new TubeStats($tube, 0, 3, 5, 2, 1, 0, 0, 0, 0, 0, 0, 0, 0));

        $connection = new Connection(['tube_name' => 'orders'], $client);

        $this->assertSame(['count' => 3, 'delayed' => 2], $connection->getQueueStats());
    }

    public function testMessageCount()
    {
        $tube = 'baz';

        $count = 51;

        $response = new TubeStats($tubeName = new TubeName($tube), 0, 51, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0);

        $client = $this->createMock(PheanstalkInterface::class);
        $client->expects($this->once())->method('useTube')->with($tubeName);
        $client->expects($this->once())->method('statsTube')->with($tubeName)->willReturn($response);

        $connection = new Connection(['tube_name' => $tube], $client);

        $this->assertSame($count, $connection->getMessageCount());
    }

    public function testMessageCountWhenABeanstalkdExceptionOccurs()
    {
        $tube = 'baz1234';

        $exception = new ClientException('foobar error');

        $client = $this->createMock(PheanstalkInterface::class);
        $client->expects($this->once())->method('statsTube')->with(new TubeName($tube))->willThrowException($exception);

        $connection = new Connection(['tube_name' => $tube], $client);

        $this->expectExceptionObject(new TransportException($exception->getMessage(), 0, $exception));
        $connection->getMessageCount();
    }

    public function testMessagePriority()
    {
        $id = '123456';
        $priority = 51;

        $tube = 'baz';

        $response = new JobStats(new JobId($id), new TubeName($tube), JobState::READY, $priority, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0);

        $client = $this->createMock(PheanstalkInterface::class);
        $client->expects($this->once())->method('statsJob')->with($this->callback(static fn (JobId $jobId): bool => $jobId->getId() === $id))->willReturn($response);

        $connection = new Connection(['tube_name' => $tube], $client);

        $this->assertSame($priority, $connection->getMessagePriority($id));
    }

    public function testMessagePriorityWhenABeanstalkdExceptionOccurs()
    {
        $id = '123456';

        $tube = 'baz1234';

        $exception = new ClientException('foobar error');

        $client = $this->createMock(PheanstalkInterface::class);
        $client->expects($this->once())->method('statsJob')->with($this->callback(static fn (JobId $jobId): bool => $jobId->getId() === $id))->willThrowException($exception);

        $connection = new Connection(['tube_name' => $tube], $client);

        $this->expectExceptionObject(new TransportException($exception->getMessage(), 0, $exception));
        $connection->getMessagePriority($id);
    }

    public function testSend()
    {
        $tube = 'xyz';

        $body = 'foo';
        $headers = ['test' => 'bar'];
        $delay = 1000;
        $expectedDelay = $delay / 1000;

        $id = '110';
        $id2 = '111';

        $client = $this->createMock(PheanstalkInterface::class);
        $client->expects($this->once())->method('useTube')->with(new TubeName($tube));
        $client->expects($this->exactly(2))->method('put')->with(
            $this->callback(static function (string $data) use ($body, $headers): bool {
                $expectedMessage = json_encode([
                    'body' => $body,
                    'headers' => $headers,
                ]);

                return $expectedMessage === $data;
            }),
            1024,
            $expectedDelay,
            90
        )->willReturnOnConsecutiveCalls(
            new Job(new JobId($id), 'foobar'),
            new Job(new JobId($id2), 'foobar'),
        );

        $connection = new Connection(['tube_name' => $tube], $client);

        $returnedId = $connection->send($body, $headers, $delay);

        $this->assertSame($id, $returnedId);

        $returnedId = $connection->send($body, $headers, $delay);

        $this->assertSame($id2, $returnedId);
    }

    public function testSendOnReconnect()
    {
        $tube = 'xyz';

        $body = 'foo';
        $headers = ['test' => 'bar'];
        $delay = 1000;
        $expectedDelay = $delay / 1000;

        $id = '110';

        $client = $this->createMock(PheanstalkInterface::class);
        $client->expects($this->exactly(2))->method('useTube')->with(new TubeName($tube));
        $client->expects($this->exactly(2))->method('put')->with(
            $this->callback(static function (string $data) use ($body, $headers): bool {
                $expectedMessage = json_encode([
                    'body' => $body,
                    'headers' => $headers,
                ]);

                return $expectedMessage === $data;
            }),
            1024,
            $expectedDelay,
            90
        )->willReturnOnConsecutiveCalls(
            $this->throwException(new ConnectionException('123', 'foobar')),
            new Job(new JobId($id), 'foobar'),
        );

        $connection = new Connection(['tube_name' => $tube], $client);

        $returnedId = $connection->send($body, $headers, $delay);

        $this->assertSame($id, $returnedId);
    }

    public function testSendAfterAFailedReconnect()
    {
        $client = $this->createMock(PheanstalkInterface::class);
        $client->expects($this->exactly(3))->method('useTube')->with(new TubeName('xyz'));
        $client->expects($this->exactly(3))->method('put')->willReturnOnConsecutiveCalls(
            $this->throwException(new ConnectionException('123', 'foobar')),
            $this->throwException(new ConnectionException('123', 'foobar')),
            new Job(new JobId('110'), 'foobar'),
        );

        $connection = new Connection(['tube_name' => 'xyz'], $client);

        try {
            $connection->send('foo', []);
            $this->fail('The second connection failure should not be retried.');
        } catch (TransportException) {
        }

        $this->assertSame('110', $connection->send('foo', []));
    }

    public function testSendWithPriority()
    {
        $tube = 'xyz';

        $body = 'foo';
        $headers = ['test' => 'bar'];
        $delay = 1000;
        $priority = 2;
        $expectedDelay = $delay / 1000;

        $id = '110';

        $client = $this->createMock(PheanstalkInterface::class);
        $client->expects($this->once())->method('useTube')->with(new TubeName($tube));
        $client->expects($this->once())->method('put')->with(
            $this->callback(static function (string $data) use ($body, $headers): bool {
                $expectedMessage = json_encode([
                    'body' => $body,
                    'headers' => $headers,
                ]);

                return $expectedMessage === $data;
            }),
            $priority,
            $expectedDelay,
            90
        )->willReturn(new Job(new JobId($id), 'foobar'));

        $connection = new Connection(['tube_name' => $tube], $client);

        $returnedId = $connection->send($body, $headers, $delay, $priority);

        $this->assertSame($id, $returnedId);
    }

    public function testSendToAnotherTube()
    {
        $usedTubes = [];

        $client = $this->createMock(PheanstalkInterface::class);
        $client->expects($this->exactly(5))->method('useTube')->willReturnCallback(static function (TubeName $tube) use (&$usedTubes) {
            $usedTubes[] = (string) $tube;
        });
        $client->expects($this->exactly(6))->method('put')->willReturn(new Job(new JobId('110'), 'foobar'));

        $connection = new Connection(['tube_name' => 'xyz'], $client);

        $connection->send('foo', []);
        $connection->send('foo', [], 0, null, 'abc');
        $connection->send('foo', [], 0, null, 'abc');
        $connection->send('foo', [], 0, null, 'xyz');
        $connection->send('foo', [], 0, null, '0');
        $connection->send('foo', []);

        $this->assertSame(['xyz', 'abc', 'xyz', '0', 'xyz'], $usedTubes);
    }

    public function testSendToAnotherTubeOnReconnect()
    {
        $usedTubes = [];

        $client = $this->createMock(PheanstalkInterface::class);
        $client->expects($this->exactly(3))->method('useTube')->willReturnCallback(static function (TubeName $tube) use (&$usedTubes) {
            $usedTubes[] = (string) $tube;
        });
        $client->expects($this->exactly(3))->method('put')->willReturnOnConsecutiveCalls(
            $this->throwException(new ConnectionException('123', 'foobar')),
            new Job(new JobId('110'), 'foobar'),
            new Job(new JobId('111'), 'foobar'),
        );

        $connection = new Connection(['tube_name' => 'xyz'], $client);

        $this->assertSame('110', $connection->send('foo', [], 0, null, 'abc'));
        $this->assertSame('111', $connection->send('foo', []));
        $this->assertSame(['abc', 'abc', 'xyz'], $usedTubes);
    }

    public function testSendWithBodyOnlyPutsOnlyTheBodyInTheJob()
    {
        $client = $this->createMock(PheanstalkInterface::class);
        $client->expects($this->once())->method('put')->with('foo', 1024, 0, 90)->willReturn(new Job(new JobId('110'), 'foo'));

        $connection = new Connection(['body_only' => true], $client);

        $this->assertSame('110', $connection->send('foo', ['type' => 'bar']));
    }

    public function testSendWithBodyOnlyPutsTheHeadersInTheJobWhenAskedToKeepThem()
    {
        $client = $this->createMock(PheanstalkInterface::class);
        $client->expects($this->once())->method('put')->with('{"body":"foo","symfony_headers":{"type":"bar"}}', 1024, 0, 90)->willReturn(new Job(new JobId('110'), 'foo'));

        $connection = new Connection(['body_only' => true], $client);

        $this->assertSame('110', $connection->send('foo', ['type' => 'bar'], 0, null, null, true));
    }

    public function testSendWhenABeanstalkdExceptionOccurs()
    {
        $tube = 'xyz';

        $body = 'foo';
        $headers = ['test' => 'bar'];
        $delay = 1000;
        $expectedDelay = $delay / 1000;

        $exception = new Exception('foo bar');

        $client = $this->createMock(PheanstalkInterface::class);
        $client->expects($this->once())->method('useTube')->with(new TubeName($tube));
        $client->expects($this->once())->method('put')->with(
            $this->callback(static function (string $data) use ($body, $headers): bool {
                $expectedMessage = json_encode([
                    'body' => $body,
                    'headers' => $headers,
                ]);

                return $expectedMessage === $data;
            }),
            1024,
            $expectedDelay,
            90
        )->willThrowException($exception);

        $connection = new Connection(['tube_name' => $tube], $client);

        $this->expectExceptionObject(new TransportException($exception->getMessage(), 0, $exception));

        $connection->send($body, $headers, $delay);
    }

    public function testKeepalive()
    {
        $id = '123456';

        $tube = 'baz';

        $client = $this->createMock(PheanstalkInterface::class);
        $client->expects($this->once())->method('useTube')->with(new TubeName($tube));
        $client->expects($this->once())->method('touch')->with($this->callback(static fn (JobId $jobId): bool => $jobId->getId() === $id));

        $connection = new Connection(['tube_name' => $tube], $client);

        $connection->keepalive($id);
    }

    public function testKeepaliveWhenABeanstalkdExceptionOccurs()
    {
        $id = '123456';

        $tube = 'baz123';

        $exception = new ServerException('baz error');

        $client = $this->createMock(PheanstalkInterface::class);
        $client->expects($this->once())->method('useTube')->with(new TubeName($tube));
        $client->expects($this->once())->method('touch')->with($this->callback(static fn (JobId $jobId): bool => $jobId->getId() === $id))->willThrowException($exception);

        $connection = new Connection(['tube_name' => $tube], $client);

        $this->expectExceptionObject(new TransportException($exception->getMessage(), 0, $exception));
        $connection->keepalive($id);
    }

    public function testKeepaliveOnReconnect()
    {
        $id = '123456';

        $tube = 'baz';

        $calls = 0;

        $client = $this->createMock(PheanstalkInterface::class);
        $client->expects($this->exactly(2))->method('useTube')->with(new TubeName($tube));
        $client->expects($this->once())->method('reserveJob')->with($this->callback(static fn (JobId $jobId): bool => $jobId->getId() === $id))->willReturn(new Job(new JobId($id), 'foobar'));
        $client->expects($this->exactly(2))->method('touch')->with($this->callback(static fn (JobId $jobId): bool => $jobId->getId() === $id))->willReturnCallback(static function () use (&$calls): void {
            if (1 === ++$calls) {
                throw new ConnectionException('123', 'foobar');
            }
        });

        $connection = new Connection(['tube_name' => $tube], $client);

        $connection->keepalive($id);
    }

    public function testKeepaliveOnReconnectWhenTheJobHasBeenReservedByAnotherConsumer()
    {
        $id = '123456';

        $tube = 'baz';

        $exception = new JobNotFoundException();

        $client = $this->createMock(PheanstalkInterface::class);
        $client->expects($this->once())->method('useTube')->with(new TubeName($tube));
        $client->expects($this->once())->method('touch')->with($this->callback(static fn (JobId $jobId): bool => $jobId->getId() === $id))->willThrowException(new ConnectionException('123', 'foobar'));
        $client->expects($this->once())->method('reserveJob')->with($this->callback(static fn (JobId $jobId): bool => $jobId->getId() === $id))->willThrowException($exception);

        $connection = new Connection(['tube_name' => $tube], $client);

        $this->expectExceptionObject(new TransportException(\sprintf('Failed to reacquire the reservation for the Beanstalkd job "%s": the job no longer exists or was reserved by another consumer.', $id), 0, $exception));
        $connection->keepalive($id);
    }

    public function testKeepaliveIsSkippedWhileAnotherCommandIsInFlight()
    {
        $id = '123456';

        $tube = 'baz';

        $connection = null;

        $client = $this->createMock(PheanstalkInterface::class);
        $client->expects($this->once())->method('useTube')->with(new TubeName($tube));
        $client->expects($this->never())->method('touch');
        $client->expects($this->once())->method('delete')->with($this->callback(static fn (JobId $jobId): bool => $jobId->getId() === $id))->willReturnCallback(static function () use (&$connection, $id): void {
            $connection->keepalive($id);
        });

        $connection = new Connection(['tube_name' => $tube], $client);

        $connection->ack($id);
    }

    public function testKeepaliveAfterAFailedCommand()
    {
        $id = '123456';

        $tube = 'baz';

        $client = $this->createMock(PheanstalkInterface::class);
        $client->expects($this->once())->method('useTube')->with(new TubeName($tube));
        $client->expects($this->once())->method('delete')->with($this->callback(static fn (JobId $jobId): bool => $jobId->getId() === $id))->willThrowException(new ServerException('baz error'));
        $client->expects($this->once())->method('touch')->with($this->callback(static fn (JobId $jobId): bool => $jobId->getId() === $id));

        $connection = new Connection(['tube_name' => $tube], $client);

        try {
            $connection->ack($id);
            $this->fail(TransportException::class.' should have been thrown.');
        } catch (TransportException) {
        }

        $connection->keepalive($id);
    }

    #[RequiresPhpExtension('pcntl')]
    #[RequiresPhpExtension('posix')]
    public function testTheKeepaliveRaisedWhileACommandIsInFlightIsSentAfterIt()
    {
        $id = '123456';

        $tube = 'baz';

        $connection = null;
        $touched = false;

        $previousHandler = pcntl_signal_get_handler(\SIGUSR1);
        $previousAsync = pcntl_async_signals(true);
        pcntl_signal(\SIGUSR1, static function () use (&$connection, $id) { $connection->keepalive($id); });

        try {
            $client = $this->createMock(PheanstalkInterface::class);
            $client->expects($this->once())->method('reserveWithTimeout')->willReturnCallback(static function () {
                posix_kill(posix_getpid(), \SIGUSR1);

                return null;
            });
            $client->expects($this->once())->method('touch')->with($this->callback(static fn (JobId $jobId): bool => $jobId->getId() === $id))->willReturnCallback(static function () use (&$touched) { $touched = true; });

            $connection = new Connection(['tube_name' => $tube], $client);

            $this->assertNull($connection->get());
            $this->assertTrue($touched);
            $this->assertTrue(pcntl_async_signals());
        } finally {
            pcntl_signal(\SIGUSR1, $previousHandler);
            pcntl_async_signals($previousAsync);
        }
    }

    #[RequiresPhpExtension('pcntl')]
    #[RequiresPhpExtension('posix')]
    public function testItDispatchesTheSignalsRaisedWhileACommandIsInFlight()
    {
        $received = false;
        $previousHandler = pcntl_signal_get_handler(\SIGUSR1);
        $previousAsync = pcntl_async_signals(true);
        pcntl_signal(\SIGUSR1, static function () use (&$received) { $received = true; });

        try {
            $client = $this->createMock(PheanstalkInterface::class);
            $client->expects($this->once())->method('reserveWithTimeout')->willReturnCallback(function () use (&$received) {
                posix_kill(posix_getpid(), \SIGUSR1);

                // the transport holds the signal back until the command has its response
                $this->assertFalse($received);

                return null;
            });

            $connection = new Connection(['tube_name' => 'baz'], $client);

            $this->assertNull($connection->get());
            $this->assertTrue($received);
            $this->assertTrue(pcntl_async_signals());
        } finally {
            pcntl_signal(\SIGUSR1, $previousHandler);
            pcntl_async_signals($previousAsync);
        }
    }

    #[RequiresPhpExtension('pcntl')]
    public function testItRestoresSignalDispatchingWhenACommandThrows()
    {
        $previousAsync = pcntl_async_signals(true);

        try {
            $client = $this->createStub(PheanstalkInterface::class);
            $client->method('reserveWithTimeout')->willThrowException(new ServerException('baz error'));

            $connection = new Connection(['tube_name' => 'baz'], $client);

            try {
                $connection->get();
                $this->fail(TransportException::class.' should have been thrown.');
            } catch (TransportException) {
            }

            $this->assertTrue(pcntl_async_signals());
        } finally {
            pcntl_async_signals($previousAsync);
        }
    }

    #[TestWith([0, 0])]
    #[TestWith([1, 1])]
    #[TestWith([920, 1])]
    #[TestWith([1000, 1])]
    #[TestWith([1001, 2])]
    public function testSendRoundsDelayUpToTheNextSecond(int $delay, int $expectedDelay)
    {
        $tube = 'xyz';
        $body = 'foo';
        $headers = ['test' => 'bar'];

        $client = $this->createMock(PheanstalkInterface::class);
        $client->expects($this->once())->method('useTube')->with(new TubeName($tube));
        $client->expects($this->once())->method('put')->with(
            $this->anything(),
            $this->anything(),
            $expectedDelay,
            $this->anything(),
        );

        $connection = new Connection(['tube_name' => $tube], $client);
        $connection->send($body, $headers, $delay);
    }
}

interface PheanstalkInterface extends PheanstalkPublisherInterface, PheanstalkSubscriberInterface, PheanstalkManagerInterface
{
    public function disconnect(): void;
}
