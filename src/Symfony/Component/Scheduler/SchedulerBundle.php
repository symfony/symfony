<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Scheduler;

use Symfony\Component\Config\Definition\Configurator\DefinitionConfigurator;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\ConsoleBundle;
use Symfony\Component\DependencyInjection\ChildDefinition;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Exception\LogicException;
use Symfony\Component\DependencyInjection\Kernel\AbstractBundle;
use Symfony\Component\DependencyInjection\Kernel\RequiredBundle;
use Symfony\Component\DependencyInjection\Kernel\ServicesBundle;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\Scheduler\Attribute\AsCronTask;
use Symfony\Component\Scheduler\Attribute\AsOneTimeTask;
use Symfony\Component\Scheduler\Attribute\AsPeriodicTask;
use Symfony\Component\Scheduler\Attribute\AsSchedule;
use Symfony\Component\Scheduler\DependencyInjection\AddScheduleMessengerPass;
use Symfony\Component\Serializer\Normalizer\DenormalizerInterface;

/**
 * Provides the scheduler services.
 */
#[RequiredBundle(ServicesBundle::class)]
#[RequiredBundle(ConsoleBundle::class, ignoreOnInvalid: true)]
class SchedulerBundle extends AbstractBundle
{
    public function getPath(): string
    {
        return $this->path ??= __DIR__;
    }

    public function build(ContainerBuilder $container): void
    {
        // before MessengerPass, which collects the "messenger.receiver" and "messenger.message_handler" tags
        $container->addCompilerPass(new AddScheduleMessengerPass(), PassConfig::TYPE_BEFORE_OPTIMIZATION, 8);
    }

    public function configure(DefinitionConfigurator $definition): void
    {
        $definition->rootNode()
            ->canBeDisabled()
            ->children()
                ->booleanNode('use_messenger_routing')
                    ->resolvesAtCompileTime()
                    ->defaultNull()
                    ->info('Whether scheduled messages are routed to the Messenger senders configured for their class, as any other dispatched message is. A class with no sender configured still runs in the scheduler worker, and a "transports" option set on a task still wins.')
                ->end()
                ->arrayNode('schedules')
                    ->info('Options of the schedules, keyed by schedule name, whether their tasks are declared with attributes or returned by a schedule provider.')
                    ->normalizeKeys(false)
                    ->useAttributeAsKey('name')
                    ->arrayPrototype()
                        ->children()
                            ->booleanNode('stateful')
                                ->resolvesAtCompileTime()
                                ->info('Whether the schedule keeps its state in the "cache.scheduler" pool and, when locks are enabled, runs in only one worker at a time.')
                                ->defaultFalse()
                            ->end()
                            ->scalarNode('cache_pool')
                                ->resolvesAtCompileTime()
                                ->info('The cache pool that stores the state of the schedule, so that a restarted worker resumes where the previous one stopped.')
                                ->defaultNull()
                            ->end()
                            ->scalarNode('lock_factory')
                                ->resolvesAtCompileTime()
                                ->info('The service ID of the lock factory used to run the schedule in only one worker at a time.')
                                ->defaultNull()
                            ->end()
                            ->booleanNode('process_only_last_missed_run')
                                ->resolvesAtCompileTime()
                                ->info('Whether a task that missed several runs runs only once instead of once per missed run.')
                                ->defaultFalse()
                            ->end()
                        ->end()
                    ->end()
                ->end()
                ->arrayNode('one_time_tasks')
                    ->info('The tasks that run once per environment, declared with #[AsOneTimeTask] and run by the "scheduler:run-one-time-tasks" command.')
                    ->canBeEnabled()
                    ->children()
                        ->scalarNode('store')
                            ->resolvesAtCompileTime()
                            ->info('The service ID of the store that remembers the tasks that ran. When not set, they are stored in a table of the Doctrine DBAL connection.')
                            ->defaultNull()
                        ->end()
                        ->scalarNode('connection')
                            ->resolvesAtCompileTime()
                            ->info('The name of the Doctrine DBAL connection of that table, the default connection when not set.')
                            ->defaultNull()
                        ->end()
                        ->scalarNode('table_name')
                            ->defaultValue('scheduler_one_time_tasks')
                            ->cannotBeEmpty()
                        ->end()
                        ->arrayNode('transports')
                            ->info('The Messenger transports the tasks are sent to, unless a task names its own. When empty, each task follows the routing of Messenger and runs in the command itself when no transport is configured for its message.')
                            ->beforeNormalization()->castToArray()->end()
                            ->scalarPrototype()->cannotBeEmpty()->end()
                        ->end()
                    ->end()
                    ->validate()
                        ->ifTrue(static fn (array $v): bool => null !== $v['store'] && null !== $v['connection'])
                        ->thenInvalid('The "store" and "connection" options cannot be used together: "connection" configures the default store.')
                    ->end()
                ->end()
            ->end()
        ;
    }

