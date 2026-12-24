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

use Doctrine\Common\Collections\ArrayCollection;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Form\CallbackTransformer;
use Symfony\Component\Form\Exception\RuntimeException;
use Symfony\Component\Form\Exception\UnexpectedTypeException;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\CollectionType;
use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\Extension\Csrf\CsrfExtension;
use Symfony\Component\Form\Form;
use Symfony\Component\Form\Forms;
use Symfony\Component\Form\FormView;
use Symfony\Component\Form\Tests\Fixtures\Author;
use Symfony\Component\Form\Tests\Fixtures\AuthorType;
use Symfony\Component\Form\Tests\Fixtures\BlockPrefixedFooTextType;
use Symfony\Component\Form\Tests\Fixtures\CollectionWithPreSetDataType;
use Symfony\Component\Form\Tests\Fixtures\CollectionWithRecursiveSetDataType;
use Symfony\Component\Form\Tests\Fixtures\CustomChildCollectionType;
use Symfony\Component\Form\Tests\Fixtures\CustomCollectionType;
use Symfony\Component\Form\Tests\Fixtures\ExtendedCollectionType;
use Symfony\Component\Form\Tests\Fixtures\Product;
use Symfony\Component\Form\Tests\Fixtures\ProductType;
use Symfony\Component\PropertyAccess\PropertyPath;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;

class CollectionTypeTest extends BaseTypeTestCase
{
    public const TESTED_TYPE = CollectionType::class;

    public function testContainsNoChildByDefault()
    {
        $form = $this->factory->create(static::TESTED_TYPE, null, [
            'entry_type' => TextTypeTest::TESTED_TYPE,
        ]);

        $this->assertCount(0, $form);
    }

    public function testSetDataAdjustsSize()
    {
        $form = $this->factory->create(static::TESTED_TYPE, null, [
            'entry_type' => TextTypeTest::TESTED_TYPE,
            'entry_options' => [
                'attr' => ['maxlength' => 20],
            ],
        ]);
        $form->setData(['foo@foo.com', 'foo@bar.com']);

        $this->assertInstanceOf(Form::class, $form[0]);
        $this->assertInstanceOf(Form::class, $form[1]);
        $this->assertCount(2, $form);
        $this->assertEquals('foo@foo.com', $form[0]->getData());
        $this->assertEquals('foo@bar.com', $form[1]->getData());
        $formAttrs0 = $form[0]->getConfig()->getOption('attr');
        $formAttrs1 = $form[1]->getConfig()->getOption('attr');
        $this->assertEquals(20, $formAttrs0['maxlength']);
        $this->assertEquals(20, $formAttrs1['maxlength']);

        $form->setData(['foo@baz.com']);
        $this->assertInstanceOf(Form::class, $form[0]);
        $this->assertArrayNotHasKey(1, $form);
        $this->assertCount(1, $form);
        $this->assertEquals('foo@baz.com', $form[0]->getData());
        $formAttrs0 = $form[0]->getConfig()->getOption('attr');
        $this->assertEquals(20, $formAttrs0['maxlength']);
    }

    public function testSetDataPreservesChildrenAddedByPreSetDataListenerInChildType()
    {
        $form = $this->factory->create(CollectionWithPreSetDataType::class, null, [
            'entry_type' => TextTypeTest::TESTED_TYPE,
        ]);

        $form->setData(['foo@foo.com']);

        $this->assertTrue($form->has('0'));
        $this->assertTrue($form->has('foo'));
        $this->assertInstanceOf(TextareaType::class, $form->get('0')->getConfig()->getType()->getInnerType());
        $this->assertSame('foo@foo.com', $form->get('0')->getData());
    }

    public function testSetDataPreservesChildrenWhenPreSetDataListenerCallsSetDataRecursively()
    {
        $form = $this->factory->create(CollectionWithRecursiveSetDataType::class, null, [
            'entry_type' => TextTypeTest::TESTED_TYPE,
        ]);

        $form->setData(['foo@foo.com']);

        $this->assertTrue($form->has('0'));
        $this->assertTrue($form->has('foo'));
    }

    public function testEntriesAreCreatedFromTheKeysOfTheViewData()
    {
        $builder = $this->factory->createBuilder(static::TESTED_TYPE, [5 => 'tea', 9 => 'milk'], [
            'entry_type' => TextTypeTest::TESTED_TYPE,
        ]);
        $builder->addModelTransformer(new CallbackTransformer(static fn (array $value) => array_combine(['x', 'y'], $value), static fn (array $value) => array_combine([5, 9], $value)));
        $builder->addViewTransformer(new CallbackTransformer(static fn (array $value) => array_combine([5, 9], $value), static fn (array $value) => array_combine(['x', 'y'], $value)));

        $view = $builder->getForm()->createView();

        $this->assertSame([5 => 'tea', 9 => 'milk'], array_map(static fn (FormView $entry) => $entry->vars['value'], $view->children));
    }

    public function testEntriesAreCreatedFromAnArrayViewDataWhenTheNormDataIsAString()
    {
        $builder = $this->factory->createBuilder(static::TESTED_TYPE, ['tea', 'milk'], [
            'entry_type' => TextTypeTest::TESTED_TYPE,
        ]);
        $builder->addModelTransformer(new CallbackTransformer(static fn (array $value) => json_encode($value), static fn (string $value) => json_decode($value, true)));
        $builder->addViewTransformer(new CallbackTransformer(static fn (string $value) => json_decode($value, true), static fn (array $value) => json_encode($value)));

        $view = $builder->getForm()->createView();

        $this->assertSame(['tea', 'milk'], array_map(static fn (FormView $entry) => $entry->vars['value'], $view->children));
    }

    public function testSubmittedEntriesAreMatchedWithTheKeysOfTheViewData()
    {
        $builder = $this->factory->createBuilder(static::TESTED_TYPE, ['a' => 'A', 'b' => 'B', 'c' => 'C'], [
            'entry_type' => TextTypeTest::TESTED_TYPE,
            'allow_add' => true,
            'allow_delete' => true,
            'delete_empty' => true,
        ]);
        $builder->addViewTransformer(new CallbackTransformer(static fn (array $value) => array_combine(array_map(static fn ($key) => 'v'.$key, array_keys($value)), $value), static fn (array $value) => array_combine(array_map(static fn ($key) => substr($key, 1), array_keys($value)), $value)));
        $form = $builder->getForm();

        $form->submit(['va' => 'A2', 'vb' => '', 'vd' => 'D', 've' => '']);

        $this->assertSame(['a' => 'A2', 'd' => 'D'], $form->getData());
    }

    public function testDeleteEmptyKeepsExistingEntriesOfTheViewDataIfDeleteNotAllowed()
    {
        $builder = $this->factory->createBuilder(static::TESTED_TYPE, ['a' => 'A', 'b' => 'B', 'c' => 'C'], [
            'entry_type' => TextTypeTest::TESTED_TYPE,
            'allow_add' => true,
            'delete_empty' => true,
        ]);
        $builder->addViewTransformer(new CallbackTransformer(static fn (array $value) => array_combine(array_map(static fn ($key) => 'v'.$key, array_keys($value)), $value), static fn (array $value) => array_combine(array_map(static fn ($key) => substr($key, 1), array_keys($value)), $value)));
        $form = $builder->getForm();

        $form->submit(['va' => 'A', 'vb' => '', 'vc' => 'C', 'vd' => '']);

        $this->assertSame(['a' => 'A', 'b' => null, 'c' => 'C'], $form->getData());
    }

