<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */


namespace Symfony\Component\Notifier\EventListener;

use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Notifier\Event\MessageEvent;
use Symfony\Component\Notifier\Message\SmsMessage;
use Symfony\Component\String\UnicodeString;

/**
 * Replaces the letters and the punctuation that are not in the GSM alphabet, so that an SMS can have 160 characters instead of 70.
 *
 * Texts that would still need Unicode are not changed.
 *
 * @author Nicolas Grekas <p@tchwork.com>
 */
final class TransliterateSmsListener implements EventSubscriberInterface
{
    private const GSM_ALPHABET = '\n\f\r -_a-~¡£¤¥§¿ÄÅÆÇÉÑÖØÜßàäåæèéìñòöøùüΓΔΘΛΞΠΣΦΨΩ€';

    public function onMessage(MessageEvent $event): void
    {
        $message = $event->getMessage();

        if (!$message instanceof SmsMessage || !preg_match('/^['.self::GSM_ALPHABET.'\p{Latin}\p{Mn}\p{P}\p{Zs}]*+$/Du', $message->getSubject())) {
            return;
        }

        $subject = new UnicodeString($message->getSubject())->toString();
        try {
            $transliterated = preg_replace_callback('/[^'.self::GSM_ALPHABET.']++/u', static fn (array $m): string => new UnicodeString($m[0])->ascii(), $subject);
        } catch (\LogicException) {
            return; // the iconv() function of some systems cannot transliterate, for example with musl
        }

        // ascii() returns question marks for the characters that it does not know
        if (preg_match('/^['.self::GSM_ALPHABET.']*+$/Du', $transliterated) && substr_count($transliterated, '?') === substr_count($subject, '?')) {
            $message->subject($transliterated);
        }
    }

    public static function getSubscribedEvents(): array
    {
        return [
            MessageEvent::class => ['onMessage', -128],
        ];
    }
}
