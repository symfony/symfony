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
use Symfony\Component\Clock\DatePoint;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Completion\CompletionInput;
use Symfony\Component\Console\Completion\CompletionSuggestions;
use Symfony\Component\Console\Exception\RuntimeException;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Helper\Dumper;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Question\ChoiceQuestion;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\ErrorHandler\Exception\FlattenException;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\InvalidArgumentException;
use Symfony\Component\Messenger\Exception\MessageDecodingFailedException;
use Symfony\Component\Messenger\Failure\FailedMessageFilter;
use Symfony\Component\Messenger\Failure\FailedMessageRepository;
use Symfony\Component\Messenger\Stamp\ErrorDetailsStamp;
use Symfony\Component\Messenger\Stamp\MessageDecodingFailedStamp;
use Symfony\Component\Messenger\Stamp\NonSendableStampInterface;
use Symfony\Component\Messenger\Stamp\RedeliveryStamp;
use Symfony\Component\Messenger\Stamp\SentToFailureTransportStamp;
use Symfony\Component\Messenger\Transport\Serialization\PhpSerializer;
use Symfony\Component\VarDumper\Caster\Caster;
use Symfony\Component\VarDumper\Caster\TraceStub;
use Symfony\Component\VarDumper\Cloner\ClonerInterface;
use Symfony\Component\VarDumper\Cloner\Stub;
use Symfony\Component\VarDumper\Cloner\VarCloner;
use Symfony\Contracts\Service\ServiceProviderInterface;

/**
 * @author Ryan Weaver <ryan@symfonycasts.com>
 *
 * @internal
 */
abstract class AbstractFailedMessagesCommand extends Command
{
    protected const DEFAULT_TRANSPORT_OPTION = 'choose';

    protected FailedMessageRepository $repository;

    public function __construct(
        ?string $globalFailureReceiverName,
        /**
         * @var ServiceProviderInterface<\Symfony\Component\Messenger\Transport\Receiver\ReceiverInterface>
         */
        protected ServiceProviderInterface $failureTransports,
        protected ?PhpSerializer $phpSerializer = null,
        private ?ClockInterface $clock = null,
    ) {
        parent::__construct();

        $this->repository = new FailedMessageRepository($failureTransports, $globalFailureReceiverName, $phpSerializer);
    }

    protected function getGlobalFailureReceiverName(): ?string
    {
        return $this->repository->getGlobalTransportName();
    }

    protected function displaySingleMessage(Envelope $envelope, SymfonyStyle $io, ?SymfonyStyle $errorIo = null): void
    {
        $errorIo ??= $io->getErrorStyle();

        $io->title('Failed Message Details');

        $messageClass = $envelope->getMessage()::class;
        $lastErrorDetailsStamp = $envelope->last(ErrorDetailsStamp::class);
        $lastMessageDecodingFailed = MessageDecodingFailedException::class === $messageClass || $envelope->last(MessageDecodingFailedStamp::class);

        $rows = [
            ['Class', OutputFormatter::escape($messageClass)],
        ];

        if (null !== $id = FailedMessageRepository::getMessageId($envelope)) {
            $rows[] = ['Message Id', OutputFormatter::escape((string) $id)];
        }

        if (!$sentToFailureTransportStamp = $envelope->last(SentToFailureTransportStamp::class)) {
            $errorIo->warning('Message does not appear to have been sent to this transport after failing');
        } else {
            $rows = array_merge($rows, [
                ['Failed at', $envelope->last(RedeliveryStamp::class)?->getRedeliveredAt()->format('Y-m-d H:i:s') ?? ''],
                ['Error', OutputFormatter::escape($lastErrorDetailsStamp?->getExceptionMessage() ?? '')],
                ['Error Code', OutputFormatter::escape((string) ($lastErrorDetailsStamp?->getExceptionCode() ?? ''))],
                ['Error Class', OutputFormatter::escape($lastErrorDetailsStamp?->getExceptionClass() ?? '(unknown)')],
                ['Transport', OutputFormatter::escape((string) $sentToFailureTransportStamp->getOriginalReceiverName())],
            ]);
        }

        $io->table([], $rows);

        $redeliveryStamps = $envelope->all(RedeliveryStamp::class);
        $io->writeln(' Message history:');
        foreach ($redeliveryStamps as $redeliveryStamp) {
            $io->writeln(\sprintf('  * Message failed at <info>%s</info> and was redelivered', $redeliveryStamp->getRedeliveredAt()->format('Y-m-d H:i:s')));
        }
        $io->newLine();

        if ($io->isVeryVerbose()) {
            $io->title('Message:');
            if ($lastMessageDecodingFailed) {
                $errorIo->error('The message could not be decoded. See below an APPROXIMATIVE representation of the class.');
            }
            $dump = new Dumper($io, null, $this->createCloner());
            $io->writeln($dump($envelope->getMessage()), OutputInterface::OUTPUT_RAW);
            $io->title('Stamps:');
            $stamps = array_merge([], ...array_values($envelope->withoutStampsOfType(NonSendableStampInterface::class)->withoutAll(ErrorDetailsStamp::class)->all()));
            $io->writeln($stamps ? $dump($stamps) : '(no data)', OutputInterface::OUTPUT_RAW);
            $io->title('Exception:');
            $flattenException = $lastErrorDetailsStamp?->getFlattenException();
            $io->writeln(null === $flattenException ? '(no data)' : $dump($flattenException), OutputInterface::OUTPUT_RAW);
        } else {
            if ($lastMessageDecodingFailed) {
                $errorIo->error('The message could not be decoded.');
            }
            $io->writeln(' Re-run command with <info>-vv</info> to see more message & error details.');
        }
    }

