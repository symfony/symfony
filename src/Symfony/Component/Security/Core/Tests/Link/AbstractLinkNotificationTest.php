<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Security\Core\Tests\Link;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\Notifier\Recipient\Recipient;
use Symfony\Component\Security\Core\Link\AbstractLinkNotification;
use Symfony\Component\Translation\Loader\ArrayLoader;
use Symfony\Component\Translation\Translator;
use Symfony\Contracts\Translation\TranslatorInterface;

class AbstractLinkNotificationTest extends TestCase
{
    use ClockSensitiveTrait;

    public function testTheEmailHasAButtonWithTheLink()
    {
        $email = $this->createNotification(3600)->asEmailMessage(new Recipient('jane@example.com'))->getMessage();

        $this->assertSame('jane@example.com', $email->getTo()[0]->getAddress());
        $this->assertSame('Welcome', $email->getSubject());
        $this->assertSame('Click on the link below to join the team. This link will expire in 1 hour. If you did not ask for it, you can ignore this message.', $email->getContext()['content']);
        $this->assertSame('Join the team', $email->getContext()['action_text']);
        $this->assertSame('https://example.com/join/t0ken', $email->getContext()['action_url']);
        $this->assertNull($email->getContext()['importance']);
    }

    #[TestWith([60, '1 minute'])]
    #[TestWith([3540, '59 minutes'])]
    #[TestWith([3599, '1 hour'])]
    #[TestWith([7140, '1 hour'])]
    #[TestWith([7200, '2 hours'])]
    #[TestWith([86400, '24 hours'])]
    public function testTheTextTellsWhenTheLinkExpires(int $lifetime, string $expiresIn)
    {
        $email = $this->createNotification($lifetime)->asEmailMessage(new Recipient('jane@example.com'))->getMessage();

        $this->assertStringContainsString(\sprintf(' This link will expire in %s. ', $expiresIn), $email->getContext()['content']);
    }

    public function testTheTextCanBeReplaced()
    {
        $notification = $this->createNotification(3600)->subject('Welcome back')->content('This link works for an hour.');

        $email = $notification->asEmailMessage(new Recipient('jane@example.com'))->getMessage();

        $this->assertSame('Welcome back', $email->getSubject());
        $this->assertSame('This link works for an hour.', $email->getContext()['content']);
        $this->assertSame('Join the team', $email->getContext()['action_text']);
        $this->assertSame('https://example.com/join/t0ken', $email->getContext()['action_url']);
    }

    #[TestWith([60, '1 minutę'])]
    #[TestWith([120, '2 minuty'])]
    #[TestWith([1800, '30 minut'])]
    #[TestWith([3600, '1 godzinę'])]
    #[TestWith([7200, '2 godziny'])]
    #[TestWith([18000, '5 godzin'])]
    public function testTheDefaultTextIsTranslated(int $lifetime, string $expiresIn)
    {
        $translator = new Translator('pl');
        $translator->addLoader('array', new ArrayLoader());
        $translator->addResource('array', [
            'Click on the link below to join the team.' => 'Kliknij poniższy link, aby dołączyć do zespołu.',
            'This link will expire in %count% minute.' => 'Ten link wygaśnie za %count% minutę.',
            'This link will expire in %count% minutes.' => 'Ten link wygaśnie za %count% minutę.|Ten link wygaśnie za %count% minuty.|Ten link wygaśnie za %count% minut.',
            'This link will expire in %count% hour.' => 'Ten link wygaśnie za %count% godzinę.',
            'This link will expire in %count% hours.' => 'Ten link wygaśnie za %count% godzinę.|Ten link wygaśnie za %count% godziny.|Ten link wygaśnie za %count% godzin.',
            'If you did not ask for it, you can ignore this message.' => 'Jeśli to nie była Twoja prośba, możesz zignorować tę wiadomość.',
            'Join the team' => 'Dołącz do zespołu',
        ], 'pl', 'security');

        $email = $this->createNotification($lifetime, $translator)->asEmailMessage(new Recipient('jane@example.com'))->getMessage();

        $this->assertSame(\sprintf('Kliknij poniższy link, aby dołączyć do zespołu. Ten link wygaśnie za %s. Jeśli to nie była Twoja prośba, możesz zignorować tę wiadomość.', $expiresIn), $email->getContext()['content']);
        $this->assertSame('Dołącz do zespołu', $email->getContext()['action_text']);
    }

    public function testTheDefaultTextStaysInEnglishWhenItsTranslationIsMissing()
    {
        $email = $this->createNotification(18000, new Translator('pl'))->asEmailMessage(new Recipient('jane@example.com'))->getMessage();

        $this->assertStringContainsString('This link will expire in 5 hours.', $email->getContext()['content']);
    }

    private function createNotification(int $lifetime, ?TranslatorInterface $translator = null): AbstractLinkNotification
    {
        $now = self::mockTime('2027-01-01 12:00:00 UTC')->now();

        return new class('https://example.com/join/t0ken', $now->modify(\sprintf('+%d seconds', $lifetime)), 'Welcome', ['email'], $translator, 'Click on the link below to join the team.', 'Join the team') extends AbstractLinkNotification {
        };
    }
}
