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
use Symfony\Component\Tui\Exception\RenderException;
use Symfony\Component\Tui\Style\Align;
use Symfony\Component\Tui\Style\DefaultStyleSheet;
use Symfony\Component\Tui\Style\Direction;
use Symfony\Component\Tui\Style\Style;
use Symfony\Component\Tui\Style\StyleSheet;
use Symfony\Component\Tui\Widget\AbstractWidget;
use Symfony\Component\Tui\Widget\ContainerWidget;
use Symfony\Component\Tui\Widget\Figlet\FontRegistry;
use Symfony\Component\Tui\Widget\ParentInterface;
use Symfony\Component\Tui\Widget\VerticallyExpandableInterface;

/**
 * Renders the widget tree with style resolution, layout, and chrome.
 *
 * The Renderer:
 * 1. Resolves styles through cascade (* → FQCN → CSS class → state → instance)
 * 2. Computes layout (vertical/horizontal with gap and fill children)
 * 3. Calls widget->render() with enriched context
 * 4. Applies chrome (padding, border, background) around widget content
 *
 * All widget types are rendered through the Renderer: containers via
 * renderContainer(), and leaf widgets by delegating to widget->render().
 *
 * @experimental
 *
 * @internal
 *
 * @author Fabien Potencier <fabien@symfony.com>
 */
final class Renderer implements WidgetRendererInterface
{
    private StyleSheet $styleSheet;
    private FontRegistry $fontRegistry;
    private PositionTracker $positionTracker;
    private LayoutEngine $layoutEngine;
    private ChromeApplier $chromeApplier;

    /** @var array<class-string, bool> */
    private array $postRenderOverridden = [];

    /** Invalidations raised by beforeRender(), which the render that follows takes into account */
    private int $syncRevisions = 0;

    /** @var array<class-string<AbstractWidget>, bool> */
    private array $beforeRenderOverridden = [];

    /** @var \WeakMap<AbstractWidget, array{?string, ?string}> The codes of the color and background around each widget, which its border is drawn with */
    private \WeakMap $outerColors;

    /** Whether a widget can tell where it draws its children: only in a frame, when the widget is not just measured and its parent told where it draws it */
    private bool $tracksComposites = false;

    /** Current terminal columns, set during render() for breakpoint resolution */
    private ?int $currentColumns = null;

    /**
     * Resolved styles for the current frame, keyed on the widget's render
     * revision so that a style changed from beforeRender() is picked up.
     *
     * @var \WeakMap<AbstractWidget, array{int, Style}>
     */
    private \WeakMap $styleCache;

    /**
     * Subtree regions in widget-relative rows, cached alongside the rendered lines.
     * Moving a cached subtree only changes its placement, not these offsets.
     *
     * @var \WeakMap<AbstractWidget, array{\WeakReference<LineBufferInterface>, int, list<array{int, int}>}>
     */
    private \WeakMap $regionCache;
    private int $committedLineCount = 0;
    private int $transientRowCount = 0;
    private readonly bool $committedRegions;

    /**
     * @param bool $committedRegions Derive committed and transient regions for ScreenWriter's committed mode
     */
    public function __construct(?StyleSheet $styleSheet = null, ?FontRegistry $fontRegistry = null, bool $committedRegions = false)
    {
        $this->fontRegistry = $fontRegistry ?? new FontRegistry();
        $this->styleCache = new \WeakMap();
        $this->regionCache = new \WeakMap();
        $this->committedRegions = $committedRegions;
        $this->positionTracker = new PositionTracker($committedRegions);
        $this->layoutEngine = new LayoutEngine($this, $this->positionTracker, $this->fontRegistry);
        $this->chromeApplier = new ChromeApplier($this);
        $this->outerColors = new \WeakMap();

        if (null !== $styleSheet) {
            // Clone the user stylesheet to preserve its runtime type
            // (e.g. TailwindStylesheet) so that its resolve() override
            // is used. Merge the defaults underneath: default rules are
            // added only for selectors the user hasn't already defined.
            $this->styleSheet = clone $styleSheet;
            $this->styleSheet->mergeDefaults(DefaultStyleSheet::create());
        } else {
            $this->styleSheet = DefaultStyleSheet::create();
        }
    }

