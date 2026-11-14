<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Bundle\FrameworkBundle\Tests\Functional;

use PHPUnit\Framework\Attributes\BackupGlobals;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Tests\Fixtures\BackslashClass;
use Symfony\Bundle\FrameworkBundle\Tests\Fixtures\ContainerExcluded;
use Symfony\Component\Console\Tester\ApplicationTester;
use Symfony\Component\Console\Tester\CommandCompletionTester;
use Symfony\Component\HttpKernel\HttpKernelInterface;

#[Group('functional')]
class ContainerDebugCommandTest extends AbstractWebTestCase
{
    #[DataProvider('provideResolvedParameters')]
    public function testResolveEnvParameter(string $parameter, mixed $expected)
    {
        static::bootKernel(['test_case' => 'ContainerDebug', 'root_config' => 'config.yml', 'debug' => true]);

        $application = new Application(static::$kernel);
        $application->setAutoExit(false);
        $tester = new ApplicationTester($application);
        $tester->run(['command' => 'debug:container', '--parameter' => $parameter, '--resolve-env' => true, '--format' => 'json'], ['interactive' => false]);

        $tester->assertCommandIsSuccessful();
        $this->assertSame([$parameter => $expected], json_decode($tester->getDisplay(), true, 512, \JSON_THROW_ON_ERROR));
    }

    public static function provideResolvedParameters(): iterable
    {
        yield 'scalar' => ['debug_env_scalar', '2.5'];
        yield 'array' => ['debug_env_array', [1, '2.5', 3]];
        yield 'nested array' => ['debug_env_nested', ['value' => 3]];
        yield 'interpolated string' => ['debug_env_string', 'prefix_2.5_suffix'];
        yield 'static value' => ['kernel.debug', true];
    }

    public function testParameterKeepsEnvPlaceholderByDefault()
    {
        static::bootKernel(['test_case' => 'ContainerDebug', 'root_config' => 'config.yml', 'debug' => true]);

        $application = new Application(static::$kernel);
        $application->setAutoExit(false);
        $tester = new ApplicationTester($application);
        $tester->run(['command' => 'debug:container', '--parameter' => 'debug_env_array', '--format' => 'json'], ['interactive' => false]);

        $tester->assertCommandIsSuccessful();
        $this->assertSame(['debug_env_array' => '%env(json:JSON)%'], json_decode($tester->getDisplay(), true, 512, \JSON_THROW_ON_ERROR));
    }

    public function testResolveEnvUsesRuntimeValueWithoutChangingThePlaceholder()
    {
        $_ENV['JSON'] = '[4, "runtime", 6]';

        try {
            static::bootKernel(['test_case' => 'ContainerDebug', 'root_config' => 'config.yml', 'debug' => true]);

            $application = new Application(static::$kernel);
            $application->setAutoExit(false);
            $tester = new ApplicationTester($application);
            $tester->run(['command' => 'debug:container', '--parameter' => 'debug_env_array', '--resolve-env' => true, '--format' => 'json'], ['interactive' => false]);

            $tester->assertCommandIsSuccessful();
            $this->assertSame(['debug_env_array' => [4, 'runtime', 6]], json_decode($tester->getDisplay(), true, 512, \JSON_THROW_ON_ERROR));

            $tester->run(['command' => 'debug:container', '--parameter' => 'debug_env_array', '--format' => 'json'], ['interactive' => false]);

            $tester->assertCommandIsSuccessful();
            $this->assertSame(['debug_env_array' => '%env(json:JSON)%'], json_decode($tester->getDisplay(), true, 512, \JSON_THROW_ON_ERROR));
        } finally {
            unset($_ENV['JSON']);
        }
    }

    #[TestWith(['config.yml'])]
    #[TestWith(['no_dump.yml'])]
    public function testResolveEnvKeepsPercentSigns(string $rootConfig)
    {
        static::bootKernel(['test_case' => 'ContainerDebug', 'root_config' => $rootConfig, 'debug' => true]);

        $application = new Application(static::$kernel);
        $application->setAutoExit(false);
        $tester = new ApplicationTester($application);
        $tester->run(['command' => 'debug:container', '--parameter' => 'debug_env_percent', '--resolve-env' => true, '--format' => 'json'], ['interactive' => false]);

        $tester->assertCommandIsSuccessful();
        $this->assertSame(['debug_env_percent' => ['p%40ss', '50%off%']], json_decode($tester->getDisplay(), true, 512, \JSON_THROW_ON_ERROR));
    }

