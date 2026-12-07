<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Scheduler\Command;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Scheduler\OneTimeTask\OneTimeTaskRunner;
use Symfony\Component\Scheduler\OneTimeTask\OneTimeTaskState;
use Symfony\Component\Scheduler\OneTimeTask\Store\OneTimeTaskStoreInterface;

/**
 * Lists the one-time tasks and their state in this environment.
 *
 * @author Oskar Stark <oskarstark@googlemail.com>
 */
#[AsCommand(name: 'debug:one-time-tasks', description: 'List the one-time tasks and their state in this environment')]
final class DebugOneTimeTasksCommand extends Command
{
    public function __construct(
        private readonly OneTimeTaskRunner $runner,
        private readonly OneTimeTaskStoreInterface $store,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->setHelp(<<<'EOF'
                The <info>%command.name%</info> command lists the one-time tasks declared in the code
                and what this environment remembers of them:

                  <info>%command.invocation%</info>

                A task is <comment>pending</comment> until it is dispatched, then <comment>dispatched</comment> until a worker
                reports that it is <comment>done</comment> or <comment>failed</comment>; it can also be recorded as <comment>skipped</comment>.
                A task whose message could not be dispatched is still <comment>pending</comment>.

                The tasks that were removed from the code are listed as long as their record exists.

                EOF
            )
        ;
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $tasks = $this->runner->getTasks();
        $records = $this->store->all();

        if (!$tasks && !$records) {
            $io->info('No one-time task is declared.');

            return Command::SUCCESS;
        }

        $ids = array_map(strval(...), array_keys($tasks + $records));
        sort($ids, \SORT_STRING);

        $timezone = new \DateTimeZone(date_default_timezone_get());
        $rows = [];
        $failures = [];

        foreach ($ids as $id) {
            $record = $records[$id] ?? null;

            if (isset($tasks[$id])) {
                $message = $tasks[$id] instanceof Envelope ? $tasks[$id]->getMessage() : $tasks[$id];
                $task = OutputFormatter::escape($message instanceof \Stringable ? (string) $message : $message::class);
            } else {
                $task = '<comment>no longer declared</comment>';
            }

            $rows[] = [
                OutputFormatter::escape($id),
                $task,
                $record?->state->value ?? 'pending',
                $record?->updatedAt->setTimezone($timezone)->format('Y-m-d H:i:s') ?? '-',
            ];

            if (OneTimeTaskState::Failed === $record?->state) {
                $failures[] = OutputFormatter::escape(\sprintf('%s: %s', $id, $record->error ?? 'unknown error'));
            }
        }

        $io->table(['Id', 'Task', 'State', 'Since'], $rows);

        if ($failures) {
            $io->section('Failures');
            $io->listing($failures);
        }

        return Command::SUCCESS;
    }
}
