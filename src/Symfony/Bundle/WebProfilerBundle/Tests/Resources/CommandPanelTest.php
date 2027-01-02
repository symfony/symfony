<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Bundle\WebProfilerBundle\Tests\Resources;

use PHPUnit\Framework\TestCase;
use Symfony\Bundle\WebProfilerBundle\Profiler\CodeExtension;
use Symfony\Bundle\WebProfilerBundle\Twig\WebProfilerExtension;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Command\TraceableCommand;
use Symfony\Component\Console\DataCollector\CommandDataCollector;
use Symfony\Component\Console\Debug\CliRequest;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;
use Symfony\Component\HttpKernel\DataCollector\RequestDataCollector;
use Symfony\Component\HttpKernel\Profiler\Profile;
use Symfony\Component\Stopwatch\Stopwatch;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;
use Twig\TwigFunction;

class CommandPanelTest extends TestCase
{
    protected function setUp(): void
    {
        if (!class_exists(CommandDataCollector::class)) {
            $this->markTestSkipped('The Console component is not installed.');
        }
    }

    public function testCommandMethodLinksToItsFile()
    {
        $heading = $this->renderHeading([
            'executor' => 'App\Command\FooCommand::execute',
            'file' => '/app/src/Command/FooCommand.php',
            'line' => 12,
        ]);

        $this->assertSame('<a href="ide:///app/src/Command/FooCommand.php:12"> <abbr title="App\Command\FooCommand">FooCommand</abbr>::execute() </a>', $heading);
    }

    public function testCommandClassAndMethodLinkToTheirOwnFilesWhenTheMethodIsInherited()
    {
        $heading = $this->renderHeading([
            'class' => 'App\Command\ChildCommand',
            'method' => 'execute',
            'file' => '/app/src/Command/ParentCommand.php',
            'line' => 12,
            'method_class' => 'App\Command\ParentCommand',
            'class_file' => '/app/src/Command/ChildCommand.php',
            'class_line' => 5,
        ]);

        $this->assertSame('<a href="ide:///app/src/Command/ChildCommand.php:5"><abbr title="App\Command\ChildCommand">ChildCommand</abbr></a>::<a href="ide:///app/src/Command/ParentCommand.php:12" title="App\Command\ParentCommand::execute()">execute() </a>', $heading);
    }

    private function renderHeading(array $command): string
    {
        $traceableCommand = new TraceableCommand(new Command('app:test')->setCode(static fn (): int => Command::SUCCESS), new Stopwatch());
        $application = new Application();
        $application->setAutoExit(false);
        $application->addCommand($traceableCommand);
        $traceableCommand->run(new ArrayInput([]), new NullOutput());

        $request = new CliRequest($traceableCommand);
        $commandCollector = new CommandDataCollector();
        $commandCollector->collect($request, $request->getResponse());
        $data = $commandCollector->__serialize();
        $data['data']['command'] = $command;
        $commandCollector->__unserialize($data);

        $requestCollector = new RequestDataCollector();
        $requestCollector->collect($request, $request->getResponse());
        $requestCollector->lateCollect();

        $profile = new Profile('token');
        $profile->addCollector($requestCollector);
        $profile->addCollector($commandCollector);
        $profile = unserialize(serialize($profile));

        $loader = new FilesystemLoader();
        $loader->addPath(\dirname(__DIR__, 2).'/Resources/views', 'WebProfiler');

        $twig = new Environment($loader, ['strict_variables' => true]);
        $twig->addExtension(new WebProfilerExtension());
        $twig->addExtension(new CodeExtension('ide://%f:%l', '', 'UTF-8'));
        $twig->addFunction(new TwigFunction('path', static fn () => ''));

        $panel = $twig->load('@WebProfiler/Collector/command.html.twig')->renderBlock('panel', ['collector' => $profile->getCollector('command'), 'profile' => $profile]);
        preg_match('~<h2>(.*?)</h2>~s', $panel, $heading);

        return trim(preg_replace('~\s+~', ' ', $heading[1]));
    }
}
