<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Bridge\Twig\Tests\Extension;

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bridge\Twig\Extension\FormExtension;
use Symfony\Bridge\Twig\Tests\Extension\Fixtures\StubTranslator;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\FormType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormView;
use Symfony\Component\Form\Test\FormIntegrationTestCase;
use Symfony\Component\Translation\TranslatableMessage;

class FormExtensionFieldHelpersTest extends FormIntegrationTestCase
{
    private FormExtension $rawExtension;
    private FormExtension $translatorExtension;
    private FormView $view;

    protected function getTypes(): array
    {
        return [new TextType(), new ChoiceType()];
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->rawExtension = new FormExtension();
        $this->translatorExtension = new FormExtension(new StubTranslator());

        $data = [
            'username' => 'tgalopin',
            'choice_multiple' => ['sugar', 'salt'],
        ];

        $form = $this->factory->createNamedBuilder('register', FormType::class, $data)
            ->add('username', TextType::class, [
                'label' => 'base.username',
                'label_translation_parameters' => ['%label_brand%' => 'Symfony'],
                'help' => 'base.username_help',
                'help_translation_parameters' => ['%help_brand%' => 'Symfony'],
                'translation_domain' => 'forms',
            ])
            ->add('choice_flat', ChoiceType::class, [
                'choices' => [
                    'base.yes' => 'yes',
                    'base.no' => 'no',
                ],
                'choice_translation_domain' => 'forms',
            ])
            ->add('choice_grouped', ChoiceType::class, [
                'choices' => [
                    'base.europe' => [
                        'base.fr' => 'fr',
                        'base.de' => 'de',
                    ],
                    'base.asia' => [
                        'base.cn' => 'cn',
                        'base.jp' => 'jp',
                    ],
                ],
                'choice_translation_domain' => 'forms',
                'label_format' => 'label format for field "%name%" with id "%id%"',
            ])
            ->add('choice_multiple', ChoiceType::class, [
                'choices' => [
                    'base.sugar' => 'sugar',
                    'base.salt' => 'salt',
                ],
                'multiple' => true,
                'expanded' => true,
                'label' => false,
            ])
            ->add('parametrized_choice_label', ChoiceType::class, [
                'choices' => [
                    (object) ['value' => 'yes', 'label' => 'parametrized.%yes%'],
                    (object) ['value' => 'no', 'label' => 'parametrized.%no%'],
                ],
                'choice_value' => 'value',
                'choice_label' => 'label',
                'choice_translation_domain' => 'forms',
                'choice_translation_parameters' => [
                    ['%yes%' => 'YES'],
                    ['%no%' => 'NO'],
                ],
            ])
            ->add('translatable_choice_label', ChoiceType::class, [
                'choices' => [
                    'yes',
                    'no',
                ],
                'choice_label' => static fn (string $choice) => new TranslatableMessage('parametrized.%value%', ['%value%' => $choice], 'forms'),
            ])
            ->getForm()
        ;

        $form->get('username')->addError(new FormError('username.max_length'));

        $this->view = $form->createView();
    }

    public function testFieldName()
    {
        $this->assertFalse($this->view->children['username']->isRendered());
        $this->assertSame('register[username]', $this->rawExtension->getFieldName($this->view->children['username']));
        $this->assertTrue($this->view->children['username']->isRendered());
    }

    public function testFieldId()
    {
        $this->assertSame('register_username', $this->rawExtension->getFieldId($this->view->children['username']));
        $this->assertSame('register_choice_multiple', $this->rawExtension->getFieldId($this->view->children['choice_multiple']));
    }

    public function testFieldValue()
    {
        $this->assertSame('tgalopin', $this->rawExtension->getFieldValue($this->view->children['username']));
        $this->assertSame(['sugar', 'salt'], $this->rawExtension->getFieldValue($this->view->children['choice_multiple']));
    }

    public function testFieldLabel()
    {
        $this->assertSame('base.username', $this->rawExtension->getFieldLabel($this->view->children['username']));
    }

    public function testFieldTranslatedLabel()
    {
        $this->assertSame('[trans]base.username[/trans]', $this->translatorExtension->getFieldLabel($this->view->children['username']));
    }

    public function testFieldLabelFromFormat()
    {
        $this->assertSame('label format for field "choice_grouped" with id "register_choice_grouped"', $this->rawExtension->getFieldLabel($this->view->children['choice_grouped']));
    }

    public function testFieldLabelFallsBackToName()
    {
        $this->assertSame('Choice flat', $this->rawExtension->getFieldLabel($this->view->children['choice_flat']));
    }

    public function testFieldLabelReturnsNullWhenLabelIsDisabled()
    {
        $this->assertNull($this->rawExtension->getFieldLabel($this->view->children['choice_multiple']));
    }

    public function testFieldHelp()
    {
        $this->assertSame('base.username_help', $this->rawExtension->getFieldHelp($this->view->children['username']));
    }

    public function testFieldTranslatedHelp()
    {
        $this->assertSame('[trans]base.username_help[/trans]', $this->translatorExtension->getFieldHelp($this->view->children['username']));
    }

