<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Messenger\Command;

use Amp\Parallel\Worker\ContextWorkerFactory;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Command\SignalableCommandInterface;
use Symfony\Component\Console\Completion\CompletionInput;
use Symfony\Component\Console\Completion\CompletionSuggestions;
use Symfony\Component\Console\Exception\InvalidOptionException;
use Symfony\Component\Console\Exception\RuntimeException;
use Symfony\Component\Console\Helper\CommandInvocation;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Question\ChoiceQuestion;
use Symfony\Component\Console\SignalRegistry\SignalRegistry;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\EventDispatcher\ScopedEventDispatcher;
use Symfony\Component\Messenger\EventListener\ResetServicesListener;
use Symfony\Component\Messenger\EventListener\StopWorkerOnFailureLimitListener;
use Symfony\Component\Messenger\EventListener\StopWorkerOnMemoryLimitListener;
use Symfony\Component\Messenger\EventListener\StopWorkerOnMessageLimitListener;
use Symfony\Component\Messenger\Execution\ParallelExecutionStrategy;
use Symfony\Component\Messenger\RoutableMessageBus;
use Symfony\Component\Messenger\Transport\Sync\SyncTransport;
use Symfony\Component\Messenger\Worker;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Symfony\Contracts\EventDispatcher\ListenerIntrospectionInterface;

/**
 * @author Samuel Roze <samuel.roze@gmail.com>
 */
#[AsCommand(name: 'messenger:consume', description: 'Consume messages')]
class ConsumeMessagesCommand extends Command implements SignalableCommandInterface
{
    private const DEFAULT_KEEPALIVE_INTERVAL = 5;

    private bool $shouldStop = false;
    private ?Worker $worker = null;