    public function testSubmitAnArrayViewDataWhenTheNormDataIsAString()
    {
        $builder = $this->factory->createBuilder(static::TESTED_TYPE, ['a' => 'A', 'b' => 'B'], [
            'entry_type' => TextTypeTest::TESTED_TYPE,
            'allow_delete' => true,
        ]);
        $builder->addModelTransformer(new CallbackTransformer(static fn (array $value) => json_encode($value), static fn (string $value) => json_decode($value, true)));
        $builder->addViewTransformer(new CallbackTransformer(static fn (string $value) => json_decode($value, true), static fn (array $value) => json_encode($value)));
        $form = $builder->getForm();

        $form->submit(['a' => 'A2']);

        $this->assertSame(['a' => 'A2'], $form->getData());
    }

    public function testThrowsExceptionIfObjectIsNotTraversable()
    {
        $form = $this->factory->create(static::TESTED_TYPE, null, [
            'entry_type' => TextTypeTest::TESTED_TYPE,
        ]);
        $this->expectException(UnexpectedTypeException::class);
        $form->setData(new \stdClass());
    }

    public function testNotResizedIfSubmittedWithMissingData()
    {
        $form = $this->factory->create(static::TESTED_TYPE, null, [
            'entry_type' => TextTypeTest::TESTED_TYPE,
        ]);
        $form->setData(['foo@foo.com', 'bar@bar.com']);
        $form->submit(['foo@bar.com']);

        $this->assertTrue($form->has('0'));
        $this->assertTrue($form->has('1'));
        $this->assertEquals('foo@bar.com', $form[0]->getData());
        $this->assertEquals('', $form[1]->getData());
    }

    public function testResizedDownIfSubmittedWithMissingDataAndAllowDelete()
    {
        $form = $this->factory->create(static::TESTED_TYPE, null, [
            'entry_type' => TextTypeTest::TESTED_TYPE,
            'allow_delete' => true,
        ]);
        $form->setData(['foo@foo.com', 'bar@bar.com']);
        $form->submit(['foo@foo.com']);

        $this->assertTrue($form->has('0'));
        $this->assertFalse($form->has('1'));
        $this->assertEquals('foo@foo.com', $form[0]->getData());
        $this->assertEquals(['foo@foo.com'], $form->getData());
    }

    public function testNotResizedIfSubmittedWithNullDataAndAllowDelete()
    {
        $form = $this->factory->create(static::TESTED_TYPE, ['foo@foo.com', 'bar@bar.com'], [
            'entry_type' => TextTypeTest::TESTED_TYPE,
            'allow_delete' => true,
        ]);
        $form->submit(['foo@bar.com', null]);

        $this->assertTrue($form->has('1'));
        $this->assertSame(['foo@bar.com', null], $form->getData());
        $this->assertSame([], $form->getExtraData());
    }

    public function testResizedDownIfSubmittedWithNullDataAndDeleteEmpty()
    {
        $form = $this->factory->create(static::TESTED_TYPE, ['foo@foo.com', 'bar@bar.com'], [
            'entry_type' => TextTypeTest::TESTED_TYPE,
            'allow_delete' => true,
            'delete_empty' => true,
        ]);
        $form->submit(['foo@foo.com', null]);

        $this->assertFalse($form->has('1'));
        $this->assertSame(['foo@foo.com'], $form->getData());
        $this->assertSame([], $form->getExtraData());
    }

    public function testDeleteEmptyPreservesUnsubmittedEntries()
    {
        $form = $this->factory->create(static::TESTED_TYPE, ['kept', '', 'original'], [
            'delete_empty' => true,
        ]);

        $form->submit([2 => 'updated'], false);

        $this->assertSame(['kept', '', 'updated'], $form->getData());
        $this->assertFalse($form->get('0')->isSubmitted());
        $this->assertFalse($form->get('1')->isSubmitted());
        $this->assertTrue($form->get('2')->isSubmitted());
        $this->assertTrue($form->isValid());
    }

    public function testResizedDownIfSubmittedWithEmptyDataAndDeleteEmpty()
    {
        $form = $this->factory->create(static::TESTED_TYPE, null, [
            'entry_type' => TextTypeTest::TESTED_TYPE,
            'allow_delete' => true,
            'delete_empty' => true,
        ]);

        $form->setData(['foo@foo.com', 'bar@bar.com']);
        $form->submit(['foo@foo.com', '']);

        $this->assertTrue($form->has('0'));
        $this->assertFalse($form->has('1'));
        $this->assertEquals('foo@foo.com', $form[0]->getData());
        $this->assertEquals(['foo@foo.com'], $form->getData());
    }

    public function testResizedDownWithDeleteEmptyCallable()
    {
        $form = $this->factory->create(static::TESTED_TYPE, null, [
            'entry_type' => AuthorType::class,
            'allow_delete' => true,
            'delete_empty' => static fn (?Author $obj = null) => null === $obj || !$obj->firstName,
        ]);

        $form->setData([new Author('Bob'), new Author('Alice')]);
        $form->submit([['firstName' => 'Bob'], ['firstName' => '']]);

        $this->assertTrue($form->has('0'));
        $this->assertFalse($form->has('1'));
        $this->assertEquals(new Author('Bob'), $form[0]->getData());
        $this->assertEquals([new Author('Bob')], $form->getData());
    }

    public function testResizedDownIfSubmittedWithCompoundEmptyDataDeleteEmptyAndNoDataClass()
    {
        $form = $this->factory->create(static::TESTED_TYPE, null, [
            'entry_type' => AuthorType::class,
            // If the field is not required, no new Author will be created if the
            // form is completely empty
            'entry_options' => ['data_class' => null],
            'allow_add' => true,
            'allow_delete' => true,
            'delete_empty' => static fn ($author) => empty($author['firstName']),
        ]);
        $form->setData([['firstName' => 'first', 'lastName' => 'last']]);
        $form->submit([
            ['firstName' => 's_first', 'lastName' => 's_last'],
            ['firstName' => '', 'lastName' => ''],
        ]);
        $this->assertTrue($form->has('0'));
        $this->assertFalse($form->has('1'));
        $this->assertEquals(['firstName' => 's_first', 'lastName' => 's_last'], $form[0]->getData());
        $this->assertEquals([['firstName' => 's_first', 'lastName' => 's_last']], $form->getData());
    }

    public function testDontAddEmptyDataIfDeleteEmpty()
    {
        $form = $this->factory->create(static::TESTED_TYPE, null, [
            'entry_type' => TextTypeTest::TESTED_TYPE,
            'allow_add' => true,
            'delete_empty' => true,
        ]);

        $form->setData(['foo@foo.com']);
        $form->submit(['foo@foo.com', '']);

        $this->assertTrue($form->has('0'));
        $this->assertFalse($form->has('1'));
        $this->assertEquals('foo@foo.com', $form[0]->getData());
        $this->assertEquals(['foo@foo.com'], $form->getData());
    }

