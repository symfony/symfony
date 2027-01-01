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

use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\SignalableCommandInterface;
use Symfony\Component\Console\Exception\RuntimeException;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Helper\CommandInvocation;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\SignalRegistry\SignalRegistry;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\EventDispatcher\ScopedEventDispatcher;
use Symfony\Component\Messenger\Event\WorkerMessageReceivedEvent;
use Symfony\Component\Messenger\Event\WorkerMessageSkipEvent;
use Symfony\Component\Messenger\EventListener\StopWorkerOnMessageLimitListener;
use Symfony\Component\Messenger\Failure\FailedMessageRepository;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Symfony\Component\Messenger\Stamp\SentToFailureTransportStamp;
use Symfony\Component\Messenger\Stamp\TrustStamp;
use Symfony\Component\Messenger\Transport\Receiver\ListableReceiverInterface;
use Symfony\Component\Messenger\Transport\Receiver\ReceiverInterface;
use Symfony\Component\Messenger\Transport\Receiver\SingleMessageReceiver;
use Symfony\Component\Messenger\Transport\Serialization\PhpSerializer;
use Symfony\Component\Messenger\Worker;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Symfony\Contracts\EventDispatcher\ListenerIntrospectionInterface;
use Symfony\Contracts\Service\ServiceProviderInterface;

/**
 * @author Ryan Weaver <ryan@symfonycasts.com>
 */
#[AsCommand(name: 'messenger:failed:retry', description: 'Retry one or more messages from the failure transport')]
class FailedMessagesRetryCommand extends AbstractFailedMessagesCommand implements SignalableCommandInterface
{
    private const DEFAULT_KEEPALIVE_INTERVAL = 5;

    private array $skippedIds = [];
    private bool $shouldStop = false;
    private bool $forceExit = false;
    private bool $redispatchFailed = false;
    private ?float $redispatchInterval = null;
    private ?float $lastRedispatch = null;
    private Clock $redispatchClock;
    private ?Worker $worker = null;
    private ScopedEventDispatcher $scopedDispatcher;

    public function __construct(
        ?string $globalReceiverName,
        ServiceProviderInterface $failureTransports,
        private MessageBusInterface $messageBus,
        private EventDispatcherInterface&ListenerIntrospectionInterface $eventDispatcher,
        private ?LoggerInterface $logger = null,
        ?PhpSerializer $phpSerializer = null,
        private ?array $signals = null,
        ?ClockInterface $clock = null,
    ) {
        $this->redispatchClock = new Clock($clock);
        parent::__construct($globalReceiverName, $failureTransports, $phpSerializer, $clock);
    }

