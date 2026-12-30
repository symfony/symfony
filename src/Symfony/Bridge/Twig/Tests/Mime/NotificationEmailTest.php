<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Bridge\Twig\Tests\Mime;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Bridge\Twig\Mime\NotificationEmail;
use Symfony\Bridge\Twig\Mime\WrappedTemplatedEmail;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;

class NotificationEmailTest extends TestCase
{
    public function test()
    {
        $email = (new NotificationEmail())
            ->markdown('Foo')
            ->exception(new \Exception())
            ->importance(NotificationEmail::IMPORTANCE_HIGH)
            ->action('Bar', 'http://example.com/')
            ->context(['a' => 'b'])
        ;

        $this->assertEquals([
            'importance' => NotificationEmail::IMPORTANCE_HIGH,
            'content' => 'Foo',
            'exception' => true,
            'action_text' => 'Bar',
            'action_url' => 'http://example.com/',
            'markdown' => true,
            'raw' => false,
            'a' => 'b',
            'footer_text' => 'Notification email sent by Symfony',
        ], $email->getContext());
    }

    public function testSerialize()
    {
        $email = unserialize(serialize((new NotificationEmail())
            ->content('Foo', true)
            ->exception(new \Exception())
            ->importance(NotificationEmail::IMPORTANCE_HIGH)
            ->action('Bar', 'http://example.com/')
            ->context(['a' => 'b'])
            ->theme('example')
        ));
        $this->assertEquals([
            'importance' => NotificationEmail::IMPORTANCE_HIGH,
            'content' => 'Foo',
            'exception' => true,
            'action_text' => 'Bar',
            'action_url' => 'http://example.com/',
            'markdown' => false,
            'raw' => true,
            'a' => 'b',
            'footer_text' => 'Notification email sent by Symfony',
        ], $email->getContext());

        $this->assertSame('@email/example/notification/body.html.twig', $email->getHtmlTemplate());
    }

    public function testTheme()
    {
        $email = (new NotificationEmail())->theme('mine');
        $this->assertSame('@email/mine/notification/body.html.twig', $email->getHtmlTemplate());
        $this->assertSame('@email/mine/notification/body.txt.twig', $email->getTextTemplate());
    }

    public function testTextTemplateWithException()
    {
        $loader = new FilesystemLoader();
        $loader->addPath(\dirname(__DIR__, 2).'/Resources/views/Email', 'email');
        $email = (new NotificationEmail())
            ->content('Foo')
            ->exception(new \Exception('Bar'))
        ;

        $twig = new Environment($loader);
        $text = $twig->render($email->getTextTemplate(), ['email' => new WrappedTemplatedEmail($twig, $email)] + $email->getContext());

        $this->assertSame(['Bar', 'Foo', 'Exception stack trace attached.'], preg_split('/\R+/', trim($text)));
    }

    public function testSubject()
    {
        $email = (new NotificationEmail())->from('me@example.com')->subject('Foo');
        $headers = $email->getPreparedHeaders();
        $this->assertSame('[LOW] Foo', $headers->get('Subject')->getValue());
    }

    #[DataProvider('provideImportances')]
    public function testImportanceSetsThePriorityHeader(string $importance, string $expectedPriority)
    {
        $email = (new NotificationEmail())->from('me@example.com')->importance($importance);

        $this->assertSame($expectedPriority, $email->getPreparedHeaders()->get('X-Priority')?->getValue());
    }

    public static function provideImportances(): iterable
    {
        yield [NotificationEmail::IMPORTANCE_URGENT, '1 (Highest)'];
        yield [NotificationEmail::IMPORTANCE_HIGH, '2 (High)'];
        yield [NotificationEmail::IMPORTANCE_MEDIUM, '3 (Normal)'];
        yield [NotificationEmail::IMPORTANCE_LOW, '4 (Low)'];
    }

    public function testExplicitPriorityWinsOverImportance()
    {
        $email = (new NotificationEmail())
            ->from('me@example.com')
            ->importance(NotificationEmail::IMPORTANCE_LOW)
            ->priority(NotificationEmail::PRIORITY_HIGHEST)
        ;

        $this->assertSame('1 (Highest)', $email->getPreparedHeaders()->get('X-Priority')->getValue());
        $this->assertSame('1 (Highest)', $email->getPreparedHeaders()->get('X-Priority')->getValue());
    }

    public function testPublicMail()
    {
        $email = NotificationEmail::asPublicEmail()
            ->markdown('Foo')
            ->action('Bar', 'http://example.com/')
            ->context(['a' => 'b'])
        ;

        $this->assertEquals([
            'importance' => null,
            'content' => 'Foo',
            'exception' => false,
            'action_text' => 'Bar',
            'action_url' => 'http://example.com/',
            'markdown' => true,
            'raw' => false,
            'a' => 'b',
            'footer_text' => null,
        ], $email->getContext());

        $email = (new NotificationEmail())
            ->markAsPublic()
            ->markdown('Foo')
            ->action('Bar', 'http://example.com/')
            ->context(['a' => 'b'])
        ;

        $this->assertEquals([
            'importance' => null,
            'content' => 'Foo',
            'exception' => false,
            'action_text' => 'Bar',
            'action_url' => 'http://example.com/',
            'markdown' => true,
            'raw' => false,
            'a' => 'b',
            'footer_text' => null,
        ], $email->getContext());
    }

    public function testPublicMailSubject()
    {
        $email = NotificationEmail::asPublicEmail()->from('me@example.com')->subject('Foo');
        $headers = $email->getPreparedHeaders();
        $this->assertSame('Foo', $headers->get('Subject')->getValue());

        $email = (new NotificationEmail())->markAsPublic()->from('me@example.com')->subject('Foo');
        $headers = $email->getPreparedHeaders();
        $this->assertSame('Foo', $headers->get('Subject')->getValue());
    }

    public function testPublicMailHasNoPriorityHeader()
    {
        $email = NotificationEmail::asPublicEmail()->from('me@example.com');

        $this->assertFalse($email->getPreparedHeaders()->has('X-Priority'));
        $this->assertFalse($email->getPreparedHeaders()->has('X-Priority'));
    }

    public function testContext()
    {
        $email = new NotificationEmail();
        $email->context(['some' => 'context']);

        $this->assertSame([
            'importance' => NotificationEmail::IMPORTANCE_LOW,
            'content' => '',
            'exception' => false,
            'action_text' => null,
            'action_url' => null,
            'markdown' => false,
            'raw' => false,
            'footer_text' => 'Notification email sent by Symfony',
            'some' => 'context',
        ], $email->getContext());

        $context = $email->getContext();
        $context['foo'] = 'bar';
        $email->context($context);

        $this->assertSame([
            'importance' => NotificationEmail::IMPORTANCE_LOW,
            'content' => '',
            'exception' => false,
            'action_text' => null,
            'action_url' => null,
            'markdown' => false,
            'raw' => false,
            'footer_text' => 'Notification email sent by Symfony',
            'some' => 'context',
            'foo' => 'bar',
        ], $email->getContext());

        $email->action('Action Text', 'Action URL');

        $this->assertSame([
            'importance' => NotificationEmail::IMPORTANCE_LOW,
            'content' => '',
            'exception' => false,
            'action_text' => 'Action Text',
            'action_url' => 'Action URL',
            'markdown' => false,
            'raw' => false,
            'footer_text' => 'Notification email sent by Symfony',
            'some' => 'context',
            'foo' => 'bar',
        ], $email->getContext());
    }
}
