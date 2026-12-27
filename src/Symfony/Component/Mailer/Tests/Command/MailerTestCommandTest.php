<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Mailer\Tests\Command;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Completion\CompletionInput;
use Symfony\Component\Console\Completion\CompletionSuggestions;
use Symfony\Component\Console\Exception\InvalidArgumentException;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Mailer\Command\MailerTestCommand;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\Email;

class MailerTestCommandTest extends TestCase
{
    public function testSendsEmail()
    {
        $from = 'from@example.com';
        $to = 'to@example.com';
        $subject = 'Foobar';
        $body = 'Lorem ipsum dolor sit amet.';

        $mailer = $this->createMock(TransportInterface::class);
        $mailer
            ->expects($this->once())
            ->method('send')
            ->with(self::callback(static fn (Email $message) => [$from, $to, $subject, $body] === [
                $message->getFrom()[0]->getAddress(),
                $message->getTo()[0]->getAddress(),
                $message->getSubject(),
                $message->getTextBody(),
            ]))
        ;

        $tester = new CommandTester(new MailerTestCommand($mailer));
        $tester->execute([
            'to' => $to,
            '--from' => $from,
            '--subject' => $subject,
            '--body' => $body,
        ]);
    }

    public function testSendsAttachments()
    {
        $mailer = $this->createMock(TransportInterface::class);
        $mailer->expects($this->once())->method('send')->willReturnCallback(function (Email $message) {
            $attachments = $message->getAttachments();
            $this->assertCount(2, $attachments);
            $this->assertSame(basename(__FILE__), $attachments[0]->getFilename());
            $this->assertSame(file_get_contents(__DIR__.'/../../LICENSE'), $attachments[1]->getBody());
        });

        $tester = new CommandTester(new MailerTestCommand($mailer));
        $tester->execute(['to' => 'to@example.com', '--attach' => [__FILE__, __DIR__.'/../../LICENSE']]);
    }

    public function testMissingAttachmentPreventsSending()
    {
        $mailer = $this->createMock(TransportInterface::class);
        $mailer->expects($this->never())->method('send');
        $tester = new CommandTester(new MailerTestCommand($mailer));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('missing.pdf');
        $tester->execute(['to' => 'to@example.com', '--attach' => [__FILE__, __DIR__.'/missing.pdf']]);
    }

    public function testCompletesAttachmentPaths()
    {
        $command = new MailerTestCommand($this->createStub(TransportInterface::class));
        $input = CompletionInput::fromTokens(['bin/console', '--attach', ''], 2);
        $input->bind($command->getDefinition());

        $command->complete($input, $suggestions = new CompletionSuggestions());

        $this->assertSame('paths', $suggestions->getPathSuggestion());
    }

    public function testUsesCustomTransport()
    {
        $transport = 'foobar';

        $mailer = $this->createMock(TransportInterface::class);
        $mailer
            ->expects($this->once())
            ->method('send')
            ->with(self::callback(static fn (Email $message) => $message->getHeaders()->getHeaderBody('X-Transport') === $transport))
        ;

        $tester = new CommandTester(new MailerTestCommand($mailer));
        $tester->execute([
            'to' => 'to@example.com',
            '--transport' => $transport,
        ]);
    }
}
