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
    /** @var array<class-string, bool> Whether the container class lists its children itself, in all() */
    private array $listsItsChildren = [];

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
    /** @var \WeakMap<ContainerWidget, SkippedPrefix> */
    private \WeakMap $skippedPrefixes;
    private int $committedLineCount = 0;
    private int $transientRowCount = 0;
    /** First row of the current frame that is not already in the scrollback */
    private int $skipAbove = 0;
    private readonly bool $committedRegions;

    /**
     * @param bool $committedRegions Derive committed and transient regions for ScreenWriter's committed mode
     */
    public function __construct(?StyleSheet $styleSheet = null, ?FontRegistry $fontRegistry = null, bool $committedRegions = false)
    {
        $this->fontRegistry = $fontRegistry ?? new FontRegistry();
        $this->styleCache = new \WeakMap();
        $this->regionCache = new \WeakMap();
        $this->skippedPrefixes = new \WeakMap();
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
        // A stylesheet changes even the children whose rows we no longer visit.
        $this->skippedPrefixes = new \WeakMap();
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
     *
     * Rows above $skipAbove already reached the scrollback: in committed mode their
     * widgets are not visited again until a replay needs them rendered.
     */
    public function renderFrame(ContainerWidget $root, int $columns, int $rows, int $skipAbove = 0): LineBufferInterface
    {
        $context = new RenderContext($columns, $rows, null, $this->fontRegistry, fillRows: true);
        if ($this->committedRegions && null !== $this->currentColumns && $columns !== $this->currentColumns) {
            // Breakpoints can reveal skipped children even when a container keeps the same width.
            $this->skippedPrefixes = new \WeakMap();
        }
        $this->currentColumns = $columns;
        $this->styleCache = new \WeakMap();
        $this->positionTracker->reset();
        $this->skipAbove = $this->committedRegions ? max(0, $skipAbove) : 0;

        $this->tracksComposites = true;
        try {
            $result = $this->renderWidgetLines($root, $context);
        } finally {
            $this->tracksComposites = false;
            $this->skipAbove = 0;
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

        $maxColumns = $resolvedStyle->getMaxColumns();
        if (null !== $maxColumns && $context->getColumns() > $maxColumns) {
            $context = $context->withColumns($maxColumns);
        }

        $styledContext = $context->withStyle($resolvedStyle);

        // Reflection once per class: the hook costs nothing to widgets that
        // do not override it, since only then do the lines need materializing
        $postRenderOverridden = $this->postRenderOverridden[$widget::class] ??= AbstractWidget::class !== new \ReflectionMethod($widget, 'postRender')->getDeclaringClass()->name;

        // The children in the scrollback are decided first: the colors of the others alone are refreshed
        $prefix = null;
        if ($widget instanceof ParentInterface) {
            [$color, $background] = $this->outerColors[$widget] ?? [null, null];
            $colors = [$resolvedStyle->getColor()?->toForegroundCode() ?? $color, $resolvedStyle->getBackground()?->toBackgroundCode() ?? $background];
            if ($this->skipAbove > 0 && $widget instanceof ContainerWidget) {
                $prefix = $this->skipScrollbackRows($widget, $context, $resolvedStyle, $colors);
            }
            $this->refreshOuterColors($widget, $colors, null !== $prefix ? $prefix->scanned : 0);
        }

        $childrenChanged = false;
        if ($widget instanceof ContainerWidget) {
            $lines = $this->renderContainer($widget, $styledContext, $resolvedStyle, $prefix);
            if (null !== $prefix && $widget->getWatchedPrefixGeneration() !== $prefix->generation) {
                // A hook changed a watched child or restructured the list while it was laid out: drop the prefix
                // and fold regions by object rather than by indices that may no longer match.
                unset($this->skippedPrefixes[$widget]);
                $childrenChanged = true;
            }
        } else {
            $innerContext = $this->chromeApplier->computeInnerContext($styledContext, $resolvedStyle);
            $lines = new ArrayLineBuffer(array_values($widget instanceof ParentInterface && $this->tracksComposites ? $this->renderComposite($widget, $innerContext, $context->getColumns(), $resolvedStyle) : $widget->render($innerContext)));
            $lines = $this->chromeApplier->apply($lines, $context->getColumns(), $resolvedStyle, $widget);
        }

        if ($postRenderOverridden) {
            $lines = new ArrayLineBuffer($widget->postRender($lines->toArray(), $context));
        }

        $this->validateLines($widget, $lines, $context->getColumns());
        // Invalidated while it rendered, by itself or a descendant, the widget must be rendered again by the next frame
        if ($revision === $widget->getRenderRevision() - $this->syncRevisions) {
            $widget->setRenderCache($lines, $cacheColumns, $cacheRows);
        }
        $this->positionTracker->markRendered($widget);
        if ($this->committedRegions) {
            $this->cacheRegions($widget, $lines, $prefix, $childrenChanged);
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
     *
     * @param array{?string, ?string} $colors
     */
    private function refreshOuterColors(AbstractWidget&ParentInterface $widget, array $colors, int $skip = 0): void
    {
        foreach ($skip ? \array_slice($widget->all(), $skip) : $widget->all() as $child) {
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
        $skipAbove = $this->skipAbove;
        if ($skipAbove > 0 && null !== $resolvedStyle->getTextAlign()) {
            // Rows shifted after layout keep no placement of their own, so none in this subtree is skipped.
            $this->skipAbove = 0;
        }
        try {
            $lines = $widget->render($innerContext);
        } finally {
            $this->skipAbove = $skipAbove;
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
    private function renderContainer(ContainerWidget $widget, RenderContext $context, Style $resolvedStyle, ?SkippedPrefix $prefix): LineBufferInterface
    {
        if (null === $prefix && $this->committedRegions) {
            // Every child is walked: the rows captured by an earlier skip may not be the ones the walk just placed.
            unset($this->skippedPrefixes[$widget]);
        }

        $candidates = null === $prefix ? $widget->all() : \array_slice($widget->all(), $prefix->scanned);
        $children = [];
        foreach ($candidates as $child) {
            if (!$this->resolveStyle($child)->getHidden()) {
                $children[] = $child;
            } elseif ($this->positionTracker->isActive()) {
                $this->positionTracker->removeWidgetRect($child);
            }
        }

        $columns = $context->getColumns();
        $rows = $context->getRows();

        if (!$children && null === $prefix) {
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

        $skipAbove = $this->skipAbove;
        if ($skipAbove > 0 && ($hasAlign || $hasVerticalAlign || null !== $resolvedStyle->getTextAlign())) {
            // Children shifted by alignment keep no placement of their own, so none in this subtree is skipped.
            $this->skipAbove = 0;
        }
        try {
            $childLines = $this->layoutEngine->layout($children, $innerColumns, $innerRows, $gap, $direction, $gapLine, Direction::Horizontal === $direction ? $verticalAlign : null, $prefix?->lines());
        } finally {
            $this->skipAbove = $skipAbove;
        }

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

    /**
     * The leading children of a plain vertical list that lie entirely in the scrollback.
     *
     * Only a plain vertical list allows skipping: chrome, alignment and postRender() read every
     * row, and a container overriding all() may key, filter or order its children otherwise than
     * add() does. A pass without position tracking goes by the container's last placement; the
     * tracked pass that follows verifies placement from the current offset.
     *
     * @param array{?string, ?string} $colors
     */
    private function skipScrollbackRows(ContainerWidget $widget, RenderContext $context, Style $resolvedStyle, array $colors): ?SkippedPrefix
    {
        $direction = $resolvedStyle->getDirection() ?? Direction::Vertical;
        if (Direction::Vertical !== $direction || null !== $resolvedStyle->getVerticalAlign()
            || !(null === ($align = $resolvedStyle->getAlign()) || Align::Left === $align) || $this->postRenderOverridden[$widget::class]
            || !$this->chromeApplier->isIdentity($resolvedStyle)
            || ($this->listsItsChildren[$widget::class] ??= ContainerWidget::class !== new \ReflectionMethod($widget, 'all')->getDeclaringClass()->name)) {
            return null;
        }

        $tracker = $this->positionTracker;
        $last = $tracker->getWidgetRect($widget);
        if (null === $last) {
            if ($tracker->isActive()) {
                // Detached containers lose their rectangles and must be walked again when reattached.
                unset($this->skippedPrefixes[$widget]);
            }

            return null;
        }
        if ($tracker->isActive()) {
            [$top, $left] = $tracker->currentOffset();
            if ($last->row !== $top || $last->col !== $left) {
                // Children keep the rectangles of their last walk relative to where the container stood.
                unset($this->skippedPrefixes[$widget]);

                return null;
            }
        } else {
            $top = $last->row;
            $left = $last->col;
        }
        if ($top < 0 || ($skip = $this->skipAbove - $top) <= 0) {
            return null;
        }

        $columns = $context->getColumns();
        $rows = $context->getRows();
        $gap = $resolvedStyle->getGap() ?? 0;
        $generation = $widget->getWatchedPrefixGeneration();
        $prefix = $this->skippedPrefixes[$widget] ?? null;
        if (null !== $prefix && ($prefix->columns !== $columns || $prefix->rows !== $rows || $prefix->top !== $top || $prefix->left !== $left
            || $prefix->gap !== $gap || $prefix->colors !== $colors || $prefix->height > $skip || $prefix->generation !== $generation)) {
            // The container moved, was restyled, inherited different colors, scrollback shortened, or a watched child changed.
            unset($this->skippedPrefixes[$widget]);
            $prefix = null;
        }
        $prefix ??= new SkippedPrefix($columns, $rows, $top, $left, $gap, $generation, $colors);

        $revision = $widget->getRenderRevision();
        $children = $widget->all();
        $childCount = \count($children);
        while ($prefix->scanned < $childCount) {
            $child = $children[$prefix->scanned];
            if ($colors !== ($this->outerColors[$child] ?? null)) {
                // Inherited colors changed before this child was admitted; let refreshOuterColors() clear its cache.
                break;
            }
            if ($this->resolveStyle($child)->getHidden()) {
                if (null !== $tracker->getWidgetRect($child)) {
                    // Still placed by an earlier walk: the walk that follows removes its rectangle
                    break;
                }
                ++$prefix->scanned;
                continue;
            }
            if ($child instanceof VerticallyExpandableInterface && $child->isVerticallyExpanded()) {
                break;
            }
            $lines = $child->getRenderCache($columns, $rows);
            if (null === $lines || $lines !== ($this->regionCache[$child][0] ?? null)?->get()) {
                break;
            }
            if ($child instanceof ParentInterface && $tracker->isUntracked($child)) {
                // Rendered by a pass without placement: only the pass that follows finds where its children lie.
                break;
            }
            $height = \count($lines);
            if (0 === $height) {
                // A child that takes no row is one the layout spaces: it and what follows are left to the walk.
                break;
            }
            $offset = $prefix->height + ($prefix->height > 0 ? $gap : 0);
            $rect = $tracker->getWidgetRect($child);
            // A row the last walk placed elsewhere, as an ancestor that aligned it then and does not any more, is placed again.
            if (null === $rect || $rect->row !== $top + $offset || $rect->col !== $left || $rect->columns !== $columns || $rect->rows !== $height) {
                break;
            }
            if ($offset + $height > $skip) {
                break;
            }
            [, $childCommitted, $childTransient] = $this->regionCache[$child];
            if ($height !== $childCommitted || [] !== $childTransient) {
                // Rows that a transient child covers, or that a child only partly committed, are left to the walk that
                // follows: the region fold then starts again there, as it does without a skip.
                break;
            }
            if ($prefix->height > 0 && $gap > 0) {
                $prefix->parts[] = $prefix->gapBuffer ??= new ArrayLineBuffer(array_fill(0, $gap, str_repeat(' ', max(1, $columns))));
                $prefix->maxVisibleWidth = max($prefix->maxVisibleWidth, $prefix->gapBuffer->getMaxVisibleWidth());
            }
            $prefix->parts[] = $lines;
            $prefix->height = $offset + $height;
            $prefix->maxVisibleWidth = max($prefix->maxVisibleWidth, $lines->getMaxVisibleWidth());
            ++$prefix->scanned;
        }

        if (0 === $prefix->height) {
            unset($this->skippedPrefixes[$widget]);

            return null;
        }
        if ($widget->getRenderRevision() !== $revision || $widget->getWatchedPrefixGeneration() !== $generation) {
            unset($this->skippedPrefixes[$widget]);

            return $prefix;
        }
        $widget->watchPrefix($prefix->scanned, $generation);
        $this->skippedPrefixes[$widget] = $prefix;

        return $prefix;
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

    private function cacheRegions(AbstractWidget $widget, LineBufferInterface $lines, ?SkippedPrefix $prefix, bool $childrenChanged): void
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
            $children = $widget->all();
            if (null !== $prefix && !$childrenChanged) {
                // Children skipped above the scrollback are committed rows without a transient one: their walk placed them, so
                // the fold carries on from where they end.
                $committed = $prefix->height;
                $previousPlaced = $lastingSeen = true;
                $children = \array_slice($children, $prefix->scanned);
            }
            foreach ($children as $child) {
                $rect = $this->positionTracker->getWidgetRect($child);
                // A hook changed the children while they were laid out: the skipped ones are no longer at the positions the
                // prefix names, but the rectangle of their last walk still tells which rows the frame holds, while they are listed.
                if (null === $rect || !$childrenChanged && !$this->positionTracker->wasPlaced($child)) {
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
