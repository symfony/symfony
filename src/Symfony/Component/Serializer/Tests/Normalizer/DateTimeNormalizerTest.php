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

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\IgnoreDeprecations;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Serializer\Encoder\CsvEncoder;
use Symfony\Component\Serializer\Encoder\XmlEncoder;
use Symfony\Component\Serializer\Exception\InvalidArgumentException;
use Symfony\Component\Serializer\Exception\NotNormalizableValueException;
use Symfony\Component\Serializer\Exception\UnexpectedValueException;
use Symfony\Component\Serializer\Normalizer\DateTimeNormalizer;
use Symfony\Component\Serializer\Serializer;

/**
 * @author Kévin Dunglas <dunglas@gmail.com>
 */
class DateTimeNormalizerTest extends TestCase
{
    private DateTimeNormalizer $normalizer;

    protected function setUp(): void
    {
        $this->normalizer = new DateTimeNormalizer();
    }

    public function testSupportsNormalization()
    {
        $this->assertTrue($this->normalizer->supportsNormalization(new \DateTime()));
        $this->assertTrue($this->normalizer->supportsNormalization(new \DateTimeImmutable()));
        $this->assertFalse($this->normalizer->supportsNormalization(new \stdClass()));
    }

    public function testNormalize()
    {
        $this->assertEquals('2016-01-01T00:00:00+00:00', $this->normalizer->normalize(new \DateTime('2016/01/01', new \DateTimeZone('UTC'))));
        $this->assertEquals('2016-01-01T00:00:00+00:00', $this->normalizer->normalize(new \DateTimeImmutable('2016/01/01', new \DateTimeZone('UTC'))));
    }

    public function testNormalizeUsingFormatPassedInContext()
    {
        $this->assertEquals('2016', $this->normalizer->normalize(new \DateTimeImmutable('2016/01/01'), null, [DateTimeNormalizer::FORMAT_KEY => 'Y']));
    }

    public function testNormalizeUsingFormatPassedInConstructor()
    {
        $normalizer = new DateTimeNormalizer([DateTimeNormalizer::FORMAT_KEY => 'y']);
        $this->assertEquals('16', $normalizer->normalize(new \DateTimeImmutable('2016/01/01', new \DateTimeZone('UTC'))));
    }

    public function testNormalizeUsingTimeZonePassedInConstructor()
    {
        $normalizer = new DateTimeNormalizer([DateTimeNormalizer::TIMEZONE_KEY => new \DateTimeZone('Asia/Tokyo')]);

        $this->assertSame('2016-12-01T00:00:00+09:00', $normalizer->normalize(new \DateTimeImmutable('2016/12/01', new \DateTimeZone('Asia/Tokyo'))));
        $this->assertSame('2016-12-01T09:00:00+09:00', $normalizer->normalize(new \DateTimeImmutable('2016/12/01', new \DateTimeZone('UTC'))));
    }

    #[DataProvider('normalizeUsingTimeZonePassedInContextProvider')]
    public function testNormalizeUsingTimeZonePassedInContext($expected, $input, $timezone)
    {
        $this->assertSame($expected, $this->normalizer->normalize($input, null, [
            DateTimeNormalizer::TIMEZONE_KEY => $timezone,
        ]));
    }

    public static function normalizeUsingTimeZonePassedInContextProvider()
    {
        yield ['2016-12-01T00:00:00+00:00', new \DateTimeImmutable('2016/12/01', new \DateTimeZone('UTC')), null];
        yield ['2016-12-01T00:00:00+09:00', new \DateTimeImmutable('2016/12/01', new \DateTimeZone('Asia/Tokyo')), new \DateTimeZone('Asia/Tokyo')];
        yield ['2016-12-01T09:00:00+09:00', new \DateTimeImmutable('2016/12/01', new \DateTimeZone('UTC')), new \DateTimeZone('Asia/Tokyo')];
        yield ['2016-12-01T09:00:00+09:00', new \DateTime('2016/12/01', new \DateTimeZone('UTC')), new \DateTimeZone('Asia/Tokyo')];
    }