    public function loadExtension(array $config, ContainerConfigurator $configurator, ContainerBuilder $container): void
    {
        if (!$config['enabled']) {
            return;
        }

        // the leading dot marks it as internal: it is consumed at build time only
        // and dropped from the compiled container by RemoveBuildParametersPass
        // a "null" value is kept as-is so SchedulerTransport can warn lazily, only
        // when a scheduled message is actually redispatched, instead of on every
        // container build regardless of whether the scheduler is actually used
        $container->setParameter('.scheduler.use_messenger_routing', $config['use_messenger_routing']);
        $container->setParameter('.scheduler.schedules', $config['schedules']);

        $configurator->import('Resources/config/scheduler.php');

        if (!class_exists(Command::class)) {
            $container->removeDefinition('console.command.scheduler_debug');
        }

        if (!interface_exists(DenormalizerInterface::class)) {
            $container->removeDefinition('serializer.normalizer.scheduler_trigger');
        }

        if ($config['one_time_tasks']['enabled']) {
            // the store is chosen by AddScheduleMessengerPass, once the Doctrine DBAL connections are known
            $container->setParameter('.scheduler.one_time_tasks', $config['one_time_tasks']);

            $configurator->import('Resources/config/one_time_tasks.php');

            if (!class_exists(Command::class)) {
                $container->removeDefinition('console.command.scheduler_run_one_time_tasks');
                $container->removeDefinition('console.command.scheduler_debug_one_time_tasks');
            }
        }

        // registered even when one-time tasks are not enabled, so that declaring one then fails with a message telling how to enable them
        $container->registerAttributeForAutoconfiguration(AsOneTimeTask::class, static function (ChildDefinition $definition, AsOneTimeTask $attribute, \ReflectionClass|\ReflectionMethod $reflector): void {
            $tagAttributes = get_object_vars($attribute);
            if ($reflector instanceof \ReflectionMethod) {
                if (isset($tagAttributes['method'])) {
                    throw new LogicException(\sprintf('"%s" attribute cannot declare a method on "%s::%s()".', $attribute::class, $reflector->class, $reflector->name));
                }
                $tagAttributes['method'] = $reflector->getName();
            }
            $definition->addTag('scheduler.one_time_task', $tagAttributes);
        });

        $container->registerAttributeForAutoconfiguration(AsSchedule::class, static function (ChildDefinition $definition, AsSchedule $attribute): void {
            $definition->addTag('scheduler.schedule_provider', ['name' => $attribute->name]);
        });

        foreach ([AsPeriodicTask::class, AsCronTask::class] as $taskAttributeClass) {
            $container->registerAttributeForAutoconfiguration(
                $taskAttributeClass,
                static function (ChildDefinition $definition, AsPeriodicTask|AsCronTask $attribute, \ReflectionClass|\ReflectionMethod $reflector): void {
                    $tagAttributes = get_object_vars($attribute) + [
                        'trigger' => match (true) {
                            $attribute instanceof AsPeriodicTask => 'every',
                            $attribute instanceof AsCronTask => 'cron',
                        },
                    ];
                    if ($reflector instanceof \ReflectionMethod) {
                        if (isset($tagAttributes['method'])) {
                            throw new LogicException(\sprintf('"%s" attribute cannot declare a method on "%s::%s()".', $attribute::class, $reflector->class, $reflector->name));
                        }
                        $tagAttributes['method'] = $reflector->getName();
                    }
                    $definition->addTag('scheduler.task', $tagAttributes);
                }
            );
        }
    }
}
