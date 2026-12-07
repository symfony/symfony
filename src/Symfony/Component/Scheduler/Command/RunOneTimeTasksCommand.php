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
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Scheduler\Exception\InvalidArgumentException;
use Symfony\Component\Scheduler\OneTimeTask\OneTimeTaskRunner;
use Symfony\Component\Scheduler\OneTimeTask\OneTimeTaskState;

/**
 * Dispatches the one-time tasks that did not run in this environment yet.
 *
 * @author Oskar Stark <oskarstark@googlemail.com>
 */
#[AsCommand(name: 'scheduler:run-one-time-tasks', description: 'Run the one-time tasks that did not run in this environment yet')]
final class RunOneTimeTasksCommand extends Command
{
    public function __construct(
        private readonly OneTimeTaskRunner $runner,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('id', InputArgument::OPTIONAL | InputArgument::IS_ARRAY, 'The ids of the tasks to consider, all the tasks when omitted', [], fn (): array => array_map(strval(...), array_keys($this->runner->getTasks())))
            ->addOption('force', null, InputOption::VALUE_NONE, 'Also run the given tasks that ran, failed or were skipped already')
            ->addOption('skip', null, InputOption::VALUE_NONE, 'Record the tasks as skipped instead of running them')
            ->setHelp(<<<'EOF'
                The <info>%command.name%</info> command dispatches the one-time tasks that have no record
                in this environment, in the order of their ids. Run it after each deployment:

                  <info>%command.invocation%</info>

                Each task is dispatched once, even when the command runs on several servers at the same time.
                A task whose message is sent to a transport runs in a worker, which records its outcome;
                the other tasks run before the command returns.

                A task whose message cannot be dispatched, as when its transport is down, did not run:
                it stays pending and the next run of the command dispatches it again.

                A task that ran before something else failed, as a message it dispatched to be handled after it,
                is done: the failure is reported and the task is not dispatched again.

                A task that ran and failed is not dispatched again. Once its cause is fixed, name the task and
                use the <info>--force</info> option to run it again:

                  <info>%command.invocation% --force 2026-12-backfill-document-titles</info>

                Use the <info>--skip</info> option to record the tasks as skipped without running them,
                as when an environment is created from scratch and has nothing to catch up with:

                  <info>%command.invocation% --skip</info>

                The command returns a non-zero status when a task cannot be dispatched, or when it fails
                before the command returns.

                EOF
            )
        ;
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $ids = $input->getArgument('id');
        $force = $input->getOption('force');

        if ($input->getOption('skip')) {
            if ($force) {
                throw new InvalidArgumentException('The "--force" and "--skip" options cannot be used together.');
            }

            if (!$records = $this->runner->skip($ids)) {
                $io->info('No pending one-time task to skip.');

                return Command::SUCCESS;
            }

            $io->listing(array_map(static fn (int|string $id): string => OutputFormatter::escape((string) $id), array_keys($records)));
            $io->success(\sprintf('Recorded %d one-time task%s as skipped.', \count($records), 1 === \count($records) ? '' : 's'));

            return Command::SUCCESS;
        }

        if ($force && !$ids) {
            throw new InvalidArgumentException('The "--force" option requires the ids of the tasks to run again.');
        }

        $errors = [];

        if (!($records = $this->runner->run($ids, $force, $errors)) && !$errors) {
            $io->info($ids ? 'No pending one-time task among the given ones; use the "--force" option to run a task again.' : 'No pending one-time task.');

            return Command::SUCCESS;
        }

        $failed = 0;
        $lines = [];

        foreach ($records as $id => $record) {
            if (OneTimeTaskState::Failed === $record->state) {
                ++$failed;
                $lines[] = \sprintf('<error>%s: failed</error> (%s)', OutputFormatter::escape((string) $id), OutputFormatter::escape($record->error ?? 'unknown error'));
            } elseif ($error = $errors[$id] ?? null) {
                $lines[] = \sprintf('%s: <info>%s</info>, <error>then failed</error> (%s)', OutputFormatter::escape((string) $id), $record->state->value, OutputFormatter::escape(OneTimeTaskRunner::describeError($error)));
            } else {
                $lines[] = \sprintf('%s: <info>%s</info>', OutputFormatter::escape((string) $id), $record->state->value);
            }
        }

        $pending = array_diff_key($errors, $records);

        foreach ($pending as $id => $error) {
            $lines[] = \sprintf('<error>%s: not dispatched</error> (%s)', OutputFormatter::escape((string) $id), OutputFormatter::escape($error::class.': '.$error->getMessage()));
        }

        $io->listing($lines);

        if ($pending) {
            $io->error(\sprintf('%d one-time task%s could not be dispatched and stay%s pending: the next run dispatches %s again.', \count($pending), 1 === \count($pending) ? '' : 's', 1 === \count($pending) ? 's' : '', 1 === \count($pending) ? 'it' : 'them'));
        }

        if ($after = \count($errors) - \count($pending)) {
            $io->error(\sprintf('%d one-time task%s ran before something else failed: %s not dispatched again.', $after, 1 === $after ? '' : 's', 1 === $after ? 'it is' : 'they are'));
        }

        if ($failed) {
            $io->error(\sprintf('%d of %d one-time task%s failed; fix the cause, then run %s again with the "--force" option.', $failed, \count($records), 1 === \count($records) ? '' : 's', 1 === $failed ? 'it' : 'them'));
        }

        if ($errors || $failed) {
            return Command::FAILURE;
        }

        $io->success(\sprintf('Dispatched %d one-time task%s.', \count($records), 1 === \count($records) ? '' : 's'));

        return Command::SUCCESS;
    }
}