    public function testResolveEnvMissingVariable()
    {
        static::bootKernel(['test_case' => 'ContainerDebug', 'root_config' => 'config.yml', 'debug' => true]);

        $application = new Application(static::$kernel);
        $application->setAutoExit(false);
        $tester = new ApplicationTester($application);
        $this->assertSame(1, $tester->run(['command' => 'debug:container', '--parameter' => 'debug_env_missing', '--resolve-env' => true]));
        $this->assertStringContainsString('Environment variable not found: "DEBUG_CONTAINER_MISSING".', $tester->getDisplay());
    }

    public function testResolveEnvUnknownParameter()
    {
        static::bootKernel(['test_case' => 'ContainerDebug', 'root_config' => 'config.yml', 'debug' => true]);

        $application = new Application(static::$kernel);
        $application->setAutoExit(false);
        $tester = new ApplicationTester($application);
        $this->assertSame(1, $tester->run(['command' => 'debug:container', '--parameter' => '.unknown', '--resolve-env' => true]));
        $this->assertStringContainsString('You have requested a non-existent parameter ".unknown".', $tester->getDisplay());
    }

    public function testResolveEnvRequiresParameter()
    {
        static::bootKernel(['test_case' => 'ContainerDebug', 'root_config' => 'config.yml', 'debug' => true]);

        $application = new Application(static::$kernel);
        $application->setAutoExit(false);
        $tester = new ApplicationTester($application);
        $this->assertSame(1, $tester->run(['command' => 'debug:container', '--resolve-env' => true]));
        $this->assertStringContainsString('The "--resolve-env" option requires "--parameter".', $tester->getDisplay());
    }

    public function testDumpContainerIfNotExists()
    {
        static::bootKernel(['test_case' => 'ContainerDebug', 'root_config' => 'config.yml', 'debug' => true]);

        $application = new Application(static::$kernel);
        $application->setAutoExit(false);

        @unlink(static::getContainer()->getParameter('debug.container.dump'));

        $tester = new ApplicationTester($application);
        $tester->run(['command' => 'debug:container']);

        $this->assertFileExists(static::getContainer()->getParameter('debug.container.dump'));
    }

    #[BackupGlobals(true)]
    public function testNoDebug()
    {
        $_SERVER['SCRIPT_FILENAME'] = __FILE__;
        $_SERVER['SYMFONY_CLI_CONSOLE_COMMAND'] = '["symfony","console"]';
        $_SERVER['SYMFONY_CLI_CONSOLE_SCRIPT'] = __FILE__;

        static::bootKernel(['test_case' => 'ContainerDebug', 'root_config' => 'config.yml', 'debug' => false]);

        $application = new Application(static::$kernel);
        $application->setAutoExit(false);

        $tester = new ApplicationTester($application);
        $tester->run(['command' => 'debug:container']);

        $this->assertStringContainsString('public', $tester->getDisplay());
        $display = preg_replace('/\s+/', ' ', preg_replace('/^\s*\/\/ ?/m', '', $tester->getDisplay(true)));
        $this->assertStringContainsString('symfony console debug:container log', $display);
    }

    public function testNoDumpedXML()
    {
        static::bootKernel(['test_case' => 'ContainerDebug', 'root_config' => 'no_dump.yml', 'debug' => true]);

        $application = new Application(static::$kernel);
        $application->setAutoExit(false);

        $tester = new ApplicationTester($application);
        $tester->run(['command' => 'debug:container']);

        $this->assertStringContainsString('public', $tester->getDisplay());
    }

