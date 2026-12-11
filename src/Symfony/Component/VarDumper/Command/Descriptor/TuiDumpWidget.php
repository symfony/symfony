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

use Symfony\Component\Tui\Ansi\AnsiUtils;
use Symfony\Component\Tui\Ansi\TextWrapper;
use Symfony\Component\Tui\Input\Key;
use Symfony\Component\Tui\Render\RenderContext;
use Symfony\Component\Tui\Widget\AbstractWidget;
use Symfony\Component\Tui\Widget\InputWidget;
use Symfony\Component\Tui\Widget\Util\StringUtils;

/**
 * @author Peter Dietrich <pd@pd-it.de>
 *
 * @internal
 */
final class TuiDumpWidget extends AbstractWidget
{
    /** @var list<TuiDumpNode> */
    private array $dumps = [];
    private ?TuiDumpNode $selected = null;
    private int $selectedLine = 0;
    private int $top = 0;
    private bool $helpVisible = false;
    private int $overlayTop = 0;
    private ?string $copyPreview = null;
    private int $limit = 25;
    private ?InputWidget $limitInput = null;
    private ?TuiDumpNode $limitWarning = null;

    public function showIgnoredDump(string $title): void
    {
        $warning = new TuiDumpNode('Limit exceeded, Ignored '.$title);
        if (null !== $this->limitWarning && $this->selected === $this->limitWarning) {
            $this->selected = $warning;
        }

        $this->limitWarning = $warning;
        $this->invalidate();
    }

    public function isFull(): bool
    {
        return \count($this->dumps) >= $this->limit;
    }