    /**
     * Add a stylesheet.
     */
    public function addStyleSheet(StyleSheet $styleSheet): void
    {
        $this->styleSheet->merge($styleSheet);
    }

    /**
     * Get the stylesheet.
     */
    public function getStyleSheet(): StyleSheet
    {
        return $this->styleSheet;
    }

    /**
     * Get the tracked position of a widget from the last render pass.
     *
     * Returns null if the widget was not rendered or is not being tracked.
     */
    public function getWidgetRect(AbstractWidget $widget): ?WidgetRect
    {
        return $this->positionTracker->getWidgetRect($widget);
    }

    /**
     * Forget the position of a widget and of its descendants, as they left the widget tree.
     */
    public function removeWidgetRect(AbstractWidget $widget): void
    {
        $this->positionTracker->removeWidgetRect($widget);
    }

    /**
     * Render the widget tree starting from root.
     */
    public function renderFrame(ContainerWidget $root, int $columns, int $rows): LineBufferInterface
    {
        $context = new RenderContext($columns, $rows, null, $this->fontRegistry, fillRows: true);
        $this->currentColumns = $columns;
        $this->styleCache = new \WeakMap();
        $this->positionTracker->reset();

        $this->tracksComposites = true;
        try {
            $result = $this->renderWidgetLines($root, $context);
        } finally {
            $this->tracksComposites = false;
        }

        $this->positionTracker->setWidgetRect($root, new WidgetRect(0, 0, $columns, \count($result)));

        if ($this->committedRegions) {
            [, $this->committedLineCount, $transient] = $this->regionCache[$root];
            $this->transientRowCount = $this->countTransientRows($transient, $this->committedLineCount);
        }

        return $result;
    }

    public function getCommittedLineCount(): int
    {
        return $this->committedLineCount;
    }

    public function getTransientRowCount(): int
    {
        return $this->transientRowCount;
    }

    public function isCommittedRegionsEnabled(): bool
    {
        return $this->committedRegions;
    }

    public function renderWidgetLines(AbstractWidget $widget, RenderContext $context): LineBufferInterface
    {
        $this->syncWidget($widget);

        $cacheColumns = $context->getColumns();
        $cacheRows = $context->getRows();
        $cached = $widget->getRenderCache($cacheColumns, $cacheRows);
        if (null !== $cached && (!$this->committedRegions || $cached === ($this->regionCache[$widget][0] ?? null)?->get())) {
            return $cached;
        }

        $revision = $widget->getRenderRevision() - $this->syncRevisions;
        $resolvedStyle = $this->resolveStyle($widget);

        if ($resolvedStyle->getHidden()) {
            $lines = new ArrayLineBuffer([]);
            $widget->setRenderCache($lines, $cacheColumns, $cacheRows);
            if ($this->committedRegions) {
                $this->regionCache[$widget] = [\WeakReference::create($lines), 0, []];
            }

            return $lines;
        }

        if ($widget instanceof ParentInterface) {
            $this->refreshOuterColors($widget, $resolvedStyle);
        }

        $maxColumns = $resolvedStyle->getMaxColumns();
        if (null !== $maxColumns && $context->getColumns() > $maxColumns) {
            $context = $context->withColumns($maxColumns);
        }

        $styledContext = $context->withStyle($resolvedStyle);

        if ($widget instanceof ContainerWidget) {
            $lines = $this->renderContainer($widget, $styledContext, $resolvedStyle);
        } else {
            $innerContext = $this->chromeApplier->computeInnerContext($styledContext, $resolvedStyle);
            $lines = new ArrayLineBuffer(array_values($widget instanceof ParentInterface && $this->tracksComposites ? $this->renderComposite($widget, $innerContext, $context->getColumns(), $resolvedStyle) : $widget->render($innerContext)));
            $lines = $this->chromeApplier->apply($lines, $context->getColumns(), $resolvedStyle, $widget);
        }

        // Reflection once per class: the hook costs nothing to widgets that
        // do not override it, since only then do the lines need materializing
        if ($this->postRenderOverridden[$widget::class] ??= AbstractWidget::class !== new \ReflectionMethod($widget, 'postRender')->getDeclaringClass()->name) {
            $lines = new ArrayLineBuffer($widget->postRender($lines->toArray(), $context));
        }

        $this->validateLines($widget, $lines, $context->getColumns());
        // Invalidated while it rendered, by itself or a descendant, the widget must be rendered again by the next frame
        if ($revision === $widget->getRenderRevision() - $this->syncRevisions) {
            $widget->setRenderCache($lines, $cacheColumns, $cacheRows);
        }
        $this->positionTracker->markRendered($widget);
        if ($this->committedRegions) {
            $this->cacheRegions($widget, $lines);
        }

        return $lines;
    }

