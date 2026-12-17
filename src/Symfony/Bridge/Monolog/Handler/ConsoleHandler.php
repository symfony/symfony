<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Bridge\Monolog\Handler;

use Monolog\Formatter\FormatterInterface;
use Monolog\Formatter\LineFormatter;
use Monolog\Handler\AbstractProcessingHandler;
use Monolog\Level;
use Monolog\LogRecord;
use Symfony\Bridge\Monolog\Formatter\ConsoleFormatter;
use Symfony\Component\Console\ConsoleEvents;
use Symfony\Component\Console\Event\ConsoleCommandEvent;
use Symfony\Component\Console\Event\ConsoleTerminateEvent;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\VarDumper\Dumper\CliDumper;

/**
 * Writes logs to the console output depending on its verbosity setting.
 *
 * It is disabled by default and gets activated as soon as a command is executed.
 * Instead of listening to the console events, the output can also be set manually.
 *
 * The minimum logging level at which this handler will be triggered depends on the
 * verbosity setting of the console output. The default mapping is:
 * - OutputInterface::VERBOSITY_NORMAL will show all WARNING and higher logs
 * - OutputInterface::VERBOSITY_VERBOSE (-v) will show all NOTICE and higher logs
 * - OutputInterface::VERBOSITY_VERY_VERBOSE (-vv) will show all INFO and higher logs
 * - OutputInterface::VERBOSITY_DEBUG (-vvv) will show all DEBUG and higher logs, i.e. all logs
 *
 * This mapping can be customized with the $verbosityLevelMap constructor parameter.
 *
 * Logs can also be restricted to a subset of channels with the SYMFONY_CONSOLE_LOG_CHANNELS
 * environment variable, which takes a comma-separated list of channels and is read when a
 * command runs. Prefixing every channel with `!` excludes them instead. Included and excluded
 * channels cannot be combined.
 *
 * @author Tobias Schultze <http://tobion.de>
 */
final class ConsoleHandler extends AbstractProcessingHandler implements EventSubscriberInterface
{
    private array $verbosityLevelMap = [
        OutputInterface::VERBOSITY_QUIET => Level::Error,
        OutputInterface::VERBOSITY_NORMAL => Level::Warning,
        OutputInterface::VERBOSITY_VERBOSE => Level::Notice,
        OutputInterface::VERBOSITY_VERY_VERBOSE => Level::Info,
        OutputInterface::VERBOSITY_DEBUG => Level::Debug,
    ];

    private ?InputInterface $input = null;
    private int $nestedCommandDepth = 0;

    /** @var array<string, true> */
    private array $channels = [];
    private bool $excludeChannels = false;

    /**
     * @param OutputInterface|null $output            The console output to use (the handler remains disabled when passing null
     *                                                until the output is set, e.g. by using console events)
     * @param bool                 $bubble            Whether the messages that are handled can bubble up the stack
     * @param array                $verbosityLevelMap Array that maps the OutputInterface verbosity to a minimum logging
     *                                                level (leave empty to use the default mapping)
     */
    public function __construct(
        private ?OutputInterface $output = null,
        bool $bubble = true,
        array $verbosityLevelMap = [],
        private readonly array $consoleFormatterOptions = [],
        private readonly bool $interactiveOnly = false,
    ) {
        parent::__construct(Level::Debug, $bubble);

        if ($verbosityLevelMap) {
            $this->verbosityLevelMap = $verbosityLevelMap;
        }
    }

    public function isHandling(LogRecord $record): bool
    {
        return
            $this->updateLevel()
            && parent::isHandling($record)
            && $this->isHandlingChannel($record->channel)
            && (!$this->interactiveOnly || $this->input?->isInteractive())
        ;
    }

    public function getBubble(): bool
    {
        if ($this->interactiveOnly && $this->input?->isInteractive()) {
            return false;
        }

        return parent::getBubble();
    }

    public function handle(LogRecord $record): bool
    {
        if (!$this->isHandling($record)) {
            return false;
        }

        parent::handle($record);

        return !$this->getBubble();
    }