    public function openLimitInput(): void
    {
        $this->limitInput = (new InputWidget())
            ->setPrompt('New limit (Enter apply, Esc cancel): ')
            ->setValue((string) $this->limit)
            ->setFocused(true)
            ->onSubmit(function (): void {
                $limit = filter_var(trim($this->limitInput->getValue()), \FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                if (false === $limit) {
                    $this->limitInput->setPrompt('Enter a positive integer: ');

                    return;
                }

                $this->limit = $limit;
                $removed = array_splice($this->dumps, $limit);
                foreach ($removed as $dump) {
                    if ($dump->contains($this->selected)) {
                        $this->selected = $this->dumps[array_key_last($this->dumps)];
                        $this->selectedLine = 0;
                        break;
                    }
                }
                if (!$this->isFull() && null !== $this->limitWarning) {
                    if ($this->selected === $this->limitWarning) {
                        $this->selected = $this->dumps[array_key_last($this->dumps)];
                        $this->selectedLine = 0;
                    }
                    $this->limitWarning = null;
                }
                $this->limitInput = null;
            })
            ->onCancel(function (): void {
                $this->limitInput = null;
            });
        $this->invalidate();
    }

    public function handleLimitInput(string $data): bool
    {
        if (null === $this->limitInput) {
            return false;
        }

        $this->limitInput->handleInput($data);
        $this->invalidate();

        return true;
    }

    public function toggleHelp(): void
    {
        $this->helpVisible = !$this->helpVisible;
        $this->overlayTop = 0;
        $this->invalidate();
    }

    public function isHelpVisible(): bool
    {
        return $this->helpVisible;
    }

    public function showCopyPreview(string $value): void
    {
        $this->copyPreview = $value;
        $this->overlayTop = 0;
        $this->invalidate();
    }

    public function closeCopyPreview(): bool
    {
        if (null === $this->copyPreview) {
            return false;
        }

        $this->copyPreview = null;
        $this->invalidate();

        return true;
    }

    public function getSelectedCopyText(): ?string
    {
        return $this->selected?->copyText;
    }

    public function append(TuiDumpNode $dump): void
    {
        if ($this->isFull()) {
            return;
        }

        $this->dumps[] = $dump;
        $this->selected ??= $dump;
        $this->invalidate();
    }

    public function navigate(string $key, int $columns, int $height): void
    {
        if ($this->helpVisible || null !== $this->copyPreview) {
            $this->overlayTop = max(0, $this->overlayTop + match ($key) {
                Key::UP => -1,
                Key::DOWN => 1,
                Key::PAGE_UP => -max(1, self::getViewportHeight($height) - 1),
                Key::PAGE_DOWN => max(1, self::getViewportHeight($height) - 1),
                default => 0,
            });
            $this->invalidate();

            return;
        }

        $rows = $this->getRows($columns);
        if (!$rows) {
            return;
        }

        $index = $this->getSelectedRowIndex($rows);
        [$node, , $parent] = $rows[$index];

        switch ($key) {
            case Key::UP:
            case Key::DOWN:
                [$this->selected, $this->selectedLine] = $rows[$index + (Key::UP === $key ? -1 : 1)] ?? $rows[$index];
                break;
            case 'shift+up':
            case 'shift+down':
                $step = 'shift+up' === $key ? -1 : 1;
                for ($target = $index + $step; isset($rows[$target]); $target += $step) {
                    [$candidate, $candidateLine] = $rows[$target];
                    if (0 === $candidateLine && $candidate !== $node && $candidate->children) {
                        $this->selected = $candidate;
                        $this->selectedLine = 0;
                        break;
                    }
                }
                break;
            case Key::PAGE_UP:
            case Key::PAGE_DOWN:
                $viewport = self::getViewportHeight($height);
                $step = max(1, $viewport - 1);
                $offset = Key::PAGE_UP === $key ? -$step : $step;
                $last = \count($rows) - 1;
                [$this->selected, $this->selectedLine] = $rows[min($last, max(0, $index + $offset))];
                $this->top = min(max(0, $last - $viewport + 1), max(0, $this->top + $offset));
                break;
            case Key::ENTER:
                if ($node->children) {
                    $node->expanded = !$node->expanded;
                    $this->selectedLine = 0;
                }
                break;
            case Key::RIGHT:
                if ($node->children) {
                    if ($node->expanded) {
                        $this->selected = $node->children[0];
                    } else {
                        $node->expanded = true;
                    }
                    $this->selectedLine = 0;
                }
                break;
            case Key::LEFT:
                if ($node->expanded) {
                    $node->expanded = false;
                    $this->selectedLine = 0;
                } elseif (null !== $parent) {
                    $this->selected = $parent;
                    $this->selectedLine = 0;
                }
                break;
        }

        $this->invalidate();
    }

    public function render(RenderContext $context): array
    {
        $height = max(1, $context->getRows());
        $footer = null !== $this->limitInput
            ? $this->limitInput->render($context)[0]
            : \sprintf('%d/%d logs - change limit with l', \count($this->dumps), $this->limit);
        if (1 === $height) {
            return [$footer];
        }

        $help = 'Up/Down navigate  Left/Right collapse/expand  ? help  q quit';
        if (null !== $this->copyPreview) {
            $value = StringUtils::stripControlBytes(StringUtils::sanitizeUtf8($this->copyPreview));
            $preview = 'Select the value in your terminal to copy it manually. c or Esc closes.'."\n\n".$value;
            $lines = $this->renderOverlay($help, $preview, $context->getColumns(), $height);

            return [...array_pad($lines, $height - 1, ''), $footer];
        }

        if ($this->helpVisible) {
            return [...array_pad($this->renderHelp($help, $context->getColumns(), $height), $height - 1, ''), $footer];
        }

        $rows = $this->getRows($context->getColumns());
        if (!$rows) {
            return [...array_pad(2 === $height ? ['Waiting for dumps...'] : [$help, 'Waiting for dumps...'], $height - 1, ''), $footer];
        }

        $showHelp = 2 < $height;
        $viewport = self::getViewportHeight($height);

        $index = $this->getSelectedRowIndex($rows);
        $this->top = min(max($this->top, $index - $viewport + 1), $index);
        $visible = array_column(\array_slice($rows, $this->top, $viewport), 3);
        $visible[$index - $this->top] = "\033[1;36m*\033[0m".substr($visible[$index - $this->top], 1);

        $lines = $showHelp ? [$help, ...$visible] : $visible;

        return [...array_pad($lines, $height - 1, ''), $footer];
    }

    /**
     * @param non-empty-list<array{TuiDumpNode, int, ?TuiDumpNode, string}> $rows
     */
    private function getSelectedRowIndex(array $rows): int
    {
        foreach ($rows as $index => [$node, $line]) {
            if ($node === $this->selected && $line === $this->selectedLine) {
                return $index;
            }
        }

        [$this->selected, $this->selectedLine] = $rows[0];

        return 0;
    }

    private function renderHelp(string $header, int $columns, int $height): array
    {
        $commands = [
            "\033[1;36mKeyboard shortcuts\033[0m",
            'Up/Down          Move one line',
            'Left/Right       Collapse/expand or move to parent/child',
            'Shift+Up/Down    Jump to the previous/next visible toggle',
            'Return           Toggle the selected branch',
            'PgUp/PgDn        Move one page',
            'c                Copy the selected scalar and toggle its preview',
            'l                Change the dump limit',
            '? / Esc          Close help',
            'q / Ctrl+C       Quit',
        ];

        return $this->renderOverlay($header, implode("\n", $commands), $columns, $height);
    }

    private function renderOverlay(string $header, string $text, int $columns, int $height): array
    {
        $lines = TextWrapper::wrapTextWithAnsi($text, max(1, $columns));
        $viewport = self::getViewportHeight($height);
        $this->overlayTop = min($this->overlayTop, max(0, \count($lines) - $viewport));
        $visible = \array_slice($lines, $this->overlayTop, $viewport);

        return 2 < $height ? [$header, ...$visible] : $visible;
    }

    private static function getViewportHeight(int $height): int
    {
        return max(1, $height - 2);
    }

    /**
     * @return list<array{TuiDumpNode, int, ?TuiDumpNode, string}>
     */
    private function getRows(int $columns): array
    {
        $rows = [];
        $selectedLine = 0;
        foreach ($this->dumps as $dump) {
            $this->appendRows($rows, $dump, null, 0, $columns, $selectedLine);
        }
        if (null !== $this->limitWarning) {
            $label = AnsiUtils::truncateToWidth($this->limitWarning->label, max(1, $columns - 2), '...');
            $rows[] = [$this->limitWarning, 0, null, "  \033[1;33m".$label."\033[0m"];
        }
        $this->selectedLine = min($this->selectedLine, $selectedLine);

        return $rows;
    }

    private function appendRows(array &$rows, TuiDumpNode $node, ?TuiDumpNode $parent, int $depth, int $columns, int &$selectedLine): void
    {
        $marker = $node->children ? ($node->expanded ? '▼ ' : '► ') : '  ';
        $label = $node->label;
        if ($node->children && !$node->expanded && null !== $node->closing) {
            $label .= ' ...'.$node->closing->label;
        }
        if ('' !== $node->context) {
            $label .= '  '.$node->context;
        }

        $indent = str_repeat(' ', min(2 * $depth, max(0, $columns - 8)));
        $lines = TextWrapper::wrapTextWithAnsi($marker.$label, max(1, $columns - \strlen($indent) - 2));
        foreach ($lines as $line => $text) {
            $rows[] = [$node, $line, $parent, '  '.$indent.$text];
        }

        if ($node === $this->selected) {
            $selectedLine = max(0, \count($lines) - 1);
        }

        if ($node->expanded) {
            foreach ($node->children as $child) {
                $this->appendRows($rows, $child, $node, $depth + 1, $columns, $selectedLine);
            }
            if (null !== $node->closing) {
                $this->appendRows($rows, $node->closing, $node, $depth, $columns, $selectedLine);
            }
        }
    }
}