    public function testDecorationStack()
    {
        static::bootKernel(['test_case' => 'ContainerDebug', 'root_config' => 'config.yml']);

        $application = new Application(static::$kernel);
        $application->setAutoExit(false);

        $tester = new ApplicationTester($application);

        // Decoration stack should be displayed by default
        $tester->run(['command' => 'debug:container', 'name' => 'original_service']);
        $display = $tester->getDisplay();
        $this->assertStringContainsString('Decoration Stack', $display);

        // Check for specific stack items
        $this->assertStringContainsString('Symfony\Bundle\FrameworkBundle\Tests\Fixtures\BackslashClass', $display);
        $this->assertStringContainsString('Symfony\Bundle\FrameworkBundle\Tests\Fixtures\WarmedClass', $display);
        $this->assertStringContainsString('Symfony\Bundle\FrameworkBundle\Tests\Fixtures\DeclaredClass', $display);

        // Ensure the service IDs are present in the stack
        $this->assertStringContainsString('original_service', $display);
        $this->assertStringContainsString('decorator_1', $display);
        $this->assertStringContainsString('decorator_2', $display);
    }

    public function testDecorationStackTxtFormat()
    {
        $output = $this->runDecorationStackWithFormat('txt');

        $this->assertStringContainsString('Decoration Stack', $output, 'Failed asserting decoration stack in txt format');
        $this->assertStringContainsString('original_service', $output, 'Failed asserting service name in txt format');
    }

    public function testDecorationStackJsonFormat()
    {
        $output = $this->runDecorationStackWithFormat('json');

        $data = json_decode($output, true);
        $this->assertIsArray($data, "Failed asserting output is valid JSON: $output");

        if (isset($data[1])) {
            $this->assertArrayHasKey('decoration_stack', $data[1], 'Failed checking for decoration_stack key in JSON output (index 1). Available keys: '.implode(', ', array_keys($data[1])));
            $this->assertIsArray($data[1]['decoration_stack']);
            $this->assertGreaterThan(1, \count($data[1]['decoration_stack']));
        } else {
            $this->assertArrayHasKey('decoration_stack', $data, 'Failed checking for decoration_stack key in JSON output. Available keys: '.implode(', ', array_keys($data)));
            $this->assertIsArray($data['decoration_stack']);
            $this->assertGreaterThan(1, \count($data['decoration_stack']));
        }
    }

    public function testDecorationStackXmlFormat()
    {
        $output = $this->runDecorationStackWithFormat('xml');

        $this->assertStringContainsString('<decoration-stack>', $output, 'Failed asserting XML tag in output');
        $this->assertStringContainsString('id="original_service"', $output);
    }

    public function testDecorationStackMdFormat()
    {
        $output = $this->runDecorationStackWithFormat('md');

        $this->assertStringContainsString('Decoration Stack', $output, 'Failed asserting decoration stack in md format');
        $this->assertStringContainsString('original_service', $output, 'Failed asserting service name in md format');
    }

    public function testNoDecorationStackForNonDecoratedService()
    {
        static::bootKernel(['test_case' => 'ContainerDebug', 'root_config' => 'config.yml']);

        $application = new Application(static::$kernel);
        $application->setAutoExit(false);

        $tester = new ApplicationTester($application);
        // Use a service that is not decorated
        $tester->run(['command' => 'debug:container', 'name' => 'console.command.container_debug']);
        $display = $tester->getDisplay();

        // Decoration stack section should NOT appear for non-decorated services
        $this->assertStringNotContainsString('Decoration Stack', $display);
    }

    public function testPrivateAlias()
    {
        static::bootKernel(['test_case' => 'ContainerDebug', 'root_config' => 'config.yml']);

        $application = new Application(static::$kernel);
        $application->setAutoExit(false);

        $tester = new ApplicationTester($application);
        $tester->run(['command' => 'debug:container', '--show-hidden' => true]);
        $this->assertStringNotContainsString('public', $tester->getDisplay());
        $this->assertStringNotContainsString('private_alias', $tester->getDisplay());

        $tester->run(['command' => 'debug:container']);
        $this->assertStringContainsString('public', $tester->getDisplay());
        $this->assertStringContainsString('private_alias', $tester->getDisplay());

        $tester->run(['command' => 'debug:container', 'name' => 'private_alias']);
        $this->assertStringContainsString('The "private_alias" service or alias has been removed', $tester->getDisplay());
    }

