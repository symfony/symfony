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
use Symfony\Component\Console\Command\TraceableCommand;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\NullOutput;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Console\Tests\Fixtures\InheritedMethodBasedTestCommand;
use Symfony\Component\Console\Tests\Fixtures\InvokableTestCommand;
use Symfony\Component\Console\Tests\Fixtures\InvokableWithAskCommand;
use Symfony\Component\Console\Tests\Fixtures\LoopExampleCommand;
use Symfony\Component\Console\Tests\Fixtures\MethodBasedParentTestCommand;
use Symfony\Component\Console\Tests\Fixtures\MethodBasedTestCommand;
use Symfony\Component\Stopwatch\Stopwatch;

class TraceableCommandTest extends TestCase
{
    private Application $application;

    protected function setUp(): void
    {
        $this->application = new Application();
        $this->application->addCommand(new LoopExampleCommand());
        $this->application->addCommand(new InvokableTestCommand());
    }

    public function testRunIsOverriddenWithoutProfile()
    {
        $command = $this->application->find('app:loop:example');
        $commandTester = new CommandTester($command);
        $commandTester->execute([]);
        $commandTester->assertCommandIsSuccessful();

        $output = $commandTester->getDisplay();
        $this->assertLoopOutputCorrectness($output);
    }

    public function testRunIsNotOverriddenWithProfile()
    {
        // Simulate the bug environment by wrapping
        // our command in TraceableCommand, which is what Symfony does
        // when you use the --profile option.
        $command = new LoopExampleCommand();
        $traceableCommand = new TraceableCommand($command, new Stopwatch());

        $this->application->addCommand($traceableCommand);

        $commandTester = new CommandTester($traceableCommand);
        $commandTester->execute([]);
        $commandTester->assertCommandIsSuccessful();

        $output = $commandTester->getDisplay();
        $this->assertLoopOutputCorrectness($output);
    }

    public function testRunOnInvokableCommand()
    {
        $command = $this->application->find('invokable:test');
        $traceableCommand = new TraceableCommand($command, new Stopwatch());

        $commandTester = new CommandTester($traceableCommand);
        $commandTester->execute([]);
        $commandTester->assertCommandIsSuccessful();
    }

    public function testRunOnInvokableCommandWithAskAttribute()
    {
        $this->application->addCommand(new InvokableWithAskCommand());
        $command = $this->application->find('invokable:ask');
        $traceableCommand = new TraceableCommand($command, new Stopwatch());

        $commandTester = new CommandTester($traceableCommand);
        $commandTester->setInputs(['World']);
        $commandTester->execute([], ['interactive' => true]);
        $commandTester->assertCommandIsSuccessful();

        self::assertStringContainsString('What is your name?', $commandTester->getDisplay());
        self::assertStringContainsString('Hello World', $commandTester->getDisplay());
    }

    #[DataProvider('provideCodeWithoutClassScope')]
    public function testRunOnCodeWithoutClassScope(callable $code)
    {
        $command = new Command('app:no-scope');
        $command->setCode($code);
        $traceableCommand = new TraceableCommand($command, new Stopwatch());

        $commandTester = new CommandTester($traceableCommand);
        $commandTester->execute([]);
        $commandTester->assertCommandIsSuccessful();

        self::assertSame(\Closure::class, $traceableCommand->invokableCommandInfo['class']);
    }

    public static function provideCodeWithoutClassScope(): iterable
    {
        yield 'static closure' => [\Closure::bind(static fn (): int => Command::SUCCESS, null, null)];
        yield 'function name' => [__NAMESPACE__.'\traceableCommandCode'];
    }

    #[DataProvider('provideInvokableCode')]
    public function testInvokableCommandInfoIdentifiesTheCommandCode(callable $code, array $expected)
    {
        $command = new Command('app:test');
        $command->setCode($code);
        $traceableCommand = new TraceableCommand($command, new Stopwatch());

        self::assertSame($expected, $traceableCommand->invokableCommandInfo);
    }

