<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Scheduler\DependencyInjection;

use Doctrine\DBAL\Connection;
use Symfony\Bridge\Doctrine\SchemaListener\SchedulerOneTimeTaskStoreSchemaListener;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\StringInput;
use Symfony\Component\Console\Messenger\RunCommandMessage;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\Compiler\ServiceLocatorTagPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Exception\InvalidArgumentException;
use Symfony\Component\DependencyInjection\Exception\LogicException;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\Lock\LockInterface;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Message\RedispatchMessage;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\StampInterface;
use Symfony\Component\Messenger\Stamp\TransportNamesStamp;
use Symfony\Component\Messenger\Transport\TransportInterface;
use Symfony\Component\Process\Messenger\RunProcessMessage;
use Symfony\Component\Process\PhpExecutableFinder;
use Symfony\Component\Scheduler\Messenger\ServiceCallMessage;
use Symfony\Component\Scheduler\OneTimeTask\Store\DoctrineDbalStore;
use Symfony\Component\Scheduler\OneTimeTask\Store\OneTimeTaskStoreInterface;
use Symfony\Component\Scheduler\RecurringMessage;
use Symfony\Component\Scheduler\Schedule;

/**
 * @internal
 */
class AddScheduleMessengerPass implements CompilerPassInterface
{
    private const MESSENGER_DEPENDENT_SERVICES = [
        'scheduler.messenger.service_call_message_handler',
        'scheduler.messenger_transport_factory',
        'scheduler.event_listener',
        'serializer.normalizer.scheduler_trigger',
        'console.command.scheduler_debug',
        'cache.scheduler',
    ];

