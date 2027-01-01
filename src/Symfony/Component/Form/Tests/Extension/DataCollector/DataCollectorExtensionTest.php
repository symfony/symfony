<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Form\Tests\Extension\DataCollector;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\Extension\DataCollector\DataCollectorExtension;
use Symfony\Component\Form\Extension\DataCollector\FormDataCollector;
use Symfony\Component\Form\Extension\DataCollector\FormDataExtractor;
use Symfony\Component\Form\Extension\DataCollector\Proxy\ResolvedTypeFactoryDataCollectorProxy;
use Symfony\Component\Form\Extension\DataCollector\Type\DataCollectorTypeExtension;
use Symfony\Component\Form\Forms;
use Symfony\Component\Form\ResolvedFormTypeFactory;

class DataCollectorExtensionTest extends TestCase
{
    private DataCollectorExtension $extension;

    protected function setUp(): void
    {
        $this->extension = new DataCollectorExtension(new FormDataCollector(new FormDataExtractor()));
    }

    public function testFormsAreNotCollectedWhileDisabled()
    {
        $disabled = true;
        $isDisabled = static function () use (&$disabled) { return $disabled; };
        $collector = new FormDataCollector(new FormDataExtractor());
        $emptyCollector = clone $collector;
        $factory = Forms::createFormFactoryBuilder()
            ->setResolvedTypeFactory(new ResolvedTypeFactoryDataCollectorProxy(new ResolvedFormTypeFactory(), $collector, $isDisabled))
            ->addTypeExtension(new DataCollectorTypeExtension($collector, $isDisabled))
            ->getFormFactory();

        $form = $factory->createNamedBuilder('foo')->add('bar', TextType::class)->getForm();
        $form->submit(['bar' => 'baz']);
        $form->createView();

        $this->assertEquals($emptyCollector, $collector);

        $disabled = false;

        $form = $factory->createNamedBuilder('foo')->add('bar', TextType::class)->getForm();
        $form->submit(['bar' => 'baz']);
        $form->createView();

        $this->assertSame(['bar'], array_keys($collector->getData()['forms']['foo']['children']));
    }

    public function testLoadTypeExtensions()
    {
        $typeExtensions = $this->extension->getTypeExtensions('Symfony\Component\Form\Extension\Core\Type\FormType');

        $this->assertIsArray($typeExtensions);
        $this->assertCount(1, $typeExtensions);
        $this->assertInstanceOf(DataCollectorTypeExtension::class, array_shift($typeExtensions));
    }
}
