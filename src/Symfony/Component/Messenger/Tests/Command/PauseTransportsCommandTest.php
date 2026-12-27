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

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Console\Tester\CommandCompletionTester;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Messenger\Command\PauseTransportsCommand;
use Symfony\Component\Messenger\Command\ResumeTransportsCommand;
use Symfony\Component\Messenger\Exception\InvalidArgumentException;
use Symfony\Component\Messenger\TransportPauser;

class PauseTransportsCommandTest extends TestCase
{
    public function testPauseThenResume()
    {
        $pauser = new TransportPauser(new ArrayAdapter(), ['async', 'emails', 'payments']);

        $tester = new CommandTester(new PauseTransportsCommand($pauser));
        $tester->execute(['transports' => ['async', 'emails']], ['capture_stderr_separately' => true]);

        $tester->assertCommandIsSuccessful();
        $this->assertStringContainsString('Workers now skip "async", "emails".', $tester->getDisplay());
        $this->assertTrue($pauser->isPaused('async'));
        $this->assertTrue($pauser->isPaused('emails'));
        $this->assertFalse($pauser->isPaused('payments'));

        $tester = new CommandTester(new ResumeTransportsCommand($pauser));
        $tester->execute(['transports' => ['emails']], ['capture_stderr_separately' => true]);

        $tester->assertCommandIsSuccessful();
        $this->assertStringContainsString('Workers now consume "emails" again.', $tester->getDisplay());
        $this->assertTrue($pauser->isPaused('async'));
        $this->assertFalse($pauser->isPaused('emails'));
    }

    /**
     * @param class-string<PauseTransportsCommand|ResumeTransportsCommand> $commandClass
     */
    #[TestWith([PauseTransportsCommand::class])]
    #[TestWith([ResumeTransportsCommand::class])]
    public function testUnknownTransport(string $commandClass)
    {
        $tester = new CommandTester(new $commandClass(new TransportPauser(new ArrayAdapter(), ['async'])));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The transport "emial" does not exist or is synchronous. Valid transports are: "async".');

        $tester->execute(['transports' => ['emial']]);
    }

    /**
     * @param class-string<PauseTransportsCommand|ResumeTransportsCommand> $commandClass
     */
    #[TestWith([PauseTransportsCommand::class])]
    #[TestWith([ResumeTransportsCommand::class])]
    public function testCompletion(string $commandClass)
    {
        $transportNames = ['async', 'emails', 'payments'];
        $tester = new CommandCompletionTester(new $commandClass(new TransportPauser(new ArrayAdapter(), $transportNames), $transportNames));

        $this->assertSame($transportNames, $tester->complete(['']));
        $this->assertSame(['emails', 'payments'], array_values($tester->complete(['async', ''])));
    }
}
