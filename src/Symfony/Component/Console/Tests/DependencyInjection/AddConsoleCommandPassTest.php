<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Console\Tests\DependencyInjection;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Command\LazyCommand;
use Symfony\Component\Console\Command\SignalableCommandInterface;
use Symfony\Component\Console\CommandChain;
use Symfony\Component\Console\CommandLoader\ContainerCommandLoader;
use Symfony\Component\Console\Completion\CompletionInput;
use Symfony\Component\Console\Completion\CompletionSuggestions;
use Symfony\Component\Console\Completion\Suggestion;
use Symfony\Component\Console\DependencyInjection\AddConsoleCommandPass;
use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Console\Tests\Fixtures\MethodBasedTestCommand;
use Symfony\Component\DependencyInjection\Argument\ServiceClosureArgument;
use Symfony\Component\DependencyInjection\ChildDefinition;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Dumper\PhpDumper;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\DependencyInjection\TypedReference;

class AddConsoleCommandPassTest extends TestCase
{
    #[DataProvider('visibilityProvider')]
    public function testProcess($public)
    {
        $container = new ContainerBuilder();
        $container->addCompilerPass(new AddConsoleCommandPass(), PassConfig::TYPE_BEFORE_REMOVING);
        $container->setParameter('my-command.class', 'Symfony\Component\Console\Tests\DependencyInjection\MyCommand');

        $id = 'my-command';
        $definition = new Definition('%my-command.class%');
        $definition->setPublic($public);
        $definition->addTag('console.command');
        $container->setDefinition($id, $definition);

        $container->compile();

        $alias = 'console.command.public_alias.my-command';

        if ($public) {
            $this->assertFalse($container->hasAlias($alias));
        } else {
            // The alias is replaced by a Definition by the ReplaceAliasByActualDefinitionPass
            // in case the original service is private
            $this->assertFalse($container->hasDefinition($id));
            $this->assertTrue($container->hasDefinition($alias));
        }

        $this->assertTrue($container->hasParameter('console.command.ids'));
        $this->assertSame([$public ? $id : $alias], $container->getParameter('console.command.ids'));
    }

    public function testProcessRegistersLazyCommands()
    {
        $container = new ContainerBuilder();
        $command = $container
            ->register('my-command', MyCommand::class)
            ->addTag('console.command', ['command' => 'my:command'])
            ->addTag('console.command', ['command' => 'my:alias'])
        ;

        (new AddConsoleCommandPass())->process($container);

        $commandLoader = $container->getDefinition('console.command_loader');
        $commandLocator = $container->getDefinition((string) $commandLoader->getArgument(0));

        $this->assertSame(ContainerCommandLoader::class, $commandLoader->getClass());
        $this->assertSame(['my:command' => 'my-command', 'my:alias' => 'my-command'], $commandLoader->getArgument(1));
        $this->assertEquals([['my-command' => new ServiceClosureArgument(new TypedReference('my-command', MyCommand::class))]], $commandLocator->getArguments());
        $this->assertSame([], $container->getParameter('console.command.ids'));
        $this->assertSame([['setName', ['my:command']], ['setAliases', [['my:alias']]]], $command->getMethodCalls());
    }

    public function testProcessFallsBackToDefaultName()
    {
        $container = new ContainerBuilder();
        $container
            ->register('with-default-name', NamedCommand::class)
            ->addTag('console.command')
        ;

        $pass = new AddConsoleCommandPass();
        $pass->process($container);

        $commandLoader = $container->getDefinition('console.command_loader');
        $commandLocator = $container->getDefinition((string) $commandLoader->getArgument(0));

        $this->assertSame(ContainerCommandLoader::class, $commandLoader->getClass());
        $this->assertSame(['default' => 'with-default-name'], $commandLoader->getArgument(1));
        $this->assertEquals([['with-default-name' => new ServiceClosureArgument(new TypedReference('with-default-name', NamedCommand::class))]], $commandLocator->getArguments());
        $this->assertSame([], $container->getParameter('console.command.ids'));

        $container = new ContainerBuilder();
        $container
            ->register('with-default-name', NamedCommand::class)
            ->addTag('console.command', ['command' => 'new-name'])
        ;

        $pass->process($container);

        $this->assertSame(['new-name' => 'with-default-name'], $container->getDefinition('console.command_loader')->getArgument(1));
    }

    public static function visibilityProvider()
    {
        return [
            [true],
            [false],
        ];
    }

