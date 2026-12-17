<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Form\Tests\Extension\Core\Type;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use Symfony\Bridge\PhpUnit\ClockMock;
use Symfony\Component\Form\ChoiceList\View\ChoiceView;
use Symfony\Component\Form\Extension\Core\Type\CurrencyType;
use Symfony\Component\Intl\Util\IntlTestHelper;
use Symfony\Component\OptionsResolver\Exception\InvalidOptionsException;

class CurrencyTypeTest extends BaseTypeTestCase
{
    public const TESTED_TYPE = CurrencyType::class;

    protected function setUp(): void
    {
        IntlTestHelper::requireIntl($this, '');

        parent::setUp();
    }

    public function testCurrenciesAreSelectable()
    {
        $choices = $this->factory->create(static::TESTED_TYPE)
            ->createView()->vars['choices'];

        $this->assertContainsEquals(new ChoiceView('EUR', 'EUR', 'Euro'), $choices);
        $this->assertContainsEquals(new ChoiceView('USD', 'USD', 'US Dollar'), $choices);
    }

    #[RequiresPhpExtension('intl')]
    public function testChoiceTranslationLocaleOption()
    {
        $choices = $this->factory
            ->create(static::TESTED_TYPE, null, [
                'choice_translation_locale' => 'uk',
            ])
            ->createView()->vars['choices'];

        // Don't check objects for identity
        $this->assertContainsEquals(new ChoiceView('EUR', 'EUR', 'євро'), $choices);
        $this->assertContainsEquals(new ChoiceView('USD', 'USD', 'долар США'), $choices);
    }

    public function testSubmitNull($expected = null, $norm = null, $view = null)
    {
        parent::testSubmitNull($expected, $norm, '');
    }

    public function testSubmitNullUsesDefaultEmptyData($emptyData = 'EUR', $expectedData = 'EUR')
    {
        parent::testSubmitNullUsesDefaultEmptyData($emptyData, $expectedData);
    }

    #[RequiresPhpExtension('intl')]
    public function testAnActiveAndLegalTenderCurrencyIn2006()
    {
        $choices = $this->factory
            ->create(static::TESTED_TYPE, null, [
                'choice_translation_locale' => 'fr',
                'active_at' => new \DateTimeImmutable('2006-01-01', new \DateTimeZone('Etc/UTC')),
                'legal_tender' => true,
            ])
            ->createView()->vars['choices'];

        $this->assertContainsEquals(new ChoiceView('SIT', 'SIT', 'tolar slovène'), $choices);
    }

    #[Group('time-sensitive')]
    public function testActiveAtDefaultsToToday()
    {
        ClockMock::withClockMock(1136116800);

        $choices = $this->factory->create(static::TESTED_TYPE)
            ->createView()->vars['choices'];

        $this->assertContains('SIT', array_column($choices, 'value'));
    }

    #[RequiresPhpExtension('intl')]
    public function testAnExpiredCurrencyIn2007()
    {
        $choices = $this->factory
            ->create(static::TESTED_TYPE, null, [
                'choice_translation_locale' => 'fr',
                'legal_tender' => true,
                // The SIT currency expired on 2007-01-14.
                'active_at' => new \DateTimeImmutable('2007-01-15', new \DateTimeZone('Etc/UTC')),
            ])
            ->createView()->vars['choices'];

        $this->assertNotContainsEquals(new ChoiceView('SIT', 'SIT', 'tolar slovène'), $choices);
    }

    #[RequiresPhpExtension('intl')]
    public function testRetrieveExpiredCurrenciesIn2007()
    {
        $choices = $this->factory
            ->create(static::TESTED_TYPE, null, [
                'choice_translation_locale' => 'fr',
                'legal_tender' => true,
                'active_at' => null,
                // The SIT currency expired on 2007-01-14.
                'not_active_at' => new \DateTimeImmutable('2007-01-15', new \DateTimeZone('Etc/UTC')),
            ])
            ->createView()->vars['choices'];

        $this->assertContainsEquals(new ChoiceView('SIT', 'SIT', 'tolar slovène'), $choices);
    }

    /**
     * The choice loader is cached per process on a key built from the options. "active_at" and
     * "not_active_at" select opposite sets of currencies, so building both in the same process
     * must not make the second form reuse the choice list of the first one.
     */
    #[RequiresPhpExtension('intl')]
    public function testActiveAtAndNotActiveAtDoNotShareTheirChoiceListForTheSameDate()
    {
        // The SIT currency expired on 2007-01-14.
        $date = new \DateTimeImmutable('2007-01-15', new \DateTimeZone('Etc/UTC'));
        $sit = new ChoiceView('SIT', 'SIT', 'tolar slovène');

        $activeChoices = $this->factory
            ->create(static::TESTED_TYPE, null, [
                'choice_translation_locale' => 'fr',
                'legal_tender' => true,
                'active_at' => $date,
            ])
            ->createView()->vars['choices'];

        $notActiveChoices = $this->factory
            ->create(static::TESTED_TYPE, null, [
                'choice_translation_locale' => 'fr',
                'legal_tender' => true,
                'active_at' => null,
                'not_active_at' => $date,
            ])
            ->createView()->vars['choices'];

        $this->assertNotContainsEquals($sit, $activeChoices);
        $this->assertContainsEquals($sit, $notActiveChoices);
    }

    public function testNullActiveAtListsLegalTenderCurrenciesWhateverTheirDates()
    {
        $choices = $this->factory
            ->create(static::TESTED_TYPE, null, [
                'active_at' => null,
            ])
            ->createView()->vars['choices'];

        $values = array_map(static fn (ChoiceView $choice): string => $choice->value, $choices);

        $this->assertContains('EUR', $values);
        $this->assertContains('SIT', $values);
        $this->assertNotContains('USN', $values);
    }

    public function testNullActiveAtListsNonLegalTenderCurrenciesWhateverTheirDates()
    {
        $choices = $this->factory
            ->create(static::TESTED_TYPE, null, [
                'active_at' => null,
                'legal_tender' => false,
            ])
            ->createView()->vars['choices'];

        $values = array_map(static fn (ChoiceView $choice): string => $choice->value, $choices);

        $this->assertContains('USN', $values);
        $this->assertNotContains('EUR', $values);
        $this->assertNotContains('SIT', $values);
    }

    public function testAnExceptionShouldBeThrownWhenTheActiveAtAndNotActiveAtOptionsAreBothSet()
    {
        $this->expectException(InvalidOptionsException::class);

        $this->expectExceptionMessage('The "active_at" and "not_active_at" options cannot be used together.');

        $this->factory
            ->create(static::TESTED_TYPE, null, [
                'active_at' => new \DateTimeImmutable(),
                'not_active_at' => new \DateTimeImmutable(),
            ])
            ->createView();
    }
}