    /**
     * Render a widget that another one draws in its own lines without telling where.
     */
    public function renderUnplacedWidgetLines(AbstractWidget $widget, RenderContext $context): LineBufferInterface
    {
        return $this->withoutPositions(fn () => $this->renderWidgetLines($widget, $context));
    }

    /**
     * Render a widget that another one draws at the given row and column of its own lines, and track its position.
     */
    public function renderWidgetLinesAt(AbstractWidget $widget, RenderContext $context, int $row, int $column): LineBufferInterface
    {
        if (!$this->tracksComposites) {
            return $this->renderWidgetLines($widget, $context);
        }

        [$parentRow, $parentColumn] = $this->positionTracker->currentOffset();
        $row += $parentRow;
        $column += $parentColumn;

        // The descendants of a cached widget are not rendered: their positions move with it, or need a new render when they are not known
        if ($widget instanceof ParentInterface
            && null !== ($cached = $widget->getRenderCache($context->getColumns(), $context->getRows()))
            && !$this->positionTracker->moveSubtree($widget, new WidgetRect($row, $column, $context->getColumns(), \count($cached)))
        ) {
            $widget->clearRenderCache();
        }

        $this->positionTracker->push($row, $column);
        $lines = $this->renderWidgetLines($widget, $context);
        $this->positionTracker->pop();

        if ($this->resolveStyle($widget)->getHidden()) {
            $this->positionTracker->removeWidgetRect($widget);
        } else {
            $this->positionTracker->setWidgetRect($widget, new WidgetRect($row, $column, $context->getColumns(), \count($lines)));
        }

        return $lines;
    }

    public function resolveStyle(AbstractWidget $widget): Style
    {
        $revision = $widget->getRenderRevision();
        $cached = $this->styleCache[$widget] ?? null;

        if (null !== $cached && $cached[0] === $revision) {
            return $cached[1];
        }

        $this->styleCache[$widget] = [$revision, $style = $this->styleSheet->resolve($widget, $this->currentColumns)];

        return $style;
    }

    public function measureIntrinsicWidth(AbstractWidget $widget, int $maxColumns, int $rows): int
    {
        $resolvedStyle = $this->resolveStyle($widget);

        // Apply maxColumns from the widget's own style
        $styleMaxColumns = $resolvedStyle->getMaxColumns();
        if (null !== $styleMaxColumns) {
            $maxColumns = min($maxColumns, $styleMaxColumns);
        }

        // Compute chrome (border + padding)
        [$innerColumns] = $this->chromeApplier->computeInnerDimensions($maxColumns, $rows, $resolvedStyle);

        if ($widget instanceof ContainerWidget) {
            // For containers, render children within inner dimensions and measure
            $children = array_values(array_filter(
                $widget->all(),
                fn (AbstractWidget $child) => !$this->resolveStyle($child)->getHidden(),
            ));

            $direction = $resolvedStyle->getDirection() ?? Direction::Vertical;
            $gap = $resolvedStyle->getGap() ?? 0;

            if (Direction::Horizontal === $direction) {
                // Horizontal container: sum of children's intrinsic widths + gaps
                $totalWidth = $gap * max(0, \count($children) - 1);
                foreach ($children as $child) {
                    $totalWidth += $this->measureIntrinsicWidth($child, $innerColumns, $rows);
                }
                $contentWidth = $totalWidth;
            } else {
                // Vertical container: widest child
                $contentWidth = 0;
                foreach ($children as $child) {
                    $contentWidth = max($contentWidth, $this->measureIntrinsicWidth($child, $innerColumns, $rows));
                }
            }
        } else {
            // For leaf widgets, render content at inner dimensions and measure widest line
            $innerContext = $this->chromeApplier->computeInnerContext(
                new RenderContext($maxColumns, $rows, null, $this->fontRegistry)->withStyle($resolvedStyle),
                $resolvedStyle,
            );
            $this->syncWidget($widget);
            // The descendants keep the positions of their last render, as this one is not drawn
            $contentLines = $this->withoutPositions(static fn () => $widget->render($innerContext));
            $widget->clearRenderCache();

            $contentWidth = 0;
            foreach ($contentLines as $line) {
                $contentWidth = max($contentWidth, AnsiUtils::visibleWidth($line));
            }
        }

        $chromeWidth = $maxColumns - $innerColumns;

        return min(max(1, $contentWidth + $chromeWidth), $maxColumns);
    }

