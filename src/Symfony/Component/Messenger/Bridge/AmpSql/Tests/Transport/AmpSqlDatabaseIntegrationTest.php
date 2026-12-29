<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Messenger\Bridge\AmpSql\Tests\Transport;

use Amp\Postgres\PostgresConfig;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Messenger\Bridge\AmpSql\Tests\Fixtures\DummyMessage;
use Symfony\Component\Messenger\Bridge\AmpSql\Transport\AmpSqlTransport;
use Symfony\Component\Messenger\Bridge\AmpSql\Transport\AmpSqlTransportFactory;
use Symfony\Component\Messenger\Bridge\AmpSql\Transport\Backend\PostgresBackend;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\Messenger\Stamp\TransportMessageIdStamp;
use Symfony\Component\Messenger\Transport\Serialization\PhpSerializer;

use function Amp\async;
use function Amp\delay;
use function Amp\Postgres\connect;

#[Group('integration')]
final class AmpSqlDatabaseIntegrationTest extends TestCase
{
    #[DataProvider('provideServerDsn')]
    public function testConcurrentConsumersDoNotClaimTheSameMessages(string $dsnEnvironmentVariable, string $defaultDsn)
    {
        $dsn = self::getAvailableDsn($dsnEnvironmentVariable, $defaultDsn);
        $options = [
            'queue_name' => 'test_'.bin2hex(random_bytes(6)),
            'table_name' => 'messenger_amp_test',
        ];
        $factory = new AmpSqlTransportFactory();
        $sender = $factory->createTransport($dsn, $options, new PhpSerializer());
        $firstConsumer = $factory->createTransport($dsn, $options, new PhpSerializer());
        $secondConsumer = $factory->createTransport($dsn, $options, new PhpSerializer());
        self::assertInstanceOf(AmpSqlTransport::class, $sender);
        self::assertInstanceOf(AmpSqlTransport::class, $firstConsumer);
        self::assertInstanceOf(AmpSqlTransport::class, $secondConsumer);

        try {
            foreach (range(1, 10) as $number) {
                $sender->send(new Envelope(new DummyMessage((string) $number)));
            }

            [$first, $second] = [
                async(static fn (): array => iterator_to_array($firstConsumer->get(10))),
                async(static fn (): array => iterator_to_array($secondConsumer->get(10))),
            ];
            $messages = [...$first->await(), ...$second->await()];
            $ids = array_map(static fn (Envelope $envelope): int|string|null => $envelope->last(TransportMessageIdStamp::class)?->getId(), $messages);

            self::assertCount(10, $messages);
            self::assertCount(10, array_unique($ids));
            foreach ($messages as $message) {
                $sender->ack($message);
            }
        } finally {
            $sender->close();
            $firstConsumer->close();
            $secondConsumer->close();
        }
    }

    #[DataProvider('provideServerDsn')]
    public function testQueueStats(string $dsnEnvironmentVariable, string $defaultDsn)
    {
        $dsn = self::getAvailableDsn($dsnEnvironmentVariable, $defaultDsn);
        $transport = (new AmpSqlTransportFactory())->createTransport($dsn, ['queue_name' => 'test_'.bin2hex(random_bytes(6)), 'table_name' => 'messenger_amp_test'], new PhpSerializer());
        self::assertInstanceOf(AmpSqlTransport::class, $transport);

        try {
            $transport->send(new Envelope(new DummyMessage('later'), [new DelayStamp(60_000)]));
            $transport->send(new Envelope(new DummyMessage('now')));

            $stats = $transport->getQueueStats();
            self::assertSame(1, $stats['count']);
            self::assertSame(1, $stats['delayed']);
            self::assertIsInt($stats['oldest_ready_age']);
        } finally {
            $transport->close();
        }
    }

    #[DataProvider('provideServerDsn')]
    public function testSendBatch(string $dsnEnvironmentVariable, string $defaultDsn)
    {
        $dsn = self::getAvailableDsn($dsnEnvironmentVariable, $defaultDsn);
        $transport = (new AmpSqlTransportFactory())->createTransport($dsn, ['queue_name' => 'test_'.bin2hex(random_bytes(6)), 'table_name' => 'messenger_amp_test'], new PhpSerializer());
        self::assertInstanceOf(AmpSqlTransport::class, $transport);

        try {
            $envelopes = [];
            foreach (range(1, 150) as $number) {
                $envelopes['m'.$number] = new Envelope(new DummyMessage((string) $number));
            }

            $sent = $transport->sendBatch($envelopes);
            $ids = array_map(static fn (Envelope $envelope): int|string|null => $envelope->last(TransportMessageIdStamp::class)?->getId(), $sent);

            self::assertSame(array_keys($envelopes), array_keys($sent));
            self::assertSame(150, $transport->getMessageCount());

            $received = iterator_to_array($transport->get(150));
            self::assertSame(array_map(strval(...), range(1, 150)), array_map(static fn (Envelope $envelope): string => $envelope->getMessage()->getValue(), $received));

            if (str_starts_with($dsn, 'amp-postgres:')) {
                self::assertSame(array_values($ids), array_map(static fn (Envelope $envelope): int|string|null => $envelope->last(TransportMessageIdStamp::class)?->getId(), $received));
            } else {
                self::assertSame(array_fill_keys(array_keys($envelopes), null), $ids);
            }

            foreach ($received as $message) {
                $transport->ack($message);
            }
        } finally {
            $transport->close();
        }
    }

