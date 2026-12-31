<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Notifier\Command;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Notifier\Inbox\InboxInterface;

/**
 * @author Oskar Stark <oskarstark@googlemail.com>
 */
#[AsCommand(
    name: 'notifier:inbox:prune',
    description: 'Remove old read messages from the inbox',
    help: <<<'HELP'
        The <info>%command.name%</info> command removes the messages that were read more than 30 days ago:

          <info>%command.invocation%</info>

        Use the <comment>--read-before</comment> option to choose another date:

          <info>%command.invocation% --read-before="-1 week"</info>

        Unread messages are never removed.
        HELP,
)]
final class InboxPruneCommand
{
    public function __construct(
        private InboxInterface $inbox,
    ) {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Option(description: 'Remove the messages read before this date')]
        string $readBefore = '-30 days',
    ): int {
        try {
            $date = new \DateTimeImmutable($readBefore);
        } catch (\DateMalformedStringException) {
            $io->error(\sprintf('The "--read-before" option is not a valid date: "%s".', $readBefore));

            return Command::INVALID;
        }

        // "30 days" instead of "-30 days" would remove all the read messages
        if ($date > new \DateTimeImmutable()) {
            $io->error(\sprintf('The "--read-before" option must be a date in the past, "%s" given.', $readBefore));

            return Command::INVALID;
        }

        $io->success(\sprintf('Removed %d read messages.', $this->inbox->prune($date)));

        return Command::SUCCESS;
    }
}