    protected function printPendingMessagesMessage(?string $failureTransportName, SymfonyStyle $io): void
    {
        if (null === $count = $this->repository->count($failureTransportName)) {
            return;
        }

        if (1 === $count) {
            $io->writeln('There is <info>1</info> message pending in the failure transport.');
        } else {
            $io->writeln(\sprintf('There are <info>%d</info> messages pending in the failure transport.', $count));
        }
    }

    /**
     * @param bool $hasIds Whether explicit message ids were given, which the filters cannot be combined with
     */
    protected function getFilter(InputInterface $input, bool $hasIds): FailedMessageFilter
    {
        $filter = new FailedMessageFilter(
            $input->getOption('class-filter'),
            $this->getDateOption($input, 'failed-after'),
            $this->getDateOption($input, 'failed-before'),
            $input->getOption('exception-filter'),
            $input->getOption('receiver-filter'),
        );

        if ($hasIds && !$filter->isEmpty()) {
            throw new RuntimeException('You cannot specify message ids when using the "--class-filter", "--exception-filter", "--receiver-filter", "--failed-after" or "--failed-before" options.');
        }

        return $filter;
    }

    private function getDateOption(InputInterface $input, string $option): ?\DateTimeImmutable
    {
        if (null === $value = $input->getOption($option)) {
            return null;
        }

        try {
            return new DatePoint($value, null, $this->clock?->now() ?? \DateTimeImmutable::createFromTimestamp(microtime(true))->setTimezone(new \DateTimeZone(date_default_timezone_get())));
        } catch (\DateMalformedStringException $e) {
            throw new InvalidArgumentException(\sprintf('The value of the "--%s" option is not a valid date: "%s".', $option, $value), previous: $e);
        }
    }

    private function createCloner(): ?ClonerInterface
    {
        if (!class_exists(VarCloner::class)) {
            return null;
        }

        $cloner = new VarCloner();
        $cloner->addCasters([FlattenException::class => static function (FlattenException $flattenException, array $a, Stub $stub): array {
            $stub->class = $flattenException->getClass();

            return [
                Caster::PREFIX_VIRTUAL.'message' => $flattenException->getMessage(),
                Caster::PREFIX_VIRTUAL.'code' => $flattenException->getCode(),
                Caster::PREFIX_VIRTUAL.'file' => $flattenException->getFile(),
                Caster::PREFIX_VIRTUAL.'line' => $flattenException->getLine(),
                Caster::PREFIX_VIRTUAL.'trace' => new TraceStub($flattenException->getTrace()),
                Caster::PREFIX_VIRTUAL.'previous' => $flattenException->getPrevious(),
            ];
        }]);

        return $cloner;
    }

    protected function printWarningAvailableFailureTransports(SymfonyStyle $io, ?string $failureTransportName): void
    {
        $failureTransports = $this->repository->getTransportNames();
        $failureTransportsCount = \count($failureTransports);
        if ($failureTransportsCount > 1) {
            $io->writeln([
                \sprintf('> Loading messages from the <info>global</info> failure transport <info>%s</info>.', OutputFormatter::escape((string) $failureTransportName)),
                '> To use a different failure transport, pass <info>--transport=</info>.',
                \sprintf('> Available failure transports are: <info>%s</info>', implode(', ', \array_map(OutputFormatter::escape(...), $failureTransports))),
                "\n",
            ]);
        }
    }

    protected function interactiveChooseFailureTransport(SymfonyStyle $io): string
    {
        $failedTransports = $this->repository->getTransportNames();
        $question = new ChoiceQuestion('Select failed transport:', $failedTransports, 0);
        $question->setMultiselect(false);

        return $io->askQuestion($question);
    }

    public function complete(CompletionInput $input, CompletionSuggestions $suggestions): void
    {
        if ($input->mustSuggestOptionValuesFor('transport')) {
            $suggestions->suggestValues($this->repository->getTransportNames());

            return;
        }

        if ($input->mustSuggestArgumentValuesFor('id')) {
            $transport = $input->getOption('transport');
            $transport = self::DEFAULT_TRANSPORT_OPTION === $transport ? $this->getGlobalFailureReceiverName() : $transport;

            if (!$this->repository->supportsListing($transport)) {
                return;
            }

            $ids = [];
            foreach ($this->repository->all($transport, limit: 50) as $envelope) {
                $ids[] = FailedMessageRepository::getMessageId($envelope);
            }
            $suggestions->suggestValues($ids);

            return;
        }

        parent::complete($input, $suggestions);
    }
}