    public function testProcessFallsBackToDefaultDescription()
    {
        $container = new ContainerBuilder();
        $container
            ->register('with-defaults', DescribedCommand::class)
            ->addTag('console.command')
        ;

        $pass = new AddConsoleCommandPass();
        $pass->process($container);

        $commandLoader = $container->getDefinition('console.command_loader');
        $commandLocator = $container->getDefinition((string) $commandLoader->getArgument(0));

        $this->assertSame(ContainerCommandLoader::class, $commandLoader->getClass());
        $this->assertSame(['cmdname' => 'with-defaults', 'cmdalias' => 'with-defaults'], $commandLoader->getArgument(1));
        $this->assertEquals([['with-defaults' => new ServiceClosureArgument(new Reference('.with-defaults.lazy'))]], $commandLocator->getArguments());
        $this->assertSame([], $container->getParameter('console.command.ids'));

        $initCounter = DescribedCommand::$initCounter;
        $command = $container->get('console.command_loader')->get('cmdname');

        $this->assertInstanceOf(LazyCommand::class, $command);
        $this->assertSame(['cmdalias'], $command->getAliases());
        $this->assertSame('Just testing', $command->getDescription());
        $this->assertTrue($command->isHidden());
        $this->assertTrue($command->isEnabled());
        $this->assertSame($initCounter, DescribedCommand::$initCounter);

        $this->assertSame('', $command->getHelp());
        $this->assertSame(1 + $initCounter, DescribedCommand::$initCounter);
    }

    public function testEscapesDefaultFromPhp()
    {
        $container = new ContainerBuilder();
        $container
            ->register('to-escape', EscapedDefaultsFromPhpCommand::class)
            ->addTag('console.command')
        ;

        $pass = new AddConsoleCommandPass();
        $pass->process($container);

        $commandLoader = $container->getDefinition('console.command_loader');
        $commandLocator = $container->getDefinition((string) $commandLoader->getArgument(0));

        $this->assertSame(ContainerCommandLoader::class, $commandLoader->getClass());
        $this->assertSame(['%%cmd%%' => 'to-escape', '%%cmdalias%%' => 'to-escape'], $commandLoader->getArgument(1));
        $this->assertEquals([['to-escape' => new ServiceClosureArgument(new Reference('.to-escape.lazy'))]], $commandLocator->getArguments());
        $this->assertSame([], $container->getParameter('console.command.ids'));

        $command = $container->get('console.command_loader')->get('%%cmd%%');

        $this->assertInstanceOf(LazyCommand::class, $command);
        $this->assertSame('%cmd%', $command->getName());
        $this->assertSame(['%cmdalias%'], $command->getAliases());
        $this->assertSame('Creates a 80% discount', $command->getDescription());
        $this->assertSame('The %command.name% help content.', $command->getHelp());
    }

    public function testProcessThrowAnExceptionIfTheServiceIsAbstract()
    {
        $container = new ContainerBuilder();
        $container->setResourceTracking(false);
        $container->addCompilerPass(new AddConsoleCommandPass(), PassConfig::TYPE_BEFORE_REMOVING);

        $definition = new Definition('Symfony\Component\Console\Tests\DependencyInjection\MyCommand');
        $definition->addTag('console.command');
        $definition->setAbstract(true);
        $container->setDefinition('my-command', $definition);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('The service "my-command" tagged "console.command" must not be abstract.');

        $container->compile();
    }

    public function testProcessThrowAnExceptionIfTheServiceIsNotASubclassOfCommand()
    {
        $container = new ContainerBuilder();
        $container->setResourceTracking(false);
        $container->addCompilerPass(new AddConsoleCommandPass(), PassConfig::TYPE_BEFORE_REMOVING);

        $definition = new Definition('SplObjectStorage');
        $definition->addTag('console.command');
        $container->setDefinition('my-command', $definition);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('The service "my-command" tagged "console.command" must either be a subclass of "Symfony\Component\Console\Command\Command", have an "__invoke()" method, or declare method-level commands.');

        $container->compile();
    }

