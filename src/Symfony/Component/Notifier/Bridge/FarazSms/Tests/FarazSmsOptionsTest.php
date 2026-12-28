<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Notifier\Bridge\FarazSms\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Notifier\Bridge\FarazSms\FarazSmsOptions;

class FarazSmsOptionsTest extends TestCase
{
    public function testFarazSmsOptions()
    {
        $options = (new FarazSmsOptions())
            ->patternCode('otp-pattern')
            ->attributes(['code' => '123456']);

        self::assertSame([
            'code' => 'otp-pattern',
            'attributes' => ['code' => '123456'],
        ], $options->toArray());
    }
}
