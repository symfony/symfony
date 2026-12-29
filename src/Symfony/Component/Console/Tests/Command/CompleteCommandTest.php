<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Console\Tests\Command;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Command\CompleteCommand;
use Symfony\Component\Console\Completion\CompletionInput;
use Symfony\Component\Console\Completion\CompletionSuggestions;
use Symfony\Component\Console\Completion\Output\BashCompletionOutput;
use Symfony\Component\Console\Completion\Suggestion;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputDefinition;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Tester\CommandTester;

class CompleteCommandTest extends TestCase
{
    private CompleteCommand $command;
    private Application $application;
    private CommandTester $tester;

    protected function setUp(): void
    {
        $this->command = new CompleteCommand();

        $this->application = new Application();
        $this->application->addCommand(new CompleteCommandTest_HelloCommand());
        $this->application->getDefinition()
            ->addOption(new InputOption('global-option', null, InputOption::VALUE_REQUIRED, '', null, ['foo', 'bar', 'baz']));

        $this->command->setApplication($this->application);
        $this->tester = new CommandTester($this->command);
    }

    public function testRequiredShellOption()
    {
        $this->expectExceptionMessage('The "--shell" option must be set.');
        $this->execute([]);
    }

    public function testUnsupportedShellOption()
    {
        $this->expectExceptionMessage('Shell completion is not supported for your shell: "unsupported" (supported: "bash", "fish", "zsh").');
        $this->execute(['--shell' => 'unsupported']);
    }

    public function testAdditionalShellSupport()
    {
        $this->expectNotToPerformAssertions();

        $this->command = new CompleteCommand(['supported' => BashCompletionOutput::class]);
        $this->command->setApplication($this->application);
        $this->tester = new CommandTester($this->command);

        $this->execute(['--shell' => 'supported', '--current' => '1', '--input' => ['bin/console']]);

        // verify that the default set of shells is still supported
        $this->execute(['--shell' => 'bash', '--current' => '1', '--input' => ['bin/console']]);
    }

    #[DataProvider('provideInputAndCurrentOptionValues')]
    public function testInputAndCurrentOptionValidation(array $input, ?string $exceptionMessage)
    {
        if ($exceptionMessage) {
            $this->expectExceptionMessage($exceptionMessage);
        }

        $this->execute($input + ['--shell' => 'bash']);

        if (!$exceptionMessage) {
            $this->tester->assertCommandIsSuccessful();
        }
    }

    public static function provideInputAndCurrentOptionValues()
    {
        yield [[], 'The "--current" option must be set and it must be an integer'];
        yield [['--current' => 'a'], 'The "--current" option must be set and it must be an integer'];
        yield [['--current' => '1', '--input' => ['bin/console']], null];
        yield [['--current' => '2', '--input' => ['bin/console']], 'Current index is invalid, it must be the number of input tokens or one more.'];
        yield [['--current' => '1', '--input' => ['bin/console', 'cache:clear']], null];
        yield [['--current' => '2', '--input' => ['bin/console', 'cache:clear']], null];
    }

    #[DataProvider('provideCompleteCommandNameInputs')]
    public function testCompleteCommandName(array $input, array $suggestions)
    {
        $this->execute(['--current' => '1', '--input' => $input]);
        $this->assertEquals(implode("\n", $suggestions).\PHP_EOL, $this->tester->getDisplay());
    }

    public static function provideCompleteCommandNameInputs()
    {
        yield 'empty' => [['bin/console'], ['help', 'list', 'completion', 'hello', 'ahoy', 'h', 'ahah']];
        yield 'partial' => [['bin/console', 'he'], ['help', 'list', 'completion', 'hello', 'ahoy', 'h', 'ahah']];
        yield 'complete-shortcut-name' => [['bin/console', 'hell'], ['hello']];
        yield 'first alias prefix' => [['bin/console', 'aho'], ['ahoy']];
        yield 'second alias prefix' => [['bin/console', 'aha'], ['ahah']];
        yield 'full alias' => [['bin/console', 'ahah'], ['ahah']];
        yield 'short-alias-completes-to-name' => [['bin/console', 'h'], ['hello']];
        yield 'ambiguous-of-same-command-completes-to-first-match' => [['bin/console', 'ah'], ['ahoy']];
    }

