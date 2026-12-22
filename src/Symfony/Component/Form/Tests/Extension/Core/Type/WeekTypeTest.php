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

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Form\Extension\Core\Type\WeekType;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormInterface;

class WeekTypeTest extends BaseTypeTestCase
{
    public const TESTED_TYPE = WeekType::class;

    public function testSubmitArray()
    {
        $form = $this->factory->create(static::TESTED_TYPE, null, [
            'widget' => 'choice',
            'input' => 'array',
        ]);

        $form->submit([
            'year' => '2019',
            'week' => '1',
        ]);

        $this->assertSame(['year' => 2019, 'week' => 1], $form->getData());
    }

    #[DataProvider('provideCompoundWidgets')]
    public function testSubmitArrayWithNonexistentWeek(string $widget)
    {
        $form = $this->factory->create(static::TESTED_TYPE, null, [
            'years' => [2021],
            'widget' => $widget,
            'input' => 'array',
        ]);

        // 2021 has 52 ISO weeks
        $form->submit([
            'year' => '2021',
            'week' => '53',
        ]);

        $this->assertFalse($form->isSynchronized());
        $this->assertNull($form->getData());
        $this->assertCount(1, $form->getErrors());
    }

    public function testSubmitArrayWithWeekZeroAndTextWidget()
    {
        $form = $this->factory->create(static::TESTED_TYPE, null, [
            'years' => [2021],
            'widget' => 'text',
            'input' => 'array',
        ]);

        $form->submit([
            'year' => '2021',
            'week' => '0',
        ]);

        $this->assertFalse($form->isSynchronized());
        $this->assertNull($form->getData());
    }

    #[DataProvider('provideCompoundWidgets')]
    public function testSubmitArrayWithLastWeekOfLongYear(string $widget)
    {
        $form = $this->factory->create(static::TESTED_TYPE, null, [
            'years' => [2020],
            'widget' => $widget,
            'input' => 'array',
        ]);

        $form->submit([
            'year' => '2020',
            'week' => '53',
        ]);

        $this->assertTrue($form->isSynchronized());
        $this->assertSame(['year' => 2020, 'week' => 53], $form->getData());
    }

    #[DataProvider('provideCompoundWidgets')]
    public function testSubmitArrayWithYearOnly(string $widget)
    {
        $form = $this->factory->create(static::TESTED_TYPE, null, [
            'years' => [2021],
            'widget' => $widget,
            'input' => 'array',
            'required' => false,
        ]);

        $form->submit([
            'year' => '2021',
            'week' => '',
        ]);

        $this->assertTrue($form->isSynchronized());
        $this->assertSame(['year' => 2021, 'week' => null], $form->getData());
    }

    public function testSubmitArrayKeepsOtherKeysOfTheInitialData()
    {
        $form = $this->factory->create(static::TESTED_TYPE, ['year' => 2020, 'week' => 5, 'label' => 'sprint'], [
            'years' => [2020],
            'widget' => 'text',
            'input' => 'array',
        ]);

        $form->submit([
            'year' => '2020',
            'week' => '6',
        ]);

        $this->assertTrue($form->isSynchronized());
        $this->assertSame(['year' => 2020, 'week' => 6, 'label' => 'sprint'], $form->getData());
    }

    public static function provideCompoundWidgets(): iterable
    {
        yield ['choice'];
        yield ['text'];
    }

    public function testSubmitString()
    {
        $form = $this->factory->create(static::TESTED_TYPE, null, [
            'years' => [2019],
            'input' => 'string',
            'widget' => 'choice',
        ]);

        $form->submit([
            'year' => '2019',
            'week' => '1',
        ]);

        $this->assertEquals('2019-W01', $form->getData());
    }

    public function testSubmitStringSingleText()
    {
        $form = $this->factory->create(static::TESTED_TYPE, null, [
            'years' => [2019],
            'input' => 'string',
            'widget' => 'single_text',
        ]);

        $form->submit('2019-W01');

        $this->assertEquals('2019-W01', $form->getData());
    }

    public function testPassDefaultPlaceholderToViewIfNotRequired()
    {
        $view = $this->factory->create(static::TESTED_TYPE, null, [
            'required' => false,
            'widget' => 'choice',
        ])
            ->createView();

        $this->assertSame('', $view['year']->vars['placeholder']);
        $this->assertSame('', $view['week']->vars['placeholder']);
    }

