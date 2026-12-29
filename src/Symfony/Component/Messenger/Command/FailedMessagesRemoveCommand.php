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
use Symfony\Component\Console\Exception\RuntimeException;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Messenger\Failure\FailedMessageRepository;

/**
 * @author Ryan Weaver <ryan@symfonycasts.com>
 */
#[AsCommand(name: 'messenger:failed:remove', description: 'Remove given messages from the failure transport')]
class FailedMessagesRemoveCommand extends AbstractFailedMessagesCommand
{
    protected function configure(): void
    {
        $this
            ->setDefinition([
                new InputArgument('id', InputArgument::OPTIONAL | InputArgument::IS_ARRAY, 'Specific message id(s) to remove'),
                new InputOption('all', null, InputOption::VALUE_NONE, 'Remove all failed messages from the transport'),
                new InputOption('force', null, InputOption::VALUE_NONE, 'Force the operation without confirmation'),
                new InputOption('transport', null, InputOption::VALUE_REQUIRED, 'Use a specific failure transport', self::DEFAULT_TRANSPORT_OPTION),
                new InputOption('show-messages', null, InputOption::VALUE_NONE, 'Display messages before removing it (if multiple ids are given)'),
                new InputOption('class-filter', null, InputOption::VALUE_REQUIRED, 'Filter by a specific class name'),
                new InputOption('exception-filter', null, InputOption::VALUE_REQUIRED, 'Filter by the exact class of the last recorded exception'),
                new InputOption('receiver-filter', null, InputOption::VALUE_REQUIRED, 'Filter by the name of the original receiver'),
                new InputOption('failed-after', null, InputOption::VALUE_REQUIRED, 'Only select messages that failed at or after this date; messages with no known failure time are never selected'),
                new InputOption('failed-before', null, InputOption::VALUE_REQUIRED, 'Only select messages that failed at or before this date; messages with no known failure time are never selected'),
            ])
            ->setHelp(<<<'EOF'
                The <info>%command.name%</info> removes given messages that are pending in the failure transport.

                    <info>%command.invocation% {id1} [{id2} ...]</info>

                The specific ids can be found via the messenger:failed:show command.

                You can remove all failed messages from the failure transport by using the "--all" option:

                    <info>%command.invocation% --all</info>

                Instead of ids, messages can be selected by class name, exception class, original receiver and failure time:

                    <info>%command.invocation% --class-filter='App\Message\SendEmail'</info>
                    <info>%command.invocation% --exception-filter='App\Exception\ServiceUnavailableException'</info>
                    <info>%command.invocation% --receiver-filter=orders</info>
                    <info>%command.invocation% --failed-after='-1 hour'</info>
                    <info>%command.invocation% --failed-after='2024-05-01 08:00' --failed-before='2024-05-01 09:30'</info>

                The "--failed-after" and "--failed-before" options accept any expression supported by
                DateTimeImmutable and both bounds are inclusive. The failure time comes from the message
                history, so messages that were never redelivered are never selected by these options.

                Filters cannot be combined with message ids nor with the "--all" option, and the number of
                matching messages is confirmed before anything is removed.
                EOF
            )
        ;
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $errorIo = $io->getErrorStyle();

        $ids = (array) $input->getArgument('id');
        $filter = $this->getFilter($input, (bool) $ids);
        $hasFilters = !$filter->isEmpty();

        $failureTransportName = $input->getOption('transport');
        if (self::DEFAULT_TRANSPORT_OPTION === $failureTransportName) {
            $failureTransportName = $this->getGlobalFailureReceiverName();
        }

        $shouldForce = $input->getOption('force');
        $shouldDeleteAllMessages = $input->getOption('all');

        $idsCount = \count($ids);

        if (!$this->repository->supportsListing($failureTransportName)) {
            throw new RuntimeException(\sprintf('The "%s" receiver does not support removing specific messages.', $failureTransportName));
        }

        if ($shouldDeleteAllMessages && $hasFilters) {
            throw new RuntimeException('You cannot use the "--all" option together with the "--class-filter", "--exception-filter", "--receiver-filter", "--failed-after" or "--failed-before" options.');
        }

        if ($hasFilters) {
            $ids = [];
            foreach ($this->repository->all($failureTransportName, $filter) as $envelope) {
                $ids[] = FailedMessageRepository::getMessageId($envelope);
            }
            $idsCount = \count($ids);

            if (!$idsCount) {
                throw new RuntimeException('No failed messages were found with this filter.');
            }

            if (!$io->confirm(\sprintf('Can you confirm you want to remove %d message%s?', $idsCount, 1 === $idsCount ? '' : 's'))) {
                return 0;
            }
        }

        if (!$shouldDeleteAllMessages && !$idsCount) {
            throw new RuntimeException('Please specify at least one message id. If you want to remove all failed messages, use the "--all" option.');
        } elseif ($shouldDeleteAllMessages && $idsCount) {
            throw new RuntimeException('You cannot specify message ids when using the "--all" option.');
        }

        $shouldDisplayMessages = $input->getOption('show-messages') || 1 === $idsCount;

        if ($shouldDeleteAllMessages) {
            $this->removeAllMessages($failureTransportName, $io, $errorIo, $shouldForce, $shouldDisplayMessages);
        } else {
            $this->removeMessagesById($ids, $failureTransportName, $io, $errorIo, $shouldForce, $shouldDisplayMessages);
        }

        return 0;
    }

    private function removeMessagesById(array $ids, string $failureTransportName, SymfonyStyle $io, SymfonyStyle $errorIo, bool $shouldForce, bool $shouldDisplayMessages): void
    {
        foreach ($ids as $id) {
            $envelope = $this->repository->find($id, $failureTransportName);

            if (null === $envelope) {
                $errorIo->error(\sprintf('The message with id "%s" was not found.', $id));
                continue;
            }

            if ($shouldDisplayMessages) {
                $this->displaySingleMessage($envelope, $io, $errorIo);
            }

            if ($shouldForce || $errorIo->confirm('Do you want to permanently remove this message?', false)) {
                $this->repository->remove($envelope, $failureTransportName);

                $io->success(\sprintf('Message with id %s removed.', $id));
            } else {
                $errorIo->note(\sprintf('Message with id %s not removed.', $id));
            }
        }
    }

    private function removeAllMessages(string $failureTransportName, SymfonyStyle $io, SymfonyStyle $errorIo, bool $shouldForce, bool $shouldDisplayMessages): void
    {
        if (!$shouldForce) {
            if (null !== $pending = $this->repository->count($failureTransportName)) {
                $question = \sprintf('Do you want to permanently remove all (%d) messages?', $pending);
            } else {
                $question = 'Do you want to permanently remove all failed messages?';
            }

            if (!$errorIo->confirm($question, false)) {
                return;
            }
        }

        $count = 0;
        foreach ($this->repository->all($failureTransportName) as $envelope) {
            if ($shouldDisplayMessages) {
                $this->displaySingleMessage($envelope, $io, $errorIo);
            }

            $this->repository->remove($envelope, $failureTransportName);
            ++$count;
        }

        $errorIo->note(\sprintf('%d messages were removed.', $count));
    }
}
