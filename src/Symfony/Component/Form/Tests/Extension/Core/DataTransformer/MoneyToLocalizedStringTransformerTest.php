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

use PHPUnit\Framework\TestCase;
use Symfony\Component\Form\Exception\TransformationFailedException;
use Symfony\Component\Form\Extension\Core\DataTransformer\MoneyToLocalizedStringTransformer;
use Symfony\Component\Intl\Util\IntlTestHelper;

class MoneyToLocalizedStringTransformerTest extends TestCase
{
    private string|false $previousLocale;
    private string $defaultLocale;

    protected function setUp(): void
    {
        $this->previousLocale = setlocale(\LC_ALL, '0');
        $this->defaultLocale = \Locale::getDefault();
    }

    protected function tearDown(): void
    {
        setlocale(\LC_ALL, $this->previousLocale);
        \Locale::setDefault($this->defaultLocale);
    }

    public function testTransform()
    {
        // Since we test against "de_AT", we need the full implementation
        IntlTestHelper::requireFullIntl($this);

        \Locale::setDefault('de_AT');

        $transformer = new MoneyToLocalizedStringTransformer(null, null, null, 100);

        $this->assertEquals('1,23', $transformer->transform(123));
    }

    public function testTransformExpectsNumeric()
    {
        $transformer = new MoneyToLocalizedStringTransformer(null, null, null, 100);

        $this->expectException(TransformationFailedException::class);

        $transformer->transform('abcd');
    }

    public function testTransformEmptyString()
    {
        $transformer = new MoneyToLocalizedStringTransformer(null, null, null, 100);

        $this->assertSame('', $transformer->transform(''));
    }

    public function testTransformEmpty()
    {
        $transformer = new MoneyToLocalizedStringTransformer();

        $this->assertSame('', $transformer->transform(null));
    }

    public function testReverseTransform()
    {
        // Since we test against "de_AT", we need the full implementation
        IntlTestHelper::requireFullIntl($this);

        \Locale::setDefault('de_AT');

        $transformer = new MoneyToLocalizedStringTransformer(null, null, null, 100);

        $this->assertEquals(123, $transformer->reverseTransform('1,23'));
    }

    public function testReverseTransformExpectsString()
    {
        $transformer = new MoneyToLocalizedStringTransformer(null, null, null, 100);

        $this->expectException(TransformationFailedException::class);

        $transformer->reverseTransform(12345);
    }

    public function testReverseTransformEmpty()
    {
        $transformer = new MoneyToLocalizedStringTransformer();

        $this->assertNull($transformer->reverseTransform(''));
    }

    public function testFloatToIntConversionMismatchOnReverseTransform()
    {
        $transformer = new MoneyToLocalizedStringTransformer(null, null, null, 100);
        IntlTestHelper::requireFullIntl($this);
        \Locale::setDefault('de_AT');

        $this->assertSame(3655, (int) $transformer->reverseTransform('36,55'));
    }

    public function testFloatToIntConversionMismatchOnTransform()
    {
        $transformer = new MoneyToLocalizedStringTransformer(null, null, \NumberFormatter::ROUND_DOWN, 100);
        IntlTestHelper::requireFullIntl($this);
        \Locale::setDefault('de_AT');

        $this->assertSame('10,20', $transformer->transform(1020));
    }

    public function testValidNumericValuesWithNonDotDecimalPointCharacter()
    {
        // calling setlocale() here is important as it changes the representation of floats when being cast to strings
        setlocale(\LC_ALL, 'de_AT.UTF-8');

        $transformer = new MoneyToLocalizedStringTransformer(4, null, null, 100);
        IntlTestHelper::requireFullIntl($this);
        \Locale::setDefault('de_AT');

        $this->assertSame('0,0035', $transformer->transform(12 / 34));
    }

    public function testHighIntNumberConversion()
    {
        $transformer = new MoneyToLocalizedStringTransformer(4, null, null, 100);

        $this->expectException(TransformationFailedException::class);

        $transformer->reverseTransform(111111111111111110.00);
    }

    public function testReverseTransformBigNumbers()
    {
        if (4 === \PHP_INT_SIZE) {
            $this->markTestSkipped('This test requires a 64bit PHP.');
        }

        \Locale::setDefault('en');

        $this->assertSame(1234567890123.45, (new MoneyToLocalizedStringTransformer())->reverseTransform('1234567890123.45'));
        $this->assertSame(12345678901234.56, (new MoneyToLocalizedStringTransformer())->reverseTransform('12345678901234.56'));
        $this->assertSame(123456789012345.0, (new MoneyToLocalizedStringTransformer(null, null, null, 100))->reverseTransform('1234567890123.45'));
        $this->assertSame(123456789012345, (new MoneyToLocalizedStringTransformer(null, null, null, 100, null, 'integer'))->reverseTransform('1234567890123.45'));
    }

    public function testIntegerAmountDoesNotLoseAMinorUnit()
    {
        if (4 === \PHP_INT_SIZE) {
            $this->markTestSkipped('This test requires a 64bit PHP.');
        }

        $transformer = new MoneyToLocalizedStringTransformer(2, false, null, 100, 'en', 'integer');
        foreach ([999999999999999, 1000000000000000, 1000000000000001, 1000000000000003, -1000000000000003] as $amount) {
            $this->assertSame($amount, $transformer->reverseTransform($transformer->transform($amount)));
        }

        // A genuine fraction of a minor unit must still be truncated.
        $transformer = new MoneyToLocalizedStringTransformer(3, false, null, 100, 'en', 'integer');
        $this->assertSame(1000000000000003, $transformer->reverseTransform('10000000000000.037'));
    }

    public function testReverseTransformDisallowsIntegerOverflow()
    {
        $transformer = new MoneyToLocalizedStringTransformer(null, null, null, 100, null, 'integer');

        $this->expectException(TransformationFailedException::class);

        $transformer->reverseTransform('92233720368547758.08');
    }
}
