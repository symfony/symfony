<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Notifier\Tests\Inbox;

use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Platforms\MySQL80Platform;
use Doctrine\DBAL\Platforms\SQLServerPlatform;
use Doctrine\DBAL\Schema\DefaultSchemaManagerFactory;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Tools\DsnParser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Notifier\Exception\InvalidArgumentException;
use Symfony\Component\Notifier\Inbox\DoctrineDbalInbox;
use Symfony\Component\Notifier\Inbox\InboxMessage;
use Symfony\Component\Notifier\Inbox\StoredInboxMessage;
use Symfony\Component\Notifier\Notification\Notification;
use Symfony\Component\Notifier\Recipient\InboxRecipientInterface;

#[RequiresPhpExtension('pdo_sqlite')]
class DoctrineDbalInboxTest extends TestCase
{
    private Connection $connection;
    private MockClock $clock;
    private DoctrineDbalInbox $inbox;
    private InboxRecipientInterface $alice;
    private InboxRecipientInterface $bob;
    private string $timezone;

    protected function setUp(): void
    {
        $this->timezone = date_default_timezone_get();
        date_default_timezone_set('Europe/Berlin');

        $config = new Configuration();
        $config->setSchemaManagerFactory(new DefaultSchemaManagerFactory());
        $this->connection = DriverManager::getConnection(new DsnParser()->parse(getenv('NOTIFIER_DOCTRINE_DSN') ?: 'pdo-sqlite://:memory:'), $config);
        $this->connection->executeStatement('DROP TABLE IF EXISTS notifier_inbox');

        $this->clock = new MockClock('2026-10-25 00:30:00 UTC');
        $this->inbox = new DoctrineDbalInbox($this->connection, 'notifier_inbox', $this->clock);
        $this->inbox->createTable();
        $this->alice = new DoctrineDbalInboxTestRecipient('alice');
        $this->bob = new DoctrineDbalInboxTestRecipient('bob');
    }

    protected function tearDown(): void
    {
        $this->connection->executeStatement('DROP TABLE IF EXISTS notifier_inbox');
        $this->connection->close();
        date_default_timezone_set($this->timezone);
    }

    public function testAStoredMessageIsReadBack()
    {
        $context = ['comment' => 42, 'ratio' => 1.0, 'url' => 'https://example.com/ü', 'nested' => ['a' => null]];
        $this->inbox->add($this->alice, new InboxMessage('Hello', 'World', Notification::IMPORTANCE_LOW, 'greeting', $context));

        [$message] = $this->inbox->list($this->alice);

        $this->assertSame('Hello', $message->subject);
        $this->assertSame('World', $message->content);
        $this->assertSame(Notification::IMPORTANCE_LOW, $message->importance);
        $this->assertSame('greeting', $message->type);
        $this->assertSame($context, $message->context);
        $this->assertNull($message->readAt);
        $this->assertEquals($message, $this->inbox->find($this->alice, $message->id));
    }

    public function testDatesSurviveTheEndOfDaylightSavingTime()
    {
        $this->inbox->add($this->alice, new InboxMessage('Before'));
        $this->clock->modify('+1 hour');
        $this->inbox->add($this->alice, new InboxMessage('After'));
        $this->inbox->markAsRead($this->alice);

        [$after, $before] = $this->inbox->list($this->alice);

        $this->assertSame('2026-10-25T02:30:00+02:00', $before->createdAt->format(\DATE_ATOM));
        $this->assertSame('2026-10-25T02:30:00+01:00', $after->createdAt->format(\DATE_ATOM));
        $this->assertSame('2026-10-25T02:30:00+01:00', $before->readAt->format(\DATE_ATOM));
    }

    public function testTheNewestMessagesComeFirst()
    {
        foreach (['1', '2', '3', '4'] as $subject) {
            $this->inbox->add($this->alice, new InboxMessage($subject));
        }
        $this->inbox->add($this->bob, new InboxMessage('Bob'));

        $this->assertSame(['4', '3', '2', '1'], self::subjects($this->inbox->list($this->alice)));
        $this->assertSame(['4', '3'], self::subjects($this->inbox->list($this->alice, 2)));
        $this->assertSame(['2', '1'], self::subjects($this->inbox->list($this->alice, 2, 2)));
        $this->assertSame(['2', '1'], self::subjects($this->inbox->list($this->alice, null, 2)));
        $this->assertSame(['Bob'], self::subjects($this->inbox->list($this->bob)));
    }