    public function testDeleteEmptyKeepsExistingEntriesOfAClonedForm()
    {
        $form = clone $this->factory->create(static::TESTED_TYPE, ['foo@foo.com', 'bar@bar.com'], [
            'entry_type' => TextTypeTest::TESTED_TYPE,
            'delete_empty' => true,
        ]);

        $form->submit(['foo@foo.com', '']);

        $this->assertSame(['foo@foo.com', null], $form->getData());
    }

    public function testDeleteEmptyRemovesNullEntriesLeftEmpty()
    {
        $form = $this->factory->create(static::TESTED_TYPE, [null, null], [
            'entry_type' => TextTypeTest::TESTED_TYPE,
            'delete_empty' => true,
        ]);

        $form->submit(['foo@foo.com', '']);

        $this->assertTrue($form->has('0'));
        $this->assertFalse($form->has('1'));
        $this->assertSame(['foo@foo.com'], $form->getData());
    }

    public function testDontAddEmptyEntriesToAnObjectCollectionIfDeleteEmpty()
    {
        $form = $this->factory->create(static::TESTED_TYPE, null, [
            'entry_type' => AuthorType::class,
            'allow_add' => true,
            'delete_empty' => static fn (?Author $author) => !$author?->firstName,
        ]);

        $form->setData($authors = new ArrayCollection([new Author('first', 'last')]));
        $form->submit([
            ['firstName' => 's_first', 'lastName' => 's_last'],
            ['firstName' => '', 'lastName' => ''],
        ]);

        $this->assertFalse($form->has('1'));
        $this->assertEquals([new Author('s_first', 's_last')], $authors->toArray());
    }

    public function testDontAddEmptyEntriesIfDeleteEmptyAndTheModelTransformerReturnsAnObject()
    {
        $builder = $this->factory->createBuilder(static::TESTED_TYPE, null, [
            'entry_type' => AuthorType::class,
            'allow_add' => true,
            'delete_empty' => static fn (?Author $author) => !$author?->firstName,
        ]);
        $builder->addModelTransformer(new CallbackTransformer(static fn (?array $value) => new ArrayCollection($value ?? []), static fn (ArrayCollection $value) => $value->toArray()));
        $form = $builder->getForm();

        $form->setData([new Author('first', 'last')]);
        $form->submit([
            ['firstName' => 's_first', 'lastName' => 's_last'],
            ['firstName' => '', 'lastName' => ''],
        ]);

        $this->assertFalse($form->has('1'));
        $this->assertEquals([new Author('s_first', 's_last')], $form->getData());
    }

    public function testNoDeleteEmptyIfDeleteNotAllowed()
    {
        $form = $this->factory->create(static::TESTED_TYPE, null, [
            'entry_type' => TextTypeTest::TESTED_TYPE,
            'allow_delete' => false,
            'delete_empty' => true,
        ]);

        $form->setData(['foo@foo.com']);
        $form->submit(['']);

        $this->assertTrue($form->has('0'));
        $this->assertEquals('', $form[0]->getData());
    }

    public function testNoDeleteEmptyOfAnArrayObjectIfDeleteNotAllowed()
    {
        $form = $this->factory->create(static::TESTED_TYPE, new \ArrayObject(['foo@foo.com']), [
            'entry_type' => TextTypeTest::TESTED_TYPE,
            'allow_delete' => false,
            'delete_empty' => true,
        ]);

        $form->submit(['']);

        $this->assertTrue($form->has('0'));
        $this->assertSame([null], $form->getData()->getArrayCopy());
    }

    public function testResizedDownIfSubmittedWithCompoundEmptyDataAndDeleteEmpty()
    {
        $form = $this->factory->create(static::TESTED_TYPE, null, [
            'entry_type' => 'Symfony\Component\Form\Tests\Fixtures\AuthorType',
            // If the field is not required, no new Author will be created if the
            // form is completely empty
            'entry_options' => ['required' => false],
            'allow_add' => true,
            'delete_empty' => true,
        ]);

        $form->setData([new Author('first', 'last')]);
        $form->submit([
            ['firstName' => 's_first', 'lastName' => 's_last'],
            ['firstName' => '', 'lastName' => ''],
        ]);

        $this->assertTrue($form->has('0'));
        $this->assertFalse($form->has('1'));
        $this->assertEquals(new Author('s_first', 's_last'), $form[0]->getData());
        $this->assertEquals([new Author('s_first', 's_last')], $form->getData());
    }

    public function testNotDeleteEmptyIfInvalid()
    {
        $form = $this->factory->create(static::TESTED_TYPE, null, [
            'entry_type' => ChoiceType::class,
            'entry_options' => [
                'choices' => ['a', 'b'],
            ],
            'allow_add' => true,
            'allow_delete' => true,
            'delete_empty' => true,
        ]);

        $form->submit(['a', 'x', '']);

        $this->assertSame(['a'], $form->getData());
        $this->assertCount(2, $form);
        $this->assertTrue($form->has('1'));
        $this->assertFalse($form[1]->isValid());
        $this->assertNull($form[1]->getData());
        $this->assertSame('x', $form[1]->getViewData());
    }

    public function testNotResizedIfSubmittedWithExtraData()
    {
        $form = $this->factory->create(static::TESTED_TYPE, null, [
            'entry_type' => TextTypeTest::TESTED_TYPE,
        ]);
        $form->setData(['foo@bar.com']);
        $form->submit(['foo@foo.com', 'bar@bar.com']);

        $this->assertTrue($form->has('0'));
        $this->assertFalse($form->has('1'));
        $this->assertEquals('foo@foo.com', $form[0]->getData());
    }

    public function testResizedUpIfSubmittedWithExtraDataAndAllowAdd()
    {
        $form = $this->factory->create(static::TESTED_TYPE, null, [
            'entry_type' => TextTypeTest::TESTED_TYPE,
            'allow_add' => true,
        ]);
        $form->setData(['foo@bar.com']);
        $form->submit(['foo@bar.com', 'bar@bar.com']);

        $this->assertTrue($form->has('0'));
        $this->assertTrue($form->has('1'));
        $this->assertEquals('foo@bar.com', $form[0]->getData());
        $this->assertEquals('bar@bar.com', $form[1]->getData());
        $this->assertEquals(['foo@bar.com', 'bar@bar.com'], $form->getData());
    }

    public function testIgnoresSubmittedEntriesWithInvalidNameWhenAllowAdd()
    {
        $form = $this->factory->create(static::TESTED_TYPE, null, [
            'entry_type' => TextTypeTest::TESTED_TYPE,
            'allow_add' => true,
        ]);
        $form->submit(['a.b' => 'x', 0 => 'y']);

        $this->assertFalse($form->has('a.b'));
        $this->assertTrue($form->has('0'));
        $this->assertSame('y', $form[0]->getData());
        $this->assertSame(['a.b' => 'x'], $form->getExtraData());
    }

    public function testIgnoresSubmittedEntriesWithEmptyNameWhenAllowAdd()
    {
        $form = $this->factory->create(static::TESTED_TYPE, null, [
            'entry_type' => TextTypeTest::TESTED_TYPE,
            'allow_add' => true,
        ]);
        $form->submit(['' => 'x', 0 => 'y']);

        $this->assertFalse($form->has(''));
        $this->assertSame([0 => 'y'], $form->getData());
        $this->assertSame(['' => 'x'], $form->getExtraData());
    }

