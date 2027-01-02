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
                            ->scalarNode('max_run_delay')
                                ->resolvesAtCompileTime()
                                ->info('How late a run may start before it is skipped, as a number of seconds or a duration like "30 minutes".')
                                ->defaultNull()
                                ->validate()
                                    ->always(static function ($delay) {
                                        (new Schedule())->maxRunDelay($delay);

                                        return $delay;
                                    })
                                ->end()
                            ->end()
                        ->end()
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