    public function testDeprecatedServiceAndAlias()
    {
        static::bootKernel(['test_case' => 'ContainerDebug', 'root_config' => 'config.yml']);

        $application = new Application(static::$kernel);
        $application->setAutoExit(false);

        $tester = new ApplicationTester($application);

        $tester->run(['command' => 'debug:container', 'name' => 'deprecated', '--format' => 'txt']);
        $this->assertStringContainsString('The "deprecated" service is deprecated since foo/bar 1.9 and will be removed in 2.0', preg_replace('/\s+/', ' ', $tester->getDisplay()));

        $tester->run(['command' => 'debug:container', 'name' => 'deprecated_alias', '--format' => 'txt']);
        $this->assertStringContainsString('The "deprecated_alias" alias is deprecated since foo/bar 1.9 and will be removed in 2.0', preg_replace('/\s+/', ' ', $tester->getDisplay()));
    }

    public function testExcludedService()
    {
        static::bootKernel(['test_case' => 'ContainerDebug', 'root_config' => 'config.yml']);

        $application = new Application(static::$kernel);
        $application->setAutoExit(false);

        $tester = new ApplicationTester($application);

        $tester->run(['command' => 'debug:container']);
        $this->assertStringNotContainsString(ContainerExcluded::class, $tester->getDisplay());
    }

    #[DataProvider('provideIgnoreBackslashWhenFindingService')]
    public function testIgnoreBackslashWhenFindingService(string $validServiceId)
    {
        static::bootKernel(['test_case' => 'ContainerDebug', 'root_config' => 'config.yml']);

        $application = new Application(static::$kernel);
        $application->setAutoExit(false);

        $tester = new ApplicationTester($application);
        $tester->run(['command' => 'debug:container', 'name' => $validServiceId]);
        $this->assertStringNotContainsString('No services found', $tester->getDisplay());
    }

    public function testTagsPartialSearch()
    {
        static::bootKernel(['test_case' => 'ContainerDebug', 'root_config' => 'config.yml']);

        $application = new Application(static::$kernel);
        $application->setAutoExit(false);

        $tester = new ApplicationTester($application);
        $tester->setInputs(['0']);
        $tester->run(['command' => 'debug:container', '--tag' => 'kernel.'], ['decorated' => false]);

        $this->assertStringMatchesFormat(<<<EOTXT

             Select one of the following tags to display its information:
            %A
              [%d] kernel.reset
            %A

            Symfony Container Services Tagged with "kernel.%a" Tag
            %A
            EOTXT,
            $tester->getDisplay()
        );
    }

    public function testDescribeUnknownParameter()
    {
        static::bootKernel(['test_case' => 'ContainerDebug', 'root_config' => 'config.yml', 'debug' => true]);

        $application = new Application(static::$kernel);
        $application->setAutoExit(false);

        $tester = new ApplicationTester($application);
        $tester->run(['command' => 'debug:container', '--parameter' => '.unknown']);

        $this->assertStringContainsString('You have requested a non-existent parameter ".unknown".', $tester->getDisplay());
    }

    public function testDescribeServiceWithEnvClosureArguments()
    {
        static::bootKernel(['test_case' => 'ContainerDebug', 'root_config' => 'config.yml', 'debug' => true]);

        $application = new Application(static::$kernel);
        $application->setAutoExit(false);

        $tester = new ApplicationTester($application);
        $tester->run(['command' => 'debug:container', 'name' => 'env_closure'], ['decorated' => false]);

        $tester->assertCommandIsSuccessful();
        $this->assertStringContainsString('Env closure (%env(REAL)%)', $tester->getDisplay());
        $this->assertStringContainsString('Stringable env closure (%env(UNKNOWN)%, default: foo)', $tester->getDisplay());
    }

