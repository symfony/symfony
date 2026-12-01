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

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\TwigBundle\DependencyInjection\Compiler\TwigLoaderPass;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Exception\LogicException;
use Symfony\Component\DependencyInjection\Loader\PhpFileLoader;
use Symfony\Component\DependencyInjection\Reference;
use Twig\Environment;
use Twig\Loader\ArrayLoader;
use Twig\Loader\ChainLoader;
use Twig\Loader\FilesystemLoader;

class TwigLoaderPassTest extends TestCase
{
    private ContainerBuilder $builder;
    private Definition $chainLoader;
    private TwigLoaderPass $pass;

    protected function setUp(): void
    {
        $this->builder = new ContainerBuilder();
        $this->builder->register('twig');
        $this->chainLoader = new Definition('loader');
        $this->pass = new TwigLoaderPass();
    }

    public function testMapperPassWithOneTaggedLoader()
    {
        $this->builder->register('test_loader_1')
            ->addTag('twig.loader');

        $this->pass->process($this->builder);

        $this->assertSame('test_loader_1', (string) $this->builder->getAlias('twig.loader'));
    }

    public function testMapperPassWithTwoTaggedLoaders()
    {
        $this->builder->setDefinition('twig.loader.chain', $this->chainLoader);
        $this->builder->register('test_loader_1')
            ->addTag('twig.loader');
        $this->builder->register('test_loader_2')
            ->addTag('twig.loader');

        $this->pass->process($this->builder);

        $this->assertSame('twig.loader.chain', (string) $this->builder->getAlias('twig.loader'));
        $calls = $this->chainLoader->getMethodCalls();
        $this->assertCount(2, $calls);
        $this->assertEquals('addLoader', $calls[0][0]);
        $this->assertEquals('addLoader', $calls[1][0]);
        $this->assertEquals('test_loader_1', (string) $calls[0][1][0]);
        $this->assertEquals('test_loader_2', (string) $calls[1][1][0]);
    }

    public function testMapperPassWithTwoTaggedLoadersWithPriority()
    {
        $this->builder->setDefinition('twig.loader.chain', $this->chainLoader);
        $this->builder->register('test_loader_1')
            ->addTag('twig.loader', ['priority' => 100]);
        $this->builder->register('test_loader_2')
            ->addTag('twig.loader', ['priority' => 200]);

        $this->pass->process($this->builder);

        $this->assertSame('twig.loader.chain', (string) $this->builder->getAlias('twig.loader'));
        $calls = $this->chainLoader->getMethodCalls();
        $this->assertCount(2, $calls);
        $this->assertEquals('addLoader', $calls[0][0]);
        $this->assertEquals('addLoader', $calls[1][0]);
        $this->assertEquals('test_loader_2', (string) $calls[0][1][0]);
        $this->assertEquals('test_loader_1', (string) $calls[1][1][0]);
    }

    public function testMapperPassWithZeroTaggedLoaders()
    {
        $this->expectException(LogicException::class);
        $this->pass->process($this->builder);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testDebugCommandFindsFilesystemLoaders(bool $decorateLoader)
    {
        if (!class_exists(CommandTester::class)) {
            $this->markTestSkipped('The debug command requires the Console component.');
        }

        $projectDir = \dirname(__DIR__, 2).\DIRECTORY_SEPARATOR.'Fixtures';
        $this->builder->setParameter('kernel.project_dir', $projectDir);
        $this->builder->setParameter('kernel.bundles_metadata', []);
        $this->builder->setParameter('twig.default_path', null);
        $this->builder->register('twig', Environment::class)
            ->setArguments([new Reference('twig.loader')]);
        $this->builder->register('twig.loader.chain', ChainLoader::class);
        $this->builder->register('filesystem_loader', FilesystemLoader::class)
            ->setArguments([['templates/Foo'], $projectDir])
            ->addTag('twig.loader');
        $this->builder->register('priority_filesystem_loader', FilesystemLoader::class)
            ->setArguments([['templates/BarBundle/Resources/views'], $projectDir])
            ->addTag('twig.loader', ['priority' => 100]);
        $this->builder->register('array_loader', ArrayLoader::class)
            ->addTag('twig.loader');

        if ($decorateLoader) {
            $this->builder->register('decorated_loader', ChainLoader::class)
                ->setDecoratedService('twig.loader')
                ->setArguments([[new Reference('decorated_loader.inner')]]);
        }

        $loader = new PhpFileLoader($this->builder, new FileLocator(__DIR__.'/../../../Resources/config'));
        $loader->load('console.php');
        $this->builder->getDefinition('twig.command.debug')->setPublic(true);
        $this->pass->process($this->builder);
        $this->builder->compile();

        $tester = new CommandTester($this->builder->get('twig.command.debug'));

        $this->assertSame(0, $tester->execute(['name' => 'index.html.twig'], ['decorated' => false]));
        $display = str_replace('\\', '/', $tester->getDisplay());
        $this->assertStringContainsString('[OK] templates/BarBundle/Resources/views/index.html.twig', $display);
        $this->assertStringContainsString('* templates/Foo/index.html.twig', $display);
    }
}
