<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Tui\Render;

use Symfony\Component\Tui\Ansi\AnsiUtils;
use Symfony\Component\Tui\Style\Border;
use Symfony\Component\Tui\Style\Style;
use Symfony\Component\Tui\Style\TextAlign;
use Symfony\Component\Tui\Widget\AbstractWidget;

/**
 * Applies chrome (padding, border, background) around widget content.
 *
 * Chrome is the visual frame around a widget's rendered lines:
 * padding adds space inside, borders draw a box, and background colors
 * fill the area. The result is cached for performance.
 *
 * @experimental
 *
 * @internal
 *
 * @author Fabien Potencier <fabien@symfony.com>
 */
final class ChromeApplier
{
    public function __construct(
        private readonly WidgetRendererInterface $widgetRenderer,
    ) {
    }

    /**
     * Apply chrome (padding, border, background) to rendered lines.
     */
    public function apply(LineBufferInterface $lines, int $width, Style $style, AbstractWidget $widget): LineBufferInterface
    {
        if ($this->isIdentity($style)) {
            return $lines;
        }

        $border = $style->getBorder();
        $padding = $style->getPadding();

        $borderLeft = $border?->left ?? 0;
        $borderRight = $border?->right ?? 0;
        $borderTop = $border?->top ?? 0;
        $borderBottom = $border?->bottom ?? 0;
        $paddingLeft = $padding?->left ?? 0;
        $paddingRight = $padding?->right ?? 0;
        $paddingTop = $padding?->top ?? 0;
        $paddingBottom = $padding?->bottom ?? 0;

        $hasVerticalPadding = $paddingTop || $paddingBottom;

        if (0 === \count($lines) && !$hasVerticalPadding && !$borderTop && !$borderBottom) {
            return new ArrayLineBuffer([]);
        }

        $outerStyle = $this->resolveOuterStyle($widget);

        [$clampedBorderLeft, $clampedBorderRight, $paddingLeft, $paddingRight] = $this->clampHorizontalChrome($borderLeft, $borderRight, $paddingLeft, $paddingRight, $width);
        if ($clampedBorderLeft !== $borderLeft || $clampedBorderRight !== $borderRight) {
            $borderLeft = $clampedBorderLeft;
            $borderRight = $clampedBorderRight;
            $border = new Border($borderTop, $borderRight, $borderBottom, $borderLeft, $border->pattern, $border->color);
        }

        $innerWidth = max(1, $width - $borderLeft - $borderRight);
        $contentWidth = max(1, $innerWidth - $paddingLeft - $paddingRight);

        $processedLines = [];
        $processedWidths = [];
        foreach ($lines as $line) {
            $lineWidth = AnsiUtils::visibleWidth($line);
            if ($lineWidth > $contentWidth) {
                $line = AnsiUtils::truncateToWidth($line, $contentWidth);
                $lineWidth = AnsiUtils::visibleWidth($line);
            }
            $processedLines[] = $line;
            $processedWidths[] = $lineWidth;
        }

        // If no content and no padding/border, return empty
        if (!$processedLines && !$paddingTop && !$paddingBottom
            && !$borderTop && !$borderBottom) {
            return new ArrayLineBuffer([]);
        }

        $styledEmptyLine = $style->apply(str_repeat(' ', $innerWidth));
        $topPadding = $paddingTop > 0 ? array_fill(0, $paddingTop, $styledEmptyLine) : [];
        $bottomPadding = $paddingBottom > 0 ? array_fill(0, $paddingBottom, $styledEmptyLine) : [];

        $contentLines = [];
        $padLen = $paddingLeft + $this->computeTextAlignOffset($style->getTextAlign() ?? TextAlign::Left, $processedWidths ? max($processedWidths) : 0, $contentWidth);
        $leftPad = str_repeat(' ', $padLen);
        foreach ($processedLines as $i => $line) {
            $lineWithPad = $leftPad.$line;
            $rightPad = str_repeat(' ', max(0, $innerWidth - $padLen - $processedWidths[$i]));
            $contentLines[] = $style->apply($lineWithPad.$rightPad);
        }

        $innerLines = [...$topPadding, ...$contentLines, ...$bottomPadding];

        return new ArrayLineBuffer($border?->wrapLines(
            $innerLines,
            $innerWidth,
            $style,
            $outerStyle,
        ) ?? $innerLines);
    }