    private function syncWidget(AbstractWidget $widget): void
    {
        // Reflection once per class: the hook costs nothing to widgets that do not override it
        if (!$this->beforeRenderOverridden[$widget::class] ??= AbstractWidget::class !== new \ReflectionMethod($widget, 'beforeRender')->class) {
            return;
        }

        $parent = $widget->getParent();
        $revision = (int) $parent?->getRenderRevision();
        $syncRevisions = $this->syncRevisions;
        try {
            $widget->beforeRender();
        } finally {
            // The ancestors are rendering and get the same invalidations as the parent. One that the widget leaves must render again
            $this->syncRevisions = $syncRevisions + ($parent === $widget->getParent() ? (int) $parent?->getRenderRevision() - $revision : 0);
        }
    }

    /**
     * Drop the render cache of the children that were rendered inside other colors.
     */
    private function refreshOuterColors(AbstractWidget&ParentInterface $widget, Style $resolvedStyle): void
    {
        [$color, $background] = $this->outerColors[$widget] ?? [null, null];
        $colors = [$resolvedStyle->getColor()?->toForegroundCode() ?? $color, $resolvedStyle->getBackground()?->toBackgroundCode() ?? $background];

        foreach ($widget->all() as $child) {
            if ($colors !== ($this->outerColors[$child] ?? null)) {
                $this->outerColors[$child] = $colors;
                $child->clearRenderCache();
            }
        }
    }

    /**
     * @template T
     *
     * @param \Closure(): T $render
     *
     * @return T
     */
    private function withoutPositions(\Closure $render): mixed
    {
        $tracksComposites = $this->tracksComposites;
        $this->tracksComposites = false;
        $stack = $this->positionTracker->suppressStack();
        try {
            return $render();
        } finally {
            $this->positionTracker->restoreStack($stack);
            $this->tracksComposites = $tracksComposites;
        }
    }

    /**
     * Render a widget that draws its children itself, which gives their positions with renderWidgetLinesAt().
     *
     * @return string[]
     */
    private function renderComposite(AbstractWidget&ParentInterface $widget, RenderContext $innerContext, int $columns, Style $resolvedStyle): array
    {
        $previousRects = array_map($this->positionTracker->getWidgetRect(...), $children = $widget->all());

        // While a layout measures the widget, the positions start at the origin: they are moved once it has its place
        [$row, $column] = $this->positionTracker->isActive() ? $this->positionTracker->currentOffset() : [0, 0];
        [$chromeTop, $chromeLeft] = $this->chromeApplier->computeChromeOffset($resolvedStyle, $columns);
        $stack = $this->positionTracker->suppressStack();
        $this->positionTracker->push($row + $chromeTop, $column + $chromeLeft);
        try {
            $lines = $widget->render($innerContext);
        } finally {
            $this->positionTracker->restoreStack($stack);
        }

        foreach ($children as $i => $child) {
            if (null !== $previousRects[$i] && $previousRects[$i] === $this->positionTracker->getWidgetRect($child)) {
                // Not drawn this time
                $this->positionTracker->removeWidgetRect($child);
            }
        }

        if (null !== $textAlign = $resolvedStyle->getTextAlign()) {
            // The lines are shifted when the chrome is applied
            $this->positionTracker->shiftContentPositions($children, $this->chromeApplier->computeTextAlignOffset($textAlign, new ArrayLineBuffer(array_values($lines))->getMaxVisibleWidth(), $innerContext->getColumns()));
        }

        return $lines;
    }

