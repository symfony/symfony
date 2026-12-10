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
use Symfony\Component\Console\Helper\Dumper;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Messenger\Exception\MessageDecodingFailedException;
use Symfony\Component\Messenger\History\HistoryEntry;
use Symfony\Component\Messenger\History\HistoryStoreInterface;
use Symfony\Component\Messenger\Transport\Serialization\SerializerInterface;

/**
 * @author Oskar Stark <oskarstark@googlemail.com>
 */
#[AsCommand(name: 'messenger:history:show', description: 'Show the messages that the workers handled')]
final class HistoryShowCommand extends Command
{
    public function __construct(
        private HistoryStoreInterface $store,
        private SerializerInterface $serializer,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->setDefinition([
                new InputArgument('id', InputArgument::OPTIONAL, 'Specific history entry to show'),
                new InputOption('max', null, InputOption::VALUE_REQUIRED, 'Maximum number of entries to list', 50),
                new InputOption('class-filter', null, InputOption::VALUE_REQUIRED, 'Filter by a specific class name'),
            ])
            ->setHelp(<<<'EOF'
                The <info>%command.name%</info> command lists the latest attempts of the workers to handle a message,
                whether they succeeded or failed:

                    <info>%command.invocation%</info>

                The listing can be narrowed down to a specific message class:

                    <info>%command.invocation% --class-filter='App\Message\SendEmail'</info>

                Or look at a specific entry by its id, and add <info>-vv</info> to see the message itself:

                    <info>%command.invocation% {id} -vv</info>
                EOF
            )
        ;
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        if (null === $id = $input->getArgument('id')) {
            $this->listEntries($io, (int) $input->getOption('max'), $input->getOption('class-filter'));

            return 0;
        }

        if (null !== $input->getOption('class-filter')) {
            throw new RuntimeException('You cannot specify a history entry id when using the "--class-filter" option.');
        }

        if (null === $entry = $this->store->find($id)) {
            throw new RuntimeException(\sprintf('The history entry "%s" was not found.', $id));
        }

        $this->showEntry($io, $entry);

        return 0;
    }

    private function listEntries(SymfonyStyle $io, int $max, ?string $classFilter): void
    {
        if ($max < 1) {
            throw new RuntimeException('The "--max" option must be a positive integer.');
        }

        $rows = [];
        foreach ($this->store->all($max, $classFilter) as $entry) {
            $rows[] = [
                OutputFormatter::escape((string) $entry->id),
                OutputFormatter::escape($entry->messageClass),
                OutputFormatter::escape($entry->transportName),
                $entry->handledAt->format('Y-m-d H:i:s'),
                $entry->duration.' ms',
                null === $entry->error ? '<info>handled</info>' : '<error>failed</error>',
                null === $entry->encodedEnvelope ? 'no' : 'yes',
            ];
        }

        if (!$rows) {
            $io->success('No handled messages were found.');

            return;
        }

        $io->table(['Id', 'Class', 'Transport', 'Handled at', 'Duration', 'Result', 'Replayable'], $rows);

        if (\count($rows) === $max) {
            $io->comment(\sprintf('Showing the %d latest entries.', $max));
        }

        $io->comment('Run <comment>messenger:history:show {id} -vv</comment> to see the details of an entry, and <comment>messenger:history:replay {id}</comment> to dispatch its message again.');
    }

    private function showEntry(SymfonyStyle $io, HistoryEntry $entry): void
    {
        $io->title('Handled Message Details');

        $io->table([], [
            ['Id', OutputFormatter::escape((string) $entry->id)],
            ['Class', OutputFormatter::escape($entry->messageClass)],
            ['Transport', OutputFormatter::escape($entry->transportName)],
            ['Handled at', $entry->handledAt->format('Y-m-d H:i:s')],
            ['Duration', $entry->duration.' ms'],
            ['Retry', (string) $entry->retryCount],
            ['Result', null === $entry->error ? 'handled' : 'failed'],
            ['Error', OutputFormatter::escape($entry->error ?? '')],
        ]);

        if (null === $entry->encodedEnvelope) {
            $io->comment('The message was not kept, so it cannot be shown nor replayed.');

            return;
        }

        if (!$io->isVeryVerbose()) {
            $io->writeln(' Re-run command with <info>-vv</info> to see the message.');

            return;
        }

        $message = $this->serializer->decode($entry->encodedEnvelope)->getMessage();

        if ($message instanceof MessageDecodingFailedException) {
            $io->getErrorStyle()->error('The message could not be decoded: '.$message->getMessage());

            return;
        }

        $io->title('Message:');
        $io->writeln((new Dumper($io))($message), OutputInterface::OUTPUT_RAW);
    }
}
