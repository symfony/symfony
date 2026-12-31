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

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Form\Exception\TransformationFailedException;
use Symfony\Component\Form\Extension\Core\DataTransformer\NumberToLocalizedStringTransformer;
use Symfony\Component\Form\Extension\Core\DataTransformer\NumericStringToLocalizedStringTransformer;
use Symfony\Component\Intl\Util\IntlTestHelper;

class NumericStringToLocalizedStringTransformerTest extends TestCase
{
    public static function provideDecimalStringsThatAFloatHolds(): iterable
    {
        yield ['1', 2, '1.00', '1.00'];
        yield ['1234.567', 2, '1234.57', '1234.57'];
        yield ['1234.567', null, '1234.567', '1234.567'];
        yield ['-0.5', 0, '-1', '-1'];
    }

    #[DataProvider('provideDecimalStringsThatAFloatHolds')]
    public function testDecimalStringsThatAFloatHolds(string $decimal, ?int $scale, string $localized, string $parsed)
    {
        $transformer = $this->createTransformer($scale, false, \NumberFormatter::ROUND_HALFUP, 'en');

        $this->assertSame($localized, $transformer->transform($decimal));
        $this->assertSame($parsed, $transformer->reverseTransform($localized));
    }

    public static function provideDigitsThatAFloatHolds(): iterable
    {
        yield ['0.1', 18, '0.100000000000000000'];
        yield ['1234.560000000000000000', 18, '1234.560000000000000000'];
        yield ['-0.7', 20, '-0.70000000000000000000'];
        yield ['12345.6789012345', null, '12345.6789012345'];
        yield ['0.00001', null, '0.00001'];
        yield ['007.50', null, '7.5'];
        yield ['1250', -2, '1300'];

        // the polyfill does not parse exponents
        if (\extension_loaded('intl')) {
            yield ['1E3', 2, '1000.00'];
        }
    }

    #[DataProvider('provideDigitsThatAFloatHolds')]
    public function testReverseTransformKeepsTheDigitsThatAFloatHolds(string $value, ?int $scale, string $parsed)
    {
        $transformer = $this->createTransformer($scale, false, \NumberFormatter::ROUND_HALFUP, 'en');

        $this->assertSame($parsed, $transformer->reverseTransform($value));
    }

    public static function provideDecimalStringsThatAFloatCannotHold(): iterable
    {
        yield ['99999999999999.99', '99999999999999.99', '99999999999999.99', 'en', false];
        yield ['9007199254740993', '9007199254740993.00', '9007199254740993.00', 'en', false];
        yield ['-1234567890123456.78', '-1234567890123456.78', '-1234567890123456.78', 'en', false];
        yield ['99999999999999.99', '99,999,999,999,999.99', '99999999999999.99', 'en', true];
        yield ['99999999999999.99', '99.999.999.999.999,99', '99999999999999.99', 'de_DE', true];
        yield ['-1234567890123456.78', '-1 234 567 890 123 456,78', '-1234567890123456.78', 'fr_FR', true];
    }

    #[DataProvider('provideDecimalStringsThatAFloatCannotHold')]
    public function testDecimalStringsThatAFloatCannotHold(string $decimal, string $localized, string $parsed, string $locale, bool $grouping)
    {
        if (4 === \PHP_INT_SIZE) {
            $this->markTestSkipped('This test requires a 64bit PHP.');
        }

        if ('en' !== $locale || 2 ** 53 < abs((int) $decimal)) {
            // Since we test against other locales or integers that the polyfill formats as floats, we need the full implementation
            IntlTestHelper::requireFullIntl($this);
        }

        $transformer = $this->createTransformer(2, $grouping, \NumberFormatter::ROUND_HALFUP, $locale);

        $this->assertSame($localized, $transformer->transform($decimal));
        $this->assertSame($parsed, $transformer->reverseTransform($localized));
    }

