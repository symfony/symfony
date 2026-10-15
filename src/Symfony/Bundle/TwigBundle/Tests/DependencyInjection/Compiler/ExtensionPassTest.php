<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Bundle\TwigBundle\Tests\DependencyInjection\Compiler;

use PHPUnit\Framework\TestCase;
use Symfony\Bridge\Twig\AppVariable;
use Symfony\Bridge\Twig\Extension\FormExtension;
use Symfony\Bundle\TwigBundle\DependencyInjection\Compiler\ExtensionPass;
use Symfony\Bundle\TwigBundle\TemplateIterator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\Form\Extension\DataCollector\FormDataCollector;
use Twig\BlockChain;
use Twig\Loader\FilesystemLoader;

class ExtensionPassTest extends TestCase
{
    public function testProcessDoesNotDropExistingFileLoaderMethodCalls()
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.debug', false);

        $container->register('twig.app_variable', AppVariable::class);
        $container->register('twig.extension.yaml');
        $container->register('twig.extension.debug.stopwatch');
        $container->register('twig.extension.expression');

        $nativeTwigLoader = new Definition(FilesystemLoader::class);
        $nativeTwigLoader->addMethodCall('addPath', []);
        $container->setDefinition('twig.loader.native_filesystem', $nativeTwigLoader);

        $templateIterator = new Definition(TemplateIterator::class, [null, null, null]);
        $container->setDefinition('twig.template_iterator', $templateIterator);

        $extensionPass = new ExtensionPass();
        $extensionPass->process($container);

        $this->assertCount(1, $nativeTwigLoader->getMethodCalls());
    }

    public function testProcessAddsTheBridgePathsWithoutRuntimeCheck()
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.debug', false);

        $container->register('twig.app_variable', AppVariable::class);
        $container->register('twig.extension.yaml');
        $container->register('twig.extension.debug.stopwatch');
        $container->register('twig.extension.expression');
        $container->register('twig.extension.form');
        $container->register('form.extension');
        $container->register('mailer');

        $nativeTwigLoader = new Definition(FilesystemLoader::class);
        $container->setDefinition('twig.loader.native_filesystem', $nativeTwigLoader);
        $container->setDefinition('twig.template_iterator', $templateIterator = new Definition(TemplateIterator::class, [null, [], null, [], null, []]));

        (new ExtensionPass())->process($container);

        $viewDir = \dirname((new \ReflectionClass(FormExtension::class))->getFileName(), 2).'/Resources/views';
        $this->assertSame([
            ['addPath', [$viewDir.'/Email', 'email', false]],
            ['addPath', [$viewDir.'/Email', '!email', false]],
            ['addPath', [$viewDir.'/Form', FilesystemLoader::MAIN_NAMESPACE, false]],
        ], $nativeTwigLoader->getMethodCalls());
        $this->assertSame($viewDir.'/Form', $templateIterator->getArgument(4));
        $this->assertDirectoryExists($viewDir.'/Email');
        $this->assertDirectoryExists($viewDir.'/Form');
    }

    public function testFormRenderingIsTracedWhenTwigAndTheCollectorSupportIt()
    {
        if (!method_exists(BlockChain::class, 'getBlockSource')) {
            $this->markTestSkipped('Twig cannot tell which template defines a block of a chain.');
        }

        $container = $this->createContainerWithTracedFormEngine(FormDataCollector::class);

        (new ExtensionPass())->process($container);

        $this->assertTrue($container->hasDefinition('debug.twig.form.engine'));
    }

    public function testFormRenderingIsNotTracedWhenTwigCannotTellWhereABlockIsDefined()
    {
        if (method_exists(BlockChain::class, 'getBlockSource')) {
            $this->markTestSkipped('Twig can tell which template defines a block of a chain.');
        }

        $container = $this->createContainerWithTracedFormEngine(FormDataCollector::class);

        (new ExtensionPass())->process($container);

        $this->assertFalse($container->hasDefinition('debug.twig.form.engine'));
    }

    public function testFormRenderingIsNotTracedWhenTheCollectorCannotStoreTheTrace()
    {
        if (!method_exists(BlockChain::class, 'getBlockSource')) {
            $this->markTestSkipped('Twig cannot tell which template defines a block of a chain.');
        }

        $container = $this->createContainerWithTracedFormEngine(\stdClass::class);

        (new ExtensionPass())->process($container);

        $this->assertFalse($container->hasDefinition('debug.twig.form.engine'));
    }

    public function testFormRenderingIsNotTracedWithoutTheFormDataCollector()
    {
        $container = $this->createContainerWithTracedFormEngine(null);

        (new ExtensionPass())->process($container);

        $this->assertFalse($container->hasDefinition('debug.twig.form.engine'));
        $this->assertTrue($container->hasDefinition('twig.form.engine'));
    }

    private function createContainerWithTracedFormEngine(?string $collectorClass): ContainerBuilder
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.debug', false);

        $container->register('twig.extension.yaml');
        $container->register('twig.extension.debug.stopwatch');
        $container->register('twig.extension.expression');
        $container->register('twig.loader.native_filesystem', FilesystemLoader::class);
        $container->register('twig.template_iterator', TemplateIterator::class)->setArguments([null, [], null, [], null, []]);

        if (null !== $collectorClass) {
            $container->setParameter('form_collector.class', $collectorClass);
            $container->register('form_collector', '%form_collector.class%');
            $container->setAlias('data_collector.form', 'form_collector');
        }
        $container->register('twig.form.engine');
        $container->register('debug.twig.form.engine');

        return $container;
    }
}