    public function process(ContainerBuilder $container): void
    {
        if ($container->hasDefinition('scheduler.messenger_transport_factory') && !$container->hasDefinition('messenger.transport_factory')) {
            if ($container->findTaggedServiceIds('scheduler.task') || $container->findTaggedServiceIds('scheduler.schedule_provider')) {
                throw new LogicException('Scheduler support cannot be enabled as the Messenger component is not '.(interface_exists(MessageBusInterface::class) ? 'enabled.' : 'installed. Try running "composer require symfony/messenger".'));
            }

            if ($container->hasDefinition('scheduler.one_time_task.runner') || $container->findTaggedServiceIds('scheduler.one_time_task')) {
                throw new LogicException('One-time tasks cannot be enabled as the Messenger component is not '.(interface_exists(MessageBusInterface::class) ? 'enabled.' : 'installed. Try running "composer require symfony/messenger".'));
            }

            // the scheduler only provides Messenger transports, there is nothing to register without it
            foreach (self::MESSENGER_DEPENDENT_SERVICES as $id) {
                $container->removeDefinition($id);
            }

            return;
        }

        if (!$container->has('event_dispatcher')) {
            $container->removeDefinition('scheduler.event_listener');
        }

        if (!$container->has('cache.app')) {
            $container->removeDefinition('cache.scheduler');
        }

        $receivers = [];
        foreach ($container->findTaggedServiceIds('messenger.receiver') as $serviceId => $tags) {
            $receivers[$serviceId] = true;
            if (isset($tags[0]['alias'])) {
                $receivers[$tags[0]['alias']] = true;
            }
        }

        $scheduleProviderIds = [];
        foreach ($container->findTaggedServiceIds('scheduler.schedule_provider') as $serviceId => $tags) {
            $name = $tags[0]['name'];

            if (isset($scheduleProviderIds[$name])) {
                throw new InvalidArgumentException(\sprintf('Schedule provider service "%s" can not replace already registered service "%s" for schedule "%s". Make sure to register only one provider per schedule name.', $serviceId, $scheduleProviderIds[$name], $name), 1);
            }

            $scheduleProviderIds[$name] = $serviceId;
        }

        $knownEnvs = $container->hasParameter('.container.known_envs') ? $container->getParameter('.container.known_envs') : [];
        $currentEnv = $container->hasParameter('kernel.environment') ? $container->getParameter('kernel.environment') : null;

        $this->registerOneTimeTasks($container, $knownEnvs, $currentEnv);

        $tasksPerSchedule = [];
        foreach ($container->findTaggedServiceIds('scheduler.task') as $serviceId => $tags) {
            foreach ($tags as $tagAttributes) {
                $scheduleName = $tagAttributes['schedule'] ?? 'default';

                // keep the schedule known even when every one of its tasks is filtered out,
                // so that its receiver still exists and workers can be started in any environment
                $tasksPerSchedule[$scheduleName] ??= [];

                if ($envs = (array) ($tagAttributes['env'] ?? [])) {
                    if ($knownEnvs && $unknownEnvs = array_diff($envs, $knownEnvs)) {
                        $container->log($this, \sprintf('Task "%s" is restricted to environment(s) "%s", which are not among the known ones ("%s"); check for a typo.', $serviceId, implode('", "', $unknownEnvs), implode('", "', $knownEnvs)));
                    }

                    if (null !== $currentEnv && !\in_array($currentEnv, $envs, true)) {
                        continue;
                    }
                }

                $isolated = $tagAttributes['isolated'] ?? false;
                $timeout = $tagAttributes['timeout'] ?? null;
                $processMessage = null;

                if (null !== $timeout && !$isolated) {
                    throw new InvalidArgumentException(\sprintf('Invalid task service "%s": option "timeout" requires option "isolated" to be true, as a command cannot be interrupted while it runs in the worker consuming the schedule.', $serviceId));
                }

                if (null !== $timeout && $timeout <= 0) {
                    throw new InvalidArgumentException(\sprintf('Invalid task service "%s": option "timeout" must be a positive number of seconds, or null to let the command run to completion.', $serviceId));
                }

                $message = $this->createTaskMessage($container, $serviceId, $tagAttributes, 'scheduler.task', $input);

                if ($isolated) {
                    if (null === $input) {
                        throw new InvalidArgumentException(\sprintf('Invalid task service "%s": option "isolated" is only supported on console commands, as a service call has no process of its own to run in.', $serviceId));
                    }

                    if (!class_exists(RunProcessMessage::class)) {
                        throw new LogicException(\sprintf('Running task "%s" in a separate process requires the Process component. Try running "composer require symfony/process".', $serviceId));
                    }

                    // the binary is looked up in the worker consuming the schedule, not when the container is compiled
                    $php = (new Definition('string'))
                        ->setFactory([new Definition(PhpExecutableFinder::class), 'find'])
                        ->setArguments([false]);

                    // resolved before splitting, since a parameter can contain several arguments
                    $tokens = (new StringInput($container->getParameterBag()->resolveValue($input)))->getRawTokens();

                    $processMessage = new Definition(RunProcessMessage::class, [
                        '$command' => [$php, '%kernel.project_dir%/bin/console', ...$tokens],
                        '$timeout' => $timeout,
                    ]);
                }

                if ($stamps = (array) ($tagAttributes['stamps'] ?? [])) {
                    $message = new Definition(Envelope::class, [$message, $this->createStampDefinitions($container, $stamps, $serviceId)]);
                    $processMessage = $processMessage ? new Definition(Envelope::class, [$processMessage, $this->createStampDefinitions($container, $stamps, $serviceId)]) : null;
                }

                if ($transports = $tagAttributes['transports'] ?? null) {
                    $message = new Definition(RedispatchMessage::class, [$message, $transports]);
                    $processMessage = $processMessage ? new Definition(RedispatchMessage::class, [$processMessage, $transports]) : null;
                }

                $taskArguments = [
                    '$message' => $message,
                ] + array_filter(match ($tagAttributes['trigger'] ?? throw new InvalidArgumentException(\sprintf('Tag "scheduler.task" is missing attribute "trigger" on service "%s".', $serviceId))) {
                    'every' => [
                        '$frequency' => $tagAttributes['frequency'] ?? throw new InvalidArgumentException(\sprintf('Tag "scheduler.task" is missing attribute "frequency" on service "%s".', $serviceId)),
                        '$from' => $tagAttributes['from'] ?? null,
                        '$until' => $tagAttributes['until'] ?? null,
                    ],
                    'cron' => [
                        '$expression' => $tagAttributes['expression'] ?? throw new InvalidArgumentException(\sprintf('Tag "scheduler.task" is missing attribute "expression" on service "%s".', $serviceId)),
                        '$timezone' => $tagAttributes['timezone'] ?? null,
                    ],
                }, static fn ($value) => null !== $value);

                $tasksPerSchedule[$scheduleName][] = $taskDefinition = (new Definition(RecurringMessage::class))
                    ->setFactory([RecurringMessage::class, $tagAttributes['trigger']])
                    ->setArguments($taskArguments);

                if ($processMessage) {
                    // the trigger and the id stay based on the command, since the process message contains paths that can change on each deployment
                    $taskDefinition->addMethodCall('withMessage', [$processMessage], true);
                }

                if ($tagAttributes['jitter'] ?? false) {
                    $taskDefinition->addMethodCall('withJitter', [$tagAttributes['jitter']], true);
                }
            }
        }

        $schedulesConfig = [];

        foreach ($container->hasParameter('.scheduler.schedules') ? $container->getParameter('.scheduler.schedules') : [] as $scheduleName => $scheduleConfig) {
            if (!isset($tasksPerSchedule[$scheduleName]) && !isset($scheduleProviderIds[$scheduleName])) {
                $knownSchedules = array_keys($tasksPerSchedule + $scheduleProviderIds);
                sort($knownSchedules);

                $container->log($this, \sprintf('Schedule "%s" is configured but no task or schedule provider uses it; check for a typo (known schedules: "%s").', $scheduleName, implode('", "', $knownSchedules)));

                continue;
            }

            $tasksPerSchedule[$scheduleName] ??= [];

            if ($scheduleConfig['stateful'] ?? false) {
                $scheduleConfig['cache_pool'] ??= 'cache.scheduler';
                $scheduleConfig['lock_factory'] ??= $container->has('lock.factory') ? 'lock.factory' : null;
            }

            $schedulesConfig[$scheduleName] = $scheduleConfig;
        }

        foreach ($tasksPerSchedule as $scheduleName => $tasks) {
            $id = "scheduler.provider.$scheduleName";
            $schedule = new Definition(Schedule::class);

            if ($tasks) {
                $schedule->addMethodCall('add', $tasks);
            }

            if (null !== $cachePool = $schedulesConfig[$scheduleName]['cache_pool'] ?? null) {
                $schedule->addMethodCall('stateful', [new Reference($cachePool)]);
            }

            if (null !== $lockFactory = $schedulesConfig[$scheduleName]['lock_factory'] ?? null) {
                $schedule->addMethodCall('lock', [(new Definition(LockInterface::class, ['scheduler_'.$scheduleName]))->setFactory([new Reference($lockFactory), 'createLock'])]);
            }

            if ($schedulesConfig[$scheduleName]['process_only_last_missed_run'] ?? false) {
                $schedule->addMethodCall('processOnlyLastMissedRun', [true]);
            }

            if (isset($scheduleProviderIds[$scheduleName])) {
                $schedule
                    ->setFactory([new Reference('.inner'), 'getSchedule'])
                    ->setDecoratedService($scheduleProviderIds[$scheduleName]);
            } else {
                $schedule->addTag('scheduler.schedule_provider', ['name' => $scheduleName]);
                $scheduleProviderIds[$scheduleName] = $id;
            }

            $container->setDefinition($id, $schedule);
        }

        foreach (array_keys($scheduleProviderIds) as $name) {
            $transportName = 'scheduler_'.$name;

            // allows to override the default transport registration
            // in case one needs to configure it further (like choosing a different serializer)
            if (isset($receivers[$transportName])) {
                continue;
            }

            $transportDefinition = (new Definition(TransportInterface::class))
                ->setFactory([new Reference('messenger.transport_factory'), 'createTransport'])
                ->setArguments(['schedule://'.$name, ['transport_name' => $transportName], new Reference('messenger.default_serializer')])
                ->addTag('messenger.receiver', ['alias' => $transportName])
            ;
            $container->setDefinition('messenger.transport.'.$transportName, $transportDefinition);
        }
    }

