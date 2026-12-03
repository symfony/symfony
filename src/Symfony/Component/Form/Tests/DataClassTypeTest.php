<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Form\Tests;

use PHPUnit\Framework\Attributes\RequiresPhp;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Form\DataClassType;
use Symfony\Component\Form\DataTransformerInterface;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\Form\Tests\Fixtures\AsFormType\PaletteData;
use Symfony\Component\OptionsResolver\OptionsResolver;

class DataClassTypeTest extends TestCase
{
    private DataClassType $type;

    protected function setUp(): void
    {
        $this->type = new DataClassType('App\SomeData', 'App\ParentType', 'some_data', ['foo' => [null, ['label' => 'Foo']]], ['label' => 'Bar']);
    }

    public function testGetParent()
    {
        $this->assertSame('App\ParentType', $this->type->getParent());
    }

    public function testConfigureOptions()
    {
        $resolver = new OptionsResolver();
        $this->type->configureOptions($resolver);

        $this->assertSame(['label' => 'Bar', 'data_class' => 'App\SomeData'], $resolver->resolve());
    }

    public function testBuildForm()
    {
        ($builder = $this->createMock(FormBuilderInterface::class))
            ->expects($this->once())
            ->method('add')
            ->with('foo', null, ['label' => 'Foo']);

        $this->type->buildForm($builder, []);
    }

    public function testBuildFormAddsTheModelTransformer()
    {
        $transformer = $this->createStub(DataTransformerInterface::class);
        $type = new DataClassType('App\SomeData', 'App\ParentType', 'some_data', ['foo' => [null, [], $transformer]], []);

        ($fieldBuilder = $this->createMock(FormBuilderInterface::class))
            ->expects($this->once())
            ->method('addModelTransformer')
            ->with($transformer);

        ($builder = $this->createMock(FormBuilderInterface::class))
            ->expects($this->once())
            ->method('get')
            ->with('foo')
            ->willReturn($fieldBuilder);

        $type->buildForm($builder, []);
    }

    public function testGetBlockPrefix()
    {
        $this->assertSame('some_data', $this->type->getBlockPrefix());
    }

    public function testGetDataClass()
    {
        $this->assertSame('App\SomeData', $this->type->getDataClass());
    }

    #[RequiresPhp('>=8.5.0')]
    public function testGetOptionClosure()
    {
        $this->assertSame('RED', DataClassType::getOptionClosure(PaletteData::class, 'primary', ['choice_label'])('red'));
        $this->assertSame('Red', DataClassType::getOptionClosure(PaletteData::class, 'accents', ['entry_options', 'choice_label'])('red'));
        $this->assertSame('Untitled', DataClassType::getOptionClosure(PaletteData::class, null, ['empty_data'])($this->createStub(FormInterface::class))->name);
    }
}
