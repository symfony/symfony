<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Bridge\Twig\Tests\Command;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Bridge\Twig\Command\DebugCommand;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Exception\InvalidArgumentException;
use Symfony\Component\Console\Tester\CommandCompletionTester;
use Symfony\Component\Console\Tester\CommandTester;
use Twig\Environment;
use Twig\Loader\ChainLoader;
use Twig\Loader\FilesystemLoader;
use Twig\Loader\LoaderInterface;
use Twig\TwigFilter;
use Twig\TwigFunction;

class DebugCommandTest extends TestCase
{
    public function testDebugCommand()
    {
        $tester = $this->createCommandTester();
        $ret = $tester->execute([], ['decorated' => false]);

        $this->assertEquals(0, $ret, 'Returns 0 in case of success');
        $this->assertStringContainsString('Functions', trim($tester->getDisplay()));
    }

    public function testFilterAndJsonFormatOptions()
    {
        $tester = $this->createCommandTester();
        $ret = $tester->execute(['--filter' => 'abs', '--format' => 'json'], ['decorated' => false]);

        $expected = [
            'filters' => ['abs' => []],
        ];

        $this->assertEquals(0, $ret, 'Returns 0 in case of success');
        $this->assertEquals($expected, json_decode($tester->getDisplay(true), true));
    }

    public function testWarningsWrongBundleOverriding()
    {
        $bundleMetadata = [
            'TwigBundle' => 'vendor/twig-bundle/',
            'WebProfilerBundle' => 'vendor/web-profiler-bundle/',
        ];
        $defaultPath = \dirname(__DIR__).\DIRECTORY_SEPARATOR.'Fixtures'.\DIRECTORY_SEPARATOR.'templates';

        $tester = $this->createCommandTester([], $bundleMetadata, $defaultPath);
        $ret = $tester->execute(['--filter' => 'unknown', '--format' => 'json'], ['decorated' => false]);

        $expected = ['warnings' => [
            'Path "templates/bundles/UnknownBundle" not matching any bundle found',
            'Path "templates/bundles/WebProfileBundle" not matching any bundle found, did you mean "WebProfilerBundle"?',
        ]];

        $this->assertEquals(0, $ret, 'Returns 0 in case of success');
        $this->assertEquals($expected, json_decode($tester->getDisplay(true), true));
    }

    public function testPathsOutsideOfTheProjectDir()
    {
        $fixturesDir = \dirname(__DIR__).\DIRECTORY_SEPARATOR.'Fixtures'.\DIRECTORY_SEPARATOR;
        $loader = new FilesystemLoader($fixturesDir.'templates');

        foreach (['temp', 'templates'] as $projectDir) {
            $tester = new CommandTester(new DebugCommand(new Environment($loader), $fixturesDir.$projectDir));
            $tester->execute(['--format' => 'json']);

            $this->assertSame([$fixturesDir.'templates'], json_decode($tester->getDisplay(true), true)['loader_paths']['(None)']);
        }
    }