    public function testAllowAddButNoPrototype()
    {
        $form = $this->factory->create(static::TESTED_TYPE, null, [
            'entry_type' => FormTypeTest::TESTED_TYPE,
            'allow_add' => true,
            'prototype' => false,
        ]);

        $this->assertFalse($form->has('__name__'));
    }

    public function testPrototypeMultipartPropagation()
    {
        $form = $this->factory
            ->create(static::TESTED_TYPE, null, [
                'entry_type' => FileTypeTest::TESTED_TYPE,
                'allow_add' => true,
                'prototype' => true,
            ])
        ;

        $this->assertTrue($form->createView()->vars['multipart']);
    }

    public function testPrototypeReferencesTheForm()
    {
        $view = $this->factory
            ->createNamedBuilder('parent', FormTypeTest::TESTED_TYPE, null, ['form_attr' => true])
            ->add('children', static::TESTED_TYPE, [
                'entry_type' => AuthorType::class,
                'allow_add' => true,
            ])
            ->getForm()
            ->createView();

        $prototype = $view['children']->vars['prototype'];

        $this->assertSame('form_parent', $prototype->vars['attr']['form']);
        $this->assertSame('form_parent', $prototype['firstName']->vars['attr']['form']);
    }

    public function testFormIdIsSetWhenOnlyThePrototypeReferencesIt()
    {
        $view = $this->factory
            ->createNamedBuilder('parent', FormTypeTest::TESTED_TYPE)
            ->add('children', static::TESTED_TYPE, [
                'entry_options' => ['form_attr' => true],
                'allow_add' => true,
            ])
            ->getForm()
            ->createView();

        $this->assertSame('form_parent', $view->vars['form_id']);
        $this->assertSame('form_parent', $view['children']->vars['prototype']->vars['attr']['form']);
    }

    public function testGetDataDoesNotContainsPrototypeNameBeforeDataAreSet()
    {
        $form = $this->factory->create(static::TESTED_TYPE, [], [
            'entry_type' => FileTypeTest::TESTED_TYPE,
            'prototype' => true,
            'allow_add' => true,
        ]);

        $data = $form->getData();
        $this->assertArrayNotHasKey('__name__', $data);
    }

    public function testGetDataDoesNotContainsPrototypeNameAfterDataAreSet()
    {
        $form = $this->factory->create(static::TESTED_TYPE, [], [
            'entry_type' => FileTypeTest::TESTED_TYPE,
            'allow_add' => true,
            'prototype' => true,
        ]);

        $form->setData(['foobar.png']);
        $data = $form->getData();
        $this->assertArrayNotHasKey('__name__', $data);
    }

    public function testPrototypeNameOption()
    {
        $form = $this->factory->create(static::TESTED_TYPE, null, [
            'entry_type' => FormTypeTest::TESTED_TYPE,
            'prototype' => true,
            'allow_add' => true,
        ]);

        $this->assertSame('__name__', $form->getConfig()->getAttribute('prototype')->getName(), '__name__ is the default');

        $form = $this->factory->create(static::TESTED_TYPE, null, [
            'entry_type' => FormTypeTest::TESTED_TYPE,
            'prototype' => true,
            'allow_add' => true,
            'prototype_name' => '__test__',
        ]);

        $this->assertSame('__test__', $form->getConfig()->getAttribute('prototype')->getName());
    }

    public function testPrototypeDefaultLabel()
    {
        $form = $this->factory->create(static::TESTED_TYPE, [], [
            'entry_type' => FileTypeTest::TESTED_TYPE,
            'allow_add' => true,
            'prototype' => true,
            'prototype_name' => '__test__',
        ]);

        $this->assertSame('__test__label__', $form->createView()->vars['prototype']->vars['label']);
    }

    public function testPrototypeData()
    {
        $form = $this->factory->create(static::TESTED_TYPE, [], [
            'allow_add' => true,
            'prototype' => true,
            'prototype_data' => 'foo',
            'entry_type' => TextTypeTest::TESTED_TYPE,
            'entry_options' => [
                'data' => 'bar',
                'label' => false,
            ],
        ]);

        $this->assertSame('foo', $form->createView()->vars['prototype']->vars['value']);
        $this->assertFalse($form->createView()->vars['prototype']->vars['label']);
    }

    public function testPrototypeDefaultRequired()
    {
        $form = $this->factory->create(static::TESTED_TYPE, [], [
            'entry_type' => FileTypeTest::TESTED_TYPE,
            'allow_add' => true,
            'prototype' => true,
            'prototype_name' => '__test__',
        ]);

        $this->assertTrue($form->createView()->vars['prototype']->vars['required']);
    }

    public function testPrototypeSetNotRequired()
    {
        $form = $this->factory->create(static::TESTED_TYPE, [], [
            'entry_type' => FileTypeTest::TESTED_TYPE,
            'allow_add' => true,
            'prototype' => true,
            'prototype_name' => '__test__',
            'required' => false,
        ]);

        $this->assertFalse($form->createView()->vars['required'], 'collection is not required');
        $this->assertFalse($form->createView()->vars['prototype']->vars['required'], '"prototype" should not be required');
    }

    public function testPrototypeSetNotRequiredIfParentNotRequired()
    {
        $child = $this->factory->create(static::TESTED_TYPE, [], [
            'entry_type' => FileTypeTest::TESTED_TYPE,
            'allow_add' => true,
            'prototype' => true,
            'prototype_name' => '__test__',
        ]);

        $parent = $this->factory->create(FormTypeTest::TESTED_TYPE, [], [
            'required' => false,
        ]);

        $child->setParent($parent);
        $this->assertFalse($parent->createView()->vars['required'], 'Parent is not required');
        $this->assertFalse($child->createView()->vars['required'], 'Child is not required');
        $this->assertFalse($child->createView()->vars['prototype']->vars['required'], '"Prototype" should not be required');
    }

    public function testPrototypeNotOverrideRequiredByEntryOptionsInFavorOfParent()
    {
        $child = $this->factory->create(static::TESTED_TYPE, [], [
            'entry_type' => FileTypeTest::TESTED_TYPE,
            'allow_add' => true,
            'prototype' => true,
            'prototype_name' => '__test__',
            'entry_options' => [
                'required' => true,
            ],
        ]);

        $parent = $this->factory->create(FormTypeTest::TESTED_TYPE, [], [
            'required' => false,
        ]);

        $child->setParent($parent);

        $this->assertFalse($parent->createView()->vars['required'], 'Parent is not required');
        $this->assertFalse($child->createView()->vars['required'], 'Child is not required');
        $this->assertFalse($child->createView()->vars['prototype']->vars['required'], '"Prototype" should not be required');
    }

    public function testEntriesAreNotRequiredByDefaultWhenCollectionIsNotRequired()
    {
        $form = $this->factory->create(static::TESTED_TYPE, ['foo'], [
            'entry_type' => TextTypeTest::TESTED_TYPE,
            'required' => false,
        ]);

        $this->assertFalse($form->isRequired());
        $this->assertFalse($form->get('0')->isRequired(), 'entry inherits the required state of the collection');
    }

