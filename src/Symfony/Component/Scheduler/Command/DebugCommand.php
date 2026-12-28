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

use Psr\Clock\ClockInterface;
use Symfony\Component\Clock\DatePoint;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Exception\InvalidArgumentException;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\NullOutput;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Scheduler\RecurringMessage;
use Symfony\Component\Scheduler\Schedule;
use Symfony\Contracts\Cache\ItemInterface;
use Symfony\Contracts\Service\ServiceProviderInterface;

/**
 * Command to list/debug schedules.
 *
 * @author Kevin Bond <kevinbond@gmail.com>
 */
#[AsCommand(name: 'debug:scheduler', description: 'List schedules and their recurring messages')]
final class DebugCommand extends Command
{
    private array $scheduleNames;

    public function __construct(private ServiceProviderInterface $schedules, private ?ClockInterface $clock = null)
    {
        $this->scheduleNames = array_keys($this->schedules->getProvidedServices());

        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('schedule', InputArgument::OPTIONAL | InputArgument::IS_ARRAY, \sprintf('The schedule name (one of "%s")', implode('", "', $this->scheduleNames)), null, $this->scheduleNames)
            ->addOption('date', null, InputOption::VALUE_REQUIRED, 'The date to use for the next run date', 'now')
            ->addOption('next', null, InputOption::VALUE_REQUIRED, 'Show up to this many runs per recurring message, in chronological order')
            ->addOption('until', null, InputOption::VALUE_REQUIRED, 'Preview runs up to and including this date (up to 1000 per message unless --next is given)')
            ->addOption('all', null, InputOption::VALUE_NONE, 'Display all recurring messages, including the terminated ones')
            ->addOption('sort', null, InputOption::VALUE_NONE, 'Sort recurring messages by next run date')
            ->addOption('format', null, InputOption::VALUE_REQUIRED, 'The output format ("txt" or "json")', 'txt', ['txt', 'json'])
            ->setHelp(<<<'EOF'
                The <info>%command.name%</info> lists schedules and their recurring messages:

                  <info>%command.invocation%</info>

                Or for a specific schedule only:

                  <info>%command.invocation% default</info>

                You can also specify a date to use for the next run date:

                  <info>%command.invocation% --date=2025-10-18</info>

                To preview the next five runs of each task or the runs in a time range:

                  <info>%command.invocation% --next=5</info>
                  <info>%command.invocation% --date=2027-01-01 --until=2027-01-02</info>

                Relative end dates are resolved from --date. Run times with jitter are estimates.

                To also display the terminated recurring messages, use the <info>--all</info> option:

                  <info>%command.invocation% --all</info>

                To sort the displayed recurring messages by their next run date, use the <info>--sort</info> option:

                  <info>%command.invocation% --sort</info>

                When combined with <info>--all</info>, rows with no next run date are listed first.

                The <info>--format</info> option specifies the format of the command output:

                  <info>%command.invocation% --format=json</info>

                EOF
            )
        ;
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $format = $input->getOption('format');
        if (!\in_array($format, ['txt', 'json'], true)) {
            throw new InvalidArgumentException('Supported formats are "txt" and "json".');
        }

        $json = 'json' === $format;
        $io = new SymfonyStyle($input, $json ? new NullOutput() : $output);
        $data = ['schedules' => []];
        $io->title('Scheduler');

        if (!$names = $input->getArgument('schedule') ?: $this->scheduleNames) {
            $io->error('No schedules found.');

            if ($json) {
                self::writeJson($output, $data);
            }

            return 2;
        }

        $dateOption = $input->getOption('date');
        $date = new DatePoint($dateOption, new \DateTimeZone(date_default_timezone_get()), $this->clock?->now() ?? \DateTimeImmutable::createFromTimestamp(microtime(true)));
        if ('now' !== $dateOption) {
            $io->comment(\sprintf('All next run dates computed from %s.', $date->format('r')));
        }

        $until = $input->getOption('until');
        $until = null === $until ? null : new DatePoint($until, $date->getTimezone(), $date);
        $next = $input->getOption('next');
        $limit = $next ?? ($until ? 1000 : 1);
        if (false === $limit = filter_var($limit, \FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])) {
            $io->error('The "--next" option must be a positive integer.');

            return self::INVALID;
        }

