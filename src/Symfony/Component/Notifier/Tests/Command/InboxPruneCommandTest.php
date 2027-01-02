<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Notifier\Tests\Command;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Notifier\Command\InboxPruneCommand;
use Symfony\Component\Notifier\Inbox\InboxInterface;

class InboxPruneCommandTest extends TestCase
{
    #[TestWith([[], '-30 days'])]
    #[TestWith([['--read-before' => '-1 week'], '-1 week'])]
    public function testItPrunesTheReadMessages(array $input, string $expectedDate)
    {
        $readBefore = null;
        $inbox = $this->createStub(InboxInterface::class);
        $inbox->method('prune')->willReturnCallback(static function (\DateTimeInterface $date) use (&$readBefore): int {
            $readBefore = $date;

            return 1284;
        });

        $tester = new CommandTester(new Command(null, new InboxPruneCommand($inbox)));

        $this->assertSame(Command::SUCCESS, $tester->execute($input));
        $this->assertEqualsWithDelta(new \DateTimeImmutable($expectedDate), $readBefore, 60);
        $this->assertStringContainsString('[OK] Removed 1284 read messages.', $tester->getDisplay());
    }

    #[TestWith(['not a date', 'The "--read-before" option is not a valid date: "not a date".'])]
    #[TestWith(['30 days', 'The "--read-before" option must be a date in the past, "30 days" given.'])]
    #[TestWith(['9999-01-01', 'The "--read-before" option must be a date in the past, "9999-01-01" given.'])]
    public function testItRefusesAnInvalidDate(string $date, string $expectedError)
    {
        $inbox = $this->createMock(InboxInterface::class);
        $inbox->expects($this->never())->method('prune');

        $tester = new CommandTester(new Command(null, new InboxPruneCommand($inbox)));

        $this->assertSame(Command::INVALID, $tester->execute(['--read-before' => $date]));
        $this->assertStringContainsString($expectedError, preg_replace('/\s+/', ' ', $tester->getDisplay()));
    }
}