    public function testProcessPrivateServicesWithSameCommand()
    {
        $container = new ContainerBuilder();
        $className = 'Symfony\Component\Console\Tests\DependencyInjection\MyCommand';

        $definition1 = new Definition($className);
        $definition1->addTag('console.command');

        $definition2 = new Definition($className);
        $definition2->addTag('console.command');

        $container->setDefinition('my-command1', $definition1);
        $container->setDefinition('my-command2', $definition2);

        (new AddConsoleCommandPass())->process($container);

        $aliasPrefix = 'console.command.public_alias.';
        $this->assertTrue($container->hasAlias($aliasPrefix.'my-command1'));
        $this->assertTrue($container->hasAlias($aliasPrefix.'my-command2'));
    }

    public function testProcessMultiCommandSameClass()
    {
        $container = new ContainerBuilder();

        $definition = new Definition(MethodBasedTestCommand::class);
        $definition->addTag('console.command');
        $definition->addTag('console.command', ['method' => 'cmd1']);
        $definition->addTag('console.command', ['method' => 'cmd2']);

        $container->setDefinition(MethodBasedTestCommand::class, $definition);

        new AddConsoleCommandPass()->process($container);
        $container->compile();

        /** @var ContainerCommandLoader $loader */
        $loader = $container->get('console.command_loader');

        $this->assertSame(['app:cmd0', 'app:cmd0:cmd1', 'app:cmd0:cmd2'], $loader->getNames());

        $commandTester = new CommandTester($loader->get('app:cmd0'));
        $this->assertSame(Command::SUCCESS, $commandTester->execute([]));
        $this->assertSame('cmd0', $commandTester->getDisplay());

        $commandTester = new CommandTester($loader->get('app:cmd0:cmd1'));
        $this->assertSame(Command::SUCCESS, $commandTester->execute([]));
        $this->assertSame('cmd1', $commandTester->getDisplay());

        $commandTester = new CommandTester($loader->get('app:cmd0:cmd2'));
        $this->assertSame(Command::SUCCESS, $commandTester->execute([]));
        $this->assertSame('cmd2', $commandTester->getDisplay());
    }

    public function testProcessPrefixesMethodCommandsWithTheClassLevelName()
    {
        $container = new ContainerBuilder();

        $definition = new Definition(GroupedCommands::class);
        $definition->addTag('console.command');
        $definition->addTag('console.command', ['method' => 'one']);
        $definition->addTag('console.command', ['method' => 'two']);
        $definition->addTag('console.command', ['method' => 'three', 'command' => 'tagged|t']);
        $container->setDefinition(GroupedCommands::class, $definition);

        new AddConsoleCommandPass()->process($container);
        $container->compile();

        /** @var ContainerCommandLoader $loader */
        $loader = $container->get('console.command_loader');

        $this->assertSame(['group:one', 'group:1', 'group:sub:two', 'group:tagged', 'group:t', 'group'], $loader->getNames());
        $this->assertTrue($container->has(GroupedCommands::class.'.command'), 'A class-level attribute without __invoke() registers the group command.');
        $this->assertTrue($loader->get('group:one')->isHidden());
        $this->assertSame(['group:1'], $loader->get('group:one')->getAliases());
        $this->assertSame('Sub two', $loader->get('group:sub:two')->getDescription());

        $group = $loader->get('group');
        $this->assertSame('A group without code of its own', $group->getDescription());
        $option = $group->getDefinition()->getOption('context');
        $this->assertSame('c', $option->getShortcut());
        $this->assertTrue($option->isValueRequired());
        $this->assertSame('default', $option->getDefault());
        $suggestions = new CompletionSuggestions();
        $option->complete(CompletionInput::fromTokens([], 0), $suggestions);
        $this->assertSame(['a', 'b'], array_map(static fn (Suggestion $s): string => $s->getValue(), $suggestions->getValueSuggestions()));
        $this->assertSame('B', $suggestions->getValueSuggestions()[1]->getDescription());
        $this->assertStringContainsString("'context'", new PhpDumper($container)->dump(), 'The listed options are dumped as scalars.');
    }

    public function testProcessedGroupRunsAsACommandTree()
    {
        $container = new ContainerBuilder();

        $definition = new Definition(DockerCommands::class);
        $definition->addTag('console.command');
        $definition->addTag('console.command', ['method' => 'up']);
        $container->setDefinition(DockerCommands::class, $definition);

        new AddConsoleCommandPass()->process($container);
        $container->compile();

        $application = new Application();
        $application->setAutoExit(false);
        $application->setCommandLoader($container->get('console.command_loader'));

        $output = new BufferedOutput();
        $this->assertSame(0, $application->run(new ArgvInput(['cli.php', 'docker', '-c', 'prod', 'compose', 'up']), $output));
        $this->assertSame('prod', $output->fetch());

        $this->assertSame(1, $application->run(new ArgvInput(['cli.php', 'docker']), $output));
        $this->assertStringContainsString('docker:compose:up', $output->fetch());
    }

