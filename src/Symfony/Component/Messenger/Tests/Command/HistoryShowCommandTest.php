<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Messenger\Tests\Command;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Exception\RuntimeException;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Messenger\Command\HistoryShowCommand;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\History\HistoryEntry;
use Symfony\Component\Messenger\Tests\Fixtures\DummyHistoryStore;
use Symfony\Component\Messenger\Tests\Fixtures\DummyMessage;
use Symfony\Component\Messenger\Transport\Serialization\PhpSerializer;

class HistoryShowCommandTest extends TestCase
{
    private string|false $colSize;
    private DummyHistoryStore $store;

    protected function setUp(): void
    {
        $this->colSize = getenv('COLUMNS');
        putenv('COLUMNS='.(200 + \strlen(\PHP_EOL)));

        $this->store = new DummyHistoryStore();
        $this->store->add(new HistoryEntry(DummyMessage::class, 'orders', new \DateTimeImmutable('2026-12-07 10:00:00'), 42, 0, null, (new PhpSerializer())->encode(new Envelope(new DummyMessage('Hey')))));
        $this->store->add(new HistoryEntry(\stdClass::class, 'invoices', new \DateTimeImmutable('2026-12-07 10:05:00'), 1300, 2, 'RuntimeException: The invoice does not exist.'));
    }

    protected function tearDown(): void
    {
        putenv($this->colSize ? 'COLUMNS='.$this->colSize : 'COLUMNS');
    }

    public function testListEntries()
    {
        $tester = new CommandTester(new HistoryShowCommand($this->store, new PhpSerializer()));
        $tester->execute([]);

        $tester->assertCommandIsSuccessful();
        $display = $tester->getDisplay(true);
        $this->assertMatchesRegularExpression('/2\s+stdClass\s+invoices\s+2026-12-07 10:05:00\s+1300 ms\s+failed\s+no/', $display);
        $this->assertMatchesRegularExpression('/1\s+'.preg_quote(DummyMessage::class, '/').'\s+orders\s+2026-12-07 10:00:00\s+42 ms\s+handled\s+yes/', $display);
        $this->assertLessThan(strpos($display, DummyMessage::class), strpos($display, 'stdClass'), 'The latest entry comes first.');
    }

    public function testListEntriesOfAClass()
    {
        $tester = new CommandTester(new HistoryShowCommand($this->store, new PhpSerializer()));
        $tester->execute(['--class-filter' => DummyMessage::class]);

        $this->assertStringContainsString(DummyMessage::class, $tester->getDisplay(true));
        $this->assertStringNotContainsString('stdClass', $tester->getDisplay(true));
    }

    public function testListLimitsTheNumberOfEntries()
    {
        $tester = new CommandTester(new HistoryShowCommand($this->store, new PhpSerializer()));
        $tester->execute(['--max' => 1]);

        $this->assertStringContainsString('stdClass', $tester->getDisplay(true));
        $this->assertStringNotContainsString(DummyMessage::class, $tester->getDisplay(true));
        $this->assertStringContainsString('Showing the 1 latest entries.', $tester->getDisplay(true));
    }

    public function testListWithoutEntries()
    {
        $tester = new CommandTester(new HistoryShowCommand(new DummyHistoryStore(), new PhpSerializer()));
        $tester->execute([]);

        $this->assertStringContainsString('No handled messages were found.', $tester->getDisplay(true));
    }

    public function testShowEntry()
    {
        $tester = new CommandTester(new HistoryShowCommand($this->store, new PhpSerializer()));
        $tester->execute(['id' => '2']);

        $display = $tester->getDisplay(true);
        $this->assertMatchesRegularExpression('/Class\s+stdClass/', $display);
        $this->assertMatchesRegularExpression('/Transport\s+invoices/', $display);
        $this->assertMatchesRegularExpression('/Retry\s+2/', $display);
        $this->assertMatchesRegularExpression('/Result\s+failed/', $display);
        $this->assertStringContainsString('RuntimeException: The invoice does not exist.', $display);
        $this->assertStringContainsString('The message was not kept, so it cannot be shown nor replayed.', $display);
    }

    public function testShowEntryDumpsTheMessageWhenVeryVerbose()
    {
        $tester = new CommandTester(new HistoryShowCommand($this->store, new PhpSerializer()));

        $tester->execute(['id' => '1']);
        $this->assertStringContainsString('Re-run command with -vv to see the message.', $tester->getDisplay(true));
        $this->assertStringNotContainsString('Hey', $tester->getDisplay(true));

        $tester->execute(['id' => '1'], ['verbosity' => OutputInterface::VERBOSITY_VERY_VERBOSE]);
        $this->assertStringContainsString('Hey', $tester->getDisplay(true));
    }

    public function testShowUnknownEntry()
    {
        $tester = new CommandTester(new HistoryShowCommand($this->store, new PhpSerializer()));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('The history entry "404" was not found.');

        $tester->execute(['id' => '404']);
    }

    public function testAnEntryCannotBeCombinedWithAClassFilter()
    {
        $tester = new CommandTester(new HistoryShowCommand($this->store, new PhpSerializer()));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('You cannot specify a history entry id when using the "--class-filter" option.');

        $tester->execute(['id' => '1', '--class-filter' => DummyMessage::class]);
    }
}