    /**
     * @param string[] $knownEnvs
     */
    private function registerOneTimeTasks(ContainerBuilder $container, array $knownEnvs, ?string $currentEnv): void
    {
        $taggedServices = $container->findTaggedServiceIds('scheduler.one_time_task');

        if (!$container->hasDefinition('scheduler.one_time_task.runner')) {
            if ($taggedServices) {
                throw new LogicException(\sprintf('Service "%s" declares a one-time task but one-time tasks are not enabled: set the "scheduler.one_time_tasks" option to true.', array_key_first($taggedServices)));
            }

            return;
        }

        $config = $container->getParameter('.scheduler.one_time_tasks');

        if (null !== $config['store']) {
            $container->setAlias('scheduler.one_time_task.store', $config['store']);
        } else {
            $connectionId = null === $config['connection'] ? 'database_connection' : 'doctrine.dbal.'.$config['connection'].'_connection';

            if (!class_exists(Connection::class) || !$container->has($connectionId)) {
                if (null !== $config['connection']) {
                    throw new LogicException(\sprintf('The "%s" Doctrine DBAL connection set in the "scheduler.one_time_tasks.connection" option does not exist.', $config['connection']));
                }

                throw new LogicException(\sprintf('One-time tasks need a store to remember the tasks that ran: set the "scheduler.one_time_tasks.store" option to the ID of a service implementing "%s", or configure a Doctrine DBAL connection to store them in a database table. Try running "composer require symfony/orm-pack".', OneTimeTaskStoreInterface::class));
            }

            $container->register('scheduler.one_time_task.store', DoctrineDbalStore::class)
                ->setArguments([new Reference($connectionId), $config['table_name']]);

            // DoctrineBundle knows nothing of this table: without the listener, a schema diff would drop it
            if (class_exists(SchedulerOneTimeTaskStoreSchemaListener::class)) {
                $container->register('scheduler.one_time_task.doctrine_schema_listener', SchedulerOneTimeTaskStoreSchemaListener::class)
                    ->setArguments([new Reference('scheduler.one_time_task.store')])
                    ->addTag('doctrine.event_listener', ['event' => 'postGenerateSchema']);
            }
        }

        if (!$container->has('event_dispatcher')) {
            $container->removeDefinition('scheduler.one_time_task.listener');
        }

        $tasks = [];
        $taskServices = [];
        $calledServices = [];

        foreach ($taggedServices as $serviceId => $tags) {
            foreach ($tags as $tagAttributes) {
                $id = $tagAttributes['id'] ?? throw new InvalidArgumentException(\sprintf('Tag "scheduler.one_time_task" is missing attribute "id" on service "%s".', $serviceId));

                if (!\is_string($id) || '' === $id || 190 < \strlen($id)) {
                    throw new InvalidArgumentException(\sprintf('Invalid one-time task on service "%s": the "id" must be a non-empty string of 190 characters at most, got "%s".', $serviceId, \is_string($id) ? $id : get_debug_type($id)));
                }

                if ($envs = (array) ($tagAttributes['env'] ?? [])) {
                    if ($knownEnvs && $unknownEnvs = array_diff($envs, $knownEnvs)) {
                        $container->log($this, \sprintf('One-time task "%s" is restricted to environment(s) "%s", which are not among the known ones ("%s"); check for a typo.', $id, implode('", "', $unknownEnvs), implode('", "', $knownEnvs)));
                    }

                    if (null !== $currentEnv && !\in_array($currentEnv, $envs, true)) {
                        continue;
                    }
                }

                // an id identifies what an environment remembers: two tasks sharing one would run only one of them
                if (isset($taskServices[$id])) {
                    throw new InvalidArgumentException(\sprintf('One-time task "%s" is declared more than once, by service "%s" and by service "%s": give each task its own id.', $id, $taskServices[$id], $serviceId));
                }

                $message = $this->createTaskMessage($container, $serviceId, $tagAttributes, 'scheduler.one_time_task');

                if (ServiceCallMessage::class === $message->getClass()) {
                    $calledServices[$serviceId] = new Reference($serviceId);
                }

                $stamps = $this->createStampDefinitions($container, (array) ($tagAttributes['stamps'] ?? []), $serviceId);

                if ($transports = array_values((array) ($tagAttributes['transports'] ?? $config['transports']))) {
                    $stamps[] = new Definition(TransportNamesStamp::class, [$transports]);
                }

                if ($stamps) {
                    $message = new Definition(Envelope::class, [$message, $stamps]);
                }

                $tasks[$id] = $message;
                $taskServices[$id] = $serviceId;
            }
        }

        $container->getDefinition('scheduler.one_time_task.runner')->replaceArgument(0, $tasks);

        // the handler of service calls only locates the services of the recurring tasks
        if ($calledServices && $container->hasDefinition('scheduler.messenger.service_call_message_handler')) {
            foreach ($container->findTaggedServiceIds('scheduler.task') as $serviceId => $tags) {
                $calledServices[$serviceId] ??= new Reference($serviceId);
            }

            $container->getDefinition('scheduler.messenger.service_call_message_handler')
                ->replaceArgument(0, ServiceLocatorTagPass::register($container, $calledServices));
        }
    }

