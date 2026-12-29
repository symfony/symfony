<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Form\Tests\Extension\Core\DataTransformer;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Form\Exception\TransformationFailedException;
use Symfony\Component\Form\Extension\Core\DataTransformer\DateTimeZoneToStringTransformer;

class DateTimeZoneToStringTransformerTest extends TestCase
{
    public function testSingle()
    {
        $transformer = new DateTimeZoneToStringTransformer();

        $this->assertNull($transformer->transform(null));
        $this->assertNull($transformer->reverseTransform(null));

        $this->assertSame('Europe/Amsterdam', $transformer->transform(new \DateTimeZone('Europe/Amsterdam')));
        $this->assertEquals(new \DateTimeZone('Europe/Amsterdam'), $transformer->reverseTransform('Europe/Amsterdam'));
    }

    public function testMultiple()
    {
        $transformer = new DateTimeZoneToStringTransformer(true);

        $this->assertNull($transformer->transform(null));
        $this->assertNull($transformer->reverseTransform(null));

        $this->assertSame(['Europe/Amsterdam'], $transformer->transform([new \DateTimeZone('Europe/Amsterdam')]));
        $this->assertEquals([new \DateTimeZone('Europe/Amsterdam')], $transformer->reverseTransform(['Europe/Amsterdam']));
    }

    #[TestWith([[]])]
    #[TestWith([[2 => 'UTC', 7 => 'Asia/Tokyo']])]
    #[TestWith([['from' => 'Europe/Paris', 'to' => 'Europe/Paris']])]
    public function testMultiplePreservesKeys(array $names)
    {
        $transformer = new DateTimeZoneToStringTransformer(true);
        $zones = array_map(static fn (string $name) => new \DateTimeZone($name), $names);

        $this->assertSame($names, $transformer->transform($zones));
        $this->assertEquals($zones, $transformer->reverseTransform($names));
    }

    public function testInvalidTimezone()
    {
        $this->expectException(TransformationFailedException::class);
        (new DateTimeZoneToStringTransformer())->transform(1);
    }

    public function testUnknownTimezone()
    {
        $this->expectException(TransformationFailedException::class);
        (new DateTimeZoneToStringTransformer(true))->reverseTransform(['Foo/Bar']);
    }

    public function testTimezoneWithNullByte()
    {
        $this->expectException(TransformationFailedException::class);
        (new DateTimeZoneToStringTransformer())->reverseTransform("Europe/Amsterdam\0");
    }
}