    public function testDescribeEnvVars()
    {
        $_SERVER['SYMFONY_DOTENV_VARS'] = 'APP_FOO,APP_BAR,APP_BAZ';
        putenv('REAL=value');
        putenv('APP_FOO=foo');
        putenv('APP_BAR=bar');
        putenv('APP_BAZ=baz');

        try {
            $display = $this->runEnvVarsCommand()->getDisplay(true);

            $this->assertMatchesRegularExpression('/Name\s+Default value\s+Real value\s+Used\s+Inlined/', $display);

            // APP_FOO has a container default and APP_BAR has nothing, but no service reads either,
            // so both are unused; APP_BAZ is in .env and read by a service, so it is used
            $this->assertMatchesRegularExpression('/^  APP_BAR\s+n\/a\s+"bar"\s+no\s+no\s*$/m', $display);
            $this->assertMatchesRegularExpression('/^  APP_BAZ\s+n\/a\s+"baz"\s+yes\s+no\s*$/m', $display);
            $this->assertMatchesRegularExpression('/^  APP_FOO\s+"foo"\s+"foo"\s+no\s+no\s*$/m', $display);
            $this->assertMatchesRegularExpression('/^  JSON\s+"\[1, "2.5", 3\]"\s+n\/a\s+yes\s+no\s*$/m', $display);
            $this->assertMatchesRegularExpression('/^  REAL\s+n\/a\s+"value"\s+yes\s+no\s*$/m', $display);
            $this->assertMatchesRegularExpression('/^  UNKNOWN\s+n\/a\s+n\/a\s+yes\s+no\s*$/m', $display);

            // variables the framework itself reads are listed, and are not reported as missing
            // because their placeholder carries a "default" fallback
            $this->assertMatchesRegularExpression('/^  SYMFONY_TRUSTED_HOSTS\s+n\/a\s+\S+\s+yes\s+no\s*$/m', $display);
            $this->assertStringContainsString('The following variables are missing:', $display);
            $this->assertStringContainsString('* UNKNOWN', $display);
            $this->assertStringNotContainsString('* SYMFONY_TRUSTED_HOSTS', $display);
            $this->assertStringNotContainsString('* APP_RUNTIME_ENV', $display);

            // "framework.form.enabled" reads FORM_ENABLED while the container is compiled, even if a service reads it at runtime too
            $this->assertMatchesRegularExpression('/^  FORM_ENABLED\s+"true"\s+n\/a\s+yes\s+yes\s*$/m', $display);
            $this->assertStringContainsString('Inlined variables were read in at least one place', $display);
        } finally {
            putenv('REAL');
            putenv('APP_FOO');
            putenv('APP_BAR');
            putenv('APP_BAZ');
            unset($_SERVER['SYMFONY_DOTENV_VARS']);
        }
    }

    public function testDescribeEnvVarsDoesNotReportTheVariablesReadOutsideTheContainerAsUnused()
    {
        $_SERVER['SYMFONY_DOTENV_VARS'] = 'APP_ENV,APP_SHARE_DIR,APP_CACHE_DIR,KERNEL_CLASS,APP_FOO';
        putenv('APP_ENV=test');
        putenv('APP_SHARE_DIR=var/share');
        putenv('APP_CACHE_DIR=var/cache');
        putenv('KERNEL_CLASS=App\Kernel');
        putenv('APP_FOO=foo');

        try {
            $display = $this->runEnvVarsCommand()->getDisplay(true);

            $this->assertMatchesRegularExpression('/^  APP_ENV\s+n\/a\s+"test"\s+yes\s+no\s*$/m', $display);
            $this->assertMatchesRegularExpression('/^  APP_SHARE_DIR\s+n\/a\s+"var\/share"\s+yes\s+no\s*$/m', $display);
            $this->assertMatchesRegularExpression('/^  APP_CACHE_DIR\s+n\/a\s+"var\/cache"\s+yes\s+no\s*$/m', $display);
            $this->assertMatchesRegularExpression('/^  KERNEL_CLASS\s+n\/a\s+"App\\\\Kernel"\s+yes\s+no\s*$/m', $display);
            $this->assertMatchesRegularExpression('/^  APP_FOO\s+"foo"\s+"foo"\s+no\s+no\s*$/m', $display);
        } finally {
            putenv('APP_ENV');
            putenv('APP_SHARE_DIR');
            putenv('APP_CACHE_DIR');
            putenv('KERNEL_CLASS');
            putenv('APP_FOO');
            unset($_SERVER['SYMFONY_DOTENV_VARS']);
        }
    }

