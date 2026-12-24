<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\JsonStreamer\Tests\Transformer;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\JsonStreamer\Exception\InvalidArgumentException;
use Symfony\Component\JsonStreamer\Transformer\DateTimeValueObjectTransformer;

class DateTimeValueObjectTransformerTest extends TestCase
{
    public function testTransform()
    {
        $transformer = new DateTimeValueObjectTransformer();

        $this->assertSame(
            '2023-07-26T00:00:00+00:00',
            $transformer->transform(new \DateTimeImmutable('2023-07-26', new \DateTimeZone('UTC')), []),
        );

        $this->assertSame(
            '26/07/2023 00:00:00',
            $transformer->transform((new \DateTimeImmutable('2023-07-26', new \DateTimeZone('UTC')))->setTime(0, 0), [DateTimeValueObjectTransformer::FORMAT_KEY => 'd/m/Y H:i:s']),
        );
    }

    public function testTransformWithTimezone()
    {
        $transformer = new DateTimeValueObjectTransformer();

        $this->assertSame(
            '2016-12-01T09:00:00+09:00',
            $transformer->transform(new \DateTimeImmutable('2016/12/01', new \DateTimeZone('UTC')), [
                DateTimeValueObjectTransformer::TIMEZONE_KEY => new \DateTimeZone('Asia/Tokyo'),
            ]),
        );

        $this->assertSame(
            '2016-12-01T00:00:00+09:00',
            $transformer->transform(new \DateTimeImmutable('2016/12/01', new \DateTimeZone('Asia/Tokyo')), [
                DateTimeValueObjectTransformer::TIMEZONE_KEY => new \DateTimeZone('Asia/Tokyo'),
            ]),
        );

        $this->assertSame(
            '2016-12-01T09:00:00+09:00',
            $transformer->transform(new \DateTimeImmutable('2016/12/01', new \DateTimeZone('UTC')), [
                DateTimeValueObjectTransformer::TIMEZONE_KEY => 'Asia/Tokyo',
            ]),
        );
    }

    public function testTransformThrowWhenInvalidNativeValue()
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The native value must implement the "\DateTimeInterface".');

