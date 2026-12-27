<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Mime\Tests\Test\Constraint;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Constraint\LogicalNot;
use PHPUnit\Framework\ExpectationFailedException;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\Header\Headers;
use Symfony\Component\Mime\Message;
use Symfony\Component\Mime\RawMessage;
use Symfony\Component\Mime\Test\Constraint\EmailHasAttachment;

class EmailHasAttachmentTest extends TestCase
{
    public function testToString()
    {
        $this->assertSame('has attachment "invoice.pdf"', (new EmailHasAttachment('invoice.pdf'))->toString());
        $this->assertSame('has attachment "invoice.pdf" of type "application/pdf"', (new EmailHasAttachment('invoice.pdf', 'application/pdf'))->toString());
    }

    #[TestWith([true, 'invoice.pdf'])]
    #[TestWith([true, 'invoice.pdf', 'text/plain'])]
    #[TestWith([true, 'invoice.pdf', 'Application/PDF'])]
    #[TestWith([true, 'logo.png', 'image/png'])]
    #[TestWith([false, 'invoice.pdf', 'image/png'])]
    #[TestWith([false, 'Invoice.pdf'])]
    #[TestWith([false, ''])]
    public function testMatches(bool $expected, string $filename, ?string $contentType = null)
    {
        $email = (new Email())
            ->attach('first', 'invoice.pdf', 'text/plain')
            ->attach('second', 'invoice.pdf', 'application/pdf')
            ->attach('unnamed')
            ->embed('logo', 'logo.png', 'image/png');

        $this->assertSame($expected, (new EmailHasAttachment($filename, $contentType))->evaluate($email, '', true));
    }

    public function testFailureListsTheAttachments()
    {
        $email = (new Email())
            ->attach('content', 'invoice.pdf', 'application/pdf')
            ->embed('logo', 'logo.png', 'image/png');

        $this->expectException(ExpectationFailedException::class);
        $this->expectExceptionMessage('Failed asserting that the Email has attachment "report.csv" of type "text/csv", attachments found: "invoice.pdf" (application/pdf), "logo.png" (image/png).');

        (new EmailHasAttachment('report.csv', 'text/csv'))->evaluate($email);
    }

    public function testFailureWithoutAttachments()
    {
        $this->expectException(ExpectationFailedException::class);
        $this->expectExceptionMessage('Failed asserting that the Email has attachment "report.csv", no attachments found.');

        (new EmailHasAttachment('report.csv'))->evaluate(new Email());
    }

    public function testNegatedFailure()
    {
        $this->expectException(ExpectationFailedException::class);
        $this->expectExceptionMessage('Failed asserting that the Email does not have attachment "report.csv", attachments found: "report.csv" (text/csv).');

        (new LogicalNot(new EmailHasAttachment('report.csv')))->evaluate((new Email())->attach('content', 'report.csv', 'text/csv'));
    }

    #[DataProvider('provideMessagesWithoutAttachments')]
    public function testOnlyEmailsAreSupported(RawMessage $message)
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Unable to test a message attachment on a RawMessage or Message instance.');

        (new LogicalNot(new EmailHasAttachment('report.csv')))->evaluate($message);
    }

    public static function provideMessagesWithoutAttachments(): iterable
    {
        yield [new RawMessage('body')];
        yield [new Message(new Headers())];
    }
}
