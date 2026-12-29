<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Notifier\Bridge\Pushover\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Notifier\Bridge\Pushover\PushoverOptions;
use Symfony\Component\Notifier\Exception\InvalidArgumentException;

final class PushoverOptionsTest extends TestCase
{
    public function testSound()
    {
        $this->assertSame(['sound' => 'updown'], (new PushoverOptions())->sound('updown')->toArray());
    }

    public function testInvalidSound()
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Pushover notification sound must be one of');

        (new PushoverOptions())->sound('invalid');
    }
}
