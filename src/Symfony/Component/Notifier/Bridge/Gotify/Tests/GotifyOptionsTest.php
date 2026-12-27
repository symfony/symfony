<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Notifier\Bridge\Gotify\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Notifier\Bridge\Gotify\GotifyOptions;
use Symfony\Component\Notifier\Notification\Notification;

/**
 * @author searchformyusername <https://github.com/searchformyusername>
 */
final class GotifyOptionsTest extends TestCase
{
    public function testToArray()
    {
        $options = new GotifyOptions()
            ->priority(5)
            ->contentType('text/markdown')
            ->clickUrl('https://example.com/orders/42')
            ->bigImageUrl('https://example.com/orders/42.png')
            ->intentUrl('https://example.com/open')
            ->extra('home::appliances::lighting::on', ['brightness' => 15]);

        $this->assertSame([
            'priority' => 5,
            'extras' => [
                'client::display' => ['contentType' => 'text/markdown'],
                'client::notification' => [
                    'click' => ['url' => 'https://example.com/orders/42'],
                    'bigImageUrl' => 'https://example.com/orders/42.png',
                ],
                'android::action' => ['onReceive' => ['intentUrl' => 'https://example.com/open']],
                'home::appliances::lighting::on' => ['brightness' => 15],
            ],
        ], $options->toArray());
    }

    public function testExtraReplacesTheValueSetUnderTheSameKey()
    {
        $options = new GotifyOptions()
            ->clickUrl('https://example.com/orders/42')
            ->extra('client::notification', ['bigImageUrl' => 'https://example.com/orders/42.png']);

        $this->assertSame(['extras' => ['client::notification' => ['bigImageUrl' => 'https://example.com/orders/42.png']]], $options->toArray());
    }

    public function testToArrayIsEmptyByDefault()
    {
        $this->assertSame([], new GotifyOptions()->toArray());
    }

    #[DataProvider('importanceProvider')]
    public function testFromNotificationMapsTheImportanceToAPriority(string $importance, int $expectedPriority)
    {
        $options = GotifyOptions::fromNotification(new Notification('Hello!')->importance($importance));

        $this->assertSame(['priority' => $expectedPriority], $options->toArray());
    }

    public static function importanceProvider(): iterable
    {
        yield [Notification::IMPORTANCE_URGENT, 10];
        yield [Notification::IMPORTANCE_HIGH, 8];
        yield [Notification::IMPORTANCE_MEDIUM, 5];
        yield [Notification::IMPORTANCE_LOW, 2];
    }
}
