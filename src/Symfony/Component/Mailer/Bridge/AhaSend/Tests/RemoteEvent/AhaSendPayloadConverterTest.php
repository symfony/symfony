<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Mailer\Bridge\AhaSend\Tests\RemoteEvent;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Mailer\Bridge\AhaSend\RemoteEvent\AhaSendPayloadConverter;

class AhaSendPayloadConverterTest extends TestCase
{
    #[DataProvider('provideTimestamps')]
    public function testTimestampFractionDigits(string $timestamp, string $expectedDate)
    {
        $event = (new AhaSendPayloadConverter())->convert([
            'type' => 'message.delivered',
            'timestamp' => $timestamp,
            'data' => [
                'id' => 'ahasend-message-id',
                'recipient' => 'someone@example.com',
            ],
        ]);

        $this->assertSame($expectedDate, $event->getDate()->format('Y-m-d\TH:i:s.uP'));
    }

    public static function provideTimestamps(): iterable
    {
        yield 'nine digits' => ['2024-10-27T19:37:30.928534039Z', '2024-10-27T19:37:30.928534+00:00'];
        yield 'seven digits' => ['2024-10-28T18:30:01.7994491Z', '2024-10-28T18:30:01.799449+00:00'];
        yield 'six digits' => ['2024-10-27T19:37:30.928534Z', '2024-10-27T19:37:30.928534+00:00'];
        yield 'five digits' => ['2024-10-27T19:37:30.92853Z', '2024-10-27T19:37:30.928530+00:00'];
        yield 'one digit' => ['2024-10-27T19:37:30.9Z', '2024-10-27T19:37:30.900000+00:00'];
        yield 'no fraction' => ['2024-10-27T19:37:30Z', '2024-10-27T19:37:30.000000+00:00'];
    }
}