    public function testFieldErrors()
    {
        $errors = $this->rawExtension->getFieldErrors($this->view->children['username']);
        $this->assertSame(['username.max_length'], iterator_to_array($errors));
    }

    public function testFieldTranslatedErrors()
    {
        $errors = $this->translatorExtension->getFieldErrors($this->view->children['username']);
        $this->assertSame(['username.max_length'], iterator_to_array($errors));
    }

    public function testFieldChoicesFlat()
    {
        $choices = $this->rawExtension->getFieldChoices($this->view->children['choice_flat']);

        $choicesArray = [];
        foreach ($choices as $label => $value) {
            $choicesArray[] = ['label' => $label, 'value' => $value];
        }

        $this->assertCount(2, $choicesArray);

        $this->assertSame('yes', $choicesArray[0]['value']);
        $this->assertSame('base.yes', $choicesArray[0]['label']);

        $this->assertSame('no', $choicesArray[1]['value']);
        $this->assertSame('base.no', $choicesArray[1]['label']);
    }

    public function testFieldTranslatedChoicesFlat()
    {
        $choices = $this->translatorExtension->getFieldChoices($this->view->children['choice_flat']);

        $choicesArray = [];
        foreach ($choices as $label => $value) {
            $choicesArray[] = ['label' => $label, 'value' => $value];
        }

        $this->assertCount(2, $choicesArray);

        $this->assertSame('yes', $choicesArray[0]['value']);
        $this->assertSame('[trans]base.yes[/trans]', $choicesArray[0]['label']);

        $this->assertSame('no', $choicesArray[1]['value']);
        $this->assertSame('[trans]base.no[/trans]', $choicesArray[1]['label']);
    }

    public function testFieldChoicesGrouped()
    {
        $choices = $this->rawExtension->getFieldChoices($this->view->children['choice_grouped']);

        $choicesArray = [];
        foreach ($choices as $groupLabel => $groupChoices) {
            $groupChoicesArray = [];
            foreach ($groupChoices as $label => $value) {
                $groupChoicesArray[] = ['label' => $label, 'value' => $value];
            }

            $choicesArray[] = ['label' => $groupLabel, 'choices' => $groupChoicesArray];
        }

        $this->assertCount(2, $choicesArray);

        $this->assertCount(2, $choicesArray[0]['choices']);
        $this->assertSame('base.europe', $choicesArray[0]['label']);

        $this->assertSame('fr', $choicesArray[0]['choices'][0]['value']);
        $this->assertSame('base.fr', $choicesArray[0]['choices'][0]['label']);

        $this->assertSame('de', $choicesArray[0]['choices'][1]['value']);
        $this->assertSame('base.de', $choicesArray[0]['choices'][1]['label']);

        $this->assertCount(2, $choicesArray[1]['choices']);
        $this->assertSame('base.asia', $choicesArray[1]['label']);

        $this->assertSame('cn', $choicesArray[1]['choices'][0]['value']);
        $this->assertSame('base.cn', $choicesArray[1]['choices'][0]['label']);

        $this->assertSame('jp', $choicesArray[1]['choices'][1]['value']);
        $this->assertSame('base.jp', $choicesArray[1]['choices'][1]['label']);
    }

    public function testFieldTranslatedChoicesGrouped()
    {
        $choices = $this->translatorExtension->getFieldChoices($this->view->children['choice_grouped']);

        $choicesArray = [];
        foreach ($choices as $groupLabel => $groupChoices) {
            $groupChoicesArray = [];
            foreach ($groupChoices as $label => $value) {
                $groupChoicesArray[] = ['label' => $label, 'value' => $value];
            }

            $choicesArray[] = ['label' => $groupLabel, 'choices' => $groupChoicesArray];
        }

        $this->assertCount(2, $choicesArray);

        $this->assertCount(2, $choicesArray[0]['choices']);
        $this->assertSame('[trans]base.europe[/trans]', $choicesArray[0]['label']);

        $this->assertSame('fr', $choicesArray[0]['choices'][0]['value']);
        $this->assertSame('[trans]base.fr[/trans]', $choicesArray[0]['choices'][0]['label']);

        $this->assertSame('de', $choicesArray[0]['choices'][1]['value']);
        $this->assertSame('[trans]base.de[/trans]', $choicesArray[0]['choices'][1]['label']);

        $this->assertCount(2, $choicesArray[1]['choices']);
        $this->assertSame('[trans]base.asia[/trans]', $choicesArray[1]['label']);

        $this->assertSame('cn', $choicesArray[1]['choices'][0]['value']);
        $this->assertSame('[trans]base.cn[/trans]', $choicesArray[1]['choices'][0]['label']);

        $this->assertSame('jp', $choicesArray[1]['choices'][1]['value']);
        $this->assertSame('[trans]base.jp[/trans]', $choicesArray[1]['choices'][1]['label']);
    }

