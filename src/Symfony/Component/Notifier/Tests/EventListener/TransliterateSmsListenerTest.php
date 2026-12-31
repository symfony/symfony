<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */


namespace Symfony\Component\Notifier\Tests\EventListener;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Notifier\Event\MessageEvent;
use Symfony\Component\Notifier\EventListener\NotificationLoggerListener;
use Symfony\Component\Notifier\EventListener\TransliterateSmsListener;
use Symfony\Component\Notifier\Message\ChatMessage;
use Symfony\Component\Notifier\Message\SmsMessage;

class TransliterateSmsListenerTest extends TestCase
{
    #[DataProvider('provideTransliteratedTexts')]
    public function testLettersAndPunctuationOutsideOfTheGsmAlphabetAreReplaced(string $text, string $expected)
    {
        $message = new SmsMessage('+37255555555', $text);
        new TransliterateSmsListener()->onMessage(new MessageEvent($message));

        $this->assertSame($expected, $message->getSubject());
    }

    public static function provideTransliteratedTexts(): iterable
    {
        yield 'letters' => ['Tu reçois ta commande à la fenêtre', 'Tu recois ta commande à la fenetre'];
        yield 'letters that are not decomposable' => ['Łódź, œuf', 'Lodz, oeuf'];
        yield 'quotes, dashes and ellipsis' => ['It’s “ready” – pick it up…', 'It\'s "ready" - pick it up...'];
        yield 'non-breaking spaces' => ["Bientôt\u{A0}! 1\u{202F}000\u{A0}€", 'Bientot ! 1 000 €'];
        yield 'decomposed letters' => ["Pre\u{302}t a\u{300} 8h", 'Pret à 8h'];
        yield 'question marks of the text' => ['Prêt ? ¿Qué día?', 'Pret ? ¿Qué dia?'];
        yield 'GSM alphabet' => ["¡Hola! äöüß ñ ΔΩ {1} [2] ~ 5€\n@", "¡Hola! äöüß ñ ΔΩ {1} [2] ~ 5€\n@"];
        yield 'empty text' => ['', ''];
    }

    #[DataProvider('provideTextsThatNeedUnicode')]
    public function testTextsThatNeedUnicodeAreNotChanged(string $text)
    {
        $message = new SmsMessage('+37255555555', $text);
        new TransliterateSmsListener()->onMessage(new MessageEvent($message));

        $this->assertSame($text, $message->getSubject());
    }

    public static function provideTextsThatNeedUnicode(): iterable
    {
        yield 'Cyrillic' => ['Привет, “друг”'];
        yield 'Greek' => ['Καλημέρα…'];
        yield 'emoji' => ['C’est prêt 🎉'];
        yield 'letters and Chinese' => ['Prêt 你好'];
        yield 'punctuation without an ASCII equivalent' => ['Prêt ⁂'];
        yield 'invalid UTF-8' => ["pr\xEAt"];
    }

    public function testOnlySmsAreChanged()
    {
        $message = new ChatMessage('C’est prêt');
        new TransliterateSmsListener()->onMessage(new MessageEvent($message));

        $this->assertSame('C’est prêt', $message->getSubject());
    }

    public function testTheTextIsReplacedAfterTheListenersThatChangeItAndBeforeTheLogger()
    {
        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new TransliterateSmsListener());
        $dispatcher->addListener(MessageEvent::class, static function (MessageEvent $event) use (&$logged) {
            $logged = $event->getMessage()->getSubject();
        }, NotificationLoggerListener::getSubscribedEvents()[MessageEvent::class][1]);
        $dispatcher->addListener(MessageEvent::class, static function (MessageEvent $event) {
            $event->getMessage()->subject($event->getMessage()->getSubject().'…');
        });

        $dispatcher->dispatch(new MessageEvent(new SmsMessage('+37255555555', 'Prêt')));

        $this->assertSame('Pret...', $logged);
    }
}
