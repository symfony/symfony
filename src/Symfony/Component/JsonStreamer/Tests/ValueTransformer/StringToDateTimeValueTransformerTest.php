<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\JsonStreamer\Tests\ValueTransformer;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\IgnoreDeprecations;
use PHPUnit\Framework\TestCase;
use Symfony\Component\JsonStreamer\Exception\InvalidArgumentException;
use Symfony\Component\JsonStreamer\ValueTransformer\StringToDateTimeValueTransformer;

#[Group('legacy')]
#[IgnoreDeprecations]
class StringToDateTimeValueTransformerTest extends TestCase
{
    public function testTransform()
    {
        $valueTransformer = new StringToDateTimeValueTransformer();

        $this->assertEquals(
            new \DateTimeImmutable('2023-07-26'),
            $valueTransformer->transform('2023-07-26', []),
        );

        $this->assertEquals(
            (new \DateTimeImmutable('2023-07-26'))->setTime(0, 0),
            $valueTransformer->transform('26/07/2023 00:00:00', [StringToDateTimeValueTransformer::FORMAT_KEY => 'd/m/Y H:i:s']),
        );
    }

    public function testTransformThrowWhenInvalidJsonValue()
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The JSON value is either not an string, or an empty string, or null; you should pass a string that can be parsed with the passed format or a valid DateTime string.');

        (new StringToDateTimeValueTransformer())->transform(true, []);
    }

    public function testTransformThrowWhenInvalidDateTimeString()
    {
        $valueTransformer = new StringToDateTimeValueTransformer();

        try {
            $valueTransformer->transform('0', []);
            $this->fail(\sprintf('A "%s" exception must have been thrown.', InvalidArgumentException::class));
        } catch (InvalidArgumentException $e) {
            $this->assertEquals("Parsing datetime string \"0\" resulted in 1 errors: \nat position 0: Unexpected character", $e->getMessage());
        }

        try {
            $valueTransformer->transform('0', [StringToDateTimeValueTransformer::FORMAT_KEY => 'Y-m-d']);
            $this->fail(\sprintf('A "%s" exception must have been thrown.', InvalidArgumentException::class));
        } catch (InvalidArgumentException $e) {
            $this->assertEquals("Parsing datetime string \"0\" using format \"Y-m-d\" resulted in 1 errors: \nat position 1: Not enough data available to satisfy format", $e->getMessage());
        }
    }

    public function testTransformUnusualDates()
    {
        $valueTransformer = new StringToDateTimeValueTransformer();

        $this->assertEquals(new \DateTimeImmutable('2021-03-01'), $valueTransformer->transform('2021-02-28T24:00:00', []));
        $this->assertEquals(new \DateTimeImmutable('2021-03-01'), $valueTransformer->transform('2021-02-28 24:00:00', [StringToDateTimeValueTransformer::FORMAT_KEY => 'Y-m-d H:i:s']));
        $this->assertEquals(new \DateTimeImmutable('2020-02-29'), $valueTransformer->transform('2020-060', []));
        $this->assertSame('03-31', $valueTransformer->transform('last day of march', [])->format('m-d'));
    }

    public function testTransformThrowWhenDateDoesNotExist()
    {
        $valueTransformer = new StringToDateTimeValueTransformer();

        try {
            $valueTransformer->transform('2021-02-29', []);
            $this->fail(\sprintf('A "%s" exception must have been thrown.', InvalidArgumentException::class));
        } catch (InvalidArgumentException $e) {
            $this->assertSame('Parsing datetime string "2021-02-29" failed: the date does not exist.', $e->getMessage());
        }

        try {
            $valueTransformer->transform('2021-02-29', [StringToDateTimeValueTransformer::FORMAT_KEY => 'Y-m-d']);
            $this->fail(\sprintf('A "%s" exception must have been thrown.', InvalidArgumentException::class));
        } catch (InvalidArgumentException $e) {
            $this->assertSame('Parsing datetime string "2021-02-29" using format "Y-m-d" failed: the date does not exist.', $e->getMessage());
        }
    }

    public function testTransformThrowWhenDateTimeStringContainsNullByte()
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("Parsing datetime string \"2023-07-26\0\" using format \"Y-m-d\" failed: null bytes are not allowed.");

        (new StringToDateTimeValueTransformer())->transform("2023-07-26\0", [StringToDateTimeValueTransformer::FORMAT_KEY => 'Y-m-d']);
    }
}
