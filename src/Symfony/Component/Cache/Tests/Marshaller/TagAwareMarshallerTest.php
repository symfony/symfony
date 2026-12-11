<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Cache\Tests\Marshaller;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Marshaller\DefaultMarshaller;
use Symfony\Component\Cache\Marshaller\SigningMarshaller;
use Symfony\Component\Cache\Marshaller\TagAwareMarshaller;

class TagAwareMarshallerTest extends TestCase
{
    #[TestWith([['tag']])]
    #[TestWith([[]])]
    public function testSignaturesAreBoundToTheKeyOfTheItem(array $tags)
    {
        $marshaller = new TagAwareMarshaller(new SigningMarshaller(str_repeat('k', 32), new DefaultMarshaller(false)));
        $item = ['value' => 'foo', 'tags' => $tags, 'meta' => pack('VN', 1, 2)];
        $serialized = $marshaller->marshall(['a' => $item, 'b' => 'bar'], $failed);

        $this->assertSame([], $failed);
        $this->assertSame($item, $marshaller->unmarshall($serialized['a'], 'a'));
        $this->assertSame('bar', $marshaller->unmarshall($serialized['b'], 'b'));

        $this->expectException(\DomainException::class);
        $marshaller->unmarshall($serialized['a'], 'b');
    }
}