    protected function configure(): void
    {
        $this
            ->setDefinition([
                new InputArgument('id', InputArgument::IS_ARRAY, 'Specific message id(s) to retry'),
                new InputOption('force', null, InputOption::VALUE_NONE, 'Force action without confirmation'),
                new InputOption('redispatch', null, InputOption::VALUE_NONE, 'Redispatch messages to their configured transport instead of handling them synchronously'),
                new InputOption('max-rate', null, InputOption::VALUE_REQUIRED, 'Maximum number of redispatch attempts per second'),
                new InputOption('transport', null, InputOption::VALUE_REQUIRED, 'Use a specific failure transport', self::DEFAULT_TRANSPORT_OPTION),
                new InputOption('keepalive', null, InputOption::VALUE_REQUIRED, 'Whether to use the transport\'s keepalive mechanism if implemented', self::DEFAULT_KEEPALIVE_INTERVAL),
                new InputOption('max', null, InputOption::VALUE_REQUIRED, 'Maximum number of matching messages to select for retry'),
                new InputOption('class-filter', null, InputOption::VALUE_REQUIRED, 'Filter by a specific class name'),
                new InputOption('exception-filter', null, InputOption::VALUE_REQUIRED, 'Filter by the exact class of the last recorded exception'),
                new InputOption('receiver-filter', null, InputOption::VALUE_REQUIRED, 'Filter by the name of the original receiver'),
                new InputOption('failed-after', null, InputOption::VALUE_REQUIRED, 'Only select messages that failed at or after this date; messages with no known failure time are never selected'),
                new InputOption('failed-before', null, InputOption::VALUE_REQUIRED, 'Only select messages that failed at or before this date; messages with no known failure time are never selected'),
            ])
            ->setHelp(<<<'EOF'
                The <info>%command.name%</info> retries message in the failure transport.

                    <info>%command.invocation%</info>

                The command will interactively ask if each message should be retried,
                discarded or skipped.

                Some transports support retrying a specific message id, which comes
                from the <info>messenger:failed:show</info> command.

                    <info>%command.invocation% {id}</info>

                Or pass multiple ids at once to process multiple messages:

                <info>%command.invocation% {id1} {id2} {id3}</info>

                Add "--redispatch" to send selected messages through the bus again, allowing
                their configured transport to process them instead of this command:

                    <info>%command.invocation% {id1} {id2} --force --redispatch</info>

                Use "--max-rate" with "--redispatch" to space out attempts, including failed ones.
                The limit applies to this command only:

                    <info>%command.invocation% --redispatch --force --max-rate=100 --max=10000</info>

                Instead of ids, messages can be selected by class name, exception class, original receiver and failure time:

                    <info>%command.invocation% --class-filter='App\Message\SendEmail'</info>
                    <info>%command.invocation% --exception-filter='App\Exception\ServiceUnavailableException'</info>
                    <info>%command.invocation% --receiver-filter=orders</info>
                    <info>%command.invocation% --failed-after='-1 hour'</info>
                    <info>%command.invocation% --failed-after='2024-05-01 08:00' --failed-before='2024-05-01 09:30'</info>

                The "--failed-after" and "--failed-before" options accept any expression supported by
                DateTimeImmutable and both bounds are inclusive. The failure time comes from the message
                history, so messages that were never redelivered are never selected by these options.

                Use "--max" to select a batch of matching messages from a transport that supports listing:

                    <info>%command.invocation% --failed-before='-1 hour' --max=100 --redispatch --force</info>

                Filters and "--max" cannot be combined with message ids. Add "--force" to retry every matching message
                without being asked about each of them.

                EOF
            )
        ;
    }

    protected function initialize(InputInterface $input, OutputInterface $output): void
    {
        if ($input->hasParameterOption('--keepalive')) {
            $this->getApplication()->setAlarmInterval((int) ($input->getOption('keepalive') ?? self::DEFAULT_KEEPALIVE_INTERVAL));
        }
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $ids = $input->getArgument('id');
        $filter = $this->getFilter($input, (bool) $ids);

        $this->lastRedispatch = $this->redispatchInterval = null;
        if (null !== $maxRate = $input->getOption('max-rate')) {
            if (!$input->getOption('redispatch')) {
                throw new RuntimeException('The "--max-rate" option requires "--redispatch".');
            }
            if (false === $maxRate = filter_var($maxRate, \FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])) {
                throw new RuntimeException('The "--max-rate" option must be a positive integer.');
            }

            $this->redispatchInterval = 1 / $maxRate;
        }