    public function testPassNoPlaceholderToViewIfRequired()
    {
        $view = $this->factory->create(static::TESTED_TYPE, null, [
            'required' => true,
            'widget' => 'choice',
        ])
            ->createView();

        $this->assertNull($view['year']->vars['placeholder']);
        $this->assertNull($view['week']->vars['placeholder']);
    }

    public function testPassPlaceholderAsString()
    {
        $view = $this->factory->create(static::TESTED_TYPE, null, [
            'placeholder' => 'Empty',
            'widget' => 'choice',
        ])
            ->createView();

        $this->assertSame('Empty', $view['year']->vars['placeholder']);
        $this->assertSame('Empty', $view['week']->vars['placeholder']);
    }

    public function testPassPlaceholderAsArray()
    {
        $view = $this->factory->create(static::TESTED_TYPE, null, [
            'placeholder' => [
                'year' => 'Empty year',
                'week' => 'Empty week',
            ],
            'widget' => 'choice',
        ])
            ->createView();

        $this->assertSame('Empty year', $view['year']->vars['placeholder']);
        $this->assertSame('Empty week', $view['week']->vars['placeholder']);
    }

    public function testPassPlaceholderAsPartialArrayAddEmptyIfNotRequired()
    {
        $view = $this->factory->create(static::TESTED_TYPE, null, [
            'required' => false,
            'placeholder' => [
                'year' => 'Empty year',
            ],
            'widget' => 'choice',
        ])
            ->createView();

        $this->assertSame('Empty year', $view['year']->vars['placeholder']);
        $this->assertSame('', $view['week']->vars['placeholder']);
    }

    public function testPassPlaceholderAsPartialArrayAddNullIfRequired()
    {
        $view = $this->factory->create(static::TESTED_TYPE, null, [
            'required' => true,
            'placeholder' => [
                'year' => 'Empty year',
            ],
            'widget' => 'choice',
        ])
            ->createView();

        $this->assertSame('Empty year', $view['year']->vars['placeholder']);
        $this->assertNull($view['week']->vars['placeholder']);
    }

    public function testPassHtml5TypeIfSingleTextAndHtml5Format()
    {
        $view = $this->factory->create(static::TESTED_TYPE, null, [
            'widget' => 'single_text',
        ])
            ->createView();

        $this->assertSame('week', $view->vars['type']);
    }

    public function testDontPassHtml5TypeIfHtml5NotAllowed()
    {
        $view = $this->factory->create(static::TESTED_TYPE, null, [
            'widget' => 'single_text',
            'html5' => false,
        ])
            ->createView();

        $this->assertArrayNotHasKey('type', $view->vars);
    }

    public function testDontPassHtml5TypeIfNotSingleText()
    {
        $view = $this->factory->create(static::TESTED_TYPE, null, [
            'widget' => 'text',
        ])
            ->createView();

        $this->assertArrayNotHasKey('type', $view->vars);
    }

    public function testYearTypeChoiceErrorsBubbleUp()
    {
        $error = new FormError('Invalid!');
        $form = $this->factory->create(static::TESTED_TYPE, null, [
            'widget' => 'choice',
        ]);

        $form['year']->addError($error);

        $this->assertSame([], iterator_to_array($form['year']->getErrors()));
        $this->assertSame([$error], iterator_to_array($form->getErrors()));
    }

    public function testWeekTypeChoiceErrorsBubbleUp()
    {
        $error = new FormError('Invalid!');
        $form = $this->factory->create(static::TESTED_TYPE, null, [
            'widget' => 'choice',
        ]);

        $form['week']->addError($error);

        $this->assertSame([], iterator_to_array($form['week']->getErrors()));
        $this->assertSame([$error], iterator_to_array($form->getErrors()));
    }

    public function testPassDefaultChoiceTranslationDomain()
    {
        $form = $this->factory->create(static::TESTED_TYPE, null, [
            'widget' => 'choice',
        ]);

        $view = $form->createView();

        $this->assertFalse($view['year']->vars['choice_translation_domain']);
        $this->assertFalse($view['week']->vars['choice_translation_domain']);
    }

    public function testPassChoiceTranslationDomainAsString()
    {
        $form = $this->factory->create(static::TESTED_TYPE, null, [
            'choice_translation_domain' => 'messages',
            'widget' => 'choice',
        ]);

        $view = $form->createView();
        $this->assertSame('messages', $view['year']->vars['choice_translation_domain']);
        $this->assertSame('messages', $view['week']->vars['choice_translation_domain']);
    }