        (new DateTimeValueObjectTransformer())->transform(new \stdClass(), []);
    }

    #[DataProvider('invalidTimezoneDataProvider')]
    public function testTransformThrowWhenInvalidTimezone(mixed $timezone, string $given)
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(\sprintf('The "date_time_timezone" option must be a valid timezone, "%s" given.', $given));

        (new DateTimeValueObjectTransformer())->transform(new \DateTimeImmutable(), [DateTimeValueObjectTransformer::TIMEZONE_KEY => $timezone]);
    }

    #[DataProvider('invalidTimezoneDataProvider')]
    public function testReverseTransformThrowWhenInvalidTimezone(mixed $timezone, string $given)
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(\sprintf('The "date_time_timezone" option must be a valid timezone, "%s" given.', $given));

        (new DateTimeValueObjectTransformer())->reverseTransform('2023-07-26', [DateTimeValueObjectTransformer::TIMEZONE_KEY => $timezone]);
    }

    /**
     * @return iterable<array{0: mixed, 1: string}>
     */
    public static function invalidTimezoneDataProvider(): iterable
    {
        yield ['Not/AZone', 'Not/AZone'];
        yield ["Europe\0/Paris", "Europe\0/Paris"];
        yield [new \stdClass(), 'stdClass'];
    }

    public function testReverseTransform()
    {
        $transformer = new DateTimeValueObjectTransformer();

        $this->assertEquals(
            new \DateTimeImmutable('2023-07-26'),
            $transformer->reverseTransform('2023-07-26', []),
        );

        $this->assertEquals(
            (new \DateTimeImmutable('2023-07-26'))->setTime(0, 0),
            $transformer->reverseTransform('26/07/2023 00:00:00', [DateTimeValueObjectTransformer::FORMAT_KEY => 'd/m/Y H:i:s']),
        );
    }

    public function testReverseTransformWithTimezone()
    {
        $transformer = new DateTimeValueObjectTransformer();

        $this->assertEquals(
            new \DateTimeImmutable('2016/12/01 17:35:00', new \DateTimeZone('Asia/Tokyo')),
            $transformer->reverseTransform('2016/12/01 17:35:00', [
                DateTimeValueObjectTransformer::FORMAT_KEY => 'Y/m/d H:i:s',
                DateTimeValueObjectTransformer::TIMEZONE_KEY => new \DateTimeZone('Asia/Tokyo'),
            ]),
        );

        $this->assertEquals(
            new \DateTimeImmutable('2016/12/01 17:35:00', new \DateTimeZone('Asia/Tokyo')),
            $transformer->reverseTransform('2016/12/01 17:35:00', [
                DateTimeValueObjectTransformer::FORMAT_KEY => 'Y/m/d H:i:s',
                DateTimeValueObjectTransformer::TIMEZONE_KEY => 'Asia/Tokyo',
            ]),
        );

        $this->assertEquals(
            new \DateTimeImmutable('2016/12/01 17:35:00', new \DateTimeZone('Asia/Tokyo')),
            $transformer->reverseTransform('2016/12/01 17:35:00', [
                DateTimeValueObjectTransformer::TIMEZONE_KEY => new \DateTimeZone('Asia/Tokyo'),
            ]),
        );
    }

    public function testReverseTransformThrowWhenInvalidJsonValue()
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The JSON value is either not an string, or an empty string; you should pass a string that can be parsed with the passed format or a valid DateTime string.');

        (new DateTimeValueObjectTransformer())->reverseTransform('', []);
    }

    public function testReverseTransformThrowWhenInvalidDateTimeString()
    {
        $valueTransformer = new DateTimeValueObjectTransformer();

        try {
            $valueTransformer->reverseTransform('0', []);
            $this->fail(\sprintf('A "%s" exception must have been thrown.', InvalidArgumentException::class));
        } catch (InvalidArgumentException $e) {
            $this->assertEquals("Parsing datetime string \"0\" resulted in 1 errors: \nat position 0: Unexpected character", $e->getMessage());
        }

        try {
            $valueTransformer->reverseTransform('0', [DateTimeValueObjectTransformer::FORMAT_KEY => 'Y-m-d']);
            $this->fail(\sprintf('A "%s" exception must have been thrown.', InvalidArgumentException::class));
        } catch (InvalidArgumentException $e) {
            $this->assertEquals("Parsing datetime string \"0\" using format \"Y-m-d\" resulted in 1 errors: \nat position 1: Not enough data available to satisfy format", $e->getMessage());
        }
    }

    public function testReverseTransformUnusualDates()
    {
        $transformer = new DateTimeValueObjectTransformer();

        $this->assertEquals(new \DateTimeImmutable('2021-03-01'), $transformer->reverseTransform('2021-02-28T24:00:00', []));
        $this->assertEquals(new \DateTimeImmutable('2021-03-01'), $transformer->reverseTransform('2021-02-28 24:00:00', [DateTimeValueObjectTransformer::FORMAT_KEY => 'Y-m-d H:i:s']));
        $this->assertEquals(new \DateTimeImmutable('2020-02-29'), $transformer->reverseTransform('2020-060', []));
        $this->assertSame('03-31', $transformer->reverseTransform('last day of march', [])->format('m-d'));
    }

    public function testReverseTransformThrowWhenDateDoesNotExist()
    {
        $transformer = new DateTimeValueObjectTransformer();

        try {
            $transformer->reverseTransform('2021-02-29', []);
            $this->fail(\sprintf('A "%s" exception must have been thrown.', InvalidArgumentException::class));
        } catch (InvalidArgumentException $e) {
            $this->assertSame('Parsing datetime string "2021-02-29" failed: the date does not exist.', $e->getMessage());
        }

        try {
            $transformer->reverseTransform('2021-02-29', [DateTimeValueObjectTransformer::FORMAT_KEY => 'Y-m-d']);
            $this->fail(\sprintf('A "%s" exception must have been thrown.', InvalidArgumentException::class));
        } catch (InvalidArgumentException $e) {
            $this->assertSame('Parsing datetime string "2021-02-29" using format "Y-m-d" failed: the date does not exist.', $e->getMessage());
        }
    }

    public function testReverseTransformThrowWhenDateTimeStringContainsNullByte()
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("Parsing datetime string \"2023-07-26\0\" using format \"Y-m-d\" failed: null bytes are not allowed.");

        (new DateTimeValueObjectTransformer())->reverseTransform("2023-07-26\0", [DateTimeValueObjectTransformer::FORMAT_KEY => 'Y-m-d']);
    }
}