    public static function provideRoundings(): iterable
    {
        yield [\NumberFormatter::ROUND_HALFUP, '1234567890123456.25', '1234567890123456.3'];
        yield [\NumberFormatter::ROUND_HALFUP, '-1234567890123456.25', '-1234567890123456.3'];
        yield [\NumberFormatter::ROUND_HALFDOWN, '1234567890123456.25', '1234567890123456.2'];
        yield [\NumberFormatter::ROUND_HALFDOWN, '1234567890123456.251', '1234567890123456.3'];
        yield [\NumberFormatter::ROUND_HALFEVEN, '1234567890123456.25', '1234567890123456.2'];
        yield [\NumberFormatter::ROUND_HALFEVEN, '1234567890123456.35', '1234567890123456.4'];
        yield [\NumberFormatter::ROUND_HALFEVEN, '-1234567890123456.25', '-1234567890123456.2'];
        yield [\NumberFormatter::ROUND_HALFEVEN, '-1234567890123456.35', '-1234567890123456.4'];
        yield [\NumberFormatter::ROUND_HALFDOWN, '-1234567890123456.25', '-1234567890123456.2'];
        yield [\NumberFormatter::ROUND_HALFDOWN, '-1234567890123456.251', '-1234567890123456.3'];
        yield [\NumberFormatter::ROUND_CEILING, '1234567890123456.21', '1234567890123456.3'];
        yield [\NumberFormatter::ROUND_CEILING, '-1234567890123456.29', '-1234567890123456.2'];
        yield [\NumberFormatter::ROUND_FLOOR, '1234567890123456.29', '1234567890123456.2'];
        yield [\NumberFormatter::ROUND_FLOOR, '-1234567890123456.21', '-1234567890123456.3'];
        yield [\NumberFormatter::ROUND_UP, '-1234567890123456.21', '-1234567890123456.3'];
        yield [\NumberFormatter::ROUND_DOWN, '-1234567890123456.29', '-1234567890123456.2'];
        yield [\NumberFormatter::ROUND_HALFUP, '9999999999999999.95', '10000000000000000.0'];
    }

    #[DataProvider('provideRoundings')]
    public function testRoundings(int $roundingMode, string $decimal, string $rounded)
    {
        if (4 === \PHP_INT_SIZE) {
            $this->markTestSkipped('This test requires a 64bit PHP.');
        }

        $transformer = $this->createTransformer(1, false, $roundingMode, 'en');

        $this->assertSame($rounded, $transformer->transform($decimal));
        $this->assertSame($rounded, $transformer->reverseTransform($decimal));
    }

    public function testRoundedDecimalStringsArePaddedToTheScale()
    {
        $transformer = $this->createTransformer(2, false, \NumberFormatter::ROUND_HALFUP, 'en');

        $this->assertSame('12.35', $transformer->transform('12.345678901234567'));
        $this->assertSame('12.35', $transformer->reverseTransform('12.345678901234567'));
        $this->assertSame('1.10', $transformer->reverseTransform('1.09999999999999999999'));
    }

    public function testIntegerPartsThatAnIntCannotHoldAreFormattedFromAFloat()
    {
        $decimal = substr_replace((string) \PHP_INT_MAX, '8', -1).'.123456789';
        $transformer = $this->createTransformer(2, false, \NumberFormatter::ROUND_HALFUP, 'en');

        $this->assertSame((new NumberToLocalizedStringTransformer(2, false, \NumberFormatter::ROUND_HALFUP, 'en'))->transform((float) $decimal), $transformer->transform($decimal));
    }

    public function testDecimalStringsAreRoundedToTheDefaultFractionDigitsWithoutScale()
    {
        $transformer = $this->createTransformer(null, false, \NumberFormatter::ROUND_HALFUP, 'en');

        $this->assertSame('12.346', $transformer->transform('12.345678901234567'));
        $this->assertSame('12.345678901234567', $transformer->reverseTransform('12.345678901234567'));
    }

    public function testTransformNull()
    {
        $this->assertSame('', $this->createTransformer()->transform(null));
    }

    public function testReverseTransformEmptyString()
    {
        $this->assertNull($this->createTransformer()->reverseTransform(''));
    }

    #[DataProvider('provideInvalidValues')]
    public function testTransformFailsWithoutANumericString(mixed $value)
    {
        $this->expectException(TransformationFailedException::class);
        $this->expectExceptionMessage('Expected a numeric string.');

        $this->createTransformer()->transform($value);
    }

    public static function provideInvalidValues(): iterable
    {
        yield [1.5];
        yield [15];
        yield ['foo'];
    }

    public function testReverseTransformFailsWithAnInvalidNumber()
    {
        $this->expectException(TransformationFailedException::class);

        $this->createTransformer()->reverseTransform('12foo');
    }

    private function createTransformer(?int $scale = 2, bool $grouping = false, int $roundingMode = \NumberFormatter::ROUND_HALFUP, string $locale = 'en'): NumericStringToLocalizedStringTransformer
    {
        return new NumericStringToLocalizedStringTransformer(
            new NumberToLocalizedStringTransformer($scale, $grouping, $roundingMode, $locale),
            $scale,
            $grouping,
            $roundingMode,
            $locale,
        );
    }
}