    #[DataProvider('groupRegistrationOrderProvider')]
    public function testACommandRegisteredUnderTheGroupNameKeepsIt(bool $groupFirst)
    {
        $container = new ContainerBuilder();

        $group = new Definition(GroupedCommands::class);
        $group->addTag('console.command');
        $group->addTag('console.command', ['method' => 'one']);

        $explicit = new Definition(ExplicitGroupCommand::class);
        $explicit->addTag('console.command');

        foreach ($groupFirst ? ['group_service' => $group, 'explicit_service' => $explicit] : ['explicit_service' => $explicit, 'group_service' => $group] as $id => $definition) {
            $container->setDefinition($id, $definition);
        }

        new AddConsoleCommandPass()->process($container);
        $container->compile();

        /** @var ContainerCommandLoader $loader */
        $loader = $container->get('console.command_loader');

        $this->assertSame('An explicit command', $loader->get('group')->getDescription());
        $this->assertTrue($loader->has('group:one'));
    }

    public static function groupRegistrationOrderProvider(): iterable
    {
        yield 'group first' => [true];
        yield 'explicit first' => [false];
    }

    public function testProcessHidesTheMethodCommandsOfAHiddenClassLevelName()
    {
        $container = new ContainerBuilder();

        $definition = new Definition(HiddenGroupCommands::class);
        $definition->addTag('console.command');
        $definition->addTag('console.command', ['method' => 'one']);
        $definition->addTag('console.command', ['method' => 'two']);
        $container->setDefinition(HiddenGroupCommands::class, $definition);

        new AddConsoleCommandPass()->process($container);
        $container->compile();

        /** @var ContainerCommandLoader $loader */
        $loader = $container->get('console.command_loader');

        $this->assertSame(['hidden-group:one', 'hidden-group:two', 'hidden-group'], $loader->getNames());
        $this->assertTrue($loader->get('hidden-group')->isHidden());
        $this->assertTrue($loader->get('hidden-group:one')->isHidden());
        $this->assertTrue($loader->get('hidden-group:two')->isHidden());
    }

    public function testProcessRejectsTheAttributeOnBothTheClassAndItsInvokeMethod()
    {
        $container = new ContainerBuilder();

        $definition = new Definition(AttributeOnBothCommand::class);
        $definition->addTag('console.command');
        $definition->addTag('console.command', ['method' => '__invoke']);
        $container->setDefinition(AttributeOnBothCommand::class, $definition);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('The "Symfony\Component\Console\Tests\DependencyInjection\AttributeOnBothCommand" class and its "__invoke()" method cannot both have the "Symfony\Component\Console\Attribute\AsCommand" attribute.');

        new AddConsoleCommandPass()->process($container);
    }

    public function testProcessRejectsAMethodCommandRepeatingTheClassLevelName()
    {
        $container = new ContainerBuilder();

        $definition = new Definition(RepeatedPrefixCommands::class);
        $definition->addTag('console.command');
        $definition->addTag('console.command', ['method' => 'one']);
        $container->setDefinition(RepeatedPrefixCommands::class, $definition);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('The name "group:one" of the command "Symfony\Component\Console\Tests\DependencyInjection\RepeatedPrefixCommands::one()" repeats the class-level name "group": method-level names are relative to it, use "one" instead.');

        new AddConsoleCommandPass()->process($container);
    }

    public function testProcessOnChildDefinitionWithClass()
    {
        $container = new ContainerBuilder();
        $container->addCompilerPass(new AddConsoleCommandPass(), PassConfig::TYPE_BEFORE_REMOVING);
        $className = 'Symfony\Component\Console\Tests\DependencyInjection\MyCommand';

        $parentId = 'my-parent-command';
        $childId = 'my-child-command';

        $parentDefinition = new Definition(/* no class */);
        $parentDefinition->setAbstract(true);

        $childDefinition = new ChildDefinition($parentId);
        $childDefinition->addTag('console.command')->setPublic(true);
        $childDefinition->setClass($className);

        $container->setDefinition($parentId, $parentDefinition);
        $container->setDefinition($childId, $childDefinition);

        $container->compile();
        $command = $container->get($childId);

        $this->assertInstanceOf($className, $command);
    }