    #[DataProvider('normalizeUsingTimeZonePassedInContextAndExpectedFormatWithMicrosecondsProvider')]
    public function testNormalizeUsingTimeZonePassedInContextAndFormattedWithMicroseconds($expected, $expectedFormat, $input, $timezone)
    {
        $this->assertSame(
            $expected,
            $this->normalizer->normalize(
                $input,
                null,
                [
                    DateTimeNormalizer::TIMEZONE_KEY => $timezone,
                    DateTimeNormalizer::FORMAT_KEY => $expectedFormat,
                ]
            )
        );
    }

    public static function normalizeUsingTimeZonePassedInContextAndExpectedFormatWithMicrosecondsProvider()
    {
        yield [
            '2018-12-01T18:03:06.067634',
            'Y-m-d\TH:i:s.u',
            \DateTime::createFromFormat(
                'Y-m-d\TH:i:s.u',
                '2018-12-01T18:03:06.067634',
                new \DateTimeZone('UTC')
            ),
            null,
        ];

        yield [
            '2018-12-01T18:03:06.067634',
            'Y-m-d\TH:i:s.u',
            \DateTime::createFromFormat(
                'Y-m-d\TH:i:s.u',
                '2018-12-01T18:03:06.067634',
                new \DateTimeZone('UTC')
            ),
            new \DateTimeZone('UTC'),
        ];

        yield [
            '2018-12-01T19:03:06.067634+01:00',
            'Y-m-d\TH:i:s.uP',
            \DateTimeImmutable::createFromFormat(
                'Y-m-d\TH:i:s.u',
                '2018-12-01T18:03:06.067634',
                new \DateTimeZone('UTC')
            ),
            new \DateTimeZone('Europe/Rome'),
        ];

        yield [
            '2018-12-01T20:03:06.067634+02:00',
            'Y-m-d\TH:i:s.uP',
            \DateTime::createFromFormat(
                'Y-m-d\TH:i:s.u',
                '2018-12-01T18:03:06.067634',
                new \DateTimeZone('UTC')
            ),
            new \DateTimeZone(\in_array('Europe/Kyiv', \DateTimeZone::listIdentifiers(), true) ? 'Europe/Kyiv' : 'Europe/Kiev'),
        ];

        yield [
            '2018-12-01T19:03:06.067634',
            'Y-m-d\TH:i:s.u',
            \DateTime::createFromFormat(
                'Y-m-d\TH:i:s.u',
                '2018-12-01T18:03:06.067634',
                new \DateTimeZone('UTC')
            ),
            new \DateTimeZone('Europe/Berlin'),
        ];
    }

    #[DataProvider('provideNormalizeUsingCastCases')]
    public function testNormalizeUsingCastPassedInConstructor(\DateTimeInterface $value, string $format, ?string $cast, string|int|float $expectedResult)
    {
        $normalizer = new DateTimeNormalizer([DateTimeNormalizer::CAST_KEY => $cast]);

        $this->assertSame($normalizer->normalize($value, null, [DateTimeNormalizer::FORMAT_KEY => $format]), $expectedResult);
    }

    #[DataProvider('provideNormalizeUsingCastCases')]
    public function testNormalizeUsingCastPassedInContext(\DateTimeInterface $value, string $format, ?string $cast, string|int|float $expectedResult)
    {
        $this->assertSame($this->normalizer->normalize($value, null, [DateTimeNormalizer::FORMAT_KEY => $format, DateTimeNormalizer::CAST_KEY => $cast]), $expectedResult);
    }

    /**
     * @return iterable<array{0: \DateTimeImmutable, 1: non-empty-string, 2: 'int'|'float'|null, 3: 'int'|'float'|'string'}>
     */
    public static function provideNormalizeUsingCastCases(): iterable
    {
        yield [
            \DateTimeImmutable::createFromFormat('U', '1703071202'),
            'Y',
            null,
            '2023',
        ];

        yield [
            \DateTimeImmutable::createFromFormat('U', '1703071202'),
            'Y',
            'int',
            2023,
        ];

        yield [
            \DateTimeImmutable::createFromFormat('U', '1703071202'),
            'Ymd',
            'int',
            20231220,
        ];

        yield [
            \DateTimeImmutable::createFromFormat('U', '1703071202'),
            'Y',
            'int',
            2023,
        ];

        yield [
            new \DateTimeImmutable('@-0.123456'),
            'U.u',
            'float',
            -0.123456,
        ];

        yield [
            new \DateTimeImmutable('@-0.250'),
            'U.v',
            'float',
            -0.25,
        ];

        yield [
            \DateTimeImmutable::createFromFormat('U.v', '1703071202.388'),
            'U.v',
            'float',
            1703071202.388,
        ];

        yield [
            \DateTimeImmutable::createFromFormat('U.u', '1703071202.388811'),
            'U.u',
            'float',
            1703071202.388811,
        ];
    }