    public function testPassChoiceTranslationDomainAsArray()
    {
        $form = $this->factory->create(static::TESTED_TYPE, null, [
            'choice_translation_domain' => [
                'year' => 'foo',
                'week' => 'test',
            ],
            'widget' => 'choice',
        ]);

        $view = $form->createView();
        $this->assertSame('foo', $view['year']->vars['choice_translation_domain']);
        $this->assertSame('test', $view['week']->vars['choice_translation_domain']);
    }

    public function testSubmitNull($expected = null, $norm = null, $view = null)
    {
        $form = $this->factory->create($this->getTestedType(), null, [
            'widget' => 'choice',
        ]);
        $form->submit(null);

        $this->assertSame(['year' => null, 'week' => null], $form->getData());
        $this->assertSame(['year' => null, 'week' => null], $form->getNormData());
        $this->assertSame(['year' => null, 'week' => null], $form->getViewData());
    }

    public function testSubmitFromChoiceEmpty()
    {
        $form = $this->factory->create(static::TESTED_TYPE, null, [
            'widget' => 'choice',
            'required' => false,
        ]);

        $form->submit([
            'year' => '',
            'week' => '',
        ]);

        $this->assertSame(['year' => null, 'week' => null], $form->getData());
    }

    public function testSubmitNullWithText()
    {
        $form = $this->factory->create(static::TESTED_TYPE, null, [
            'widget' => 'text',
        ]);
        $form->submit(null);

        $this->assertSame(['year' => null, 'week' => null], $form->getViewData());
    }

    public function testSubmitNullWithSingleText()
    {
        $form = $this->factory->create(static::TESTED_TYPE, null, [
            'widget' => 'single_text',
            'input' => 'string',
        ]);
        $form->submit(null);

        $this->assertTrue($form->isSynchronized());
        $this->assertNull($form->getData());
        $this->assertSame(['year' => null, 'week' => null], $form->getNormData());
        $this->assertNull($form->getViewData());
    }

    #[DataProvider('provideInputsForEmptySingleText')]
    public function testSubmitEmptySingleTextClearsTheWeek(string $input, array|string $data, ?array $expected)
    {
        $form = $this->factory->create(static::TESTED_TYPE, $data, [
            'widget' => 'single_text',
            'input' => $input,
            'required' => false,
        ]);
        $form->submit('');

        $this->assertTrue($form->isSynchronized());
        $this->assertSame($expected, $form->getData());
        $this->assertNull($form->getViewData());
    }

    public static function provideInputsForEmptySingleText(): iterable
    {
        yield 'array' => ['array', ['year' => 2026, 'week' => 52], ['year' => null, 'week' => null]];
        yield 'string' => ['string', '2026-W52', null];
    }

    public function testSubmitNullUsesDefaultEmptyData($emptyData = [], $expectedData = null)
    {
        $form = $this->factory->create(static::TESTED_TYPE, null, [
            'empty_data' => $emptyData,
            'widget' => 'choice',
        ]);
        $form->submit(null);

        $this->assertSame(['year' => null, 'week' => null], $form->getData());
    }

    #[DataProvider('provideEmptyData')]
    public function testSubmitNullUsesDateEmptyDataString($widget, $emptyData, $expectedData)
    {
        $form = $this->factory->create(static::TESTED_TYPE, null, [
            'widget' => $widget,
            'years' => [2019],
            'empty_data' => $emptyData,
        ]);
        $form->submit(null);

        $this->assertSame($expectedData, $form->getData());
    }

    public static function provideEmptyData(): array
    {
        $lazyEmptyData = static fn (FormInterface $form) => [
            'year' => (string) $form->getConfig()->getOption('years')[0],
            'week' => '1',
        ];

        return [
            'Compound text field' => ['text', ['year' => '2019', 'week' => '1'], ['year' => 2019, 'week' => 1]],
            'Compound choice field' => ['choice', ['year' => '2019', 'week' => '1'], ['year' => 2019, 'week' => 1]],
            'Compound text field with lazy empty data' => ['text', $lazyEmptyData, ['year' => 2019, 'week' => 1]],
            'Compound choice field with lazy empty data' => ['choice', $lazyEmptyData, ['year' => 2019, 'week' => 1]],
        ];
    }
}