    #[TestWith([0, 0, 'The limit must be greater than 0, "0" given.'])]
    #[TestWith([-1, 0, 'The limit must be greater than 0, "-1" given.'])]
    #[TestWith([null, -1, 'The offset must be greater than or equal to 0, "-1" given.'])]
    public function testListRefusesAnInvalidRange(?int $limit, int $offset, string $message)
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        $this->inbox->list($this->alice, $limit, $offset);
    }

    public function testMessagesAreMarkedAsRead()
    {
        foreach (['1', '2', '3'] as $subject) {
            $this->inbox->add($this->alice, new InboxMessage($subject));
        }
        $this->assertSame(3, $this->inbox->countUnread($this->alice));

        [$third, $second, $first] = $this->inbox->list($this->alice);
        $this->inbox->markAsRead($this->alice, []);
        $this->assertSame(3, $this->inbox->countUnread($this->alice));

        $this->inbox->markAsRead($this->alice, [$first->id, $third->id]);
        $this->assertSame(1, $this->inbox->countUnread($this->alice));
        $this->assertSame(['2'], self::subjects($this->inbox->list($this->alice, null, 0, true)));
        $this->assertEquals($this->clock->now(), $this->inbox->find($this->alice, $first->id)->readAt);
        $this->assertNull($this->inbox->find($this->alice, $second->id)->readAt);
    }

    public function testMarkingAllMessagesKeepsTheDateOfTheOnesAlreadyRead()
    {
        $this->inbox->add($this->alice, new InboxMessage('1'));
        $this->inbox->add($this->alice, new InboxMessage('2'));
        $this->inbox->add($this->bob, new InboxMessage('Bob'));
        [$second, $first] = $this->inbox->list($this->alice);

        $this->inbox->markAsRead($this->alice, [$first->id]);
        $firstReadAt = $this->clock->now();
        $this->clock->modify('+5 minutes');
        $this->inbox->markAsRead($this->alice);

        $this->assertSame(0, $this->inbox->countUnread($this->alice));
        $this->assertSame(1, $this->inbox->countUnread($this->bob));
        $this->assertEquals($firstReadAt, $this->inbox->find($this->alice, $first->id)->readAt);
        $this->assertEquals($this->clock->now(), $this->inbox->find($this->alice, $second->id)->readAt);
    }

    public function testARecipientCannotAccessTheMessagesOfAnother()
    {
        $this->inbox->add($this->alice, new InboxMessage('Private'));
        [$message] = $this->inbox->list($this->alice);

        foreach (['bob', 'Alice', 'alicé', ''] as $id) {
            $other = new DoctrineDbalInboxTestRecipient($id);
            $this->inbox->markAsRead($other, [$message->id]);
            $this->inbox->markAsRead($other);

            $this->assertNull($this->inbox->find($other, $message->id), $id);
            $this->assertSame([], $this->inbox->list($other), $id);
            $this->assertSame(0, $this->inbox->countUnread($other), $id);
        }

        $this->assertSame(1, $this->inbox->countUnread($this->alice));
    }

    #[TestWith([''])]
    #[TestWith(['0'])]
    #[TestWith(['abc'])]
    #[TestWith(['1 OR 1=1'])]
    #[TestWith(['01'])]
    #[TestWith(['99999999999999999999999'])]
    public function testAMalformedIdMatchesNoMessage(string $id)
    {
        $this->inbox->add($this->alice, new InboxMessage('Hello'));

        $this->inbox->markAsRead($this->alice, [$id]);

        $this->assertNull($this->inbox->find($this->alice, $id));
        $this->assertSame(1, $this->inbox->countUnread($this->alice));
    }

    public function testPruneRemovesTheMessagesReadBeforeADate()
    {
        $this->inbox->add($this->alice, new InboxMessage('Read long ago'));
        $this->inbox->add($this->bob, new InboxMessage('Read long ago too'));
        $this->inbox->markAsRead($this->alice);
        $this->inbox->markAsRead($this->bob);
        $this->inbox->add($this->alice, new InboxMessage('Never read'));

        $this->clock->modify('+10 days');
        $this->inbox->add($this->bob, new InboxMessage('Just read'));
        $this->inbox->markAsRead($this->bob);

        $this->assertSame(2, $this->inbox->prune($this->clock->now()));
        $this->assertSame(['Never read'], self::subjects($this->inbox->list($this->alice)));
        $this->assertSame(['Just read'], self::subjects($this->inbox->list($this->bob)));
    }

    public function testAMessageIsStoredInTheTransactionOfTheCaller()
    {
        $this->connection->beginTransaction();
        $this->inbox->add($this->alice, new InboxMessage('Hello'));
        $this->connection->rollBack();

        $this->assertSame([], $this->inbox->list($this->alice));
    }

    public function testConfigureSchemaAddsTheTable()
    {
        $schema = $this->inbox->configureSchema(new Schema(), $this->connection, static fn () => false);

        $this->assertTrue($schema->hasTable('notifier_inbox'));
        $this->assertSame($schema, $this->inbox->configureSchema($schema, $this->connection, static fn () => true));
    }

    public function testConfigureSchemaSkipsAnotherDatabase()
    {
        $other = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);

        $this->assertFalse($this->inbox->configureSchema(new Schema(), $other, static fn () => false)->hasTable('notifier_inbox'));
        $this->assertTrue($this->inbox->configureSchema(new Schema(), $other, static fn () => true)->hasTable('notifier_inbox'));
    }

    #[DataProvider('providePlatformsWithCaseInsensitiveStrings')]
    public function testRecipientIdsAreComparedByBytes(AbstractPlatform $platform, string $expectedColumn)
    {
        $connection = $this->createStub(Connection::class);
        $connection->method('getDatabasePlatform')->willReturn($platform);

        $schema = new DoctrineDbalInbox($connection)->configureSchema(new Schema(), $connection, static fn () => true);

        $this->assertStringContainsString($expectedColumn, implode("\n", $schema->toSql($platform)));
    }

    public static function providePlatformsWithCaseInsensitiveStrings(): iterable
    {
        yield 'MySQL' => [new MySQL80Platform(), 'recipient_id VARBINARY(190) NOT NULL'];
        yield 'SQL Server' => [new SQLServerPlatform(), 'recipient_id NVARCHAR(190) COLLATE Latin1_General_BIN2 NOT NULL'];
    }

    /**
     * @param list<StoredInboxMessage> $messages
     *
     * @return list<string>
     */
    private static function subjects(array $messages): array
    {
        return array_map(static fn (StoredInboxMessage $message) => $message->subject, $messages);
    }
}

class DoctrineDbalInboxTestRecipient implements InboxRecipientInterface
{
    public function __construct(
        private string $id,
    ) {
    }

    public function getInboxId(): string
    {
        return $this->id;
    }
}