    /**
     * Render a container widget with its children.
     */
    private function renderContainer(ContainerWidget $widget, RenderContext $context, Style $resolvedStyle): LineBufferInterface
    {
        $children = [];
        foreach ($widget->all() as $child) {
            if (!$this->resolveStyle($child)->getHidden()) {
                $children[] = $child;
            } elseif ($this->positionTracker->isActive()) {
                $this->positionTracker->removeWidgetRect($child);
            }
        }

        $columns = $context->getColumns();
        $rows = $context->getRows();

        if (!$children) {
            return $this->chromeApplier->apply(new ArrayLineBuffer([]), $columns, $resolvedStyle, $widget);
        }

        [$innerColumns, $innerRows] = $this->chromeApplier->computeInnerDimensions($columns, $rows, $resolvedStyle);

        $direction = $resolvedStyle->getDirection() ?? Direction::Vertical;
        $gap = $resolvedStyle->getGap() ?? 0;

        $gapLine = null;
        if ($gap > 0) {
            $gapContent = str_repeat(' ', max(1, $innerColumns));
            $gapLine = $resolvedStyle->isPlain() ? $gapContent : $resolvedStyle->apply($gapContent);
        }

        if ($this->positionTracker->isActive()) {
            [$parentRow, $parentCol] = $this->positionTracker->currentOffset();
            [$chromeTop, $chromeLeft] = $this->chromeApplier->computeChromeOffset($resolvedStyle, $columns);
            $this->positionTracker->push($parentRow + $chromeTop, $parentCol + $chromeLeft);
        }

        $align = $resolvedStyle->getAlign();
        $hasAlign = null !== $align && Align::Left !== $align;
        $verticalAlign = $resolvedStyle->getVerticalAlign();
        $hasVerticalAlign = null !== $verticalAlign;

        $childLines = $this->layoutEngine->layout(
            $children,
            $innerColumns,
            $innerRows,
            $gap,
            $direction,
            $gapLine,
            Direction::Horizontal === $direction ? $verticalAlign : null,
        );

        $this->positionTracker->pop();

        if ($hasVerticalAlign && \count($childLines) < $innerRows
            && ($context->shouldFillRows() || $widget->isVerticallyExpanded())
        ) {
            if (0 < $verticalOffset = $this->layoutEngine->computeVerticalAlignOffset(\count($childLines), $innerRows, $verticalAlign)) {
                $childLines = new ConcatenatedLineBuffer([
                    new ArrayLineBuffer(array_fill(0, $verticalOffset, '')),
                    $childLines,
                ]);
                $this->positionTracker->shiftContentPositions($children, 0, $verticalOffset);
            }
        }

        $shouldPad = ($widget->isVerticallyExpanded() && !$context->shouldFillRows())
            || ($context->shouldFillRows() && $hasVerticalAlign);
        if ($shouldPad && \count($childLines) < $innerRows) {
            $childLines = new ConcatenatedLineBuffer([
                $childLines,
                new ArrayLineBuffer(array_fill(0, $innerRows - \count($childLines), '')),
            ]);
        }

        if ($hasAlign && 0 < $alignOffset = $this->layoutEngine->computeAlignOffset($childLines, $innerColumns, $align)) {
            $childLines = $this->layoutEngine->shiftLines($childLines, $alignOffset);
            $this->positionTracker->shiftContentPositions($children, $alignOffset);
        }

        if (null !== $textAlign = $resolvedStyle->getTextAlign()) {
            // The lines are shifted when the chrome is applied
            $this->positionTracker->shiftContentPositions($children, $this->chromeApplier->computeTextAlignOffset($textAlign, $childLines->getMaxVisibleWidth(), $innerColumns));
        }

        return $this->chromeApplier->apply($childLines, $columns, $resolvedStyle, $widget);
    }

