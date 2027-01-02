<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Messenger\Bridge\Doctrine\Tests\Transport;

use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\DefaultSchemaManagerFactory;
use Doctrine\DBAL\Tools\DsnParser;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Messenger\Bridge\Doctrine\Tests\Fixtures\DummyMessage;
use Symfony\Component\Messenger\Bridge\Doctrine\Transport\Connection;

/**
 * This tests a using Doctrine PostgreSql connection without using PostgreSqlConnection
 * that gets used when use_notify is enabled.
 */
#[RequiresPhpExtension('pdo_pgsql')]
#[Group('integration')]
class DoctrinePostgreSqlRegularIntegrationTest extends TestCase
{
    private \Doctrine\DBAL\Connection $driverConnection;
    private Connection $connection;

    public function testSendBatchPreservesKeysAndSpecialCharactersAcrossStatements()
    {
        $messages = [
            'empty' => ['', []],
            42 => ['NULL', ['value' => 'NULL']],
            'special' => [" {a,b} \"c\" \\ \n é ", ['value' => 'a,"b"\\c'], 600000],
        ];
        for ($i = 0; $i < 1000; ++$i) {
            $messages['key'.$i] = ['message '.$i, []];
        }

        $ids = $this->connection->sendBatch($messages);

        $this->assertSame(array_keys($messages), array_keys($ids));
        $rows = $this->driverConnection->fetchAllAssociative('SELECT id, body, headers, created_at, available_at FROM queue_table ORDER BY id');
        $this->assertSame(array_values($ids), \array_map(\strval(...), array_column($rows, 'id')));
        $this->assertSame(array_column($messages, 0), array_column($rows, 'body'));
        $this->assertSame($messages['special'][1], json_decode($rows[2]['headers'], true));
        $this->assertSame($rows[0]['created_at'], $rows[0]['available_at']);
        $this->assertGreaterThan($rows[2]['created_at'], $rows[2]['available_at']);
        $this->assertSame(1002, $this->connection->getMessageCount());
    }

    public function testSendAndGetWithAutoSetupEnabledAndNotSetupAlready()
    {
        $this->connection->send('{"message": "Hi"}', ['type' => DummyMessage::class]);

        $encoded = $this->connection->get();
        $this->assertSame('{"message": "Hi"}', $encoded[0]['body']);
        $this->assertSame(['type' => DummyMessage::class], $encoded[0]['headers']);

        $this->assertNull($this->connection->get());
    }

    public function testSendAndGetWithAutoSetupEnabledAndSetupAlready()
    {
        $this->connection->setup();

        $this->connection->send('{"message": "Hi"}', ['type' => DummyMessage::class]);

        $encoded = $this->connection->get();
        $this->assertSame('{"message": "Hi"}', $encoded[0]['body']);
        $this->assertSame(['type' => DummyMessage::class], $encoded[0]['headers']);

        $this->assertNull($this->connection->get());
    }

    public function testSendAndGetWithSkipLockedEnabled()
    {
        $connection = new Connection(['table_name' => 'queue_table', 'skip_locked' => true], $this->driverConnection);
        $connection->setup();

        $connection->send('{"message": "Hi"}', ['type' => DummyMessage::class]);

        $encoded = $connection->get();
        $this->assertSame('{"message": "Hi"}', $encoded[0]['body']);
        $this->assertSame(['type' => DummyMessage::class], $encoded[0]['headers']);

        $this->assertNull($this->connection->get());
    }

    public function testEmptyBatchSetsUpTheTable()
    {
        $this->assertNull($this->connection->get(10));
        $this->assertSame(0, (int) $this->driverConnection->fetchOne('SELECT COUNT(*) FROM queue_table'));
    }

    public function testBatchSkipsLockedRowsAndReturnsOnlyClaimedMessagesInAvailabilityOrder()
    {
        $ids = $this->connection->sendBatch([['locked', []], ['later', []], ['earlier', ['type' => 'test']], ['delayed', [], 600000], ['busy', []], ['other queue', []]]);
        $this->driverConnection->executeStatement("UPDATE queue_table SET available_at = available_at - INTERVAL '1 minute', delivered_at = created_at - INTERVAL '2 hours' WHERE id = ?", [$ids[2]]);
        $this->driverConnection->executeStatement('UPDATE queue_table SET delivered_at = created_at WHERE id = ?', [$ids[4]]);
        $this->driverConnection->executeStatement("UPDATE queue_table SET queue_name = 'other' WHERE id = ?", [$ids[5]]);
        $other = DriverManager::getConnection($this->driverConnection->getParams(), $this->driverConnection->getConfiguration());
        $other->beginTransaction();

        try {
            $other->fetchOne('SELECT id FROM queue_table WHERE id = ? FOR UPDATE', [$ids[0]]);
            $this->driverConnection->executeStatement("SET lock_timeout = '2s'");

            $batch = $this->connection->get(3);

            $this->assertSame(['earlier', 'later'], array_column($batch, 'body'));
            $this->assertSame(['type' => 'test'], $batch[0]['headers']);
            $this->assertNotNull($batch[0]['delivered_at']);
            $this->assertNull($batch[1]['delivered_at']);
            $this->assertNull($this->connection->get(3));
        } finally {
            $other->rollBack();
            $other->close();
        }

        $this->connection->release($ids[2]);
        $this->assertSame(['earlier', 'locked'], array_column($this->connection->get(3), 'body'));
    }

    protected function setUp(): void
    {
        if (!$host = getenv('POSTGRES_HOST')) {
            $this->markTestSkipped('Missing POSTGRES_HOST env variable');
        }

        $url = "pdo-pgsql://postgres:password@$host";
        $params = (new DsnParser())->parse($url);
        $config = new Configuration();
        $config->setSchemaManagerFactory(new DefaultSchemaManagerFactory());

        $this->driverConnection = DriverManager::getConnection($params, $config);
        $this->connection = new Connection(['table_name' => 'queue_table'], $this->driverConnection);
    }

    protected function tearDown(): void
    {
        if (!isset($this->driverConnection)) {
            return;
        }
        $this->driverConnection->createSchemaManager()->dropTable('queue_table');
        $this->driverConnection->close();
    }
}