    public function testMalformedTemplateName()
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Malformed namespaced template name "@foo" (expecting "@namespace/template_name").');
        $this->createCommandTester()->execute(['name' => '@foo']);
    }

    #[DataProvider('getDebugTemplateNameTestData')]
    public function testDebugTemplateName(array $input, string $output, array $paths)
    {
        $tester = $this->createCommandTester($paths);
        $ret = $tester->execute($input, ['decorated' => false]);

        $this->assertEquals(0, $ret, 'Returns 0 in case of success');
        $this->assertStringMatchesFormat($output, $tester->getDisplay(true));
    }

    public static function getDebugTemplateNameTestData()
    {
        $defaultPaths = [
            'templates/' => null,
            'templates/bundles/TwigBundle/' => 'Twig',
            'vendors/twig-bundle/Resources/views/' => 'Twig',
        ];

        yield 'no template paths configured for your application' => [
            'input' => ['name' => 'base.html.twig'],
            'output' => <<<TXT

                Matched File
                ------------

                 Template name "base.html.twig" not found%A

                Configured Paths
                ----------------

                 No template paths configured for your application%s

                 ----------- -------------------------------------%A
                  Namespace   Paths%A
                 ----------- -------------------------------------%A
                  @Twig       vendors/twig-bundle/Resources/views%e%A
                 ----------- -------------------------------------%A


                TXT,
            'paths' => ['vendors/twig-bundle/Resources/views/' => 'Twig'],
        ];

        yield 'no matched template' => [
            'input' => ['name' => '@App/foo.html.twig'],
            'output' => <<<TXT

                Matched File
                ------------

                 Template name "@App/foo.html.twig" not found%A

                Configured Paths
                ----------------

                 No template paths configured for "@App" namespace%A

                 ----------- -------------------------------------%A
                  Namespace   Paths%A
                 ----------- -------------------------------------%A
                  (None)      templates%e%A
                  %A
                  @Twig       templates/bundles/TwigBundle%e%A
                              vendors/twig-bundle/Resources/views%e%A 
                 ----------- -------------------------------------%A


                TXT,
            'paths' => $defaultPaths,
        ];

        yield 'matched file' => [
            'input' => ['name' => 'base.html.twig'],
            'output' => <<<TXT

                Matched File
                ------------

                 [OK] templates%ebase.html.twig%A

                Configured Paths
                ----------------

                 ----------- ------------%A
                  Namespace   Paths%A
                 ----------- ------------%A
                  (None)      templates%e%A
                 ----------- ------------%A


                TXT,
            'paths' => $defaultPaths,
        ];

        yield 'overridden files' => [
            'input' => ['name' => '@Twig/error.html.twig'],
            'output' => <<<TXT

                Matched File
                ------------

                 [OK] templates%ebundles%eTwigBundle%eerror.html.twig%A

                Overridden Files
                ----------------

                 * vendors%etwig-bundle%eResources%eviews%eerror.html.twig

                Configured Paths
                ----------------

                 ----------- -------------------------------------- 
                  Namespace   Paths%A
                 ----------- -------------------------------------- 
                  @Twig       templates/bundles/TwigBundle%e%A
                              vendors/twig-bundle/Resources/views%e%A
                 ----------- -------------------------------------- 


                TXT,
            'paths' => $defaultPaths,
        ];

        yield 'template namespace alternative' => [
            'input' => ['name' => '@Twg/error.html.twig'],
            'output' => <<<TXT

                Matched File
                ------------

                 Template name "@Twg/error.html.twig" not found%A

                Configured Paths
                ----------------

                 No template paths configured for "@Twg" namespace%A
                %A
                %wDid you mean this?%A
                %w@Twig%A


                TXT,
            'paths' => $defaultPaths,
        ];

        yield 'template name alternative' => [
            'input' => ['name' => '@Twig/eror.html.twig'],
            'output' => <<<TXT

                Matched File
                ------------

                 Template name "@Twig/eror.html.twig" not found%A
                %A
                %wDid you mean one of these?%A
                %w@Twig/base.html.twig%A
                %w@Twig/error.html.twig%A

                Configured Paths
                ----------------

                 ----------- -------------------------------------- 
                  Namespace   Paths                                 
                 ----------- -------------------------------------- 
                  @Twig       templates/bundles/TwigBundle%e%A
                              vendors/twig-bundle/Resources/views%e%A
                 ----------- -------------------------------------- 


                TXT,
            'paths' => $defaultPaths,
        ];
    }

    public function testDebugTemplateNameWithChainLoader()
    {
        $tester = $this->createCommandTester(['templates/' => null], [], null, true);
        $ret = $tester->execute(['name' => 'base.html.twig'], ['decorated' => false]);

        $this->assertEquals(0, $ret, 'Returns 0 in case of success');
        $this->assertStringContainsString('[OK]', $tester->getDisplay());
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testDebugTemplateNameWithExplicitLoaders(bool $useChainLoader)
    {
        $projectDir = \dirname(__DIR__).\DIRECTORY_SEPARATOR.'Fixtures';
        $filesystemLoader = new FilesystemLoader(['templates', 'vendors/twig-bundle/Resources/views'], $projectDir);
        if ($useChainLoader) {
            $filesystemLoader = new ChainLoader([$filesystemLoader]);
        }
        $loader = $this->createStub(LoaderInterface::class);
        $loaders = (static function () use ($loader, $filesystemLoader) {
            yield $loader;
            yield $filesystemLoader;
        })();
        $tester = new CommandTester(new DebugCommand(new Environment($loader), $projectDir, [], null, null, $loaders));

        $this->assertSame(0, $tester->execute(['name' => 'base.html.twig'], ['decorated' => false]));
        $display = str_replace('\\', '/', $tester->getDisplay());
        $this->assertStringContainsString('[OK] templates/base.html.twig', $display);
        $this->assertStringContainsString('* vendors/twig-bundle/Resources/views/base.html.twig', $display);

        $this->assertSame(0, $tester->execute(['name' => 'base.html.twig', '--format' => 'json']));
        $this->assertSame([
            'templates',
            'vendors/twig-bundle/Resources/views',
        ], json_decode($tester->getDisplay(), true)['loader_paths']['(None)']);
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function testWithGlobals(bool $decorated)
    {
        $message = '<error>foo</error>';
        $tester = $this->createCommandTester([], [], null, false, ['message' => $message]);
        $tester->execute([], ['decorated' => $decorated]);
        $display = $tester->getDisplay();
        $this->assertStringContainsString(json_encode($message), $display);
    }

    public function testWithGlobalsJson()
    {
        $globals = ['message' => '<error>foo</error>'];
        $tester = $this->createCommandTester([], [], null, false, $globals);
        $tester->execute(['--format' => 'json'], ['decorated' => true]);
        $display = $tester->getDisplay();
        $display = json_decode($display, true);
        $this->assertSame($globals, $display['globals']);
    }

    public function testWithMarkupInDefaultValues()
    {
        $environment = new Environment(new FilesystemLoader());
        $environment->addFunction(new TwigFunction('markup', [self::class, 'markup']));
        $environment->addFilter(new TwigFilter('markup', [self::class, 'markup']));

        $tester = new CommandTester(new DebugCommand($environment));
        $tester->execute(['--filter' => 'markup'], ['decorated' => false]);

        $this->assertStringContainsString(' * markup(value, tag = "<info>")', $tester->getDisplay());
        $this->assertStringContainsString(' * markup(tag = "<info>")', $tester->getDisplay());
    }

    public function testPathsJsonWithDecoratedOutput()
    {
        $tester = $this->createCommandTester(['templates' => 'custom<info>']);
        $tester->execute(['name' => '@custom<info>/test.html.twig', '--format' => 'json'], ['decorated' => true]);
        $display = $tester->getDisplay();
        $data = json_decode($display, true);
        $this->assertIsArray($data);
        $this->assertSame(['@custom<info>' => ['templates']], $data['loader_paths']);
    }

    public function testPathsTextWithMarkup()
    {
        $tester = $this->createCommandTester(['templates' => 'custom<info>']);
        $tester->execute(['name' => '@custom<info>/test.html.twig'], ['decorated' => false]);
        $display = $tester->getDisplay();
        $this->assertStringContainsString('Template name "@custom<info>/test.html.twig" not found', $display);
        $this->assertStringContainsString('@custom<info>   templates'.\DIRECTORY_SEPARATOR, $display);
    }

    public function testPathsTextWithMarkupInAnUnknownNamespace()
    {
        $tester = $this->createCommandTester(['templates' => 'custom']);
        $tester->execute(['name' => '@unknown<info>/test.html.twig'], ['decorated' => false]);

        $this->assertStringContainsString('No template paths configured for "@unknown<info>" namespace', $tester->getDisplay());
    }

    public function testPathsTextWithMarkupInTheMatchedAndOverriddenFiles()
    {
        $dir = sys_get_temp_dir().'/sf-twig-debug-command-test';
        @mkdir($dir);
        $dir = realpath($dir);

        try {
            @mkdir($dir.'/a<info>');
            @mkdir($dir.'/b<info>');

            if (!is_dir($dir.'/a<info>') || !is_dir($dir.'/b<info>')) {
                $this->markTestSkipped('The filesystem does not support "<" and ">" in file names.');
            }
            touch($dir.'/a<info>/page.html.twig');
            touch($dir.'/b<info>/page.html.twig');

            $tester = new CommandTester(new DebugCommand(new Environment(new FilesystemLoader(['a<info>', 'b<info>'], $dir)), $dir));
            $tester->execute(['name' => 'page.html.twig'], ['decorated' => false]);
            $display = $tester->getDisplay();

            $this->assertStringContainsString('[OK] a<info>/page.html.twig', $display);
            $this->assertStringContainsString('* b<info>/page.html.twig', $display);
        } finally {
            @unlink($dir.'/a<info>/page.html.twig');
            @unlink($dir.'/b<info>/page.html.twig');
            @rmdir($dir.'/a<info>');
            @rmdir($dir.'/b<info>');
            @rmdir($dir);
        }
    }

    public function testPathsJsonWithInvalidUtf8()
    {
        $tester = $this->createCommandTester(['templates' => "custom\xFF"]);
        $tester->execute(['name' => "@custom\xFF/test.html.twig", '--format' => 'json'], ['decorated' => false]);

        $this->assertSame(["@custom\u{FFFD}" => ['templates']], json_decode($tester->getDisplay(), true, 512, \JSON_THROW_ON_ERROR)['loader_paths']);
    }

    public function testWithFilter()
    {
        $tester = $this->createCommandTester();
        $tester->execute(['--format' => 'json'], ['decorated' => false]);
        $display = $tester->getDisplay();
        $display1 = json_decode($display, true);
        $tester->execute(['--filter' => 'date', '--format' => 'json'], ['decorated' => false]);
        $display = $tester->getDisplay();
        $display2 = json_decode($display, true);
        $this->assertNotSame($display1, $display2);
    }

    #[DataProvider('provideCompletionSuggestions')]
    public function testComplete(array $input, array $expectedSuggestions)
    {
        $projectDir = \dirname(__DIR__).\DIRECTORY_SEPARATOR.'Fixtures';
        $loader = new FilesystemLoader([], $projectDir);
        $environment = new Environment($loader);

        $application = new Application();
        $command = new DebugCommand($environment, $projectDir, [], null, null);
        if (method_exists($application, 'addCommand')) {
            $application->addCommand($command);
        } else {
            $application->add($command);
        }

        $tester = new CommandCompletionTester($application->find('debug:twig'));
        $suggestions = $tester->complete($input, 2);
        $this->assertSame($expectedSuggestions, $suggestions);
    }

    public static function provideCompletionSuggestions(): iterable
    {
        yield 'name' => [['email'], []];
        yield 'option --format' => [['--format', ''], ['txt', 'json']];
    }

    public static function markup(string $value, string $tag = '<info>'): string
    {
        return $value.$tag;
    }

    private function createCommandTester(array $paths = [], array $bundleMetadata = [], ?string $defaultPath = null, bool $useChainLoader = false, array $globals = []): CommandTester
    {
        $projectDir = \dirname(__DIR__).\DIRECTORY_SEPARATOR.'Fixtures';
        $loader = new FilesystemLoader([], $projectDir);
        foreach ($paths as $path => $namespace) {
            if (null === $namespace) {
                $loader->addPath($path);
            } else {
                $loader->addPath($path, $namespace);
            }
        }

        if ($useChainLoader) {
            $loader = new ChainLoader([$loader]);
        }

        $environment = new Environment($loader);
        foreach ($globals as $name => $value) {
            $environment->addGlobal($name, $value);
        }

        $application = new Application();
        $command = new DebugCommand($environment, $projectDir, $bundleMetadata, $defaultPath, null);
        if (method_exists($application, 'addCommand')) {
            $application->addCommand($command);
        } else {
            $application->add($command);
        }
        $command = $application->find('debug:twig');

        return new CommandTester($command);
    }
}