    public function testEntriesKeepTheirRequiredStateWhenInheritRequiredIsFalse()
    {
        $form = $this->factory->create(static::TESTED_TYPE, ['foo'], [
            'entry_type' => TextTypeTest::TESTED_TYPE,
            'allow_add' => true,
            'required' => false,
            'inherit_required' => false,
        ]);

        $view = $form->createView();

        $this->assertFalse($form->isRequired(), 'collection is not required');
        $this->assertTrue($form->get('0')->isRequired(), 'entry keeps its own required state');
        $this->assertTrue($view->vars['prototype']->vars['required'], '"prototype" keeps its own required state');
    }

    public function testEntriesRespectEntryOptionsRequiredWhenInheritRequiredIsFalse()
    {
        $form = $this->factory->create(static::TESTED_TYPE, ['foo'], [
            'entry_type' => TextTypeTest::TESTED_TYPE,
            'allow_add' => true,
            'required' => false,
            'inherit_required' => false,
            'entry_options' => [
                'required' => false,
            ],
        ]);

        $view = $form->createView();

        $this->assertFalse($form->get('0')->isRequired(), 'entry keeps the required state from the entry options');
        $this->assertFalse($view->vars['prototype']->vars['required'], '"prototype" keeps the required state from the entry options');
    }

    public function testEntriesFollowAnOuterFormThatIsNotRequiredWhenInheritRequiredIsFalse()
    {
        $child = $this->factory->create(static::TESTED_TYPE, ['foo'], [
            'entry_type' => TextTypeTest::TESTED_TYPE,
            'inherit_required' => false,
        ]);

        $parent = $this->factory->create(FormTypeTest::TESTED_TYPE, [], [
            'required' => false,
        ]);

        $child->setParent($parent);

        $this->assertFalse($child->get('0')->isRequired(), 'entry follows the form holding the collection');
    }

    public function testEntriesKeepTheirRequiredStateInNestedCollectionsWhenInheritRequiredIsFalse()
    {
        $form = $this->factory->create(static::TESTED_TYPE, [['foo']], [
            'entry_type' => static::TESTED_TYPE,
            'required' => false,
            'inherit_required' => false,
            'entry_options' => [
                'entry_type' => TextTypeTest::TESTED_TYPE,
                'required' => false,
                'inherit_required' => false,
            ],
        ]);

        $this->assertFalse($form->isRequired(), 'outer collection is not required');
        $this->assertFalse($form->get('0')->isRequired(), 'inner collection is not required');
        $this->assertTrue($form->get('0')->get('0')->isRequired(), 'entry keeps its own required state');
    }

    public function testPrototypeOptionsOverrideEntryOptions()
    {
        $form = $this->factory->create(static::TESTED_TYPE, [], [
            'allow_add' => true,
            'prototype' => true,
            'entry_type' => TextTypeTest::TESTED_TYPE,
            'entry_options' => [
                'help' => null,
            ],
            'prototype_options' => [
                'help' => 'foo',
            ],
        ]);

        $this->assertSame('foo', $form->createView()->vars['prototype']->vars['help']);
    }

    public function testPrototypeOptionsAppliedToNewFields()
    {
        $form = $this->factory->create(static::TESTED_TYPE, ['first'], [
            'allow_add' => true,
            'prototype' => true,
            'entry_type' => TextTypeTest::TESTED_TYPE,
            'entry_options' => [
                'disabled' => true,
            ],
            'prototype_options' => [
                'disabled' => false,
            ],
        ]);

        $form->submit(['first_changed', 'second']);

        $this->assertTrue($form->has('0'));
        $this->assertTrue($form->has('1'));
        $this->assertSame('first', $form[0]->getData());
        $this->assertSame('second', $form[1]->getData());
        $this->assertSame(['first', 'second'], $form->getData());
    }

    public function testEntriesBlockPrefixes()
    {
        $collectionView = $this->factory->createNamed('fields', static::TESTED_TYPE, [''], [
            'allow_add' => true,
        ])
            ->createView()
        ;

        $expectedBlockPrefixes = [
            'form',
            'collection_entry',
            'text',
            '_fields_entry',
        ];

        $this->assertCount(1, $collectionView);
        $this->assertSame($expectedBlockPrefixes, $collectionView[0]->vars['block_prefixes']);
        $this->assertSame($expectedBlockPrefixes, $collectionView->vars['prototype']->vars['block_prefixes']);
    }

    public function testEntriesBlockPrefixesWithCsrfProtection()
    {
        $tokenManager = $this->createStub(CsrfTokenManagerInterface::class);
        $tokenManager->method('getToken')->willReturn(new CsrfToken('fields', 'token'));
        $factory = Forms::createFormFactoryBuilder()
            ->addExtension(new CsrfExtension($tokenManager))
            ->getFormFactory();

        $collectionView = $factory->createNamed('fields', static::TESTED_TYPE, [''])->createView();

        $this->assertSame(['form', 'collection_entry', 'text', '_fields_entry'], $collectionView[0]->vars['block_prefixes']);
        $this->assertSame(['form', 'hidden', 'csrf_token', '_fields__token'], $collectionView['_token']->vars['block_prefixes']);
    }

    #[DataProvider('provideCollectionEntryBlockPrefixes')]
    public function testEntriesInheritCollectionBlockPrefixes(string $type, array $options, array $prefixes)
    {
        $view = $this->factory->createNamed('fields', $type, ['value'], $options + [
            'allow_add' => true,
            'entry_options' => ['block_prefix' => 'entry_custom'],
            'prototype_options' => ['block_prefix' => 'prototype_custom'],
        ])->createView();

        $this->assertSame(['form', ...$prefixes, 'text', 'entry_custom', '_fields_entry'], $view[0]->vars['block_prefixes']);
        $this->assertSame(['form', ...$prefixes, 'text', 'prototype_custom', '_fields_entry'], $view->vars['prototype']->vars['block_prefixes']);
    }

    public static function provideCollectionEntryBlockPrefixes(): iterable
    {
        yield 'block prefix option' => [CollectionType::class, ['block_prefix' => 'custom'], ['collection_entry', 'custom_entry']];
        yield 'custom collection type' => [CustomCollectionType::class, [], ['collection_entry', 'custom_collection_entry']];
        yield 'inherited collection type' => [CustomChildCollectionType::class, [], ['collection_entry', 'custom_collection_entry', 'custom_child_collection_entry']];
        yield 'type and option' => [CustomChildCollectionType::class, ['block_prefix' => 'custom'], ['collection_entry', 'custom_collection_entry', 'custom_child_collection_entry', 'custom_entry']];
        yield 'collection subclass' => [ExtendedCollectionType::class, [], ['collection_entry', 'extended_collection_entry']];
    }

    public function testEmptyCollectionPrototypeInheritsBlockPrefixes()
    {
        $view = $this->factory->createNamed('fields', CustomCollectionType::class, [], [
            'allow_add' => true,
        ])->createView();

        $this->assertCount(0, $view);
        $this->assertSame(['form', 'collection_entry', 'custom_collection_entry', 'text', '_fields_entry'], $view->vars['prototype']->vars['block_prefixes']);
    }