        foreach ($names as $name) {
            $io->section($name);

            /** @var Schedule $schedule */
            $schedule = $this->schedules->get($name)->getSchedule();
            if (!$messages = $schedule->getRecurringMessages()) {
                $io->warning(\sprintf('No recurring messages found for schedule "%s".', $name));
                $data['schedules'][] = ['name' => $name, 'messages' => []];

                continue;
            }
            $effectiveDate = $date;
            if ('now' === $dateOption && null !== $checkpoint = self::getStatefulCheckpointTime($schedule, $name)) {
                $effectiveDate = $checkpoint;
                $io->comment(\sprintf('Schedule "%s" is stateful: next run dates computed from stored checkpoint %s.', $name, $effectiveDate->format('r')));
            }

            $recurringMessages = [];
            $cut = false;
            foreach ($messages as $message) {
                $cursor = $effectiveDate;
                for ($i = 0; $i < $limit; ++$i) {
                    $row = self::renderRecurringMessage($message, $cursor, $date, 0 === $i && $input->getOption('all'));
                    if (null === $row || ($until && $row[2] > $until) || ($i && $row[2] <= $cursor)) {
                        break;
                    }
                    $recurringMessages[] = $row;
                    if (null === $row[2] || $row[2] <= $cursor) {
                        break;
                    }
                    $cursor = $row[2];
                }
                $cut = $cut || $i === $limit;
            }

            if (null !== $next || $until || $input->getOption('sort')) {
                usort($recurringMessages, static fn (array $a, array $b): int => $a[2] <=> $b[2]);
            }

            if ($json) {
                $data['schedules'][] = [
                    'name' => $name,
                    'messages' => \array_map(static fn (array $row): array => ['trigger' => $row[0], 'provider' => $row[1], 'next_run' => $row[2]?->format('Y-m-d\TH:i:s.uP')], array_values($recurringMessages)),
                ];

                continue;
            }

            $io->table(
                ['Trigger', 'Provider', 'Next Run On', 'Next Run In'],
                \array_map(static fn (array $row): array => [$row[0], $row[1], $row[2]?->format('r') ?? '-', self::formatDateInterval($row[3]) ?? '-'], $recurringMessages),
            );

            if ($cut && $until && null === $next) {
                $io->warning(\sprintf('The list stops after %d runs per recurring message. Use the "--next" option to change this limit.', $limit));
            }
        }

        if ($json) {
            self::writeJson($output, $data);
        }

        return 0;
    }

    /**
     * Returns a stateful schedule's last-run time, read from its cache without populating it.
     *
     * This mirrors the worker's checkpoint storage (key and `[\DateTimeImmutable $time, int $index,
     * \DateTimeImmutable $from]` tuple, owned by {@see \Symfony\Component\Scheduler\Generator\Checkpoint}).
     * It is a best-effort base date for the displayed next runs, not an exact replay of the worker;
     * anything unexpected falls back to `null` so `debug:scheduler` keeps using `now` instead of crashing.
     */
    private static function getStatefulCheckpointTime(Schedule $schedule, string $name): ?\DateTimeImmutable
    {
        if (!$state = $schedule->getState()) {
            return null;
        }

        $checkpoint = $state->get('scheduler_checkpoint_'.$name, static function (ItemInterface $item, bool &$save) {
            $save = false;

            return null;
        });

        if (!\is_array($checkpoint)) {
            return null;
        }

        return ($checkpoint[0] ?? null) instanceof \DateTimeImmutable ? $checkpoint[0] : null;
    }

    /**
     * @return array{0:string,1:string,2:\DateTimeImmutable|null,3:\DateInterval|null}|null
     */
    private static function renderRecurringMessage(RecurringMessage $recurringMessage, \DateTimeImmutable $date, \DateTimeImmutable $now, bool $all): ?array
    {
        $trigger = $recurringMessage->getTrigger();

        $next = $trigger->getNextRunDate($date);
        if (null === $next && !$all) {
            return null;
        }

        $provider = $recurringMessage->getProvider();
        $description = $provider instanceof \Stringable ? (string) $provider : $provider->getId();

        return [(string) $trigger, $description, $next, $next ? $now->diff($next) : null];
    }

    private static function writeJson(OutputInterface $output, array $data): void
    {
        $output->writeln(json_encode($data, \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES | \JSON_INVALID_UTF8_SUBSTITUTE), OutputInterface::OUTPUT_RAW);
    }

    private static function formatDateInterval(?\DateInterval $interval): ?string
    {
        if (null === $interval) {
            return null;
        }

        // same unit vocabulary as Helper::formatTime(), which stops at days
        $units = [
            'y' => 'y',
            'm' => 'mo',
            'd' => 'd',
            'h' => 'h',
            'i' => 'min',
            's' => 's',
        ];

        $parts = [];
        foreach ($units as $property => $unit) {
            if ('s' === $property || 0 === $value = $interval->$property) {
                continue;
            }

            $parts[] = $value.' '.$unit;
        }

        // seconds carry the fraction, so that a sub-second interval is not reported as zero
        if (0 < $seconds = round($interval->s + $interval->f, 3)) {
            $parts[] = rtrim(rtrim(\sprintf('%.3F', $seconds), '0'), '.').' s';
        }

        if (!$parts) {
            return '0 s';
        }

        // a next run date in the past means the schedule is overdue
        return ($interval->invert ? '-' : '').implode(', ', $parts);
    }
}
