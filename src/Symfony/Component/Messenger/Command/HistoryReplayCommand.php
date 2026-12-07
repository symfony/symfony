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

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Exception\RuntimeException;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\MessageDecodingFailedException;
use Symfony\Component\Messenger\History\HistoryStoreInterface;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\MessageDecodingFailedStamp;
use Symfony\Component\Messenger\Transport\Serialization\SerializerInterface;

/**
 * @author Oskar Stark <oskarstark@googlemail.com>
 */
#[AsCommand(name: 'messenger:history:replay', description: 'Dispatch again messages that the workers handled')]
final class HistoryReplayCommand extends Command
{
    public function __construct(
        private HistoryStoreInterface $store,
        private SerializerInterface $serializer,
        private MessageBusInterface $bus,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->setDefinition([
                new InputArgument('id', InputArgument::IS_ARRAY | InputArgument::REQUIRED, 'History entries of the messages to dispatch again'),
                new InputOption('force', null, InputOption::VALUE_NONE, 'Force action without confirmation'),
            ])
            ->setHelp(<<<'EOF'
                The <info>%command.name%</info> command dispatches again the message of one or more history entries:

                    <info>%command.invocation% {id1} {id2}</info>

                Each message is dispatched as a new one: it is routed as any message the application dispatches,
                and its handlers run again, whatever the result of the recorded attempt was. No entry is replayed
                when one of them cannot be: its message was not kept, or it does not decode to the recorded class anymore.
                EOF
            )
        ;
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $envelopes = [];
        foreach (array_unique($input->getArgument('id')) as $id) {
            $envelopes[$id] = $this->decode($id);
        }

        foreach ($envelopes as $id => $envelope) {
            $io->writeln(\sprintf(' * <info>%s</info> %s', OutputFormatter::escape((string) $id), OutputFormatter::escape($envelope->getMessage()::class)));
        }

        if (!$input->getOption('force') && !$io->confirm(1 === \count($envelopes) ? 'Do you want to dispatch this message again?' : 'Do you want to dispatch these messages again?', false)) {
            return 0;
        }

        foreach ($envelopes as $envelope) {
            $this->bus->dispatch($envelope);
        }

        $io->success(1 === \count($envelopes) ? 'The message was dispatched again.' : \sprintf('%d messages were dispatched again.', \count($envelopes)));

        return 0;
    }

    private function decode(string $id): Envelope
    {
        if (null === $entry = $this->store->find($id)) {
            throw new RuntimeException(\sprintf('The history entry "%s" was not found.', $id));
        }

        if (null === $entry->encodedEnvelope) {
            throw new RuntimeException(\sprintf('The history entry "%s" cannot be replayed: its message was not kept.', $id));
        }

        $envelope = $this->serializer->decode($entry->encodedEnvelope);
        $message = $envelope->getMessage();

        if ($message instanceof MessageDecodingFailedException) {
            throw new RuntimeException(\sprintf('The history entry "%s" cannot be replayed: "%s"', $id, $message->getMessage()));
        }

        if ($message::class !== $entry->messageClass || $envelope->last(MessageDecodingFailedStamp::class)) {
            throw new RuntimeException(\sprintf('The history entry "%s" cannot be replayed: its message does not decode to "%s" anymore.', $id, $entry->messageClass));
        }

        return $envelope;
    }
}