    public function setInput(InputInterface $input): void
    {
        $this->input = $input;
    }

    /**
     * Sets the console output to use for printing logs.
     */
    public function setOutput(OutputInterface $output): void
    {
        $this->output = $output;
    }

    /**
     * Disables the output.
     */
    public function close(): void
    {
        $this->input = null;
        $this->nestedCommandDepth = 0;
        $this->output = null;

        parent::close();
    }

    /**
     * Before a command is executed, the handler gets activated and the console output
     * is set in order to know where to write the logs.
     */
    public function onCommand(ConsoleCommandEvent $event): void
    {
        $this->setInput($event->getInput());

        if (1 !== ++$this->nestedCommandDepth) {
            return;
        }

        if (\is_string($channels = $_ENV['SYMFONY_CONSOLE_LOG_CHANNELS'] ?? $_SERVER['SYMFONY_CONSOLE_LOG_CHANNELS'] ?? getenv('SYMFONY_CONSOLE_LOG_CHANNELS'))) {
            $this->setChannels(explode(',', $channels));
        }

        $output = $event->getOutput();
        if ($output instanceof ConsoleOutputInterface) {
            $output = $output->getErrorOutput();
        }

        $this->setOutput($output);
    }

    /**
     * After a command has been executed, it disables the output.
     */
    public function onTerminate(ConsoleTerminateEvent $event): void
    {
        if ($this->nestedCommandDepth && !--$this->nestedCommandDepth) {
            $this->close();
        }
    }

    public static function getSubscribedEvents(): array
    {
        return [
            ConsoleEvents::COMMAND => ['onCommand', 255],
            ConsoleEvents::TERMINATE => ['onTerminate', -255],
        ];
    }

    protected function write(LogRecord $record): void
    {
        // at this point we've determined for sure that we want to output the record, so use the output's own verbosity
        $this->output->write((string) $record->formatted, false, $this->output->getVerbosity());
    }

    protected function getDefaultFormatter(): FormatterInterface
    {
        if (!class_exists(CliDumper::class)) {
            return new LineFormatter();
        }
        if (!$this->output) {
            return new ConsoleFormatter($this->consoleFormatterOptions);
        }

        return new ConsoleFormatter(array_replace([
            'colors' => $this->output->isDecorated(),
            'multiline' => OutputInterface::VERBOSITY_DEBUG <= $this->output->getVerbosity(),
        ], $this->consoleFormatterOptions));
    }

    /**
     * @param string[] $channels
     */
    private function setChannels(array $channels): void
    {
        $this->channels = [];
        $this->excludeChannels = false;

        foreach ($channels as $channel) {
            if ('' === $channel = trim($channel)) {
                continue;
            }

            if ($exclude = str_starts_with($channel, '!')) {
                $channel = substr($channel, 1);
            }

            if ($this->channels && $exclude !== $this->excludeChannels) {
                throw new \InvalidArgumentException('Cannot combine included and excluded channels in "SYMFONY_CONSOLE_LOG_CHANNELS".');
            }

            $this->excludeChannels = $exclude;
            $this->channels[$channel] = true;
        }
    }

    private function isHandlingChannel(string $channel): bool
    {
        if (!$this->channels) {
            return true;
        }

        return $this->excludeChannels !== isset($this->channels[$channel]);
    }

    /**
     * Updates the logging level based on the verbosity setting of the console output.
     *
     * @return bool Whether the handler is enabled and verbosity is not set to quiet
     */
    private function updateLevel(): bool
    {
        if (null === $this->output) {
            return false;
        }

        $verbosity = $this->output->getVerbosity();
        if (isset($this->verbosityLevelMap[$verbosity])) {
            $this->setLevel($this->verbosityLevelMap[$verbosity]);
        } elseif (OutputInterface::VERBOSITY_SILENT === $verbosity) {
            return false;
        } else {
            $this->setLevel(Level::Debug);
        }

        return true;
    }
}
