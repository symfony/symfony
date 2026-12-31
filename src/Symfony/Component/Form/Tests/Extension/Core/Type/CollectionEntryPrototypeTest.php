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

use PHPUnit\Framework\TestCase;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\ChoiceList\Loader\CallbackChoiceLoader;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\CollectionType;
use Symfony\Component\Form\Extension\Core\Type\PolymorphicCollectionType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\Forms;
use Symfony\Component\Form\Tests\Fixtures\NumericEntryTypeProvider;

class CollectionEntryPrototypeTest extends TestCase
{
    public function testReusesConfigurationForAddedRowsWithIndependentFormTrees()
    {
        $type = new PrototypeChoiceEntryType();
        $factory = Forms::createFormFactoryBuilder()->addType($type)->getFormFactory();
        $form = $factory->create(CollectionType::class, [4 => ['choice' => 'a']], [
            'entry_type' => PrototypeChoiceEntryType::class,
            'allow_add' => true,
            'prototype' => false,
            'reuse_entry_prototype' => true,
        ]);
        $existing = $form->get('4');
        $form->submit([4 => ['choice' => 'b'], 8 => ['choice' => 'a'], 12 => ['choice' => 'b']]);

        $this->assertSame(2, $type->builds);
        $this->assertSame($existing, $form->get('4'));
        $this->assertSame([4 => ['choice' => 'b'], 8 => ['choice' => 'a'], 12 => ['choice' => 'b']], $form->getData());
        $this->assertSame('[8]', (string) $form->get('8')->getPropertyPath());
        $this->assertSame('[12]', (string) $form->get('12')->getPropertyPath());
        $this->assertNotSame($form->get('8')->get('choice'), $form->get('12')->get('choice'));
        $this->assertSame($form->get('12'), $form->get('12')->get('choice')->getParent());
    }

    public function testNestedLazyChoicesOnlyShowTheSelectionOfTheirRow()
    {
        $type = new PrototypeChoiceEntryType();
        $type->choiceOptions = [
            'choice_lazy' => true,
            'choice_loader' => new CallbackChoiceLoader(static fn () => ['A' => 'a', 'B' => 'b']),
        ];
        $factory = Forms::createFormFactoryBuilder()->addType($type)->getFormFactory();
        $form = $factory->create(CollectionType::class, [], [
            'entry_type' => PrototypeChoiceEntryType::class,
            'allow_add' => true,
            'prototype' => false,
            'reuse_entry_prototype' => true,
        ]);
        $form->submit([['choice' => 'a'], ['choice' => 'b']]);
        $view = $form->createView();

        $this->assertSame(['a'], array_column($view[0]['choice']->vars['choices'], 'value'));
        $this->assertSame(['b'], array_column($view[1]['choice']->vars['choices'], 'value'));
    }

    public function testPolymorphicPrototypesKeepTheirOwnRowAsParent()
    {
        $form = Forms::createFormFactory()->create(CollectionType::class, [], [
            'entry_type' => PolymorphicCollectionType::class,
            'entry_options' => [
                'allow_add' => true,
                'entry_types' => ['text' => TextType::class],
                'entry_type_provider' => new NumericEntryTypeProvider(),
            ],
            'allow_add' => true,
            'prototype' => false,
            'reuse_entry_prototype' => true,
        ]);
        $form->submit([['first'], ['second']]);
        $form->createView();

        foreach ($form as $row) {
            $this->assertSame($row, $row->getConfig()->getAttribute('prototypes')['text']->getParent());
        }
    }

    public function testInvalidChoiceDoesNotAffectOtherRowsOrTheNextForm()
    {
        $type = new PrototypeChoiceEntryType();
        $factory = Forms::createFormFactoryBuilder()->addType($type)->getFormFactory();
        $options = ['entry_type' => PrototypeChoiceEntryType::class, 'allow_add' => true, 'prototype' => false];
        $submitted = [3 => ['choice' => 'invalid'], 5 => ['choice' => 'a'], 7 => ['choice' => 'b']];
        $ordinary = $factory->create(CollectionType::class, [], $options)->submit($submitted);
        $reused = $factory->create(CollectionType::class, [], $options + ['reuse_entry_prototype' => true])->submit($submitted);

        $this->assertSame(4, $type->builds);
        $this->assertSame($ordinary->getData(), $reused->getData());
        $this->assertFalse($reused->get('3')->get('choice')->isSynchronized());
        $this->assertTrue($reused->get('5')->get('choice')->isSynchronized());
        $this->assertTrue($reused->get('7')->get('choice')->isSynchronized());
        $this->assertSame((string) $ordinary->getErrors(true), (string) $reused->getErrors(true));

        $fresh = $factory->create(CollectionType::class, [], $options + ['reuse_entry_prototype' => true])->submit([3 => ['choice' => 'b']]);
        $this->assertTrue($fresh->isValid());
    }
}

class PrototypeChoiceEntryType extends AbstractType
{
    public int $builds = 0;
    public array $choiceOptions = ['choices' => ['A' => 'a', 'B' => 'b']];

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        ++$this->builds;

        $builder->add('choice', ChoiceType::class, $this->choiceOptions);
    }
}