    #[DataProvider('provideCompleteCommandInputDefinitionInputs')]
    public function testCompleteCommandInputDefinition(array $input, array $suggestions)
    {
        $this->execute(['--current' => '2', '--input' => $input]);
        $this->assertEquals(implode("\n", $suggestions).\PHP_EOL, $this->tester->getDisplay());
    }

    public static function provideCompleteCommandInputDefinitionInputs()
    {
        yield 'definition' => [['bin/console', 'hello', '-'], ['--help', '--silent', '--quiet', '--verbose', '--version', '--ansi', '--no-ansi', '--no-interaction', '--global-option']];
        yield 'custom' => [['bin/console', 'hello'], ['Fabien', 'Robin', 'Wouter']];
        yield 'definition-aliased' => [['bin/console', 'ahoy', '-'], ['--help', '--silent', '--quiet', '--verbose', '--version', '--ansi', '--no-ansi', '--no-interaction', '--global-option']];
        yield 'custom-aliased' => [['bin/console', 'ahoy'], ['Fabien', 'Robin', 'Wouter']];
        yield 'custom-aliased-input' => [['bin/console', 'ahoy', 'Fa'], ['Fabien', 'Robin', 'Wouter']];
        yield 'global-option-values' => [['bin/console', '--global-option'], ['foo', 'bar', 'baz']];
        yield 'global-option-with-command-values' => [['bin/console', 'ahoy', '--global-option'], ['foo', 'bar', 'baz']];
    }

    #[DataProvider('provideCompletePathsInputs')]
    public function testCompletePaths(string $shell, array $input, string $display)
    {
        $this->application->addCommand(new CompleteCommandTest_FileCommand());

        $this->execute(['--shell' => $shell, '--current' => (string) \count($input), '--input' => $input]);
        $this->assertSame($display, $this->tester->getDisplay(true));
    }

    public static function provideCompletePathsInputs()
    {
        yield 'bash-paths' => ['bash', ['bin/console', 'file'], ":paths\ndefault\n"];
        yield 'bash-directories' => ['bash', ['bin/console', 'file', '--dir'], ":directories\n\n"];
        yield 'zsh-paths' => ['zsh', ['bin/console', 'file'], ":paths\ndefault\tThe default file\n"];
        yield 'fish-paths' => ['fish', ['bin/console', 'file'], ":paths\ndefault\tThe default file"];
    }

    #[DataProvider('provideOldScriptVersions')]
    public function testOldScriptsGetNoPathSuggestion(array $version)
    {
        $this->application->addCommand(new CompleteCommandTest_FileCommand());

        $this->tester->execute(['--shell' => 'bash', '--current' => '2', '--input' => ['bin/console', 'file']] + $version);

        $this->tester->assertCommandIsSuccessful();
        $this->assertSame("default\n", $this->tester->getDisplay(true));
    }

    public static function provideOldScriptVersions()
    {
        yield 'api-version-1' => [['--api-version' => '1']];
        yield 'symfony-5.4-to-6.1' => [['--symfony' => '6.1']];
        yield 'no-version' => [[]];
    }

    public function testUnsupportedApiVersion()
    {
        $this->tester->execute(['--shell' => 'bash', '--current' => '1', '--input' => ['bin/console'], '--api-version' => '0.9']);

        $this->assertSame(126, $this->tester->getStatusCode());
        $this->assertStringContainsString('Completion script version is not supported ("0.9" given, ">=1" required).', $this->tester->getDisplay());
    }

    public function testFileExtensionsUseTheScriptVersion()
    {
        $this->application->addCommand(new CompleteCommandTest_FileCommand());

        foreach (['1' => '', '2' => ':paths', '3' => ':files:yaml|yml'] as $version => $header) {
            $this->execute(['--api-version' => (string) $version, '--current' => '3', '--input' => ['bin/console', 'file', '--yaml']]);
            $this->assertSame($header, trim($this->tester->getDisplay(true)));
        }
    }

