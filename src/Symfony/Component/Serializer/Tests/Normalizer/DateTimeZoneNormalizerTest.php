<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Serializer\Tests\Normalizer;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Serializer\Exception\InvalidArgumentException;
use Symfony\Component\Serializer\Exception\NotNormalizableValueException;
use Symfony\Component\Serializer\Normalizer\DateTimeZoneNormalizer;

/**
 * @author Jérôme Desjardins <jewome62@gmail.com>
 */
class DateTimeZoneNormalizerTest extends TestCase
{
    private DateTimeZoneNormalizer $normalizer;

    protected function setUp(): void
    {
        $this->normalizer = new DateTimeZoneNormalizer();
    }

    public function testSupportsNormalization()
    {
        $this->assertTrue($this->normalizer->supportsNormalization(new \DateTimeZone('UTC')));
        $this->assertFalse($this->normalizer->supportsNormalization(new \DateTimeImmutable()));
        $this->assertFalse($this->normalizer->supportsNormalization(new \stdClass()));
    }

    public function testNormalize()
    {
        $this->assertEquals('UTC', $this->normalizer->normalize(new \DateTimeZone('UTC')));
        $this->assertEquals('Asia/Tokyo', $this->normalizer->normalize(new \DateTimeZone('Asia/Tokyo')));
    }

    public function testNormalizeBadObjectTypeThrowsException()
    {
        $this->expectException(InvalidArgumentException::class);
        $this->normalizer->normalize(new \stdClass());
    }

    public function testSupportsDenormalization()
    {
        $this->assertTrue($this->normalizer->supportsDenormalization(null, \DateTimeZone::class));
        $this->assertFalse($this->normalizer->supportsDenormalization(null, \DateTimeImmutable::class));
        $this->assertFalse($this->normalizer->supportsDenormalization(null, \stdClass::class));
    }

    public function testDenormalize()
    {
        $this->assertEquals(new \DateTimeZone('UTC'), $this->normalizer->denormalize('UTC', \DateTimeZone::class, null));
        $this->assertEquals(new \DateTimeZone('Asia/Tokyo'), $this->normalizer->denormalize('Asia/Tokyo', \DateTimeZone::class, null));
    }

    #[TestWith([-5, '-05:00'])]
    #[TestWith(['+00', '+00:00'])]
    #[TestWith(['+09', '+09:00'])]
    #[TestWith(['+05:45', '+05:45'])]
    public function testDenormalizeOffset(int|string $offset, string $expected)
    {
        $this->assertSame($expected, $this->normalizer->denormalize($offset, \DateTimeZone::class)->getName());
    }

    public function testDenormalizeNullTimeZoneThrowsException()
    {
        $this->expectException(NotNormalizableValueException::class);
        $this->normalizer->denormalize(null, \DateTimeZone::class, null);
    }

    public function testDenormalizeBadTimeZoneThrowsException()
    {
        $this->expectException(NotNormalizableValueException::class);
        $this->normalizer->denormalize('Jupiter/Europa', \DateTimeZone::class, null);
    }

    public function testDenormalizeArrayThrowsException()
    {
        try {
            $this->normalizer->denormalize([], \DateTimeZone::class, null, ['deserialization_path' => 'timezone']);
            $this->fail('Expected a NotNormalizableValueException.');
        } catch (NotNormalizableValueException $e) {
            $this->assertSame('array', $e->getCurrentType());
            $this->assertSame(['string'], $e->getExpectedTypes());
            $this->assertSame('timezone', $e->getPath());
            $this->assertSame('The data is either not a string or an empty string, you should pass a string that can be parsed as a DateTimeZone.', $e->getMessage());
        }
    }

    public function testDenormalizeInvalidObjectThrowsException()
    {
        $this->expectException(NotNormalizableValueException::class);

        $this->normalizer->denormalize(new \stdClass(), \DateTimeZone::class);
    }

    public function testDenormalizeNullByteThrowsException()
    {
        $this->expectException(NotNormalizableValueException::class);
        $this->normalizer->denormalize("UTC\0", \DateTimeZone::class, null);
    }
}