    /**
     * Creates the message that runs a task: a command when the service is one, a call to the service otherwise.
     *
     * @param array<string, mixed> $tagAttributes
     * @param string|null          $input         The input of the command to run, null when the task is a call to a service
     *
     * @param-out string|null $input
     */
    private function createTaskMessage(ContainerBuilder $container, string $serviceId, array $tagAttributes, string $tagName, ?string &$input = null): Definition
    {
        $input = null;
        $serviceDefinition = $container->getDefinition($serviceId);

        $commandTags = $serviceDefinition->getTag('console.command');
        $method = $tagAttributes['method'] ?? '__invoke';
        $commandTag = array_find($commandTags, static fn ($tag) => $method === ($tag['method'] ?? '__invoke'));

        // with no method-level #[AsCommand], the class-level command applies to all tasks
        if (null === $commandTag && !array_any($commandTags, static fn ($tag) => isset($tag['method']))) {
            $commandTag = $commandTags[0] ?? null;
        }

        if (null !== $commandTag) {
            $r = $container->getReflectionClass($serviceDefinition->getClass());
            /** @var AsCommand|null $attribute */
            $attribute = ($r->getAttributes(AsCommand::class)[0] ?? null)?->newInstance();
            $prefix = '';

            // method-level names are relative to the class-level one, as in AddConsoleCommandPass
            if ('__invoke' !== $commandMethod = $commandTag['method'] ?? '__invoke') {
                $prefix = array_find($commandTags, static fn ($tag) => '__invoke' === ($tag['method'] ?? '__invoke'))['command'] ?? $attribute?->name ?? '';
                $prefix = explode('|', ltrim($prefix, '|'))[0];
                $attribute = $r->hasMethod($commandMethod) ? ($r->getMethod($commandMethod)->getAttributes(AsCommand::class)[0] ?? null)?->newInstance() : null;
            }

            $aliases = explode('|', $commandTag['command'] ?? $attribute?->name ?? '');
            if ('' !== $prefix) {
                $aliases = array_map(static fn (string $name) => '' === $name ? $name : $prefix.':'.$name, $aliases);
            }
            if ('' === $commandName = array_shift($aliases)) {
                $commandName = array_shift($aliases) ?? '';
            }
            // a name set in configure() or in the constructor is only known once the command is instantiated
            if ('' === $commandName) {
                throw new InvalidArgumentException(\sprintf('Tag "%s" on service "%s" cannot resolve the name of the command to run: add a "command" attribute to its "console.command" tag, or an #[AsCommand] attribute to "%s".', $tagName, $serviceId, $serviceDefinition->getClass()));
            }
            if (\is_array($arguments = $tagAttributes['arguments'] ?? '')) {
                $input = (string) new ArrayInput(['command' => $commandName, ...$arguments]);
            } else {
                $input = $commandName.('' !== $arguments ? " $arguments" : '');
            }

            return new Definition(RunCommandMessage::class, [$input]);
        }

        $r = $container->getReflectionClass($serviceDefinition->getClass(), false);

        if ($r && !$r->hasMethod($method) && !$r->hasMethod('__call')) {
            if (isset($tagAttributes['method'])) {
                throw new InvalidArgumentException(\sprintf('Invalid task service "%s": method "%s::%s()" does not exist.', $serviceId, $r->getName(), $method));
            }

            throw new InvalidArgumentException(\sprintf('Invalid task service "%s": class "%s" has no "__invoke()" method, and the task sets no "method" option.%s', $serviceId, $r->getName(), 'scheduler.task' === $tagName ? ' To dispatch a message on a schedule, return a "RecurringMessage" from a schedule provider instead.' : ''));
        }

        return new Definition(ServiceCallMessage::class, [$serviceId, $method, (array) ($tagAttributes['arguments'] ?? [])]);
    }