    public function testDescribeEnvVarsWithoutDotenv()
    {
        putenv('REAL=value');

        try {
            $display = $this->runEnvVarsCommand()->getDisplay(true);

            // an absent SYMFONY_DOTENV_VARS used to add a row with no name and a count of its own
            $this->assertDoesNotMatchRegularExpression('/^\s+n\/a\s+n\/a\s+(yes|no)\s+(yes|no)\s*$/m', $display);
            $this->assertStringNotContainsString('* '.\PHP_EOL, $display);
            $this->assertMatchesRegularExpression('/^  REAL\s+n\/a\s+"value"\s+yes\s+no\s*$/m', $display);
            $this->assertStringNotContainsString('APP_BAR', $display);
        } finally {
            putenv('REAL');
        }
    }

    private function runEnvVarsCommand(): ApplicationTester
    {
        static::bootKernel(['test_case' => 'ContainerDebug', 'root_config' => 'config.yml', 'debug' => true]);

        $application = new Application(static::$kernel);
        $application->setAutoExit(false);

        @unlink(static::getContainer()->getParameter('debug.container.dump'));

        $tester = new ApplicationTester($application);
        $tester->run(['command' => 'debug:container', '--env-vars' => true], ['decorated' => false]);

        return $tester;
    }

    public function testDescribeEnvVar()
    {
        static::bootKernel(['test_case' => 'ContainerDebug', 'root_config' => 'config.yml', 'debug' => true]);

        $application = new Application(static::$kernel);
        $application->setAutoExit(false);

        @unlink(static::getContainer()->getParameter('debug.container.dump'));

        $tester = new ApplicationTester($application);
        $tester->run(['command' => 'debug:container', '--env-var' => 'js'], ['decorated' => false]);

        $this->assertStringContainsString(file_get_contents(__DIR__.'/Fixtures/describe_env_vars.txt'), $tester->getDisplay(true));
    }

    #[TestWith([true, 'config.yml'])]
    #[TestWith([false, 'config.yml'])]
    #[TestWith([true, 'no_dump.yml'])]
    public function testDescribeParameterWithPercentSigns(bool $debug, string $rootConfig)
    {
        static::bootKernel(['test_case' => 'ContainerDebug', 'root_config' => $rootConfig, 'debug' => $debug]);

        $application = new Application(static::$kernel);
        $application->setAutoExit(false);

        $tester = new ApplicationTester($application);
        $tester->run(['command' => 'debug:container', '--parameter' => 'percent'], ['decorated' => false]);

        $this->assertStringContainsString(' 50%off% ', $tester->getDisplay());

        $tester->run(['command' => 'debug:container', '--parameters' => true], ['decorated' => false]);

        $this->assertMatchesRegularExpression('/ percent +50%off% /', $tester->getDisplay());
    }

    public function testGetDeprecation()
    {
        static::bootKernel(['test_case' => 'ContainerDebug', 'root_config' => 'config.yml', 'debug' => true]);
        $path = \sprintf('%s/%sDeprecations.log', static::$kernel->getContainer()->getParameter('kernel.build_dir'), static::$kernel->getContainer()->getParameter('kernel.container_class'));
        touch($path);
        file_put_contents($path, serialize([[
            'type' => 16384,
            'message' => 'The "Symfony\Bundle\FrameworkBundle\Controller\Controller" class is deprecated since Symfony 4.2, use Symfony\Bundle\FrameworkBundle\Controller\AbstractController instead.',
            'file' => '/home/hamza/project/contrib/sf/vendor/symfony/framework-bundle/Controller/Controller.php',
            'line' => 17,
            'trace' => [[
                'file' => '/home/hamza/project/contrib/sf/src/Controller/DefaultController.php',
                'line' => 9,
                'function' => 'spl_autoload_call',
            ]],
            'count' => 1,
        ]]));
        $application = new Application(static::$kernel);
        $application->setAutoExit(false);

        @unlink(static::getContainer()->getParameter('debug.container.dump'));

        $tester = new ApplicationTester($application);
        $tester->run(['command' => 'debug:container', '--deprecations' => true]);

        $tester->assertCommandIsSuccessful();
        $this->assertStringContainsString('Symfony\Bundle\FrameworkBundle\Controller\Controller', $tester->getDisplay());
        $this->assertStringContainsString('/home/hamza/project/contrib/sf/vendor/symfony/framework-bundle/Controller/Controller.php', $tester->getDisplay());
    }

