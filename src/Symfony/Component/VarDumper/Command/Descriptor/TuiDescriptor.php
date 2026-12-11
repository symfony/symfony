<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\VarDumper\Command\Descriptor;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Tui\Ansi\AnsiUtils;
use Symfony\Component\Tui\Event\InputEvent;
use Symfony\Component\Tui\Input\Key;
use Symfony\Component\Tui\Input\Keybindings;
use Symfony\Component\Tui\Tui;
use Symfony\Component\Tui\Widget\Util\StringUtils;
use Symfony\Component\VarDumper\Cloner\Data;
use Symfony\Component\VarDumper\Server\TuiDumpServer;

/**
 * @author Peter Dietrich <pd@pd-it.de>
 *
 * @internal
 */
final class TuiDescriptor implements DumpDescriptorInterface
{
    private int $count = 0;
    private ?TuiDumpWidget $widget = null;
    private ?TuiDumpRenderer $renderer = null;

    public function run(string $host, SymfonyStyle $io): int
    {
        if (!class_exists(Tui::class)) {
            $io->error('Install the "symfony/tui" component to use the "tui" format.');

            return Command::FAILURE;
        }

        if (!stream_isatty(\STDIN) || !stream_isatty(\STDOUT)) {
            $io->error('The "tui" format requires an interactive terminal.');

            return Command::FAILURE;
        }

        $this->count = 0;
        $this->widget = new TuiDumpWidget();
        $this->listen($host, $io);

        return Command::SUCCESS;
    }

    private function listen(string $host, OutputInterface $output): void
    {
        $navigation = [Key::UP, Key::DOWN, Key::LEFT, Key::RIGHT, Key::ENTER, Key::PAGE_UP, Key::PAGE_DOWN, Key::shift(Key::UP), Key::shift(Key::DOWN)];
        $keys = new Keybindings([
            'quit' => ['q'],
            'interrupt' => [Key::ctrl('c')],
            'limit' => ['l'],
            'help' => ['?'],
            'closeHelp' => [Key::ESCAPE],
            'copy' => ['c'],
        ] + array_combine($navigation, array_map(static fn (string $key): array => [$key], $navigation)));
        $tui = new Tui(keybindings: $keys);
        $tui->add($this->widget);
        $tui->addListener(function (InputEvent $event) use ($keys, $tui, $navigation): void {
            if (!$keys->matches($event->getData(), 'interrupt') && $this->widget->handleLimitInput($event->getData())) {
                $event->stopPropagation();
                $tui->requestRender();

                return;
            }

            if ($keys->matches($event->getData(), 'quit') || $keys->matches($event->getData(), 'interrupt')) {
                $event->stopPropagation();
                $tui->stop();

                return;
            }

            if ($keys->matches($event->getData(), 'limit')) {
                $event->stopPropagation();
                $this->widget->openLimitInput();
                $tui->requestRender();

                return;
            }

            if (($keys->matches($event->getData(), 'closeHelp') || $keys->matches($event->getData(), 'copy'))
                && $this->widget->closeCopyPreview()
            ) {
                $event->stopPropagation();
                $tui->requestRender();

                return;
            }

            if ($keys->matches($event->getData(), 'help')
                || '?' === $keys->getParser()->decodePrintable($event->getData())
                || ($this->widget->isHelpVisible() && $keys->matches($event->getData(), 'closeHelp'))
            ) {
                $event->stopPropagation();
                $this->widget->closeCopyPreview();
                $this->widget->toggleHelp();
                $tui->requestRender();

                return;
            }

            if ($keys->matches($event->getData(), 'copy')) {
                $event->stopPropagation();
                if (!$this->widget->isHelpVisible() && null !== $value = $this->widget->getSelectedCopyText()) {
                    $tui->getTerminal()->write("\033]52;c;".base64_encode($value)."\007");
                    $this->widget->showCopyPreview($value);
                    $tui->requestRender();
                }

                return;
            }

            foreach ($navigation as $key) {
                if ($keys->matches($event->getData(), $key)) {
                    $event->stopPropagation();
                    $terminal = $tui->getTerminal();
                    $this->widget->navigate($key, $terminal->getColumns(), $terminal->getRows());
                    $tui->requestRender();

                    return;
                }
            }
        });

        (new TuiDumpServer())->run($host, function (Data $data, array $context, int $clientId) use ($output, $tui): void {
            $this->describe($output, $data, $context, $clientId);
            $tui->requestRender();
        }, static function () use ($tui): void {
            $terminal = $tui->getTerminal();
            // Use the alternate screen buffer to preserve the shell's contents.
            $terminal->write("\033[?1049h");
            try {
                $terminal->clearScreen();
                $tui->run();
            } finally {
                $terminal->write("\033[?1049l");
            }
        });
    }

    public function describe(OutputInterface $output, Data $data, array $context, int $clientId): void
    {
        $this->widget ??= new TuiDumpWidget();
        $this->renderer ??= new TuiDumpRenderer();
        $source = $context['source'] ?? [];
        if (isset($source['name'], $source['line']) && \is_string($source['name']) && \is_int($source['line'])) {
            $label = $source['name'].':'.$source['line'];
        } else {
            $label = $context['cli']['command_line'] ?? $context['request']['uri'] ?? '';
        }
        $title = \is_string($label) ? StringUtils::stripControlBytes(StringUtils::sanitizeUtf8(str_replace(["\r", "\n", "\t"], ' ', $label))) : '';
        if ($this->widget->isFull()) {
            if ('' === $title) {
                $title = AnsiUtils::stripAnsiCodes($this->renderer->render($data->withMaxDepth(0))->label);
            }
            $this->widget->showIgnoredDump($title);

            return;
        }

        $dump = $this->renderer->render($data);
        $dump->context = '#'.++$this->count;
        if ('' !== $title) {
            $dump->context .= ' '.$title;
        }
        $this->widget->append($dump);
    }
}