    /**
     * The container holds classes, not objects, so a stamp is declared as a class name, on its own or mapped to the arguments its constructor takes.
     *
     * @param array<mixed> $stamps
     *
     * @return Definition[]
     */
    private function createStampDefinitions(ContainerBuilder $container, array $stamps, string $serviceId): array
    {
        $definitions = [];

        foreach ($stamps as $class => $arguments) {
            if (\is_int($class)) {
                [$class, $arguments] = [$arguments, []];
            }

            if (\is_object($class)) {
                throw new InvalidArgumentException(\sprintf('Option "stamps" of task "%s" must list stamp classes, not instances: pass "%s::class" instead, or "%s::class => [...$arguments]" when the stamp takes constructor arguments.', $serviceId, $class::class, $class::class));
            }

            $reflector = \is_string($class) ? $container->getReflectionClass($class) : null;

            if (!$reflector?->implementsInterface(StampInterface::class) || !$reflector->isInstantiable()) {
                throw new InvalidArgumentException(\sprintf('Option "stamps" of task "%s" must list instantiable classes implementing "%s", got "%s".', $serviceId, StampInterface::class, \is_string($class) ? $class : get_debug_type($class)));
            }

            $definition = new Definition($class);
            foreach ((array) $arguments as $key => $value) {
                $definition->setArgument(\is_string($key) && !str_starts_with($key, '$') ? '$'.$key : $key, $value);
            }
            $definitions[] = $definition;
        }

        return $definitions;
    }
}
