<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Bridge\Monolog\Tests\Formatter;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Bridge\Monolog\Formatter\ConsoleFormatter;
use Symfony\Bridge\Monolog\Tests\RecordFactory;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\VarDumper\Cloner\VarCloner;

class ConsoleFormatterTest extends TestCase
{
    public function testFormat()
    {
        $record = RecordFactory::create(datetime: new \DateTimeImmutable('2013-01-13 12:34:56 Europe/Berlin'));
        $formatter = new ConsoleFormatter();

        self::assertSame("12:34:56 <fg=cyan>WARNING  </> <comment>[test]</> test\n", $formatter->format($record));
    }

    public function testItEscapesTheRecordFields()
    {
        $formatter = new ConsoleFormatter(['colors' => false]);

        $record = RecordFactory::create(message: "SELECT * FROM t WHERE a < 1 AND b > 2\033[2J\u{9b}2J", channel: '<fg=red>app</>');

        $output = $formatter->format($record);

        $this->assertStringNotContainsString("\033", $output);
        $this->assertStringNotContainsString("\u{9b}", $output);
        $this->assertStringContainsString('['.OutputFormatter::escape('<fg=red>app</>').']', $output);
        $this->assertStringContainsString(OutputFormatter::escape('SELECT * FROM t WHERE a < 1 AND b > 2'), $output);
    }

    public function testItEscapesTheDumpedContext()
    {
        $formatter = new ConsoleFormatter(['colors' => false]);

        $record = RecordFactory::create(context: ['user' => '<fg=red>alice</>']);

        $this->assertStringContainsString(OutputFormatter::escape('"user" => "<fg=red>alice</>"'), $formatter->format($record));
    }

    public function testItKeepsTheMarkupAroundReplacedPlaceholders()
    {
        $formatter = new ConsoleFormatter(['colors' => false]);

        $record = RecordFactory::create(message: 'Hello {user}', context: ['user' => '<fg=red>alice</>']);

        $this->assertStringContainsString('Hello <comment>'.OutputFormatter::escape('<fg=red>alice</>').'</>', $formatter->format($record));
    }

    #[TestWith(['say "hi"', 'say "hi"'])]
    #[TestWith(['"alice"', '"alice"'])]
    #[TestWith(['"', '"'])]
    #[TestWith(["\"a\nb\"", '"a\nb"'])]
    #[TestWith(["a\nb", 'a\nb'])]
    public function testPlaceholderKeepsTheQuotesOfTheValue(string $value, string $expected)
    {
        $formatter = new ConsoleFormatter(['colors' => false]);

        $record = RecordFactory::create('warning', 'Hello {user}', 'test', ['user' => $value]);

        $this->assertStringContainsString('Hello <comment>'.$expected.'</>', $formatter->format($record));
    }

    public function testRemovingControlCharactersDoesNotCreatePlaceholders()
    {
        $formatter = new ConsoleFormatter(['colors' => false, 'format' => '%message%']);
        $record = RecordFactory::create(message: "Hello {user} and {user\x01} and {user\u{80}}", context: ['user' => 'alice']);

        $this->assertSame('Hello <comment>alice</> and {user} and {user}', $formatter->format($record));
    }

    public function testRemovingControlCharactersDoesNotCreateOthers()
    {
        $formatter = new ConsoleFormatter(['colors' => false, 'format' => '%message%']);
        $record = RecordFactory::create(message: "a\xC2\xC2\x9B\x9B31m b\xC2\x00\x9B31m c\xC2\x1B\x9B31m");

        $this->assertSame("a\xC231m b31m c31m", $formatter->format($record));
    }

    public function testEmptyPlaceholdersDoNotCreateControlCharacters()
    {
        $formatter = new ConsoleFormatter(['colors' => false, 'format' => '%message%']);
        $record = RecordFactory::create(message: "a\xC2{x}\x9B31m b\xC2\x00\xC2\x00\x9B{x}\x9B31m", context: ['x' => '']);

        $this->assertSame("a\x9B31m b\x9B31m", (new OutputFormatter())->format($formatter->format($record)));
    }

    public function testPlaceholderWithManyContextKeys()
    {
        $formatter = new ConsoleFormatter(['colors' => false, 'format' => '%message%']);
        $record = RecordFactory::create(message: "Hello {user}, \x000\x00 and \x0020000\x00", context: array_fill(0, 20000, null) + ['user' => 'alice']);

        $this->assertSame('Hello <comment>alice</>, 0 and 20000', $formatter->format($record));
    }

    public function testPlaceholderInMessageWithDataContext()
    {
        $formatter = new ConsoleFormatter(['colors' => false]);

        // LogRecord::$context must be an array, so the Data object is nested inside it
        $record = RecordFactory::create(message: 'Hello {user}', context: ['user' => (new VarCloner())->cloneVar('alice')]);

        self::assertStringContainsString('Hello <comment>alice</>', $formatter->format($record));
    }
}