    public function testGetDeprecationNone()
    {
        static::bootKernel(['test_case' => 'ContainerDebug', 'root_config' => 'config.yml', 'debug' => true]);
        $path = \sprintf('%s/%sDeprecations.log', static::$kernel->getContainer()->getParameter('kernel.build_dir'), static::$kernel->getContainer()->getParameter('kernel.container_class'));
        touch($path);
        file_put_contents($path, serialize([]));

        $application = new Application(static::$kernel);
        $application->setAutoExit(false);

        @unlink(static::getContainer()->getParameter('debug.container.dump'));

        $tester = new ApplicationTester($application);
        $tester->run(['command' => 'debug:container', '--deprecations' => true]);

        $tester->assertCommandIsSuccessful();
        $this->assertStringContainsString('[OK] There are no deprecations in the logs!', $tester->getDisplay());
    }

    public function testGetDeprecationNoFile()
    {
        static::bootKernel(['test_case' => 'ContainerDebug', 'root_config' => 'config.yml', 'debug' => true]);
        $path = \sprintf('%s/%sDeprecations.log', static::$kernel->getContainer()->getParameter('kernel.build_dir'), static::$kernel->getContainer()->getParameter('kernel.container_class'));
        @unlink($path);

        $application = new Application(static::$kernel);
        $application->setAutoExit(false);

        @unlink(static::getContainer()->getParameter('debug.container.dump'));

        $tester = new ApplicationTester($application);
        $tester->run(['command' => 'debug:container', '--deprecations' => true]);

        $tester->assertCommandIsSuccessful();
        $this->assertStringContainsString('[WARNING] The deprecation file does not exist', $tester->getDisplay());
    }

    public static function provideIgnoreBackslashWhenFindingService(): array
    {
        return [
            [BackslashClass::class],
            ['FixturesBackslashClass'],
            ['\\'.BackslashClass::class],
        ];
    }

    #[DataProvider('provideCompletionSuggestions')]
    public function testComplete(array $input, array $expectedSuggestions, array $notExpectedSuggestions = [])
    {
        static::bootKernel(['test_case' => 'ContainerDebug', 'root_config' => 'config.yml', 'debug' => true]);

        $application = new Application(static::$kernel);
        $tester = new CommandCompletionTester($application->find('debug:container'));
        $suggestions = $tester->complete($input);

        foreach ($expectedSuggestions as $expectedSuggestion) {
            $this->assertContains($expectedSuggestion, $suggestions);
        }
        foreach ($notExpectedSuggestions as $notExpectedSuggestion) {
            $this->assertNotContains($notExpectedSuggestion, $suggestions);
        }
    }

    public static function provideCompletionSuggestions(): iterable
    {
        $serviceId = 'console.command.container_debug';
        $hiddenServiceId = '.console.command.container_debug.lazy';
        $interfaceServiceId = HttpKernelInterface::class;

        yield 'name' => [
            [''],
            [$serviceId, $interfaceServiceId],
            [$hiddenServiceId],
        ];

        yield 'name (with hidden)' => [
            ['--show-hidden', ''],
            [$serviceId, $interfaceServiceId, $hiddenServiceId],
        ];

        yield 'name (with current value)' => [
            ['--show-hidden', 'console'],
            [$serviceId, $hiddenServiceId],
            [$interfaceServiceId],
        ];

        yield 'name (no suggestion with --tags)' => [
            ['--tags', ''],
            [],
            [$serviceId, $interfaceServiceId, $hiddenServiceId],
        ];

        yield 'option --tag' => [
            ['--tag', ''],
            ['console.command'],
        ];

        yield 'option --parameter' => [
            ['--parameter', ''],
            ['kernel.debug'],
        ];

        yield 'option --format' => [
            ['--format', ''],
            ['txt', 'xml', 'json', 'md'],
        ];
    }

    private function runDecorationStackWithFormat(string $format): string
    {
        static::bootKernel(['test_case' => 'ContainerDebug', 'root_config' => 'config.yml']);

        $application = new Application(static::$kernel);
        $application->setAutoExit(false);

        $tester = new ApplicationTester($application);
        $tester->run(['command' => 'debug:container', 'name' => 'original_service', '--format' => $format]);

        return $tester->getDisplay();
    }
}