    #[DataProvider('provideDuplicateEntryBlockPrefixes')]
    public function testEntryBlockPrefixesAreNotDuplicated(array $options, array $prefixes)
    {
        $view = $this->factory->createNamed('fields', static::TESTED_TYPE, ['value'], $options + ['allow_add' => true])->createView();

        $this->assertSame($prefixes, $view[0]->vars['block_prefixes']);
        $this->assertSame($prefixes, $view->vars['prototype']->vars['block_prefixes']);
    }

    public static function provideDuplicateEntryBlockPrefixes(): iterable
    {
        yield 'entry block prefix' => [['block_prefix' => 'custom', 'entry_options' => ['block_prefix' => 'custom_entry']], ['form', 'collection_entry', 'text', 'custom_entry', '_fields_entry']];
        yield 'collection block prefix' => [['block_prefix' => 'collection'], ['form', 'collection_entry', 'text', '_fields_entry']];
    }

    public function testEntriesBlockPrefixesWithCustomBlockPrefix()
    {
        $collectionView = $this->factory->createNamed('fields', static::TESTED_TYPE, [''], [
            'allow_add' => true,
            'entry_options' => ['block_prefix' => 'field'],
        ])
            ->createView()
        ;

        $expectedBlockPrefixes = [
            'form',
            'collection_entry',
            'text',
            'field',
            '_fields_entry',
        ];

        $this->assertCount(1, $collectionView);
        $this->assertSame($expectedBlockPrefixes, $collectionView[0]->vars['block_prefixes']);
        $this->assertSame($expectedBlockPrefixes, $collectionView->vars['prototype']->vars['block_prefixes']);
    }

    public function testEntriesBlockPrefixesWithCustomBlockPrefixedType()
    {
        $collectionView = $this->factory->createNamed('fields', static::TESTED_TYPE, [''], [
            'allow_add' => true,
            'entry_type' => BlockPrefixedFooTextType::class,
        ])
            ->createView()
        ;

        $expectedBlockPrefixes = [
            'form',
            'collection_entry',
            'block_prefixed_foo_text',
            'foo',
            '_fields_entry',
        ];

        $this->assertCount(1, $collectionView);
        $this->assertSame($expectedBlockPrefixes, $collectionView[0]->vars['block_prefixes']);
        $this->assertSame($expectedBlockPrefixes, $collectionView->vars['prototype']->vars['block_prefixes']);
    }

    public function testPrototypeBlockPrefixesWithoutTheCustomBlockPrefixOfTheEntries()
    {
        $options = [
            'allow_add' => true,
            'entry_options' => ['block_prefix' => 'field'],
            'prototype_options' => ['block_prefix' => null],
        ];
        $expectedBlockPrefixes = ['form', 'collection_entry', 'text', '_fields_entry'];

        $collectionView = $this->factory->createNamed('fields', static::TESTED_TYPE, [''], $options)->createView();

        $this->assertSame(['form', 'collection_entry', 'text', 'field', '_fields_entry'], $collectionView[0]->vars['block_prefixes']);
        $this->assertSame($expectedBlockPrefixes, $collectionView->vars['prototype']->vars['block_prefixes']);

        $collectionView = $this->factory->createNamed('fields', static::TESTED_TYPE, [], $options)->createView();

        $this->assertSame($expectedBlockPrefixes, $collectionView->vars['prototype']->vars['block_prefixes']);
    }

    public function testPrototypeBlockPrefixesWithACustomBlockPrefixNotSetOnTheEntries()
    {
        $options = [
            'allow_add' => true,
            'prototype_options' => ['block_prefix' => 'field'],
        ];
        $expectedBlockPrefixes = ['form', 'collection_entry', 'text', 'field', '_fields_entry'];

        $collectionView = $this->factory->createNamed('fields', static::TESTED_TYPE, [''], $options)->createView();

        $this->assertSame(['form', 'collection_entry', 'text', '_fields_entry'], $collectionView[0]->vars['block_prefixes']);
        $this->assertSame($expectedBlockPrefixes, $collectionView->vars['prototype']->vars['block_prefixes']);

        $collectionView = $this->factory->createNamed('fields', static::TESTED_TYPE, [], $options)->createView();

        $this->assertSame($expectedBlockPrefixes, $collectionView->vars['prototype']->vars['block_prefixes']);
    }

    public function testPrototypeBlockPrefixesWithCustomBlockPrefix()
    {
        $collectionView = $this->factory->createNamed('fields', static::TESTED_TYPE, [], [
            'allow_add' => true,
            'entry_options' => ['block_prefix' => 'field'],
        ])
            ->createView()
        ;

        $expectedBlockPrefixes = [
            'form',
            'collection_entry',
            'text',
            'field',
            '_fields_entry',
        ];

        $this->assertCount(0, $collectionView);
        $this->assertSame($expectedBlockPrefixes, $collectionView->vars['prototype']->vars['block_prefixes']);
    }

    public function testEntryNameMapsTheSubmittedDataByNameInsteadOfIndex()
    {
        $form = $this->factory->create(static::TESTED_TYPE, null, [
            'entry_type' => ProductType::class,
            'entry_name' => 'id',
        ]);
        $form->setData([$coffee = new Product(2, 'Coffee'), $tea = new Product(1, 'Tea')]);

        $this->assertSame([2, 1], array_keys(iterator_to_array($form)));
        $this->assertSame('[0]', (string) $form[2]->getPropertyPath());
        $this->assertSame('[1]', (string) $form[1]->getPropertyPath());
        $this->assertSame($coffee, $form[2]->getData());
        $this->assertSame($tea, $form[1]->getData());

        // submitted from a page that was rendered when the entries were in the other order
        $form->submit([1 => ['name' => 'Green tea'], 2 => ['name' => 'Coffee']]);

        $this->assertSame('Green tea', $tea->name);
        $this->assertSame('Coffee', $coffee->name);
        $this->assertSame([$coffee, $tea], $form->getData());
    }

    public function testEntryNameAcceptsAPropertyPathObjectOrACallable()
    {
        $form = $this->factory->create(static::TESTED_TYPE, [new Product(7, 'Tea')], [
            'entry_type' => ProductType::class,
            'entry_name' => new PropertyPath('id'),
        ]);

        $this->assertSame([7], array_keys(iterator_to_array($form)));

        $form = $this->factory->create(static::TESTED_TYPE, [new Product(7, 'Tea'), new Product(null, 'Coffee')], [
            'entry_type' => ProductType::class,
            'entry_name' => static fn (Product $product, int $key) => $product->id ?? 'new_'.$key,
        ]);

        $this->assertSame([7, 'new_1'], array_keys(iterator_to_array($form)));
        $this->assertSame('[1]', (string) $form['new_1']->getPropertyPath());
    }

    public function testEntryNameRemovesTheEntriesMissingFromTheSubmissionIfAllowDelete()
    {
        $form = $this->factory->create(static::TESTED_TYPE, null, [
            'entry_type' => ProductType::class,
            'entry_name' => 'id',
            'allow_delete' => true,
        ]);
        $form->setData([$tea = new Product(1, 'Tea'), new Product(2, 'Coffee'), $milk = new Product(3, 'Milk')]);
        $form->submit([3 => ['name' => 'Milk'], 1 => ['name' => 'Tea']]);

        $this->assertSame([1, 3], array_keys(iterator_to_array($form)));
        $this->assertSame([0 => $tea, 2 => $milk], $form->getData());
    }

