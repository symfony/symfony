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

use Psr\Container\ContainerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Completion\CompletionInput;
use Symfony\Component\Console\Completion\CompletionSuggestions;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Messenger\Exception\InvalidArgumentException;
use Symfony\Component\Messenger\Transport\Receiver\MessageCountAwareInterface;
use Symfony\Component\Messenger\Transport\Receiver\QueueStatsAwareInterface;

/**
 * @author Kévin Thérage <therage.kevin@gmail.com>
 */
#[AsCommand(name: 'messenger:stats', description: 'Show the message count for one or more transports')]
class StatsCommand extends Command
{
    public function __construct(
        private ContainerInterface $transportLocator,
        private array $transportNames = [],
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('transport_names', InputArgument::IS_ARRAY | InputArgument::OPTIONAL, 'List of transports\' names')
            ->addOption('format', '', InputOption::VALUE_REQUIRED, \sprintf('The output format ("%s")', implode('", "', $this->getAvailableFormatOptions())), 'txt')
            ->setHelp(<<<EOF
                The <info>%command.name%</info> command counts the messages for all the transports:

                    <info>%command.invocation%</info>

                Or specific transports only:

                    <info>%command.invocation% <transportNames></info>

                The command also shows the age in seconds of the oldest ready message
                and the numbers of delayed and in-flight messages for transports that provide them.

                The <info>--format</info> option specifies the format of the command output:

                  <info>%command.invocation% --format=json</info>
                  <info>%command.invocation% --format=openmetrics</info>

                EOF
            )
        ;
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $errorIo = $io->getErrorStyle();

        $format = $input->getOption('format');
        if (!\in_array($format, $this->getAvailableFormatOptions(), true)) {
            throw new InvalidArgumentException('Invalid output format.');
        }

        $transportNames = $this->transportNames;
        if ($input->getArgument('transport_names')) {
            $transportNames = $input->getArgument('transport_names');
        }

        if ('openmetrics' === $format) {
            $transportNames = array_unique($transportNames);
        }

        $outputTable = [];
        $uncountableTransports = [];
        foreach ($transportNames as $transportName) {
            if (!$this->transportLocator->has($transportName)) {
                if ($this->formatSupportsWarnings($format)) {
                    $errorIo->warning(\sprintf('The "%s" transport does not exist.', $transportName));
                }

                continue;
            }
            $transport = $this->transportLocator->get($transportName);
            if (!$transport instanceof MessageCountAwareInterface) {
                $uncountableTransports[] = $transportName;

                continue;
            }
            $outputTable[] = [$transportName, $transport instanceof QueueStatsAwareInterface ? $transport->getQueueStats() : ['count' => $transport->getMessageCount()]];
        }

        match ($format) {
            'txt' => $this->outputText($io, $errorIo, $outputTable, $uncountableTransports),
            'json' => $this->outputJson($io, $outputTable, $uncountableTransports),
            'openmetrics' => $this->outputOpenMetrics($output, $outputTable),
        };

        return 0;
    }

    private function outputText(SymfonyStyle $io, SymfonyStyle $errorIo, array $outputTable, array $uncountableTransports): void
    {
        $rows = [];
        foreach ($outputTable as [$name, $stats]) {
            $rows[] = [
                OutputFormatter::escape($name),
                $stats['count'],
                isset($stats['oldest_ready_age']) ? $stats['oldest_ready_age'].' s' : '-',
                $stats['delayed'] ?? '-',
                $stats['in_flight'] ?? '-',
            ];
        }
        $io->table(['Transport', 'Count', 'Oldest ready', 'Delayed', 'In flight'], $rows);

        if ($uncountableTransports) {
            $errorIo->note(\sprintf('Unable to get message count for the following transports: "%s".', implode('", "', $uncountableTransports)));
        }
    }

    private function outputJson(SymfonyStyle $io, array $outputTable, array $uncountableTransports): void
    {
        $output = ['transports' => []];
        foreach ($outputTable as [$transportName, $stats]) {
            $output['transports'][$transportName] = $stats;
        }

        if ($uncountableTransports) {
            $output['uncountable_transports'] = $uncountableTransports;
        }

        $io->writeln(json_encode($output, \JSON_PRETTY_PRINT | \JSON_INVALID_UTF8_SUBSTITUTE), OutputInterface::OUTPUT_RAW);
    }

    private function outputOpenMetrics(OutputInterface $output, array $outputTable): void
    {
        $transports = [];
        foreach ($outputTable as [$name, $stats]) {
            if (!preg_match('//u', $name)) {
                throw new InvalidArgumentException('Transport names must be valid UTF-8 for OpenMetrics output.');
            }

            $transports[strtr($name, ['\\' => '\\\\', '"' => '\\"', "\n" => '\n'])] = $stats;
        }

        foreach ([
            'count' => 'symfony_messenger_messages_ready',
            'delayed' => 'symfony_messenger_messages_delayed',
            'in_flight' => 'symfony_messenger_messages_in_flight',
            'oldest_ready_age' => 'symfony_messenger_oldest_message_age_seconds',
        ] as $key => $metric) {
            $samples = '';
            foreach ($transports as $name => $stats) {
                if (isset($stats[$key])) {
                    $samples .= \sprintf("%s{transport=\"%s\"} %d\n", $metric, $name, $stats[$key]);
                }
            }

            if ('' !== $samples) {
                $output->write("# TYPE $metric gauge\n".$samples, false, OutputInterface::OUTPUT_RAW);
            }
        }

        $output->write("# EOF\n", false, OutputInterface::OUTPUT_RAW);
    }

    private function formatSupportsWarnings(string $format): bool
    {
        return 'txt' === $format;
    }

    public function complete(CompletionInput $input, CompletionSuggestions $suggestions): void
    {
        if ($input->mustSuggestOptionValuesFor('format')) {
            $suggestions->suggestValues($this->getAvailableFormatOptions());
        }
    }

    /** @return list<'txt'|'json'|'openmetrics'> */
    private function getAvailableFormatOptions(): array
    {
        return ['txt', 'json', 'openmetrics'];
    }
}