    private function validateLines(AbstractWidget $widget, LineBufferInterface $lines, int $availableColumns): void
    {
        if ($lines->getMaxVisibleWidth() <= $availableColumns) {
            return;
        }

        foreach ($lines as $i => $line) {
            if ('' === $line || AnsiUtils::containsImage($line)) {
                continue;
            }

            $lineWidth = AnsiUtils::visibleWidth($line);
            if ($lineWidth > $availableColumns) {
                throw new RenderException(\sprintf("Widget \"%s\" rendered line %d with width %d, exceeding the available %d columns.\nLine preview: \"%s\".", $widget::class, $i, $lineWidth, $availableColumns, mb_substr(AnsiUtils::stripAnsiCodes($line), 0, 100)), $i, $lineWidth, $availableColumns);
            }
        }
    }

    private function cacheRegions(AbstractWidget $widget, LineBufferInterface $lines): void
    {
        $height = \count($lines);
        $committed = 0;
        $transient = [];
        // Only container layout supplies placement. Composites and postRender()
        // can move or clip descendants without updating their rectangles.
        if ($widget instanceof ContainerWidget && !$this->postRenderOverridden[$widget::class] && $this->positionTracker->isActive()) {
            [$origin] = $this->positionTracker->currentOffset();
            $style = $this->resolveStyle($widget);
            $vertical = Direction::Vertical === ($style->getDirection() ?? Direction::Vertical);
            $gap = $style->getGap() ?? 0;
            $previousPlaced = false;
            $lastingSeen = false;
            foreach ($widget->all() as $child) {
                if (!$this->positionTracker->wasPlaced($child) || null === $rect = $this->positionTracker->getWidgetRect($child)) {
                    continue;
                }
                [, $childCommitted, $childTransient] = $this->regionCache[$child] ?? [null, 0, []];
                $offset = $rect->row - $origin;
                if ($child->isFinal() && $rect->rows > 0) {
                    $childCommitted = $rect->rows;
                }
                if ($childCommitted > 0) {
                    $committed = max($committed, min($height, $offset + $childCommitted));
                }
                // Horizontal siblings can retain the same rows: conservatively
                // keep them lasting unless the container itself is transient.
                if (!$vertical) {
                    continue;
                }
                if ($child->isTransient()) {
                    $childTransient = [[0, $rect->rows]];
                } elseif ($child instanceof VerticallyExpandableInterface && $child->isVerticallyExpanded()) {
                    $childTransient = [];
                }
                $transientChild = 0 === $childCommitted && $rect->rows > 0 && $this->countTransientRows($childTransient) === $rect->rows;
                // Removing a transient child also removes one vertical gap.
                // Before the first lasting child, that is the following gap;
                // afterwards it is the gap immediately preceding the child.
                if ($gap > 0 && $previousPlaced && ($transientChild || !$lastingSeen)) {
                    $transient[] = [max(0, $offset - $gap), min($height, $offset)];
                }
                $previousPlaced = true;
                $lastingSeen = $lastingSeen || !$transientChild;
                foreach ($childTransient as [$first, $last]) {
                    $first = max(0, $offset + $first);
                    $last = min($height, $offset + $last);
                    if ($last > $first) {
                        $transient[] = [$first, $last];
                    }
                }
            }
        }
        $this->regionCache[$widget] = [\WeakReference::create($lines), $widget->isFinal() ? $height : $committed, $widget->isTransient() ? [[0, $height]] : $transient];
    }

    /**
     * @param list<array{int, int}> $regions
     */
    private function countTransientRows(array $regions, int $committed = 0): int
    {
        usort($regions, static fn (array $a, array $b): int => $a[0] <=> $b[0]);
        $count = 0;
        $end = $committed;
        foreach ($regions as [$first, $last]) {
            $count += max(0, $last - max($first, $end));
            $end = max($end, $last);
        }

        return $count;
    }
}