    public function testProcessOnChildDefinitionWithParentClass()
    {
        $container = new ContainerBuilder();
        $container->addCompilerPass(new AddConsoleCommandPass(), PassConfig::TYPE_BEFORE_REMOVING);
        $className = 'Symfony\Component\Console\Tests\DependencyInjection\MyCommand';

        $parentId = 'my-parent-command';
        $childId = 'my-child-command';

        $parentDefinition = new Definition($className);
        $parentDefinition->setAbstract(true);

        $childDefinition = new ChildDefinition($parentId);
        $childDefinition->addTag('console.command')->setPublic(true);

        $container->setDefinition($parentId, $parentDefinition);
        $container->setDefinition($childId, $childDefinition);

        $container->compile();
        $command = $container->get($childId);

        $this->assertInstanceOf($className, $command);
    }

    public function testProcessOnChildDefinitionWithoutClass()
    {
        $container = new ContainerBuilder();
        $container->addCompilerPass(new AddConsoleCommandPass(), PassConfig::TYPE_BEFORE_REMOVING);

        $parentId = 'my-parent-command';
        $childId = 'my-child-command';

        $parentDefinition = new Definition();
        $parentDefinition->setAbstract(true);

        $childDefinition = new ChildDefinition($parentId);
        $childDefinition->addTag('console.command')->setPublic(true);

        $container->setDefinition($parentId, $parentDefinition);
        $container->setDefinition($childId, $childDefinition);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('The definition for "my-child-command" has no class.');

        $container->compile();
    }

    public function testProcessInvokableCommand()
    {
        $container = new ContainerBuilder();
        $container->addCompilerPass(new AddConsoleCommandPass(), PassConfig::TYPE_BEFORE_REMOVING);

        $definition = new Definition(InvokableCommand::class);
        $definition->addTag('console.command', [
            'command' => 'invokable',
            'description' => 'The command description',
            'usages' => ['usage1', 'usage2'],
            'help' => 'The %command.name% command help content.',
        ]);
        $container->setDefinition('invokable_command', $definition);

        $container->compile();
        $command = $container->get('console.command_loader')->get('invokable');

        self::assertTrue($container->has('invokable_command.command'));
        self::assertSame('The command description', $command->getDescription());
        self::assertSame('The %command.name% command help content.', $command->getHelp());
        self::assertCount(2, $command->getUsages());
        $this->assertStringContainsString('usage1', $command->getUsages()[0]);
    }

    public function testProcessInvokableCommandReadsHelpAndUsagesFromItsAttribute()
    {
        $container = new ContainerBuilder();
        $container->addCompilerPass(new AddConsoleCommandPass(), PassConfig::TYPE_BEFORE_REMOVING);
        $container->register('invokable_command', InvokableCommandWithUsages::class)
            ->addTag('console.command', ['command' => 'invokable-usages', 'description' => 'Just testing']);

        $container->compile();
        $command = $container->get('console.command_loader')->get('invokable-usages');

        self::assertSame('The %command.name% help content.', $command->getHelp());
        self::assertSame(['invokable-usages usage1', 'invokable-usages usage2'], $command->getUsages());
    }

    public function testProcessCommandSubclassAddsTheUsagesOfItsAttributeOnce()
    {
        $container = new ContainerBuilder();
        $container->addCompilerPass(new AddConsoleCommandPass(), PassConfig::TYPE_BEFORE_REMOVING);
        $container->register('command_with_usages', CommandWithUsages::class)
            ->addTag('console.command', ['command' => 'with-usages', 'description' => 'Just testing']);

        $container->compile();
        $command = $container->get('console.command_loader')->get('with-usages');

        self::assertSame(['with-usages usage1'], $command->getUsages());
    }

    public function testProcessCommandWithDescriptionWithpercentageSigns()
    {
        $container = new ContainerBuilder();
        $container
            ->register(
                'description_with_percentage_signs_command',
                DescriptionWithPercentageSignsCommand::class,
            )
            ->addTag('console.command')
        ;
        $pass = new AddConsoleCommandPass();
        $pass->process($container);

        $command = $container->get('console.command_loader')->get('description-percentage-signs');

        self::assertTrue($container->has('description_with_percentage_signs_command.command'));
        self::assertSame('Just testing %percentage-signs%', $command->getDescription());
    }

