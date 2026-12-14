<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Mime\Tests\Encoder;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Mime\Encoder\IdnAddressEncoder;
use Symfony\Component\Mime\Exception\AddressEncoderException;

class IdnAddressEncoderTest extends TestCase
{
    public function testEncodeString()
    {
        $this->assertSame('test@xn--fuball-cta.test', (new IdnAddressEncoder())->encodeString('test@fußball.test'));
    }

    #[TestWith(['local@-ä.com'])]
    #[TestWith(["local@example.com\xC2\xA0"])]
    public function testThrowsOnInvalidAddress(string $invalidAddress)
    {
        $this->expectException(AddressEncoderException::class);
        (new IdnAddressEncoder())->encodeString($invalidAddress);
    }
}