    public static function provideInvokableCode(): iterable
    {
        $method = new \ReflectionMethod(MethodBasedTestCommand::class, 'cmd1');
        $invoke = new \ReflectionMethod(MethodBasedTestCommand::class, '__invoke');

        yield 'method' => [new MethodBasedTestCommand()->cmd1(...), [
            'executor' => MethodBasedTestCommand::class.'::cmd1',
            'file' => $method->getFileName(),
            'line' => $method->getStartLine(),
        ]];
        yield '__invoke' => [new MethodBasedTestCommand()(...), [
            'class' => MethodBasedTestCommand::class,
            'file' => $invoke->getFileName(),
            'line' => $invoke->getStartLine(),
        ]];

        $inherited = new \ReflectionClass(InheritedMethodBasedTestCommand::class);
        $parentMethod = new \ReflectionMethod(InheritedMethodBasedTestCommand::class, 'parentCmd');
        $traitMethod = new \ReflectionMethod(InheritedMethodBasedTestCommand::class, 'traitCmd');

        yield 'method of a parent class' => [new InheritedMethodBasedTestCommand()->cmd1(...), [
            'class' => InheritedMethodBasedTestCommand::class,
            'method' => 'cmd1',
            'file' => $method->getFileName(),
            'line' => $method->getStartLine(),
            'method_class' => MethodBasedTestCommand::class,
            'class_file' => $inherited->getFileName(),
            'class_line' => $inherited->getStartLine(),
        ]];
        yield '__invoke of a parent class' => [new InheritedMethodBasedTestCommand()(...), [
            'class' => InheritedMethodBasedTestCommand::class,
            'method' => '__invoke',
            'file' => $invoke->getFileName(),
            'line' => $invoke->getStartLine(),
            'method_class' => MethodBasedTestCommand::class,
            'class_file' => $inherited->getFileName(),
            'class_line' => $inherited->getStartLine(),
        ]];
        yield 'method of a parent class in the same file' => [new InheritedMethodBasedTestCommand()->parentCmd(...), [
            'class' => InheritedMethodBasedTestCommand::class,
            'method' => 'parentCmd',
            'file' => $inherited->getFileName(),
            'line' => $parentMethod->getStartLine(),
            'method_class' => MethodBasedParentTestCommand::class,
            'class_file' => $inherited->getFileName(),
            'class_line' => $inherited->getStartLine(),
        ]];
        yield 'method of a trait' => [new InheritedMethodBasedTestCommand()->traitCmd(...), [
            'class' => InheritedMethodBasedTestCommand::class,
            'method' => 'traitCmd',
            'file' => $traitMethod->getFileName(),
            'line' => $traitMethod->getStartLine(),
            'method_class' => InheritedMethodBasedTestCommand::class,
            'class_file' => $inherited->getFileName(),
            'class_line' => $inherited->getStartLine(),
        ]];
        yield 'closure' => [static fn (): int => Command::SUCCESS, [
            'class' => self::class,
            'file' => __FILE__,
            'line' => __LINE__ - 3,
        ]];
    }

    public function testArgumentsCaptureValueSetDuringInteract()
    {
        $this->application->addCommand(new InvokableWithAskCommand());
        $command = $this->application->find('invokable:ask');
        $traceableCommand = new TraceableCommand($command, new Stopwatch());

        $commandTester = new CommandTester($traceableCommand);
        $commandTester->setInputs(['Robin']);
        $commandTester->execute([], ['interactive' => true]);
        $commandTester->assertCommandIsSuccessful();

        self::assertSame('Robin', $traceableCommand->arguments['name']);
        self::assertTrue($traceableCommand->isInteractive);
        self::assertSame(['name' => 'Robin'], $traceableCommand->interactiveInputs);
    }

    public function testDurationsDontContainThePreviousCalls()
    {
        $command = new class('foo') extends Command {
            public function getSubscribedSignals(): array
            {
                return [2, 15];
            }

            public function handleSignal(int $signal, int|false $previousExitCode = 0): int|false
            {
                usleep(2000);

                return false;
            }

            protected function execute(InputInterface $input, OutputInterface $output): int
            {
                usleep(2000);

                return self::SUCCESS;
            }
        };
        $stopwatch = new Stopwatch();
        $traceableCommand = new TraceableCommand($command, $stopwatch);

        foreach ([2, 15, 2] as $signal) {
            $traceableCommand->handleSignal($signal);
        }

        $this->assertSame($stopwatch->getEvent('foo.handle_signal')->getDuration(), array_sum(array_column($traceableCommand->handledSignals, 'duration')));

        $traceableCommand->run(new ArrayInput([]), new NullOutput());
        $traceableCommand->run(new ArrayInput([]), new NullOutput());

        $this->assertSame($stopwatch->getEvent('foo')->getPeriods()[1]->getDuration().' ms', $traceableCommand->duration);
    }

    public function assertLoopOutputCorrectness(string $output)
    {
        $completeChar = '\\' !== \DIRECTORY_SEPARATOR ? '▓' : '=';
        self::assertMatchesRegularExpression('~3/3\s+\['.$completeChar.'+]\s+100%~u', $output);
        self::assertStringContainsString('Loop finished.', $output);
        self::assertEquals(3, substr_count($output, 'Hello world'));
    }
}

function traceableCommandCode(): int
{
    return Command::SUCCESS;
}