    public function testFieldChoicesMultiple()
    {
        $choices = $this->rawExtension->getFieldChoices($this->view->children['choice_multiple']);

        $choicesArray = [];
        foreach ($choices as $label => $value) {
            $choicesArray[] = ['label' => $label, 'value' => $value];
        }

        $this->assertCount(2, $choicesArray);

        $this->assertSame('sugar', $choicesArray[0]['value']);
        $this->assertSame('base.sugar', $choicesArray[0]['label']);

        $this->assertSame('salt', $choicesArray[1]['value']);
        $this->assertSame('base.salt', $choicesArray[1]['label']);
    }

    public function testFieldTranslatedChoicesMultiple()
    {
        $choices = $this->translatorExtension->getFieldChoices($this->view->children['choice_multiple']);

        $choicesArray = [];
        foreach ($choices as $label => $value) {
            $choicesArray[] = ['label' => $label, 'value' => $value];
        }

        $this->assertCount(2, $choicesArray);

        $this->assertSame('sugar', $choicesArray[0]['value']);
        $this->assertSame('[trans]base.sugar[/trans]', $choicesArray[0]['label']);

        $this->assertSame('salt', $choicesArray[1]['value']);
        $this->assertSame('[trans]base.salt[/trans]', $choicesArray[1]['label']);
    }

    public function testChoiceParametrizedLabel()
    {
        $choices = $this->translatorExtension->getFieldChoices($this->view->children['parametrized_choice_label']);

        $choicesArray = [];
        foreach ($choices as $label => $value) {
            $choicesArray[] = ['label' => $label, 'value' => $value];
        }

        $this->assertCount(2, $choicesArray);

        $this->assertSame('yes', $choicesArray[0]['value']);
        $this->assertSame('[trans]parametrized.YES[/trans]', $choicesArray[0]['label']);

        $this->assertSame('no', $choicesArray[1]['value']);
        $this->assertSame('[trans]parametrized.NO[/trans]', $choicesArray[1]['label']);
    }

    public function testChoiceTranslatableLabel()
    {
        $choices = $this->translatorExtension->getFieldChoices($this->view->children['translatable_choice_label']);

        $choicesArray = [];
        foreach ($choices as $label => $value) {
            $choicesArray[] = ['label' => $label, 'value' => $value];
        }

        $this->assertCount(2, $choicesArray);

        $this->assertSame('yes', $choicesArray[0]['value']);
        $this->assertSame('[trans]parametrized.yes[/trans]', $choicesArray[0]['label']);

        $this->assertSame('no', $choicesArray[1]['value']);
        $this->assertSame('[trans]parametrized.no[/trans]', $choicesArray[1]['label']);
    }

    public function testTranslatableMessagesWhenTranslationDomainIsFalse()
    {
        $view = $this->factory->createNamed('name', ChoiceType::class, null, [
            'label' => new TranslatableMessage('label'),
            'help' => new TranslatableMessage('help'),
            'choices' => ['foo'],
            'choice_label' => static fn (string $choice) => new TranslatableMessage($choice),
            'translation_domain' => false,
            'choice_translation_domain' => false,
        ])->createView();

        $this->assertSame('[trans]label[/trans]', $this->translatorExtension->getFieldLabel($view));
        $this->assertSame('[trans]help[/trans]', $this->translatorExtension->getFieldHelp($view));
        $this->assertSame(['[trans]foo[/trans]' => 'foo'], iterator_to_array($this->translatorExtension->getFieldChoices($view)));
    }

    #[DataProvider('providePreferredChoices')]
    public function testFieldChoicesWithPreferredChoices(array $choices, bool $duplicatePreferredChoices, array $expected)
    {
        $view = $this->factory->createNamed('choice', ChoiceType::class, null, [
            'choices' => $choices,
            'preferred_choices' => ['jp', 'de'],
            'duplicate_preferred_choices' => $duplicatePreferredChoices,
        ])->createView();

        $fieldChoices = [];
        foreach ($this->rawExtension->getFieldChoices($view) as $label => $value) {
            $fieldChoices[] = [$label, is_iterable($value) ? iterator_to_array($value) : $value];
        }

        $this->assertSame($expected, $fieldChoices);
    }

    public static function providePreferredChoices(): iterable
    {
        $flat = ['France' => 'fr', 'Germany' => 'de', 'Japan' => 'jp'];
        $grouped = ['Europe' => ['France' => 'fr', 'Germany' => 'de'], 'Asia' => ['Japan' => 'jp']];

        yield 'flat, duplicated' => [$flat, true, [['France', 'fr'], ['Germany', 'de'], ['Japan', 'jp']]];
        yield 'flat, not duplicated' => [$flat, false, [['Japan', 'jp'], ['Germany', 'de'], ['France', 'fr']]];
        yield 'grouped, duplicated' => [$grouped, true, [['Europe', ['France' => 'fr', 'Germany' => 'de']], ['Asia', ['Japan' => 'jp']]]];
        yield 'grouped, not duplicated' => [$grouped, false, [['Europe', ['Germany' => 'de']], ['Asia', ['Japan' => 'jp']], ['Europe', ['France' => 'fr']]]];
    }
}
