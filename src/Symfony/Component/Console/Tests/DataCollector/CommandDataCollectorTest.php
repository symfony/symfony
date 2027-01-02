<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Console\Tests\DataCollector;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Command\TraceableCommand;
use Symfony\Component\Console\DataCollector\CommandDataCollector;
use Symfony\Component\Console\Debug\CliRequest;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;
use Symfony\Component\Console\Tests\Fixtures\ExecuteParentTestCommand;
use Symfony\Component\Console\Tests\Fixtures\InheritedExecuteTestCommand;
use Symfony\Component\Console\Tests\Fixtures\LoopExampleCommand;
use Symfony\Component\Console\Tests\Fixtures\TraitExecuteTestCommand;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Stopwatch\Stopwatch;

class CommandDataCollectorTest extends TestCase
{
    #[DataProvider('provideCommandsWithExecute')]
    public function testCommandIdentifiesTheExecuteMethod(Command $command, array $expected)
    {
        $application = new Application();
        $application->setAutoExit(false);
        $traceableCommand = new TraceableCommand($command, new Stopwatch());
        $application->addCommand($traceableCommand);
        $traceableCommand->run(new ArrayInput([]), new NullOutput());

        $collector = new CommandDataCollector();
        $collector->collect(new CliRequest($traceableCommand), new Response());

        self::assertSame($expected, $collector->getCommand());
    }

    public static function provideCommandsWithExecute(): iterable
    {
        $execute = new \ReflectionMethod(LoopExampleCommand::class, 'execute');

        yield 'execute' => [new LoopExampleCommand(), [
            'executor' => LoopExampleCommand::class.'::execute',
            'file' => $execute->getFileName(),
            'line' => $execute->getStartLine(),
        ]];

        $inherited = new \ReflectionClass(InheritedExecuteTestCommand::class);
        $execute = new \ReflectionMethod(ExecuteParentTestCommand::class, 'execute');

        yield 'execute of a parent class' => [new InheritedExecuteTestCommand(), [
            'class' => InheritedExecuteTestCommand::class,
            'method' => 'execute',
            'file' => $execute->getFileName(),
            'line' => $execute->getStartLine(),
            'method_class' => ExecuteParentTestCommand::class,
            'class_file' => $inherited->getFileName(),
            'class_line' => $inherited->getStartLine(),
        ]];

        $withTrait = new \ReflectionClass(TraitExecuteTestCommand::class);
        $execute = new \ReflectionMethod(TraitExecuteTestCommand::class, 'execute');

        yield 'execute of a trait' => [new TraitExecuteTestCommand(), [
            'class' => TraitExecuteTestCommand::class,
            'method' => 'execute',
            'file' => $execute->getFileName(),
            'line' => $execute->getStartLine(),
            'method_class' => TraitExecuteTestCommand::class,
            'class_file' => $withTrait->getFileName(),
            'class_line' => $withTrait->getStartLine(),
        ]];
    }
}