    public function testEntryNameAppendsNewEntriesAfterTheExistingOnesIfAllowAdd()
    {
        $form = $this->factory->create(static::TESTED_TYPE, null, [
            'entry_type' => ProductType::class,
            'entry_name' => 'id',
            'allow_add' => true,
        ]);
        $form->setData([$tea = new Product(1, 'Tea'), $coffee = new Product(2, 'Coffee')]);

        // "0" is what a client-side counter names a new entry; it must not overwrite the entry at index 0
        $form->submit([1 => ['name' => 'Tea'], 2 => ['name' => 'Coffee'], 0 => ['name' => 'Milk'], 'new_1' => ['name' => 'Sugar']]);

        $this->assertSame([1, 2, 0, 'new_1'], array_keys(iterator_to_array($form)));
        $this->assertSame('[2]', (string) $form[0]->getPropertyPath());
        $this->assertSame('[3]', (string) $form['new_1']->getPropertyPath());

        $data = $form->getData();

        $this->assertSame([0, 1, 2, 3], array_keys($data));
        $this->assertSame($tea, $data[0]);
        $this->assertSame($coffee, $data[1]);
        $this->assertSame('Milk', $data[2]->name);
        $this->assertSame('Sugar', $data[3]->name);
    }

    public function testEntryNameWithDeleteEmpty()
    {
        $form = $this->factory->create(static::TESTED_TYPE, null, [
            'entry_type' => ProductType::class,
            'entry_name' => 'id',
            'allow_add' => true,
            'allow_delete' => true,
            'delete_empty' => static fn (?Product $product) => !$product?->name,
        ]);
        $form->setData([new Product(1, 'Tea'), $coffee = new Product(2, 'Coffee')]);
        $form->submit([1 => ['name' => ''], 2 => ['name' => 'Coffee'], 'new_1' => ['name' => ''], 'new_2' => ['name' => 'Milk']]);

        $this->assertSame([2, 'new_2'], array_keys(iterator_to_array($form)));
        $this->assertSame('[3]', (string) $form['new_2']->getPropertyPath());

        $data = $form->getData();

        $this->assertSame([1, 3], array_keys($data));
        $this->assertSame($coffee, $data[1]);
        $this->assertSame('Milk', $data[3]->name);
    }

    public function testEntryNameWithKeepAsList()
    {
        $form = $this->factory->create(static::TESTED_TYPE, null, [
            'entry_type' => ProductType::class,
            'entry_name' => 'id',
            'allow_add' => true,
            'allow_delete' => true,
            'keep_as_list' => true,
        ]);
        $form->setData([new Product(1, 'Tea'), $coffee = new Product(2, 'Coffee'), $milk = new Product(3, 'Milk')]);
        $form->submit([2 => ['name' => 'Coffee'], 3 => ['name' => 'Milk'], 'new_1' => ['name' => 'Sugar']]);

        $this->assertSame([2, 3, 'new_1'], array_keys(iterator_to_array($form)));
        $this->assertSame('[0]', (string) $form[2]->getPropertyPath());
        $this->assertSame('[1]', (string) $form[3]->getPropertyPath());
        $this->assertSame('[2]', (string) $form['new_1']->getPropertyPath());

        $data = $form->getData();

        $this->assertSame([0, 1, 2], array_keys($data));
        $this->assertSame($coffee, $data[0]);
        $this->assertSame($milk, $data[1]);
        $this->assertSame('Sugar', $data[2]->name);
    }

    #[DataProvider('provideKeepAsList')]
    public function testEntryNameIgnoresThePropertyPathOfTheEntryOptions(bool $keepAsList)
    {
        $form = $this->factory->create(static::TESTED_TYPE, [$coffee = new Product(2, 'Coffee')], [
            'entry_type' => ProductType::class,
            'entry_name' => 'id',
            'entry_options' => ['property_path' => null],
            'allow_add' => true,
            'keep_as_list' => $keepAsList,
        ]);

        $this->assertSame($coffee, $form[2]->getData());

        $form->submit([2 => ['name' => 'Espresso'], 'new_1' => ['name' => 'Tea']]);

        $this->assertSame('[0]', (string) $form[2]->getPropertyPath());
        $this->assertSame('[1]', (string) $form['new_1']->getPropertyPath());

        $data = $form->getData();

        $this->assertSame([0, 1], array_keys($data));
        $this->assertSame($coffee, $data[0]);
        $this->assertSame('Espresso', $coffee->name);
        $this->assertSame('Tea', $data[1]->name);
    }

    public static function provideKeepAsList(): iterable
    {
        yield [false];
        yield [true];
    }

    public function testEntryNameWithAModelTransformer()
    {
        $builder = $this->factory->createBuilder(static::TESTED_TYPE, null, [
            'entry_name' => static fn (string $value) => $value,
            'allow_add' => true,
        ]);
        $builder->addModelTransformer(new CallbackTransformer(static fn (?array $value) => array_values($value ?? []), static fn (array $value) => $value));
        $form = $builder->getForm();

        $form->setData([5 => 'tea', 9 => 'milk']);
        $form->submit(['tea' => 'tea', 'milk' => 'milk', 'new_1' => 'coffee']);

        $this->assertSame(['tea', 'milk', 'coffee'], $form->getData());
    }

    public function testEntryNameDoesNotRenameThePrototype()
    {
        $form = $this->factory->create(static::TESTED_TYPE, [new Product(1, 'Tea')], [
            'entry_type' => ProductType::class,
            'entry_name' => 'id',
            'allow_add' => true,
        ]);

        $this->assertSame('__name__', $form->createView()->vars['prototype']->vars['name']);
    }