    public function testMergeApplicationDefinitionKeepsNativeArguments()
    {
        $this->command->addArgument('native');

        foreach ([false, true, false, true] as $mergeArgs) {
            $this->command->mergeApplicationDefinition($mergeArgs);

            $this->assertSame($mergeArgs ? ['command', 'native'] : ['native'], array_keys($this->command->getDefinition()->getArguments()));
        }
    }

    public function testSetDefinitionClearsMergedDefinition()
    {
        foreach ([new InputDefinition([new InputOption('replacement')]), [new InputOption('replacement')]] as $definition) {
            $this->command->mergeApplicationDefinition();
            $this->command->setDefinition($definition);

            $this->assertSame($this->command->getNativeDefinition(), $this->command->getDefinition());
            $this->assertTrue($this->command->getDefinition()->hasOption('replacement'));
        }
    }

    public function testSetApplicationClearsMergedDefinition()
    {
        $this->command->mergeApplicationDefinition();
        $this->command->setApplication(null);

        $this->assertSame($this->command->getNativeDefinition(), $this->command->getDefinition());

        $application = new Application();
        $application->getDefinition()->addOption(new InputOption('other-global'));
        $this->command->setApplication($application);

        $this->assertSame($this->command->getNativeDefinition(), $this->command->getDefinition());

        $this->command->mergeApplicationDefinition();

        $this->assertTrue($this->command->getDefinition()->hasOption('other-global'));
        $this->assertFalse($this->command->getDefinition()->hasOption('global-option'));
    }

    public function testApplicationOptionConflictingWithOwnOption()
    {
        $options = $this->application->getDefinition()->getOptions();

        foreach ([
            [new InputOption('config', 'c', InputOption::VALUE_REQUIRED, '', null, ['foo', 'bar']), '-c'],
            [new InputOption('config', 'C|s', InputOption::VALUE_REQUIRED, '', null, ['foo', 'bar']), '-s'],
            [new InputOption('shell', null, InputOption::VALUE_REQUIRED, '', null, ['foo', 'bar']), '--shell'],
        ] as [$option, $optionToken]) {
            $this->application->getDefinition()->setOptions($options);
            $this->application->getDefinition()->addOption($option);

            $this->tester->execute(['-s' => 'bash', '-a' => '1', '-c' => '2', '-i' => ['bin/console', 'hello', $optionToken]], ['verbosity' => OutputInterface::VERBOSITY_DEBUG]);

            $this->assertEquals("foo\nbar".\PHP_EOL, $this->tester->getDisplay());
        }
    }

    private function execute(array $input)
    {
        // run in verbose mode to assert exceptions
        $this->tester->execute($input ? ($input + ['--shell' => 'bash', '--api-version' => CompleteCommand::COMPLETION_API_VERSION]) : $input, ['verbosity' => OutputInterface::VERBOSITY_DEBUG]);
    }
}

class CompleteCommandTest_HelloCommand extends Command
{
    public function configure(): void
    {
        $this->setName('hello')
             ->setAliases(['ahoy', 'h', 'ahah'])
             ->setDescription('Hello test command')
             ->addArgument('name', InputArgument::REQUIRED)
        ;
    }

    public function complete(CompletionInput $input, CompletionSuggestions $suggestions): void
    {
        if ($input->mustSuggestArgumentValuesFor('name')) {
            $suggestions->suggestValues(['Fabien', 'Robin', 'Wouter']);

            return;
        }

        parent::complete($input, $suggestions);
    }
}

class CompleteCommandTest_FileCommand extends Command
{
    public function configure(): void
    {
        $this->setName('file')
             ->addArgument('file')
             ->addOption('dir', null, InputOption::VALUE_REQUIRED)
             ->addOption('yaml', null, InputOption::VALUE_REQUIRED)
        ;
    }

    public function complete(CompletionInput $input, CompletionSuggestions $suggestions): void
    {
        if ($input->mustSuggestArgumentValuesFor('file')) {
            $suggestions->suggestPaths()->suggestValue(new Suggestion('default', 'The default file'));
        } elseif ($input->mustSuggestOptionValuesFor('dir')) {
            $suggestions->suggestDirectories();
        } elseif ($input->mustSuggestOptionValuesFor('yaml')) {
            $suggestions->suggestPaths('yaml', 'yml');
        }
    }
}
