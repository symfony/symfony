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
    #[TestWith(['test@fußball.test', 'test@xn--fuball-cta.test'])]
    #[TestWith(['test@EXAMPLE.org', 'test@EXAMPLE.org'])]
    #[TestWith(['élise@EXAMPLE.org', 'élise@EXAMPLE.org'])]
    #[TestWith(['"sales@équipe"@EXAMPLE.org', '"sales@équipe"@EXAMPLE.org'])]
    #[TestWith(['"sales@équipe"@fußball.test', '"sales@équipe"@xn--fuball-cta.test'])]
    #[TestWith(['élise', 'élise'])]
    public function testEncodeString(string $address, string $expected)
    {
        $this->assertSame($expected, (new IdnAddressEncoder())->encodeString($address));
    }

    #[TestWith(['local@-ä.com'])]
    #[TestWith(["local@example.com\xC2\xA0"])]
    public function testThrowsOnInvalidAddress(string $invalidAddress)
    {
        $this->expectException(AddressEncoderException::class);
        (new IdnAddressEncoder())->encodeString($invalidAddress);
    }
}