    /**
     * Clamp the border, then the padding, so that at least 1 column is left for the content.
     *
     * A border alone can be wider than the box (e.g. 1 column each side in a 2-column container, which
     * a horizontal layout hands out as soon as there are enough children), and so can the padding
     * (e.g. padding=50 in a 10-column container).
     *
     * @return array{int, int, int, int} [borderLeft, borderRight, paddingLeft, paddingRight]
     */
    private function clampHorizontalChrome(int $borderLeft, int $borderRight, int $paddingLeft, int $paddingRight, int $width): array
    {
        $available = max(0, $width - 1);
        $borderLeft = min($borderLeft, $available);
        $borderRight = min($borderRight, $available -= $borderLeft);
        $paddingLeft = min($paddingLeft, $available -= $borderRight);
        $paddingRight = min($paddingRight, $available - $paddingLeft);

        return [$borderLeft, $borderRight, $paddingLeft, $paddingRight];
    }

    /**
     * Whether apply() would return the lines as they are.
     */
    public function isIdentity(Style $style): bool
    {
        $border = $style->getBorder();
        $padding = $style->getPadding();

        return !($border?->top ?? 0)
            && !($border?->right ?? 0)
            && !($border?->bottom ?? 0)
            && !($border?->left ?? 0)
            && !($padding?->top ?? 0)
            && !($padding?->right ?? 0)
            && !($padding?->bottom ?? 0)
            && !($padding?->left ?? 0)
            && null === $style->getTextAlign()
            && $style->isPlain();
    }

    /**
     * Compute inner dimensions (content area after border/padding).
     *
     * @return array{int, int} [innerColumns, innerRows]
     */
    public function computeInnerDimensions(int $columns, int $rows, Style $style): array
    {
        $border = $style->getBorder();
        $padding = $style->getPadding();

        $hChrome = ($border?->left ?? 0) + ($border?->right ?? 0)
            + ($padding?->left ?? 0) + ($padding?->right ?? 0);
        $vChrome = ($border?->top ?? 0) + ($border?->bottom ?? 0)
            + ($padding?->top ?? 0) + ($padding?->bottom ?? 0);

        return [
            max(1, $columns - $hChrome),
            max(1, $rows - $vChrome),
        ];
    }

    /**
     * Compute the top-left chrome offset (border + padding) for a style in a box of the given width.
     *
     * @return array{int, int} [topOffset, leftOffset]
     */
    public function computeChromeOffset(Style $style, int $columns): array
    {
        $border = $style->getBorder();
        $padding = $style->getPadding();

        $top = ($border?->top ?? 0) + ($padding?->top ?? 0);
        [$borderLeft, , $paddingLeft] = $this->clampHorizontalChrome($border->left ?? 0, $border->right ?? 0, $padding->left ?? 0, $padding->right ?? 0, $columns);

        return [$top, $borderLeft + $paddingLeft];
    }

    /**
     * Compute the left offset that the text alignment adds to the lines.
     *
     * The offset comes from the widest line so that all lines shift uniformly, which preserves the internal alignment of multi-line content like FIGlet.
     */
    public function computeTextAlignOffset(TextAlign $textAlign, int $maxLineWidth, int $contentWidth): int
    {
        $availableSpace = max(0, $contentWidth - $maxLineWidth);

        return match ($textAlign) {
            TextAlign::Left => 0,
            TextAlign::Center => $availableSpace >> 1,
            TextAlign::Right => $availableSpace,
        };
    }

    /**
     * Compute a RenderContext with inner dimensions (content area after border/padding).
     *
     * Widgets receive this context so they render into the content area without
     * needing to account for their own chrome.
     */
    public function computeInnerContext(RenderContext $context, Style $style): RenderContext
    {
        [$innerColumns, $innerRows] = $this->computeInnerDimensions($context->getColumns(), $context->getRows(), $style);

        // Strip layout properties from the style so leaf widgets only see
        // visual formatting (color, bold, etc.). The Renderer owns layout
        // (padding, border, gap, direction, hidden, cursorShape, textAlign, align, verticalAlign); widgets own content.
        return new RenderContext($innerColumns, $innerRows, $context->getStyle()->withoutLayoutProperties(), $context->getFontRegistry());
    }

    /**
     * Resolve the outer style for a widget by accumulating resolved
     * ancestor styles from root to immediate parent.
     *
     * This ensures that visual properties (color, background) set on
     * a grandparent propagate through intermediate containers that
     * don't override them.
     */
    private function resolveOuterStyle(AbstractWidget $widget): ?Style
    {
        // Collect ancestors from immediate parent to root
        $ancestors = [];
        $parent = $widget;
        while (null !== $parent = $parent->getParent()) {
            $ancestors[] = $parent;
        }

        if (!$ancestors) {
            return null;
        }

        // Resolve each ancestor's style from root (last) to immediate
        // parent (first) so closer ancestors override more distant ones
        $resolvedStyles = [];
        for ($i = \count($ancestors) - 1; $i >= 0; --$i) {
            $resolvedStyles[] = $this->widgetRenderer->resolveStyle($ancestors[$i]);
        }

        return Style::mergeAll($resolvedStyles);
    }
}