    public function testNormalizeInvalidObjectThrowsException()
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The object must implement the "\DateTimeInterface".');
        $this->normalizer->normalize(new \stdClass());
    }

    public function testSupportsDenormalization()
    {
        $this->assertTrue($this->normalizer->supportsDenormalization('2016-01-01T00:00:00+00:00', \DateTimeInterface::class));
        $this->assertTrue($this->normalizer->supportsDenormalization('2016-01-01T00:00:00+00:00', \DateTime::class));
        $this->assertTrue($this->normalizer->supportsDenormalization('2016-01-01T00:00:00+00:00', \DateTimeImmutable::class));
        $this->assertTrue($this->normalizer->supportsDenormalization('2016-01-01T00:00:00+00:00', DateTimeImmutableChild::class));
        $this->assertTrue($this->normalizer->supportsDenormalization('2016-01-01T00:00:00+00:00', DateTimeChild::class));
        $this->assertFalse($this->normalizer->supportsDenormalization('foo', 'Bar'));
    }

    public function testDenormalize()
    {
        $this->assertEquals(new \DateTimeImmutable('2016/01/01', new \DateTimeZone('UTC')), $this->normalizer->denormalize('2016-01-01T00:00:00+00:00', \DateTimeInterface::class));
        $this->assertEquals(new \DateTimeImmutable('2016/01/01', new \DateTimeZone('UTC')), $this->normalizer->denormalize('2016-01-01T00:00:00+00:00', \DateTimeImmutable::class));
        $this->assertEquals(new \DateTime('2016/01/01', new \DateTimeZone('UTC')), $this->normalizer->denormalize('2016-01-01T00:00:00+00:00', \DateTime::class));
        $this->assertEquals(new DateTimeImmutableChild('2016/01/01', new \DateTimeZone('UTC')), $this->normalizer->denormalize('2016-01-01T00:00:00+00:00', DateTimeImmutableChild::class));
        $this->assertEquals(new DateTimeImmutableChild('2016/01/01', new \DateTimeZone('UTC')), $this->normalizer->denormalize('2016-01-01T00:00:00+00:00', DateTimeImmutableChild::class));
        $this->assertEquals(new DateTimeChild('2016/01/01', new \DateTimeZone('UTC')), $this->normalizer->denormalize('2016-01-01T00:00:00+00:00', DateTimeChild::class));
        $this->assertEquals(new \DateTimeImmutable('2023-05-06T17:35:34.000000+0000', new \DateTimeZone('UTC')), $this->normalizer->denormalize(1683394534, \DateTimeImmutable::class, null, [DateTimeNormalizer::FORMAT_KEY => 'U']));
        $this->assertEquals(new \DateTimeImmutable('2023-05-06T17:35:34.123400+0000', new \DateTimeZone('UTC')), $this->normalizer->denormalize(1683394534.1234, \DateTimeImmutable::class, null, [DateTimeNormalizer::FORMAT_KEY => 'U.u']));
    }

    public function testDenormalizeWithNullDefaultFormat()
    {
        $normalizer = new DateTimeNormalizer([DateTimeNormalizer::FORMAT_KEY => null]);

        $this->assertEquals(new \DateTimeImmutable('2016-01-01T00:00:00+00:00'), $normalizer->denormalize('2016-01-01T00:00:00+00:00', \DateTimeImmutable::class));
    }

    #[Group('legacy')]
    #[IgnoreDeprecations]
    public function testDenormalizeAndShowDeprecationForDateTime()
    {
        $this->expectUserDeprecationMessage('Since symfony/serializer 8.1: Parsing date "  2016-01-01T00:00:00+00:00  " for type "DateTime" using the loose constructor is deprecated and will throw a "Symfony\\Component\\Serializer\\Exception\\NotNormalizableValueException" in 9.0 when it does not match the default format "Y-m-d\\TH:i:sP". Either fix the input to match the format, or pass "datetime_format" => null in the denormalization context to opt in to the loose parser explicitly.');
        $this->assertEquals(new \DateTime('2016/01/01', new \DateTimeZone('UTC')), $this->normalizer->denormalize('  2016-01-01T00:00:00+00:00  ', \DateTime::class));
    }

    #[Group('legacy')]
    #[IgnoreDeprecations]
    public function testDenormalizeAndShowDeprecationForDateTimeChild()
    {
        $this->expectUserDeprecationMessage('Since symfony/serializer 8.1: Parsing date "  2016-01-01T00:00:00+00:00  " for type "Symfony\\Component\\Serializer\\Tests\\Normalizer\\DateTimeChild" using the loose constructor is deprecated and will throw a "Symfony\\Component\\Serializer\\Exception\\NotNormalizableValueException" in 9.0 when it does not match the default format "Y-m-d\\TH:i:sP". Either fix the input to match the format, or pass "datetime_format" => null in the denormalization context to opt in to the loose parser explicitly.');
        $this->assertEquals(new DateTimeChild('2016/01/01', new \DateTimeZone('UTC')), $this->normalizer->denormalize('  2016-01-01T00:00:00+00:00  ', DateTimeChild::class));
    }

    public function testDenormalizeWithExplicitNullFormatSuppressesDeprecation()
    {
        $this->assertEquals(new \DateTime('2016/01/01', new \DateTimeZone('UTC')), $this->normalizer->denormalize('  2016-01-01T00:00:00+00:00  ', \DateTime::class, null, [DateTimeNormalizer::FORMAT_KEY => null]));
    }

    public function testDenormalizeNegativeFractionalTimestamps()
    {
        $context = [DateTimeNormalizer::FORMAT_KEY => 'U.u'];

        $this->assertEquals(new \DateTimeImmutable('@-0.25'), $this->normalizer->denormalize(-0.25, \DateTimeImmutable::class, null, $context));
        $this->assertEquals(new \DateTime('@-1.1'), $this->normalizer->denormalize(-1.1, \DateTime::class, null, $context));
        $this->assertEquals(new \DateTimeImmutable('@-2'), $this->normalizer->denormalize(-2.0, \DateTimeImmutable::class, null, $context));
        $this->assertEquals(new \DateTimeImmutable('@-0.9'), $this->normalizer->denormalize('-1.100000', \DateTimeImmutable::class, null, $context));
        $this->assertEquals(new \DateTimeImmutable('@-1.1'), $this->normalizer->denormalize('-1.100000', \DateTimeImmutable::class, null, $context + [DateTimeNormalizer::CAST_KEY => 'float']));
        $this->assertEquals(new \DateTimeImmutable('@-0.25'), $this->normalizer->denormalize(-0.25, \DateTimeImmutable::class, null, [DateTimeNormalizer::FORMAT_KEY => 'U.v']));
    }

    #[DataProvider('provideFloatCastRoundTripCases')]
    public function testFloatCastRoundTripThroughStringEncoders(string $format, string $dateTimeFormat, string $date)
    {
        $serializer = new Serializer([$this->normalizer], [new CsvEncoder(), new XmlEncoder()]);
        $context = [DateTimeNormalizer::FORMAT_KEY => $dateTimeFormat, DateTimeNormalizer::CAST_KEY => 'float', CsvEncoder::AS_COLLECTION_KEY => false];
        $date = new \DateTimeImmutable($date);

        $data = $serializer->decode($serializer->serialize(['date' => $date], $format, $context), $format, $context);

        $this->assertEquals($date, $serializer->denormalize($data['date'], \DateTimeImmutable::class, $format, $context));
    }

    public static function provideFloatCastRoundTripCases(): iterable
    {
        foreach (['csv', 'xml'] as $format) {
            foreach (['U.u', 'U.v'] as $dateTimeFormat) {
                foreach (['@-0.25', '@-2', '@1703071202', '@1703071202.388'] as $date) {
                    yield "$format $dateTimeFormat $date" => [$format, $dateTimeFormat, $date];
                }
            }
        }
    }

    public function testDenormalizeUsingTimezonePassedInConstructor()
    {
        $timezone = new \DateTimeZone('Asia/Tokyo');
        $expected = new \DateTimeImmutable('2016/12/01 17:35:00', $timezone);
        $normalizer = new DateTimeNormalizer([DateTimeNormalizer::TIMEZONE_KEY => $timezone]);

        $this->assertEquals($expected, $normalizer->denormalize('2016.12.01 17:35:00', \DateTimeImmutable::class, null, [
            DateTimeNormalizer::FORMAT_KEY => 'Y.m.d H:i:s',
        ]));
    }

    public function testDenormalizeUsingFormatPassedInContext()
    {
        $this->assertEquals(new \DateTimeImmutable('2016/01/01'), $this->normalizer->denormalize('2016.01.01', \DateTimeInterface::class, null, [DateTimeNormalizer::FORMAT_KEY => 'Y.m.d|']));
        $this->assertEquals(new \DateTimeImmutable('2016/01/01'), $this->normalizer->denormalize('2016.01.01', \DateTimeImmutable::class, null, [DateTimeNormalizer::FORMAT_KEY => 'Y.m.d|']));
        $this->assertEquals(new \DateTime('2016/01/01'), $this->normalizer->denormalize('2016.01.01', \DateTime::class, null, [DateTimeNormalizer::FORMAT_KEY => 'Y.m.d|']));
    }

    #[DataProvider('denormalizeUsingTimezonePassedInContextProvider')]
    public function testDenormalizeUsingTimezonePassedInContext($input, $expected, $timezone, $format = null)
    {
        $actual = $this->normalizer->denormalize($input, \DateTimeInterface::class, null, [
            DateTimeNormalizer::TIMEZONE_KEY => $timezone,
            DateTimeNormalizer::FORMAT_KEY => $format,
        ]);

        $this->assertEquals($expected, $actual);
    }

    public static function denormalizeUsingTimezonePassedInContextProvider()
    {
        yield 'with timezone' => [
            '2016/12/01 17:35:00',
            new \DateTimeImmutable('2016/12/01 17:35:00', new \DateTimeZone('Asia/Tokyo')),
            new \DateTimeZone('Asia/Tokyo'),
            'Y/m/d H:i:s',
        ];
        yield 'with timezone as string' => [
            '2016/12/01 17:35:00',
            new \DateTimeImmutable('2016/12/01 17:35:00', new \DateTimeZone('Asia/Tokyo')),
            'Asia/Tokyo',
            'Y/m/d H:i:s',
        ];
        yield 'with format without timezone information' => [
            '2016.12.01 17:35:00',
            new \DateTimeImmutable('2016/12/01 17:35:00', new \DateTimeZone('Asia/Tokyo')),
            new \DateTimeZone('Asia/Tokyo'),
            'Y.m.d H:i:s',
        ];
        yield 'ignored with format with timezone information' => [
            '2016-12-01T17:35:00Z',
            new \DateTimeImmutable('2016/12/01 17:35:00', new \DateTimeZone('UTC')),
            'Europe/Paris',
            \DateTimeInterface::RFC3339,
        ];
    }

    public function testDenormalizeUsingPreserveContextTimezoneAndFormatPassedInConstructor()
    {
        $normalizer = new DateTimeNormalizer(
            [
                DateTimeNormalizer::TIMEZONE_KEY => new \DateTimeZone('Asia/Tokyo'),
                DateTimeNormalizer::FORMAT_KEY => 'Y-m-d\\TH:i:sO',
                DateTimeNormalizer::FORCE_TIMEZONE_KEY => true,
            ]
        );
        $actual = $normalizer->denormalize('2016-12-01T12:34:56+0000', \DateTimeInterface::class);
        $this->assertEquals(new \DateTimeZone('Asia/Tokyo'), $actual->getTimezone());
    }

    public function testDenormalizeUsingPreserveContextTimezoneAndFormatPassedInContext()
    {
        $actual = $this->normalizer->denormalize(
            '2016-12-01T12:34:56+0000',
            \DateTimeInterface::class,
            null,
            [
                DateTimeNormalizer::TIMEZONE_KEY => new \DateTimeZone('Asia/Tokyo'),
                DateTimeNormalizer::FORMAT_KEY => 'Y-m-d\\TH:i:sO',
                DateTimeNormalizer::FORCE_TIMEZONE_KEY => true,
            ]
        );
        $this->assertEquals(new \DateTimeZone('Asia/Tokyo'), $actual->getTimezone());
    }

    public function testDenormalizeUsingPreserveContextTimezoneWithoutFormat()
    {
        $actual = $this->normalizer->denormalize(
            '2016-12-01T12:34:56+0000',
            \DateTimeInterface::class,
            null,
            [
                DateTimeNormalizer::TIMEZONE_KEY => new \DateTimeZone('Asia/Tokyo'),
                DateTimeNormalizer::FORCE_TIMEZONE_KEY => true,
            ]
        );
        $this->assertEquals(new \DateTimeZone('Asia/Tokyo'), $actual->getTimezone());
    }

    public function testDenormalizeUsingPreserveContextShouldBeIgnoredWithoutTimezoneInContext()
    {
        $actual = $this->normalizer->denormalize(
            '2016-12-01T12:34:56+0000',
            \DateTimeInterface::class,
            null,
            [DateTimeNormalizer::FORCE_TIMEZONE_KEY => true]
        );
        $this->assertEquals(new \DateTimeZone('+00:00'), $actual->getTimezone());
    }

    public function testDenormalizeInvalidDataThrowsException()
    {
        $this->expectException(UnexpectedValueException::class);
        $this->normalizer->denormalize('invalid date', \DateTimeInterface::class);
    }

    public function testDenormalizeWrongTypeThrowsException()
    {
        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('The data is either not an string, an empty string, or null; you should pass a string that can be parsed with the passed format or a valid DateTime string.');
        $this->normalizer->denormalize(['date' => '2023-03-03 00:00:00.000000', 'timezone_type' => 1, 'timezone' => '+01:00'], \DateTimeInterface::class);
    }

    public function testDenormalizeNullThrowsException()
    {
        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('The data is either not an string, an empty string, or null; you should pass a string that can be parsed with the passed format or a valid DateTime string.');
        $this->normalizer->denormalize(null, \DateTimeInterface::class);
    }

    public function testDenormalizeEmptyStringThrowsException()
    {
        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('The data is either not an string, an empty string, or null; you should pass a string that can be parsed with the passed format or a valid DateTime string.');
        $this->normalizer->denormalize('', \DateTimeInterface::class);
    }

    public function testDenormalizeStringWithSpacesOnlyThrowsAnException()
    {
        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('The data is either not an string, an empty string, or null; you should pass a string that can be parsed with the passed format or a valid DateTime string.');
        $this->normalizer->denormalize('  ', \DateTimeInterface::class);
    }

    public function testDenormalizeDateTimeStringWithSpacesUsingFormatPassedInContextThrowsAnException()
    {
        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage("Parsing datetime string \"  2016.01.01  \" using format \"Y.m.d|\" resulted in 2 errors: \nat position 0: Unexpected data found.\nat position 12: Trailing data");
        $this->normalizer->denormalize('  2016.01.01  ', \DateTime::class, null, [DateTimeNormalizer::FORMAT_KEY => 'Y.m.d|']);
    }

    public function testDenormalizeTimestampWithFormatInContext()
    {
        $normalizer = new DateTimeNormalizer();
        $denormalizedDate = $normalizer->denormalize(1698202249, \DateTimeInterface::class, null, [DateTimeNormalizer::FORMAT_KEY => 'U']);

        $this->assertSame('2023-10-25 02:50:49', $denormalizedDate->format('Y-m-d H:i:s'));
    }

    public function testDenormalizeTimestampWithFormatInDefaultContext()
    {
        $normalizer = new DateTimeNormalizer([DateTimeNormalizer::FORMAT_KEY => 'U']);
        $denormalizedDate = $normalizer->denormalize(1698202249, \DateTimeInterface::class);

        $this->assertSame('2023-10-25 02:50:49', $denormalizedDate->format('Y-m-d H:i:s'));
    }

    public function testDenormalizeDateTimeStringWithDefaultContextFormat()
    {
        $format = 'd/m/Y';
        $string = '01/10/2018';

        $normalizer = new DateTimeNormalizer([DateTimeNormalizer::FORMAT_KEY => $format]);
        $denormalizedDate = $normalizer->denormalize($string, \DateTimeInterface::class);

        $this->assertSame('01/10/2018', $denormalizedDate->format($format));
    }

    #[Group('legacy')]
    #[IgnoreDeprecations]
    public function testDenormalizeDateTimeStringWithDefaultContextAllowsErrorFormat()
    {
        $format = 'd/m/Y'; // the default format
        $string = '2020-01-01'; // the value which is in the wrong format, but is accepted because of `new \DateTimeImmutable` in DateTimeNormalizer::denormalize
        $this->expectUserDeprecationMessage('Since symfony/serializer 8.1: Parsing date "2020-01-01" for type "DateTimeImmutable" using the loose constructor is deprecated and will throw a "Symfony\\Component\\Serializer\\Exception\\NotNormalizableValueException" in 9.0 when it does not match the default format "d/m/Y". Either fix the input to match the format, or pass "datetime_format" => null in the denormalization context to opt in to the loose parser explicitly.');

        $normalizer = new DateTimeNormalizer([DateTimeNormalizer::FORMAT_KEY => $format]);
        $denormalizedDate = $normalizer->denormalize($string, \DateTimeInterface::class);

        $this->assertSame('2020-01-01', $denormalizedDate->format('Y-m-d'));
    }

    public function testDenormalizeDateTimeStringNotInDefaultFormatWithClassThrowingOnFormatMismatch()
    {
        $denormalizedDate = $this->normalizer->denormalize('2026-03-29T01:30:00.123Z', ThrowingDateTimeImmutable::class, null, [DateTimeNormalizer::FORMAT_KEY => null]);

        $this->assertInstanceOf(ThrowingDateTimeImmutable::class, $denormalizedDate);
        $this->assertSame('2026-03-29T01:30:00.123+00:00', $denormalizedDate->format(\DateTimeInterface::RFC3339_EXTENDED));
    }

    public function testDenormalizeFormatMismatchWithClassThrowingOnFormatMismatchThrowsException()
    {
        $this->expectException(NotNormalizableValueException::class);
        $this->normalizer->denormalize('2016-01-01T00:00:00+00:00', ThrowingDateTimeImmutable::class, null, [DateTimeNormalizer::FORMAT_KEY => 'Y-m-d|']);
    }

    #[DataProvider('denormalizeNonexistentDateProvider')]
    public function testDenormalizeNonexistentDateThrowsException(string $data, array $defaultContext, array $context)
    {
        $this->expectException(NotNormalizableValueException::class);

        (new DateTimeNormalizer($defaultContext))->denormalize($data, \DateTimeImmutable::class, null, $context);
    }

    public static function denormalizeNonexistentDateProvider(): iterable
    {
        yield 'february 30th with the default format' => ['2020-02-30T10:00:00+00:00', [], []];
        yield 'february 29th of a common year with the default format' => ['2021-02-29T10:00:00+00:00', [], []];
        yield 'april 31st with a format in the context' => ['2020-04-31', [], [DateTimeNormalizer::FORMAT_KEY => 'Y-m-d|']];
        yield 'april 31st with a format in the default context' => ['31/04/2020', [DateTimeNormalizer::FORMAT_KEY => 'd/m/Y|'], []];
        yield 'february 30th with a default format that the constructor reads as another date' => ['30-02-20', [DateTimeNormalizer::FORMAT_KEY => 'd-m-y'], []];
        yield 'february 31st falling back to the constructor' => ['2020-02-31', [], []];
        yield 'february 31st falling back to the constructor after a default format mismatch' => ['2020-02-31', [DateTimeNormalizer::FORMAT_KEY => 'd/m/Y'], []];
    }

    public function testDenormalizeNonexistentDateWithClassParsingAnotherDateInConstructorThrowsException()
    {
        $this->expectException(NotNormalizableValueException::class);
        $this->expectExceptionMessage('The parsed date was invalid');

        $this->normalizer->denormalize('2020-02-30', ReparsingDateTimeImmutable::class);
    }

    public function testDenormalizeNonexistentDateMessageContainsTheWarning()
    {
        $this->expectException(NotNormalizableValueException::class);
        $this->expectExceptionMessage('The parsed date was invalid');

        $this->normalizer->denormalize('2020-04-31', \DateTimeImmutable::class, null, [DateTimeNormalizer::FORMAT_KEY => 'Y-m-d|']);
    }

    public function testDenormalizeTrailingDataWithThePlusModifierIsAccepted()
    {
        $this->assertSame('2020-01-01', $this->normalizer->denormalize('2020-01-01 trailing', \DateTimeImmutable::class, null, [DateTimeNormalizer::FORMAT_KEY => 'Y-m-d+'])->format('Y-m-d'));
        $this->assertSame('2020-01-01', (new DateTimeNormalizer([DateTimeNormalizer::FORMAT_KEY => 'Y-m-d+']))->denormalize('2020-01-01 trailing', \DateTime::class)->format('Y-m-d'));
    }

    public function testDenormalizeLeapSecondAndEndOfDayAreAccepted()
    {
        $this->assertSame('2017-01-01T00:00:00+00:00', $this->normalizer->denormalize('2016-12-31T23:59:60+00:00', \DateTimeImmutable::class)->format(\DateTimeInterface::RFC3339));
        $this->assertSame('2020-01-02T00:00:00+00:00', $this->normalizer->denormalize('2020-01-01T24:00:00+00:00', \DateTimeImmutable::class)->format(\DateTimeInterface::RFC3339));
    }

    public function testDenormalizeLastDayOfMonthIsAccepted()
    {
        $this->assertSame('2020-02-29', $this->normalizer->denormalize('2020-02-29T10:00:00+00:00', \DateTimeImmutable::class)->format('Y-m-d'));
        $this->assertSame('2020-04-30', $this->normalizer->denormalize('2020-04-30', \DateTimeImmutable::class, null, [DateTimeNormalizer::FORMAT_KEY => 'Y-m-d|'])->format('Y-m-d'));
        $this->assertSame('2020-02-29', $this->normalizer->denormalize('2020-02-29', \DateTimeImmutable::class, null, [DateTimeNormalizer::FORMAT_KEY => null])->format('Y-m-d'));
    }

    public function testDenormalizeOrdinalDateIsAccepted()
    {
        $this->assertSame('2020-02-29', $this->normalizer->denormalize('2020-060', \DateTimeImmutable::class, null, [DateTimeNormalizer::FORMAT_KEY => null])->format('Y-m-d'));
        $this->assertSame('2021-12-31', $this->normalizer->denormalize('2021365', \DateTimeImmutable::class, null, [DateTimeNormalizer::FORMAT_KEY => null])->format('Y-m-d'));
    }

    public function testDenormalizeFormatMismatchThrowsException()
    {
        $this->expectException(UnexpectedValueException::class);
        $this->normalizer->denormalize('2016-01-01T00:00:00+00:00', \DateTimeInterface::class, null, [DateTimeNormalizer::FORMAT_KEY => 'Y-m-d|']);
    }

    public function testDenormalizeNullByteThrowsException()
    {
        $this->expectException(NotNormalizableValueException::class);
        $this->normalizer->denormalize("2016-01-01T00:00:00+00:00\0", \DateTimeInterface::class);
    }

    public function testDenormalizeNullByteUsingFormatPassedInContextThrowsException()
    {
        $this->expectException(NotNormalizableValueException::class);
        $this->normalizer->denormalize("2016-01-01\0", \DateTimeInterface::class, null, [DateTimeNormalizer::FORMAT_KEY => 'Y-m-d']);
    }
}

class DateTimeChild extends \DateTime
{
}

class DateTimeImmutableChild extends \DateTimeImmutable
{
}

class ThrowingDateTimeImmutable extends \DateTimeImmutable
{
    public static function createFromFormat(string $format, string $datetime, ?\DateTimeZone $timezone = null): static
    {
        return parent::createFromFormat($format, $datetime, $timezone) ?: throw new \InvalidArgumentException('Invalid date.');
    }
}

class ReparsingDateTimeImmutable extends \DateTimeImmutable
{
    public function __construct(string $datetime = 'now', ?\DateTimeZone $timezone = null)
    {
        parent::__construct($datetime, $timezone);
        parent::__construct($this->format('Y-m-d H:i:s.u e'));
    }
}