        $max = $input->getOption('max');
        if (null !== $max) {
            if ($ids) {
                throw new RuntimeException('You cannot specify message ids when using the "--max" option.');
            }
            if (false === $max = filter_var($max, \FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])) {
                throw new RuntimeException('The "--max" option must be a positive integer.');
            }
        }

        $this->scopedDispatcher = new ScopedEventDispatcher($this->eventDispatcher);
        $this->scopedDispatcher->addSubscriber(new StopWorkerOnMessageLimitListener(1));

        $io = new SymfonyStyle($input, $output);
        $errorIo = $io->getErrorStyle();
        $errorIo->comment('Quit this command with CONTROL-C.');
        if (!$output->isVeryVerbose()) {
            $errorIo->comment('Re-run the command with a -vv option to see logs about consumed messages.');
        }

        $failureTransportName = $input->getOption('transport');
        if (self::DEFAULT_TRANSPORT_OPTION === $failureTransportName) {
            $this->printWarningAvailableFailureTransports($errorIo, $this->getGlobalFailureReceiverName());
        }
        if ('' === $failureTransportName || null === $failureTransportName) {
            $failureTransportName = $this->interactiveChooseFailureTransport($errorIo);
        }
        $failureTransportName = self::DEFAULT_TRANSPORT_OPTION === $failureTransportName ? $this->getGlobalFailureReceiverName() : $failureTransportName;

        $this->printPendingMessagesMessage($failureTransportName, $io);

        $io->writeln(\sprintf('To retry all the messages, run <comment>%s %s</comment>', CommandInvocation::formatEscaped('messenger:consume'), OutputFormatter::escape((string) $failureTransportName)));

        $shouldForce = $input->getOption('force');
        $shouldRedispatch = $input->getOption('redispatch');

        if (null !== $max || !$filter->isEmpty()) {
            if (!$this->repository->supportsListing($failureTransportName)) {
                throw new RuntimeException(\sprintf('The "%s" receiver does not support %s.', $failureTransportName, $filter->isEmpty() ? 'the "--max" option' : 'filtering messages'));
            }

            $ids = [];
            foreach ($this->repository->all($failureTransportName, $filter, $max) as $envelope) {
                $ids[] = FailedMessageRepository::getMessageId($envelope);
            }

            if (!$ids && $filter->isEmpty()) {
                $io->success('No failed messages were found.');

                return 0;
            }

            if (!$ids) {
                throw new RuntimeException('No failed messages were found with this filter.');
            }
        }

        if (!$ids) {
            if (!$input->isInteractive()) {
                throw new RuntimeException('Message id must be passed when in non-interactive mode.');
            }

            $this->runInteractive($failureTransportName, $io, $errorIo, $shouldForce, $shouldRedispatch);

            return 0;
        }

        $this->retrySpecificIds($failureTransportName, $ids, $io, $errorIo, $shouldForce, $shouldRedispatch);

        if (!$this->shouldStop && !$this->redispatchFailed) {
            $io->success('All done!');
        }

        return 0;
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
            $this->logger?->info('Sending keepalive request.', ['transport_names' => $this->worker->getMetadata()->getTransportNames()]);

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

        return $this->forceExit ? 0 : false;
    }

    private function runInteractive(string $failureTransportName, SymfonyStyle $io, SymfonyStyle $errorIo, bool $shouldForce, bool $shouldRedispatch): void
    {
        $receiver = $this->repository->getReceiver($failureTransportName);
        $count = 0;
        $this->skippedIds = [];
        if ($receiver instanceof ListableReceiverInterface) {
            // for listable receivers, find the messages one-by-one
            // this avoids using get(), which for some less-robust
            // transports (like Doctrine), will cause the message
            // to be temporarily "acked", even if the user aborts
            // handling the message
            while (!$this->shouldStop) {
                $envelopes = [];
                foreach ($this->repository->all($failureTransportName, limit: \count($this->skippedIds) + 1) as $envelope) {
                    if (isset($this->skippedIds[(string) FailedMessageRepository::getMessageId($envelope)])) {
                        continue;
                    }

                    ++$count;
                    $envelopes[] = $envelope;
                    break;
                }

                // break the loop if all messages are consumed
                if (!$envelopes) {
                    break;
                }

                $this->retrySpecificEnvelopes($envelopes, $failureTransportName, $io, $errorIo, $shouldForce, $shouldRedispatch);
            }
        } else {
            // get() and ask messages one-by-one
            $count = $this->runWorker($failureTransportName, $receiver, $io, $errorIo, $shouldForce, $shouldRedispatch);
        }

        // avoid success message if nothing was processed
        if (1 <= $count && !$this->shouldStop && !$this->redispatchFailed) {
            $io->success('All failed messages have been handled, removed or skipped!');
        }
    }

    private function runWorker(string $failureTransportName, ReceiverInterface $receiver, SymfonyStyle $io, SymfonyStyle $errorIo, bool $shouldForce, bool $shouldRedispatch): int
    {
        $count = 0;
        $listener = function (WorkerMessageReceivedEvent $messageReceivedEvent) use ($failureTransportName, $io, $errorIo, $receiver, $shouldForce, $shouldRedispatch, &$count) {
            ++$count;
            $envelope = $messageReceivedEvent->getEnvelope();

            $this->displaySingleMessage($envelope, $io, $errorIo);

            $this->forceExit = true;
            try {
                $choice = $shouldForce ? 'retry' : $errorIo->choice('Please select an action', ['retry', 'delete', 'skip'], 'retry');
                $shouldHandle = 'retry' === $choice;
            } finally {
                $this->forceExit = false;
            }

            if ($shouldHandle) {
                if ($shouldRedispatch) {
                    $messageReceivedEvent->shouldHandle(false);

                    $this->waitForRedispatch();

                    try {
                        $this->messageBus->dispatch(FailedMessageRepository::prepareForRedispatch($envelope));
                    } catch (\Throwable $e) {
                        // the message is left on the failure transport so that
                        // it can be redispatched once the cause is fixed
                        $this->redispatchFailed = true;
                        $errorIo->error(\sprintf('The message could not be redispatched and was kept in the failure transport: %s', $e->getMessage()));

                        return;
                    }

                    // ack the original envelope: the failure transport needs the
                    // stamps that were stripped from the redispatched one
                    $receiver->ack($envelope);
                }

                return;
            }

            if ('skip' === $choice) {
                if (!$this->scopedDispatcher->hasListeners(WorkerMessageSkipEvent::class)) {
                    throw new RuntimeException('Cannot requeue the skipped message because no skip listener is registered.');
                }

                // the worker adds the ReceivedStamp after this listener: without a TrustStamp, the message would look dispatched in this process
                $skipped = $envelope->last(TrustStamp::class) ? $envelope : $envelope->with(TrustStamp::untrusted());
                $event = $this->scopedDispatcher->dispatch(new WorkerMessageSkipEvent($skipped->with(new ReceivedStamp($failureTransportName)), $envelope->last(SentToFailureTransportStamp::class)?->getOriginalReceiverName() ?? $failureTransportName));
                $this->skippedIds[(string) FailedMessageRepository::getMessageId($event->getEnvelope())] = true;
            }

            $messageReceivedEvent->shouldHandle(false);
            $receiver->reject($envelope);
        };
        $this->scopedDispatcher->addListener(WorkerMessageReceivedEvent::class, $listener);

        $this->worker = new Worker(
            [$failureTransportName => $receiver],
            $this->messageBus,
            $this->scopedDispatcher,
            $this->logger
        );
        if ($this->shouldStop) {
            $this->worker->stop();
        }

        try {
            $this->worker->run();
        } finally {
            $this->worker = null;
            $this->scopedDispatcher->removeListener(WorkerMessageReceivedEvent::class, $listener);
        }

        return $count;
    }

    private function waitForRedispatch(): void
    {
        if (null === $this->redispatchInterval) {
            return;
        }

        $now = (float) $this->redispatchClock->now()->format('U.u');
        if (null !== $this->lastRedispatch) {
            $deadline = min($this->lastRedispatch, $now) + $this->redispatchInterval;
            // A keepalive signal can interrupt the sleep.
            while ($now < $deadline) {
                $this->redispatchClock->sleep($deadline - $now);
                $before = $now;
                $now = (float) $this->redispatchClock->now()->format('U.u');
                if ($now <= $before) {
                    break;
                }
            }
        }
        $this->lastRedispatch = $now;
    }

    private function retrySpecificIds(string $failureTransportName, array $ids, SymfonyStyle $io, SymfonyStyle $errorIo, bool $shouldForce, bool $shouldRedispatch): void
    {
        $receiver = $this->repository->getReceiver($failureTransportName);

        if (!$receiver instanceof ListableReceiverInterface) {
            throw new RuntimeException(\sprintf('The "%s" receiver does not support retrying messages by id.', $failureTransportName));
        }

        foreach ($ids as $id) {
            $envelope = $this->repository->find($id, $failureTransportName);
            if (null === $envelope) {
                throw new RuntimeException(\sprintf('The message "%s" was not found.', $id));
            }

            $singleReceiver = new SingleMessageReceiver($receiver, $envelope);
            $this->runWorker($failureTransportName, $singleReceiver, $io, $errorIo, $shouldForce, $shouldRedispatch);

            if ($this->shouldStop) {
                break;
            }
        }
    }

    private function retrySpecificEnvelopes(array $envelopes, string $failureTransportName, SymfonyStyle $io, SymfonyStyle $errorIo, bool $shouldForce, bool $shouldRedispatch): void
    {
        $receiver = $this->repository->getReceiver($failureTransportName);

        foreach ($envelopes as $envelope) {
            $singleReceiver = new SingleMessageReceiver($receiver, $envelope);
            $this->runWorker($failureTransportName, $singleReceiver, $io, $errorIo, $shouldForce, $shouldRedispatch);

            if ($this->shouldStop) {
                break;
            }
        }
    }
}