    #[DataProvider('provideServerDsn')]
    public function testReleaseMakesTheMessagesAvailableAgain(string $dsnEnvironmentVariable, string $defaultDsn)
    {
        $dsn = self::getAvailableDsn($dsnEnvironmentVariable, $defaultDsn);
        $options = ['queue_name' => 'test_'.bin2hex(random_bytes(6)), 'table_name' => 'messenger_amp_test'];
        $factory = new AmpSqlTransportFactory();
        $transport = $factory->createTransport($dsn, $options, new PhpSerializer());
        $other = $factory->createTransport($dsn, $options, new PhpSerializer());
        self::assertInstanceOf(AmpSqlTransport::class, $transport);

        try {
            foreach (['first', 'second', 'third'] as $value) {
                $transport->send(new Envelope(new DummyMessage($value)));
            }
            $received = iterator_to_array($transport->get(3));

            $transport->release($received[1]);
            $transport->release($received[2]);

            $released = iterator_to_array($other->get(3));
            self::assertSame(['second', 'third'], array_map(static fn (Envelope $envelope): string => $envelope->getMessage()->getValue(), $released));
            foreach ([$received[0], ...$released] as $envelope) {
                $transport->ack($envelope);
            }
        } finally {
            $transport->close();
            $other->close();
        }
    }

    #[DataProvider('provideServerDsn')]
    public function testLateKeepaliveAndReleasePreserveAnotherConsumersClaim(string $dsnEnvironmentVariable, string $defaultDsn)
    {
        $dsn = self::getAvailableDsn($dsnEnvironmentVariable, $defaultDsn);
        $options = ['queue_name' => 'test_'.bin2hex(random_bytes(6)), 'table_name' => 'messenger_amp_test'];
        $factory = new AmpSqlTransportFactory();
        $transport = $factory->createTransport($dsn, $options, new PhpSerializer());
        $other = $factory->createTransport($dsn, ['redeliver_timeout' => 0] + $options, new PhpSerializer());
        $third = $factory->createTransport($dsn, $options, new PhpSerializer());
        self::assertInstanceOf(AmpSqlTransport::class, $transport);
        self::assertInstanceOf(AmpSqlTransport::class, $other);

        try {
            $transport->send(new Envelope(new DummyMessage('redelivered')));
            $received = iterator_to_array($transport->get())[0];
            delay(0.01);
            $receivedByOther = iterator_to_array($other->get())[0];

            $transport->keepalive($received);
            $transport->release($received);

            self::assertSame([], iterator_to_array($third->get()));

            $other->keepalive($receivedByOther);
            $other->release($receivedByOther);

            $releasedByOther = iterator_to_array($third->get());
            self::assertSame(['redelivered'], array_map(static fn (Envelope $envelope): string => $envelope->getMessage()->getValue(), $releasedByOther));
            $third->ack($releasedByOther[0]);
        } finally {
            $transport->close();
            $other->close();
            $third->close();
        }
    }

    public function testPostgresUsesTheIndexToSkipTheDelayedMessages()
    {
        $dsn = parse_url(self::getAvailableDsn('AMP_SQL_POSTGRES_DSN', 'amp-postgres://postgres:password@127.0.0.1:5432/postgres'));
        $connection = connect(new PostgresConfig($dsn['host'], $dsn['port'] ?? PostgresConfig::DEFAULT_PORT, $dsn['user'] ?? null, $dsn['pass'] ?? null, substr($dsn['path'] ?? '', 1)));
        $backend = new PostgresBackend();

        try {
            $backend->setup($connection, 'messenger_amp_test');
            $connection->query('SET enable_seqscan = off');
            $plan = $connection->query(\sprintf("EXPLAIN SELECT id FROM messenger_amp_test WHERE queue_name = 'test' AND available_at <= %s", $backend->getNowExpression()));

            self::assertMatchesRegularExpression('/Index Cond: .*available_at <=/', implode("\n", array_column(iterator_to_array($plan, false), 'QUERY PLAN')));
        } finally {
            $connection->close();
        }
    }

    /** @return iterable<string, array{string, string}> */
    public static function provideServerDsn(): iterable
    {
        yield 'MySQL' => ['AMP_SQL_MYSQL_DSN', 'amp-mysql://root:password@127.0.0.1:3306/messenger'];
        yield 'PostgreSQL' => ['AMP_SQL_POSTGRES_DSN', 'amp-postgres://postgres:password@127.0.0.1:5432/postgres'];
    }

    private static function getAvailableDsn(string $dsnEnvironmentVariable, string $defaultDsn): string
    {
        $dsn = getenv($dsnEnvironmentVariable);
        $required = false !== $dsn;
        $dsn = $dsn ?: $defaultDsn;
        $parts = parse_url($dsn);
        if (false === $parts || !isset($parts['host'], $parts['scheme'])) {
            self::fail('The database DSN is invalid.');
        }

        $port = $parts['port'] ?? match ($parts['scheme']) {
            'amp-mysql' => 3306,
            'amp-postgres' => 5432,
        };
        $socket = @fsockopen(trim($parts['host'], '[]'), $port, $errorCode, $errorMessage, 0.1);
        if (false === $socket) {
            $message = \sprintf('%s is not available: %s (%d).', $parts['scheme'], $errorMessage, $errorCode);
            if ($required) {
                self::fail($message);
            }
            self::markTestSkipped($message);
        }
        fclose($socket);

        return $dsn;
    }
}