    public function __construct(
        private RoutableMessageBus $routableBus,
        private ContainerInterface $receiverLocator,
        private EventDispatcherInterface&ListenerIntrospectionInterface $eventDispatcher,
        private ?LoggerInterface $logger = null,
        private array $receiverNames = [],
        private ?ResetServicesListener $resetServicesListener = null,
        private array $busIds = [],
        private ?ContainerInterface $rateLimiterLocator = null,
        private ?array $signals = null,
        private string $console = '',
        private ?ContainerInterface $cooldownStrategyLocator = null,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $defaultReceiverName = 1 === \count($this->receiverNames) ? current($this->receiverNames) : null;

        $this
            ->setDefinition([
                new InputArgument('receivers', InputArgument::IS_ARRAY, 'Names or regular expression patterns of the receivers/transports to consume in order of priority', $defaultReceiverName ? [$defaultReceiverName] : []),
                new InputOption('limit', 'l', InputOption::VALUE_REQUIRED, 'Limit the number of received messages'),
                new InputOption('failure-limit', 'f', InputOption::VALUE_REQUIRED, 'The number of failed messages the worker can consume'),
                new InputOption('memory-limit', 'm', InputOption::VALUE_REQUIRED, 'The memory limit the worker can consume'),
                new InputOption('time-limit', 't', InputOption::VALUE_REQUIRED, 'The time limit in seconds the worker can handle new messages'),
                new InputOption('stop-when-empty', null, InputOption::VALUE_NONE, 'Stop the worker once the transports have no message left instead of waiting for new ones'),
                new InputOption('sleep', null, InputOption::VALUE_REQUIRED, 'Seconds to sleep before asking for new messages after no messages were found', 1),
                new InputOption('bus', 'b', InputOption::VALUE_REQUIRED, 'Name of the bus to which received messages should be dispatched (if not passed, bus is determined automatically)'),
                new InputOption('priority', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Poll receivers by priority, highest first, rotating between ties (receiver=priority[:weight])'),
                new InputOption('queues', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Limit receivers to only consume from the specified queues'),
                new InputOption('no-reset', null, InputOption::VALUE_OPTIONAL, 'Do not reset container services after each message, or pass a number to reset every N messages', false),
                new InputOption('all', null, InputOption::VALUE_NONE, 'Consume messages from all receivers'),
                new InputOption('exclude-receivers', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Exclude specific receivers/transports from consumption (can only be used with --all)'),
                new InputOption('keepalive', null, InputOption::VALUE_OPTIONAL, 'Whether to use the transport\'s keepalive mechanism if implemented', self::DEFAULT_KEEPALIVE_INTERVAL),
                new InputOption('concurrency', null, InputOption::VALUE_REQUIRED, 'The number of concurrent messages to process', 1),
                new InputOption('fetch-size', null, InputOption::VALUE_REQUIRED, 'The number of messages to fetch per call to the transport (defaults to --concurrency)'),
            ])
            ->setHelp(<<<'EOF'
                The <info>%command.name%</info> command consumes messages and dispatches them to the message bus.

                    <info>%command.invocation% <receiver-name></info>

                You can specify a single receiver name or use a regular expression to match
                multiple receivers. When a regular expression matches multiple transport names,
                the order of the receivers will match their order in the configuration:

                    <info>%command.invocation% "receiver1|receiver2"</info>

                To get a different order, pass each name or regular expression as a separate argument:

                    <info>%command.invocation% receiver2 receiver1</info>

                Use the <info>--limit</info> option to limit the number of messages received:

                    <info>%command.invocation% <receiver-name> --limit=10</info>

                Use the <info>--failure-limit</info> option to stop the worker when the given number of failed messages is reached:

                    <info>%command.invocation% <receiver-name> --failure-limit=2</info>

                Use the <info>--memory-limit</info> option to stop the worker if it exceeds a given memory usage limit. You can use shorthand byte values [K, M or G]:

                    <info>%command.invocation% <receiver-name> --memory-limit=128M</info>

                Use the <info>--time-limit</info> option to stop the worker when the given time limit (in seconds) is reached.
                If a message is being handled, the worker will stop after the processing is finished:

                    <info>%command.invocation% <receiver-name> --time-limit=3600</info>

                Use the <info>--stop-when-empty</info> option to handle the messages that are already in the
                transports and exit instead of waiting for new ones. Delayed messages, including failed
                messages that wait for their retry delay, are left in the transports, and so are the
                messages of the transports cooling down after failures:

                    <info>%command.invocation% <receiver-name> --stop-when-empty</info>

                Use the <info>--bus</info> option to specify the message bus to dispatch received messages
                to instead of trying to determine it automatically. This is required if the
                messages didn't originate from Messenger:

                    <info>%command.invocation% <receiver-name> --bus=event_bus</info>

                Use <info>--priority</info> to rotate between receivers of equal priority (default: 0).
                The optional weight sets the number of consecutive batches per turn (default: 1).
                Here, two batches from a alternate with one from b before falling back to c:

                    <info>%command.invocation% a b c --priority=a=1:2 --priority=b=1</info>

                Use the <info>--queues</info> option to limit a receiver to only certain queues (only supported by some receivers):

                    <info>%command.invocation% <receiver-name> --queues=fasttrack</info>

                Use the <info>--no-reset</info> option to prevent services resetting after each message (may lead to leaking services' state between messages):

                    <info>%command.invocation% <receiver-name> --no-reset</info>

                Use the <info>--all</info> option to consume from all receivers:

                    <info>%command.invocation% --all</info>

                Use the <info>--exclude-receivers</info> option to exclude specific receivers/transports from consumption (can only be used with <info>--all</info>):

                    <info>%command.invocation% --all --exclude-receivers=<receiver-name></info>

                Use the <info>--concurrency</info> option to process several messages at the same time:

                    <info>%command.invocation% <receiver-name> --concurrency=4</info>

                Use the <info>--fetch-size</info> option to control how many messages are fetched per call to the transport (defaults to the value of <info>--concurrency</info>):

                    <info>%command.invocation% <receiver-name> --concurrency=4 --fetch-size=8</info>
                EOF
            )
        ;
    }

    protected function initialize(InputInterface $input, OutputInterface $output): void
    {
        if ($input->hasParameterOption('--keepalive')) {
            $this->getApplication()->setAlarmInterval((int) ($input->getOption('keepalive') ?? self::DEFAULT_KEEPALIVE_INTERVAL));
        }

        if ($input->getOption('exclude-receivers') && !$input->getOption('all')) {
            throw new InvalidOptionException('The "--exclude-receivers" option can only be used with the "--all" option.');
        }

        $concurrency = $input->getOption('concurrency');
        if (!is_numeric($concurrency) || 0 >= (int) $concurrency) {
            throw new InvalidOptionException(\sprintf('Option "concurrency" must be a positive integer, "%s" passed.', $concurrency));
        }

        $fetchSize = $input->getOption('fetch-size');
        if (null !== $fetchSize && false === filter_var($fetchSize, \FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])) {
            throw new InvalidOptionException(\sprintf('Option "fetch-size" must be a positive integer, "%s" passed.', $fetchSize));
        }
    }

    protected function interact(InputInterface $input, OutputInterface $output): void
    {
        $io = new SymfonyStyle($input, $output);

        if ($input->getOption('all')) {
            return;
        }

        if ($this->receiverNames && !$input->getArgument('receivers')) {
            if (1 === \count($this->receiverNames)) {
                $input->setArgument('receivers', $this->receiverNames);

                return;
            }

            $io->block('Which transports/receivers do you want to consume?', null, 'fg=white;bg=blue', ' ', true);

            $io->writeln('Choose which receivers you want to consume messages from in order of priority.');
            if (\count($this->receiverNames) > 1) {
                $io->writeln(\sprintf('Hint: to consume from multiple, use a list of their names, e.g. <comment>%s</comment>', implode(', ', $this->receiverNames)));
            }

            $question = new ChoiceQuestion('Select receivers to consume:', $this->receiverNames, 0);
            $question->setMultiselect(true);

            $input->setArgument('receivers', $io->askQuestion($question));
        }
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if ($input->getOption('exclude-receivers') && !$input->getOption('all')) {
            throw new InvalidOptionException('The "--exclude-receivers" option can only be used with the "--all" option.');
        }

        $receivers = [];
        $rateLimiters = [];
        $cooldownStrategies = [];
        if ($input->getOption('all')) {
            $receiverNames = $this->receiverNames;
        } else {
            $receiverNames = [];
            foreach ($input->getArgument('receivers') as $receiver) {
                $receiverNames = array_merge($receiverNames, preg_grep(\sprintf('{^%s$}', $receiver), $this->receiverNames) ?: [$receiver]);
            }
            $receiverNames = array_unique($receiverNames);
        }

        if (!$receiverNames) {
            throw new RuntimeException('Please pass at least one receiver.');
        }

        if ($input->getOption('all') && $excludedTransports = $input->getOption('exclude-receivers')) {
            $receiverNames = array_diff($receiverNames, $excludedTransports);

            if (!$receiverNames) {
                throw new RuntimeException('All transports/receivers have been excluded, please specify at least one to consume from.');
            }
        }

        foreach ($receiverNames as $receiverName) {
            if (!$this->receiverLocator->has($receiverName)) {
                $message = \sprintf('The receiver "%s" does not exist.', $receiverName);
                if ($this->receiverNames) {
                    $message .= \sprintf(' Valid receivers are: %s.', implode(', ', $this->receiverNames));
                }

                throw new RuntimeException($message);
            }

            $receiver = $this->receiverLocator->get($receiverName);
            if ($receiver instanceof SyncTransport) {
                $idx = array_search($receiverName, $receiverNames);
                unset($receiverNames[$idx]);

                continue;
            }

            $receivers[$receiverName] = $receiver;
            if ($this->rateLimiterLocator?->has($receiverName)) {
                $rateLimiters[$receiverName] = $this->rateLimiterLocator->get($receiverName);
            }

            if ($this->cooldownStrategyLocator?->has($receiverName)) {
                $cooldownStrategies[$receiverName] = $this->cooldownStrategyLocator->get($receiverName);
            }
        }

        $priorities = $weights = [];
        foreach ($input->getOption('priority') as $value) {
            preg_match('/^(.+)=([^:=]+)(?::([^:=]+))?$/D', $value, $parts);
            $priority = filter_var($parts[2] ?? null, \FILTER_VALIDATE_INT);
            $weight = filter_var($parts[3] ?? 1, \FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if (!isset($parts[1], $receivers[$parts[1]]) || false === $priority || false === $weight) {
                throw new InvalidOptionException(\sprintf('Expected "receiver=priority[:weight]" with a selected receiver, an integer priority and a positive weight, got "%s".', $value));
            }

            $priorities[$parts[1]] = $priority;
            $weights[$parts[1]] = $weight;
        }

        $resetInterval = match ($resetInterval = $input->getOption('no-reset')) {
            false => 1,
            null => 0,
            default => filter_var($resetInterval, \FILTER_VALIDATE_INT, \FILTER_NULL_ON_FAILURE),
        };

        if (0 > ($resetInterval ?? -1)) {
            throw new InvalidOptionException(\sprintf('Option "no-reset" must be a positive integer, "%s" passed.', $input->getOption('no-reset')));
        }

        $subscribers = [];
        $this->resetServicesListener?->setInterval($resetInterval > 0 ? $resetInterval : 1);
        if ($this->resetServicesListener && $resetInterval > 0) {
            $subscribers[] = $this->resetServicesListener;
        }

        $stopsWhen = [];
        if (null !== $limit = $input->getOption('limit')) {
            if (!is_numeric($limit) || 0 >= $limit) {
                throw new InvalidOptionException(\sprintf('Option "limit" must be a positive integer, "%s" passed.', $limit));
            }

            $stopsWhen[] = "processed {$limit} messages";
            $subscribers[] = new StopWorkerOnMessageLimitListener($limit, $this->logger);
        }

        if ($failureLimit = $input->getOption('failure-limit')) {
            $stopsWhen[] = "reached {$failureLimit} failed messages";
            $subscribers[] = new StopWorkerOnFailureLimitListener($failureLimit, $this->logger);
        }

        if ($memoryLimit = $input->getOption('memory-limit')) {
            $stopsWhen[] = "exceeded {$memoryLimit} of memory";
            $subscribers[] = new StopWorkerOnMemoryLimitListener($this->convertToBytes($memoryLimit), $this->logger);
        }

        if (null !== $timeLimit = $input->getOption('time-limit')) {
            if (!is_numeric($timeLimit) || 0 >= $timeLimit) {
                throw new InvalidOptionException(\sprintf('Option "time-limit" must be a positive integer, "%s" passed.', $timeLimit));
            }

            $stopsWhen[] = "been running for {$timeLimit}s";
        }

        if ($stopWhenEmpty = $input->getOption('stop-when-empty')) {
            $stopsWhen[] = 'found no message left in the transports';
        }

        $stopsWhen[] = \sprintf('received a stop signal via the %s command', CommandInvocation::formatEscaped('messenger:stop-workers'));

        $io = new SymfonyStyle($input, $output);
        $errorIo = $io->getErrorStyle();
        $io->success(\sprintf('Consuming messages from transport%s "%s".', \count($receivers) > 1 ? 's' : '', implode(', ', $receiverNames)));

        if ($stopsWhen) {
            $last = array_pop($stopsWhen);
            $stopsWhen = ($stopsWhen ? implode(', ', $stopsWhen).' or ' : '').$last;
            $errorIo->comment("The worker will automatically exit once it has {$stopsWhen}.");
        }

        $errorIo->comment('Quit the worker with CONTROL-C.');

        if (OutputInterface::VERBOSITY_VERBOSE > $output->getVerbosity()) {
            $errorIo->comment('Re-run the command with a -vv option to see logs about consumed messages.');
        }

        $bus = $input->getOption('bus') ? $this->routableBus->getMessageBus($input->getOption('bus')) : $this->routableBus;

        $messageExecutionStrategy = null;

        if (1 < $concurrency = (int) $input->getOption('concurrency')) {
            if (!class_exists(ContextWorkerFactory::class)) {
                throw new RuntimeException('Parallel message execution requires the "amphp/parallel" package. Try running "composer require amphp/parallel".');
            }

            if (!$this->console) {
                throw new RuntimeException('Parallel message execution requires the console entry point to be configured.');
            }

            $messageExecutionStrategy = new ParallelExecutionStrategy(
                $this->console,
                $concurrency,
                $resetInterval,
                $memoryLimit ? $this->convertToBytes($memoryLimit) : null,
                $this->logger,
            );
        }

        $eventDispatcher = $this->eventDispatcher;

        if ($subscribers) {
            $eventDispatcher = new ScopedEventDispatcher($eventDispatcher);

            foreach ($subscribers as $subscriber) {
                $eventDispatcher->addSubscriber($subscriber);
            }
        }

        $this->worker = new Worker($receivers, $bus, $eventDispatcher, $this->logger, $rateLimiters, new Clock(), $messageExecutionStrategy, $cooldownStrategies);
        if ($this->shouldStop) {
            $this->worker->stop();
        }
        $options = [
            'sleep' => $input->getOption('sleep') * 1000000,
            'time_limit' => null !== $timeLimit ? (int) $timeLimit : null,
            'stop_when_empty' => $stopWhenEmpty,
            'receiver_priorities' => $priorities,
            'receiver_weights' => $weights,
        ];
        if ($queues = $input->getOption('queues')) {
            $options['queues'] = $queues;
        }

        $options['fetch_size'] = (int) ($input->getOption('fetch-size') ?? $concurrency);
        if ($busName = $input->getOption('bus')) {
            $options['bus_name'] = $busName;
        }

        try {
            $this->worker->run($options);
        } finally {
            $this->worker = null;
            $this->shouldStop = false;
            $messageExecutionStrategy?->shutdown();
        }

        return 0;
    }

    public function complete(CompletionInput $input, CompletionSuggestions $suggestions): void
    {
        if ($input->mustSuggestArgumentValuesFor('receivers')) {
            $suggestions->suggestValues(array_diff($this->receiverNames, array_diff($input->getArgument('receivers'), [$input->getCompletionValue()])));

            return;
        }

        if ($input->mustSuggestOptionValuesFor('bus')) {
            $suggestions->suggestValues($this->busIds);
        }

        if ($input->mustSuggestOptionValuesFor('exclude-receivers')) {
            $suggestions->suggestValues($this->receiverNames);
        }
    }

    public function getSubscribedSignals(): array
    {
        if (null !== $this->signals) {
            return $this->signals;
        }

        if (SignalRegistry::isSupported()) {
            return [\SIGTERM, \SIGINT, \SIGQUIT, \SIGALRM];
        }

        // Windows doesn't define the SIG* constants, 2 is SIGINT
        return SignalRegistry::isSupported(2) ? [2] : [];
    }

    public function handleSignal(int $signal, int|false $previousExitCode = 0): int|false
    {
        if (!$this->worker) {
            if (!\defined('SIGALRM') || \SIGALRM !== $signal) {
                $this->shouldStop = true;
            }

            return false;
        }

        if (\defined('SIGALRM') && \SIGALRM === $signal) {
            $this->logger?->debug('Sending keepalive request.', ['transport_names' => $this->worker->getMetadata()->getTransportNames()]);

            $this->worker->keepalive($this->getApplication()->getAlarmInterval());

            return false;
        }

        if ($this->shouldStop && 2 === $signal /* SIGINT */) {
            $this->logger?->info('Received signal {signal} again, forcing exit.', ['signal' => $signal, 'transport_names' => $this->worker->getMetadata()->getTransportNames()]);

            return 0 === $previousExitCode ? 128 + $signal : $previousExitCode;
        }

        $this->logger?->info('Received signal {signal}.', ['signal' => $signal, 'transport_names' => $this->worker->getMetadata()->getTransportNames()]);

        $this->worker->stop();
        $this->shouldStop = true;

        return false;
    }

    private function convertToBytes(string $memoryLimit): int
    {
        $memoryLimit = strtolower($memoryLimit);
        $max = ltrim($memoryLimit, '+');
        if (str_starts_with($max, '0x')) {
            $max = \intval($max, 16);
        } elseif (preg_match('/^0\d/', $max)) {
            $max = \intval($max, 8);
        } else {
            $max = (float) $max;
        }

        switch (substr(rtrim($memoryLimit, 'b'), -1)) {
            case 't': $max *= 1024;
                // no break
            case 'g': $max *= 1024;
                // no break
            case 'm': $max *= 1024;
                // no break
            case 'k': $max *= 1024;
        }

        return (int) $max;
    }
}
