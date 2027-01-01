<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Bundle\TwigBundle\Tests\CacheWarmer;

use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\TwigBundle\CacheWarmer\TemplateCacheWarmer;
use Symfony\Bundle\TwigBundle\Tests\TestCase;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\Filesystem\Filesystem;
use Twig\Environment;
use Twig\Loader\ArrayLoader;
use Twig\Loader\FilesystemLoader;
use Twig\Source;

class TemplateCacheWarmerTest extends TestCase
{
    private string $cacheDir;

    protected function setUp(): void
    {
        $this->cacheDir = sys_get_temp_dir().'/'.uniqid('twig_template_cache_warmer_', true);
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->cacheDir);
    }

    public function testWarmUpCompilesTemplatesListedUnderSeveralNamesOnce()
    {
        $loader = new class extends FilesystemLoader {
            public array $compiledTemplates = [];

            public function getSourceContext(string $name): Source
            {
                $this->compiledTemplates[] = $name;

                return parent::getSourceContext($name);
            }
        };
        $loader->addPath(__DIR__.'/../Fixtures/templates/CacheWarmer/override', 'Foo');
        $loader->addPath(__DIR__.'/../Fixtures/templates/CacheWarmer/bundle', 'Foo');
        $loader->addPath(__DIR__.'/../Fixtures/templates/CacheWarmer/bundle', '!Foo');
        $twig = new Environment($loader, ['cache' => $this->cacheDir]);

        $warmer = new TemplateCacheWarmer(new ServiceLocator(['twig' => static fn () => $twig]), [
            '@Foo/invalid.html.twig',
            '@!Foo/invalid.html.twig',
            '@Foo/valid.html.twig',
            '@!Foo/valid.html.twig',
            '@Foo/overridden.html.twig',
            '@!Foo/overridden.html.twig',
        ]);
        $warmer->warmUp($this->cacheDir);

        $this->assertSame(['@Foo/invalid.html.twig', '@Foo/valid.html.twig', '@Foo/overridden.html.twig', '@!Foo/overridden.html.twig'], $loader->compiledTemplates);
        $this->assertCount(3, glob($this->cacheDir.'/*/*.php'));
    }

    public function testWarmUpDoesNotLoadTheTemplates()
    {
        $twig = new Environment(new ArrayLoader([
            'invalid' => '{% if %}',
            'layout' => 'Hello {% block name %}{% endblock %}',
            'page' => '{% extends "layout" %}{% block name %}Fabien{% endblock %}',
        ]), ['cache' => $this->cacheDir]);

        $warmer = new TemplateCacheWarmer(new ServiceLocator(['twig' => static fn () => $twig]), ['invalid', 'layout', 'missing', 'page']);
        $warmer->warmUp($this->cacheDir);

        foreach (['layout', 'page'] as $name) {
            $class = $twig->getTemplateClass($name);
            $this->assertFileExists($twig->getCache(false)->generateKey($name, $class));
            $this->assertFalse(class_exists($class, false));
        }

        $this->assertCount(2, glob($this->cacheDir.'/*/*.php'));
        $this->assertSame('Hello Fabien', $twig->render('page'));
    }

    #[TestWith([false, 'old'])]
    #[TestWith([true, 'new'])]
    public function testWarmUpWithAnExistingCache(bool $autoReload, string $expected)
    {
        $filesystem = new Filesystem();
        $filesystem->dumpFile($template = $this->cacheDir.'/templates/page.html.twig', 'old');
        touch($template, time() - 10);

        $createEnvironment = fn () => new Environment(new FilesystemLoader($this->cacheDir.'/templates'), ['cache' => $this->cacheDir.'/twig', 'auto_reload' => $autoReload]);

        $twig = $createEnvironment();
        (new TemplateCacheWarmer(new ServiceLocator(['twig' => static fn () => $twig]), ['page.html.twig']))->warmUp($this->cacheDir);

        $filesystem->dumpFile($template, 'new');
        touch($template, time() + 10);

        $twig = $createEnvironment();
        (new TemplateCacheWarmer(new ServiceLocator(['twig' => static fn () => $twig]), ['page.html.twig']))->warmUp($this->cacheDir);

        $this->assertStringContainsString($expected, file_get_contents(glob($this->cacheDir.'/twig/*/*.php')[0]));
    }
}