    public function testEntryNameMustGiveEachEntryAName()
    {
        $form = $this->factory->create(static::TESTED_TYPE, null, [
            'entry_type' => ProductType::class,
            'entry_name' => 'id',
        ]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('The "entry_name" option must return an int or a string for each entry, but it returned "null" for the entry at key "1".');

        $form->setData([new Product(1, 'Tea'), new Product(null, 'Coffee')]);
    }

    public function testEntryNameMustBeUnique()
    {
        $form = $this->factory->create(static::TESTED_TYPE, null, [
            'entry_type' => ProductType::class,
            'entry_name' => 'id',
        ]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('The "entry_name" option must return a distinct name for each entry, but it returned "1" for the entries at keys "0" and "2".');

        $form->setData([new Product(1, 'Tea'), new Product(2, 'Coffee'), new Product(1, 'Milk')]);
    }

    public function testBlockPrefixesOfEntriesAddedOnSubmit()
    {
        $form = $this->factory->createNamed('fields', static::TESTED_TYPE, [''], [
            'allow_add' => true,
            'prototype_options' => ['block_prefix' => 'field'],
        ]);
        $form->submit(['', '']);
        $collectionView = $form->createView();

        $this->assertSame(['form', 'collection_entry', 'text', '_fields_entry'], $collectionView[0]->vars['block_prefixes']);
        $this->assertSame(['form', 'collection_entry', 'text', 'field', '_fields_entry'], $collectionView[1]->vars['block_prefixes']);

        $form = $this->factory->createNamed('fields', static::TESTED_TYPE, [''], [
            'allow_add' => true,
            'entry_options' => ['block_prefix' => 'field'],
            'prototype_options' => ['block_prefix' => null],
        ]);
        $form->submit(['', '']);
        $collectionView = $form->createView();

        $this->assertSame(['form', 'collection_entry', 'text', 'field', '_fields_entry'], $collectionView[0]->vars['block_prefixes']);
        $this->assertSame(['form', 'collection_entry', 'text', '_fields_entry'], $collectionView[1]->vars['block_prefixes']);
    }

    public function testSubmitNull($expected = null, $norm = null, $view = null)
    {
        parent::testSubmitNull([], [], []);
    }

    public function testSubmitNullUsesDefaultEmptyData($emptyData = [], $expectedData = [])
    {
        // resize form listener always set an empty array
        parent::testSubmitNullUsesDefaultEmptyData($emptyData, $expectedData);
    }

    public function testKeepAsListSubmitsTheEntriesOfAList()
    {
        $form = $this->factory->create(static::TESTED_TYPE, ['a', 'b'], [
            'allow_add' => true,
            'keep_as_list' => true,
        ]);

        $form->submit(['x', 'y', 'z']);

        $this->assertSame(['x', 'y', 'z'], $form->getData());
        $this->assertTrue($form->get('0')->isSubmitted());
        $this->assertTrue($form->get('1')->isSubmitted());
        $this->assertTrue($form->get('2')->isSubmitted());
    }

    public function testKeepAsListKeepsTheTransformationErrorsOfTheEntries()
    {
        $form = $this->factory->create(static::TESTED_TYPE, [], [
            'entry_type' => IntegerType::class,
            'allow_add' => true,
            'keep_as_list' => true,
        ]);

        $form->submit(['5', 'not a number']);

        $this->assertSame([5, null], $form->getData());
        $this->assertTrue($form->get('1')->isSubmitted());
        $this->assertFalse($form->get('1')->isSynchronized());
        $this->assertSame('not a number', $form->get('1')->getViewData());
    }

    public function testKeepAsListRenumbersTheEntriesThatFollowAGap()
    {
        $form = $this->factory->create(static::TESTED_TYPE, ['a', 'b', 'c'], [
            'allow_delete' => true,
            'keep_as_list' => true,
        ]);

        $form->submit([0 => 'x', 2 => 'z']);

        $this->assertSame(['x', 'z'], $form->getData());
        $this->assertTrue($form->get('0')->isSubmitted());
        $this->assertFalse($form->has('2'));
        $this->assertSame('z', $form->get('1')->getData());
        $this->assertSame('[1]', (string) $form->get('1')->getPropertyPath());
    }

    public function testKeepAsListRenumbersAnEntryAddedUnderTheIndexOfAMovedOne()
    {
        $form = $this->factory->create(static::TESTED_TYPE, [0 => 'a', 2 => 'c'], [
            'allow_add' => true,
            'keep_as_list' => true,
        ]);

        $form->submit([0 => 'a', 2 => 'c', 1 => 'b', 3 => 'd']);

        $this->assertSame(['a', 'c', 'b', 'd'], $form->getData());
        $this->assertSame([0, 1, 2, 3], array_keys($form->all()));
        $this->assertSame('c', $form->get('1')->getData());
        $this->assertSame('b', $form->get('2')->getData());
    }

    public function testKeepAsListKeepsTheOptionsOfAnEntryThatKeepsItsIndex()
    {
        $form = $this->factory->create(static::TESTED_TYPE, ['a', 'b', 'c'], [
            'keep_as_list' => true,
        ]);
        $form->add('1', TextTypeTest::TESTED_TYPE, ['disabled' => true]);

        $form->submit(['x', 'attack', 'z']);

        $this->assertSame(['x', 'b', 'z'], $form->getData());
        $this->assertTrue($form->get('1')->isDisabled());
    }

    public function testKeepAsListDoesNotSubmitADisabledEntryThatIsRenumbered()
    {
        $form = $this->factory->create(static::TESTED_TYPE, ['a', 'b', 'c'], [
            'allow_delete' => true,
            'keep_as_list' => true,
        ]);
        $form->add('2', TextTypeTest::TESTED_TYPE, ['disabled' => true]);

        $form->submit([0 => 'a', 2 => 'attack']);

        $this->assertSame(['a', 'c'], $form->getData());
    }

    public function testKeepAsListKeepsTheExtraFieldsNamedLikeTheNewIndexOfAnEntry()
    {
        $form = $this->factory->create(static::TESTED_TYPE, [2 => 'old'], [
            'keep_as_list' => true,
        ]);

        $form->submit([2 => 'new', 0 => 'extra']);

        $this->assertSame(['new'], $form->getData());
        $this->assertSame([0 => 'extra'], $form->getExtraData());
    }

    public function testKeepAsListKeepsTheTransformationErrorsOfTheRenumberedEntries()
    {
        $form = $this->factory->create(static::TESTED_TYPE, [], [
            'entry_type' => IntegerType::class,
            'allow_add' => true,
            'keep_as_list' => true,
        ]);

        $form->submit([1 => 'not a number']);

        $this->assertSame([null], $form->getData());
        $this->assertTrue($form->get('0')->isSubmitted());
        $this->assertFalse($form->get('0')->isSynchronized());
    }

    public function testKeepAsListSubmitsTheMissingFieldsOfTheRenumberedEntries()
    {
        $form = $this->factory->create(static::TESTED_TYPE, [], [
            'entry_type' => AuthorType::class,
            'allow_add' => true,
            'keep_as_list' => true,
        ]);

        $form->submit([1 => ['firstName' => 'Bernhard', 'extra' => 'foo']]);

        $this->assertEquals([new Author('Bernhard')], $form->getData());
        $this->assertTrue($form->get('0')->get('lastName')->isSubmitted());
        $this->assertSame(['extra' => 'foo'], $form->get('0')->getExtraData());
    }

    public function testKeepAsListKeepsTheMissingFieldsOfTheRenumberedEntriesWithoutClearingThem()
    {
        $form = $this->factory->create(static::TESTED_TYPE, [new Author('a', 'b'), new Author('c', 'd')], [
            'entry_type' => AuthorType::class,
            'allow_delete' => true,
            'keep_as_list' => true,
        ]);

        $form->submit([1 => ['firstName' => 'Bernhard']], false);

        $this->assertEquals([new Author('Bernhard', 'd')], $form->getData());
        $this->assertTrue($form->get('0')->get('firstName')->isSubmitted());
        $this->assertFalse($form->get('0')->get('lastName')->isSubmitted());
    }

    public function testEntryNameKeepAsListKeepsTheRenumberedEntriesSubmitted()
    {
        $form = $this->factory->create(static::TESTED_TYPE, null, [
            'entry_type' => ProductType::class,
            'entry_name' => 'id',
            'allow_delete' => true,
            'keep_as_list' => true,
        ]);
        $form->setData([new Product(1, 'Tea'), $coffee = new Product(2, 'Coffee')]);

        $form->submit([2 => ['name' => 'Espresso']]);

        $this->assertSame([$coffee], $form->getData());
        $this->assertSame('Espresso', $coffee->name);
        $this->assertSame('[0]', (string) $form[2]->getPropertyPath());
        $this->assertTrue($form[2]->isSubmitted());
    }
}
