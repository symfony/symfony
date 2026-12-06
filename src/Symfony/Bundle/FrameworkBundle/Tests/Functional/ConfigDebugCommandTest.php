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
use Symfony\Bundle\FrameworkBundle\Command\ConfigDebugCommand;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Tests\Functional\Bundle\TestBundle\EnvVarLoader\StatefulEnvVarLoader;
use Symfony\Component\Console\Exception\InvalidArgumentException;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;
use Symfony\Component\Console\Tester\CommandCompletionTester;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Yaml\Yaml;

#[Group('functional')]
class ConfigDebugCommandTest extends AbstractWebTestCase
{
    #[BackupGlobals(true)]
    #[TestWith([true])]
    #[TestWith([false])]
    public function testShowList(bool $debug)
    {
        $_SERVER['SCRIPT_FILENAME'] = __FILE__;
        $_SERVER['SYMFONY_CLI_CONSOLE_COMMAND'] = '["symfony","console"]';
        $_SERVER['SYMFONY_CLI_CONSOLE_SCRIPT'] = __FILE__;

        $tester = $this->createCommandTester($debug);
        $ret = $tester->execute([]);

        $this->assertSame(0, $ret, 'Returns 0 in case of success');
        $this->assertStringContainsString('Available registered bundles with their extension alias if available', $tester->getDisplay());
        $this->assertStringContainsString('  DefaultConfigTestBundle            default_config_test', $tester->getDisplay());
        $this->assertStringContainsString('  ExtensionWithoutConfigTestBundle   extension_without_config_test', $tester->getDisplay());
        $this->assertStringContainsString('  FrameworkBundle                    framework', $tester->getDisplay());
        $this->assertStringContainsString('  TestBundle                         test', $tester->getDisplay());
        $this->assertStringContainsString('Available registered non-bundle extension aliases', $tester->getDisplay());
        $this->assertStringContainsString('  foo', $tester->getDisplay());
        $this->assertStringContainsString('  test_dump', $tester->getDisplay());
        $display = preg_replace('/\s+/', ' ', preg_replace('/^\s*\/\/ ?/m', '', $tester->getDisplay(true)));
        $this->assertStringContainsString('symfony console debug:config FrameworkBundle', $display);
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function testDumpKernelExtension(bool $debug)
    {
        $tester = $this->createCommandTester($debug);
        $ret = $tester->execute(['name' => 'foo']);

        $this->assertSame(0, $ret, 'Returns 0 in case of success');
        $this->assertStringContainsString('foo:', $tester->getDisplay());
        $this->assertStringContainsString('    foo: bar', $tester->getDisplay());
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function testDumpBundleName(bool $debug)
    {
        $tester = $this->createCommandTester($debug);
        $ret = $tester->execute(['name' => 'TestBundle']);

        $this->assertSame(0, $ret, 'Returns 0 in case of success');
        $this->assertStringContainsString('custom: foo', $tester->getDisplay());
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function testDumpWithBundleRegisteringServicesInBuild(bool $debug)
    {
        $tester = $this->createCommandTester($debug);
        $ret = $tester->execute(['name' => 'framework']);

        $this->assertSame(0, $ret, 'Returns 0 in case of success');
        $this->assertStringContainsString('secret: test', $tester->getDisplay());
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function testDumpBundleOption(bool $debug)
    {
        $tester = $this->createCommandTester($debug);
        $ret = $tester->execute(['name' => 'TestBundle', 'path' => 'custom']);

        $this->assertSame(0, $ret, 'Returns 0 in case of success');
        $this->assertStringContainsString('foo', $tester->getDisplay());
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function testDumpBundleOptionWithDotInKey(bool $debug)
    {
        $tester = $this->createCommandTester($debug);
        $ret = $tester->execute(['name' => 'TestBundle', 'path' => 'options.option.main']);

        $this->assertSame(0, $ret, 'Returns 0 in case of success');
        $this->assertStringContainsString('data: foo', $tester->getDisplay());
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function testDumpBundleOptionWithDotInKeyResolvesEachKey(bool $debug)
    {
        $tester = $this->createCommandTester($debug);
        $ret = $tester->execute(['name' => 'TestBundle', 'path' => 'options.option.sub.data']);

        $this->assertSame(0, $ret, 'Returns 0 in case of success');
        $this->assertStringContainsString('bar', $tester->getDisplay());
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function testDumpBundleOptionWithUnknownDottedKey(bool $debug)
    {
        $tester = $this->createCommandTester($debug);
        $ret = $tester->execute(['name' => 'TestBundle', 'path' => 'options.option.nope']);

        $this->assertSame(1, $ret);
        $this->assertStringContainsString('Unable to find configuration for "test.options.option.nope"', $tester->getDisplay());
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function testDumpWithoutTitleIsValidJson(bool $debug)
    {
        $tester = $this->createCommandTester($debug);
        $ret = $tester->execute(['name' => 'TestBundle', '--format' => 'json']);

        $this->assertSame(0, $ret, 'Returns 0 in case of success');
        $this->assertJson($tester->getDisplay());
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function testDumpBundleOptionPrintsTitleOnlyForTxt(bool $debug)
    {
        $tester = $this->createCommandTester($debug);

        $ret = $tester->execute(['name' => 'framework', 'path' => 'session', '--format' => 'json']);

        $this->assertSame(0, $ret, 'Returns 0 in case of success');
        $this->assertJson($tester->getDisplay());
        $this->assertSame('session.storage.factory.native', json_decode($tester->getDisplay(), true)['storage_factory_id']);

        $ret = $tester->execute(['name' => 'framework', 'path' => 'session', '--format' => 'yaml']);

        $this->assertSame(0, $ret, 'Returns 0 in case of success');
        $this->assertSame('session.storage.factory.native', Yaml::parse($tester->getDisplay())['storage_factory_id']);

        $ret = $tester->execute(['name' => 'framework', 'path' => 'session']);

        $this->assertSame(0, $ret, 'Returns 0 in case of success');
        $this->assertStringContainsString('Current configuration for "framework.session"', $tester->getDisplay());
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function testDumpWithUnsupportedFormat(bool $debug)
    {
        $tester = $this->createCommandTester($debug);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Supported formats are "txt", "yaml", "json"');

        $tester->execute([
            'name' => 'test',
            '--format' => 'xml',
        ]);
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function testParametersValuesAreResolved(bool $debug)
    {
        $tester = $this->createCommandTester($debug);
        $ret = $tester->execute(['name' => 'framework']);

        $this->assertSame(0, $ret, 'Returns 0 in case of success');
        $this->assertStringContainsString("locale: '%env(LOCALE)%'", $tester->getDisplay());
        $this->assertStringContainsString('secret: test', $tester->getDisplay());
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function testParametersValuesAreFullyResolved(bool $debug)
    {
        $tester = $this->createCommandTester($debug);
        $ret = $tester->execute(['name' => 'framework', '--resolve-env' => true]);

        $this->assertSame(0, $ret, 'Returns 0 in case of success');
        $this->assertStringContainsString('locale: en', $tester->getDisplay());
        $this->assertStringContainsString('secret: test', $tester->getDisplay());
        $this->assertStringContainsString('cookie_httponly: true', $tester->getDisplay());
        $this->assertStringContainsString('ide: null', $tester->getDisplay());
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function testDefaultParameterValueIsResolvedIfConfigIsExisting(bool $debug)
    {
        $tester = $this->createCommandTester($debug);
        $ret = $tester->execute(['name' => 'framework']);

        $this->assertSame(0, $ret, 'Returns 0 in case of success');
        $kernelCacheDir = self::$kernel->getContainer()->getParameter('kernel.cache_dir');
        $this->assertStringContainsString(\sprintf("dsn: 'file:%s/profiler'", $kernelCacheDir), $tester->getDisplay());
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function testDumpExtensionConfigWithoutBundle(bool $debug)
    {
        $tester = $this->createCommandTester($debug);
        $ret = $tester->execute(['name' => 'test_dump']);

        $this->assertSame(0, $ret, 'Returns 0 in case of success');
        $this->assertStringContainsString('enabled: true', $tester->getDisplay());
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function testDumpUndefinedBundleOption(bool $debug)
    {
        $tester = $this->createCommandTester($debug);
        $tester->execute(['name' => 'TestBundle', 'path' => 'foo']);

        $this->assertStringContainsString('Unable to find configuration for "test.foo"', $tester->getDisplay());
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function testDumpWithPrefixedEnv(bool $debug)
    {
        $tester = $this->createCommandTester($debug);
        $tester->execute(['name' => 'FrameworkBundle']);

        $this->assertStringContainsString("cookie_httponly: '%env(bool:COOKIE_HTTPONLY)%'", $tester->getDisplay());
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function testDumpFallsBackToDefaultConfigAndResolvesParameterValue(bool $debug)
    {
        $tester = $this->createCommandTester($debug);
        $ret = $tester->execute(['name' => 'DefaultConfigTestBundle']);

        $this->assertSame(0, $ret, 'Returns 0 in case of success');
        $this->assertStringContainsString('foo: bar', $tester->getDisplay());
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function testDumpFallsBackToDefaultConfigAndResolvesEnvPlaceholder(bool $debug)
    {
        $tester = $this->createCommandTester($debug);
        $ret = $tester->execute(['name' => 'DefaultConfigTestBundle']);

        $this->assertSame(0, $ret, 'Returns 0 in case of success');
        $this->assertStringContainsString("baz: '%env(BAZ)%'", $tester->getDisplay());
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function testDumpThrowsExceptionWhenDefaultConfigFallbackIsImpossible(bool $debug)
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('The extension with alias "extension_without_config_test" does not have configuration.');

        $tester = $this->createCommandTester($debug);
        $tester->execute(['name' => 'ExtensionWithoutConfigTestBundle']);
    }

    #[DataProvider('provideCompletionSuggestions')]
    public function testComplete(bool $debug, array $input, array $expectedSuggestions)
    {
        $application = $this->createApplication($debug);

        $application->addCommand(new ConfigDebugCommand());
        $tester = new CommandCompletionTester($application->get('debug:config'));
        $suggestions = $tester->complete($input);

        foreach ($expectedSuggestions as $expectedSuggestion) {
            $this->assertContains($expectedSuggestion, $suggestions);
        }
    }

    public static function provideCompletionSuggestions(): \Generator
    {
        $name = ['default_config_test', 'extension_without_config_test', 'framework', 'test', 'foo', 'test_dump'];
        yield 'name, no debug' => [false, [''], $name];
        yield 'name, debug' => [true, [''], $name];

        // the forwarded keys are unset from the framework configuration, so "debug:config framework"
        // no longer offers them; they are reachable under their own extension name instead
        $nameWithPath = ['secret', 'session.enabled', 'default_locale'];
        yield 'name with existing path, no debug' => [false, ['framework', ''], $nameWithPath];
        yield 'name with existing path, debug' => [true, ['framework', ''], $nameWithPath];

        yield 'option --format, no debug' => [false, ['--format', ''], ['yaml', 'json']];
        yield 'option --format, debug' => [true, ['--format', ''], ['yaml', 'json']];
    }

    public function testDumpWhenTheCachedContainerIsStale()
    {
        // a resource dated in the future keeps the cached container stale, so the command's copy of the kernel builds the container again when it boots
        $configFile = __DIR__.'/app/ConfigDump/config.yml';
        $mtime = filemtime($configFile);
        touch($configFile, time() + 10);

        try {
            // the kernel does not check a container again once it found it fresh in this process, so this test needs its own environment
            $application = new Application(static::bootKernel(['debug' => true, 'test_case' => 'ConfigDump', 'root_config' => 'config.yml', 'environment' => 'stale_container']));
            $application->doRun(new ArrayInput([]), new NullOutput());
            $tester = new CommandTester($application->find('debug:config'));
            $ret = $tester->execute(['name' => 'framework', 'path' => 'secret']);
        } finally {
            touch($configFile, $mtime);
        }

        $this->assertSame(0, $ret, 'Returns 0 in case of success');
        $this->assertStringContainsString('test', $tester->getDisplay());
    }

    public function testDumpPathDeepIntoScalar()
    {
        $tester = $this->createCommandTester(true);

        $tester->execute(['name' => 'framework', 'path' => 'secret.foo']);

        $this->assertSame(1, $tester->getStatusCode());
        $this->assertStringContainsString('Unable to find configuration for "framework.secret.foo"', $tester->getDisplay());
    }

    public function testDumpAliasedOption()
    {
        $tester = $this->createCommandTester(true);

        $ret = $tester->execute(['name' => 'framework', 'path' => 'cache.app']);

        $this->assertSame(0, $ret);
        $this->assertStringContainsString('"framework.cache" is an alias of the "cache" configuration.', $tester->getDisplay());
        $this->assertStringContainsString('Current configuration for "cache.app"', $tester->getDisplay());
        $this->assertStringContainsString('cache.adapter.filesystem', $tester->getDisplay());
    }

    public function testDumpAliasedSection()
    {
        $tester = $this->createCommandTester(true);

        $ret = $tester->execute(['name' => 'framework', 'path' => 'cache']);

        $this->assertSame(0, $ret);
        $this->assertStringContainsString('Current configuration for extension with alias "cache"', $tester->getDisplay());
        $this->assertStringContainsString('app: cache.adapter.filesystem', $tester->getDisplay());
    }

    public function testEnvVarsResolvedFromRunningContainerProcessor()
    {
        // This test reproduces the scenario where an env var is only resolvable via a
        // loader (e.g. SodiumVault) that is already initialized in the running container
        // but cannot be re-instantiated inside the freshly built container (e.g. because
        // its secrets dir or decryption key depends on another vault secret – a circular
        // dependency). StatefulEnvVarLoader simulates such a vault: after its state is
        // cleared, new instances return nothing, but the already-running processor
        // retains the value in its $loadedVars cache.
        StatefulEnvVarLoader::setEnvVar('TEST_VAULT_SECRET', 'from_loader');

        $application = $this->createApplication(true);

        // Accessing the primer service forces the running container's EnvVarProcessor
        // to call StatefulEnvVarLoader::loadEnvVars() and cache the result.
        static::$kernel->getContainer()->get('test.vault_env_var_primer');

        // Clear the loader's static state: from this point on, new StatefulEnvVarLoader
        // instances (as would be created by the freshly compiled container) return [].
        StatefulEnvVarLoader::reset();

        $tester = new CommandTester($application->find('debug:config'));
        $ret = $tester->execute(['name' => 'foo', '--resolve-env' => true]);

        $this->assertSame(0, $ret);
        $this->assertStringContainsString('vault_test_secret: from_loader', $tester->getDisplay());
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function testResolveEnvDoesNotEscapePercentSigns(bool $debug)
    {
        try {
            StatefulEnvVarLoader::setEnvVar('TEST_VAULT_SECRET', 'p%40ss');
            $tester = $this->createCommandTester($debug);
            $ret = $tester->execute(['name' => 'foo', '--resolve-env' => true]);

            $this->assertSame(0, $ret);
            $this->assertStringContainsString('vault_test_secret: p%40ss', $tester->getDisplay());
        } finally {
            StatefulEnvVarLoader::reset();
        }
    }

    public function testDumpWithMarkupAndInvalidUtf8()
    {
        try {
            StatefulEnvVarLoader::setEnvVar('TEST_VAULT_SECRET', '<info>val</info></error>');
            $application = $this->createApplication(true);

            $tester = new CommandTester($application->find('debug:config'));
            $ret = $tester->execute(['name' => 'foo', '--resolve-env' => true, '--format' => 'yaml'], ['decorated' => true]);

            $this->assertSame(0, $ret);
            $this->assertStringContainsString('vault_test_secret: \'<info>val</info></error>\'', $tester->getDisplay());

            $ret = $tester->execute(['name' => 'foo', 'path' => 'vault_test_secret', '--resolve-env' => true], ['decorated' => true]);

            $this->assertSame(0, $ret);
            $this->assertStringContainsString(\PHP_EOL."'<info>val</info></error>'".\PHP_EOL, $tester->getDisplay());

            $ret = $tester->execute(['name' => 'foo', '--resolve-env' => true, '--format' => 'json'], ['decorated' => true]);

            $this->assertSame(0, $ret);
            $this->assertStringContainsString('"vault_test_secret": "<info>val</info></error>"', $tester->getDisplay());

            StatefulEnvVarLoader::setEnvVar('TEST_VAULT_SECRET', "bad\xFF");
            $tester = new CommandTester($this->createApplication(true)->find('debug:config'));
            $ret = $tester->execute(['name' => 'foo', '--resolve-env' => true, '--format' => 'json']);

            $this->assertSame(0, $ret);
            $this->assertStringContainsString("\"vault_test_secret\": \"bad\u{FFFD}\"", $tester->getDisplay());
        } finally {
            StatefulEnvVarLoader::reset();
        }
    }

    private function createCommandTester(bool $debug): CommandTester
    {
        $command = $this->createApplication($debug)->find('debug:config');

        return new CommandTester($command);
    }

    private function createApplication(bool $debug): Application
    {
        $kernel = static::bootKernel(['debug' => $debug, 'test_case' => 'ConfigDump', 'root_config' => 'config.yml']);
        $application = new Application($kernel);
        $application->doRun(new ArrayInput([]), new NullOutput());

        return $application;
    }
}