    public function testProcessInvokableSignalableCommand()
    {
        $container = new ContainerBuilder();
        $container->addCompilerPass(new AddConsoleCommandPass(), PassConfig::TYPE_BEFORE_REMOVING);

        $definition = new Definition(InvokableSignalableCommand::class);
        $definition->addTag('console.command', [
            'command' => 'invokable-signalable',
            'description' => 'The command description',
            'help' => 'The %command.name% command help content.',
        ]);
        $container->setDefinition('invokable_signalable_command', $definition);

        $container->compile();
        $command = $container->get('console.command_loader')->get('invokable-signalable');

        self::assertTrue($container->has('invokable_signalable_command.command'));
        self::assertSame('The command description', $command->getDescription());
        self::assertSame('The %command.name% command help content.', $command->getHelp());
        self::assertSame([15], $command->getCommand()->getSubscribedSignals());
    }
}

class MyCommand extends Command
{
}

#[AsCommand(name: 'default')]
class NamedCommand extends Command
{
}

#[AsCommand(name: '%cmd%|%cmdalias%', description: 'Creates a 80% discount', help: 'The %command.name% help content.')]
class EscapedDefaultsFromPhpCommand extends Command
{
}

#[AsCommand(name: '|cmdname|cmdalias', description: 'Just testing')]
class DescribedCommand extends Command
{
    public static int $initCounter = 0;

    public function __construct()
    {
        ++self::$initCounter;

        parent::__construct();
    }
}

#[AsCommand(name: 'invokable', description: 'Just testing', help: 'The %command.name% help content.')]
class InvokableCommand
{
    public function __invoke(): void
    {
    }
}

#[AsCommand(name: 'with-usages', description: 'Just testing', usages: ['usage1'])]
class CommandWithUsages extends Command
{
}

#[AsCommand(name: 'invokable-usages', description: 'Just testing', help: 'The %command.name% help content.', usages: ['usage1', 'usage2'])]
class InvokableCommandWithUsages
{
    public function __invoke(): void
    {
    }
}

#[AsCommand(name: 'description-percentage-signs', description: 'Just testing %percentage-signs%')]
class DescriptionWithPercentageSignsCommand
{
    public function __invoke(): void
    {
    }
}

#[AsCommand(name: 'group', description: 'A group without code of its own', options: [new InputOption('context', 'c', InputOption::VALUE_REQUIRED, 'The context', 'default', ['a', new Suggestion('b', 'B')])])]
class GroupedCommands
{
    #[AsCommand(name: 'one', aliases: ['1'], hidden: true)]
    public function one(): int
    {
        return Command::SUCCESS;
    }

    #[AsCommand(name: 'sub:two', description: 'Sub two')]
    public function two(): int
    {
        return Command::SUCCESS;
    }

    public function three(): int
    {
        return Command::SUCCESS;
    }
}

#[AsCommand(name: 'docker', description: 'Manage containers', options: [new InputOption('context', 'c', InputOption::VALUE_REQUIRED)])]
class DockerCommands
{
    #[AsCommand(name: 'compose:up')]
    public function up(CommandChain $chain, OutputInterface $output): int
    {
        $output->write($chain->getInput('docker')->getOption('context'));

        return Command::SUCCESS;
    }
}

#[AsCommand(name: 'group', description: 'An explicit command')]
class ExplicitGroupCommand extends Command
{
}

#[AsCommand(name: 'hidden-group', hidden: true)]
class HiddenGroupCommands
{
    #[AsCommand(name: 'one')]
    public function one(): int
    {
        return Command::SUCCESS;
    }

    #[AsCommand(name: 'two', hidden: true)]
    public function two(): int
    {
        return Command::SUCCESS;
    }
}

#[AsCommand(name: 'both')]
class AttributeOnBothCommand
{
    #[AsCommand(name: 'both-invoke')]
    public function __invoke(): int
    {
        return Command::SUCCESS;
    }
}

#[AsCommand(name: 'group')]
class RepeatedPrefixCommands
{
    #[AsCommand(name: 'group:one')]
    public function one(): int
    {
        return Command::SUCCESS;
    }
}

#[AsCommand(name: 'invokable-signalable', description: 'Just testing', help: 'The %command.name% help content.')]
class InvokableSignalableCommand implements SignalableCommandInterface
{
    public function __invoke(): void
    {
    }

    public function getSubscribedSignals(): array
    {
        return [15];
    }

    public function handleSignal(int $signal, false|int $previousExitCode = 0): int|false
    {
        return false;
    }
}
