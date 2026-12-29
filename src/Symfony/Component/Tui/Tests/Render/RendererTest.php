<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Tui\Tests\Render;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Tui\Ansi\AnsiUtils;
use Symfony\Component\Tui\Exception\RenderException;
use Symfony\Component\Tui\Render\ConcatenatedLineBuffer;
use Symfony\Component\Tui\Render\LineBufferInterface;
use Symfony\Component\Tui\Render\RenderContext;
use Symfony\Component\Tui\Render\Renderer;
use Symfony\Component\Tui\Style\Align;
use Symfony\Component\Tui\Style\Border;
use Symfony\Component\Tui\Style\Direction;
use Symfony\Component\Tui\Style\Padding;
use Symfony\Component\Tui\Style\Style;
use Symfony\Component\Tui\Style\StyleSheet;
use Symfony\Component\Tui\Style\TextAlign;
use Symfony\Component\Tui\Style\VerticalAlign;
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;
use Symfony\Component\Tui\Widget\AbstractWidget;
use Symfony\Component\Tui\Widget\CollapsibleWidget;
use Symfony\Component\Tui\Widget\ContainerWidget;
use Symfony\Component\Tui\Widget\ParentInterface;
use Symfony\Component\Tui\Widget\TextWidget;

class RendererTest extends TestCase
{
    #[DataProvider('sharedTreeLayouts')]
    public function testFreshBuffersFromAnotherRendererKeepDescendantsAligned(Direction $direction, bool $fill, int $expectedRow)
    {
        $root = new ContainerWidget();
        $root->setStyle((new Style())->withDirection($direction)->withVerticalAlign(VerticalAlign::Bottom));
        $root->add(new TextWidget("A\nB\nC"));
        $nested = new ContainerWidget();
        $nested->expandVertically($fill);
        $nested->add($text = new TextWidget('Z'));
        $root->add($nested);
        $first = new Renderer(null, null, true);
        foreach ([$first, new Renderer(null, null, true), $first] as $renderer) {
            $lines = $renderer->renderFrame($root, 40, $expectedRow + 1);
            $this->assertSame($expectedRow, $renderer->getWidgetRect($text)?->row);
            $this->assertStringContainsString('Z', $lines->getLine($expectedRow));
        }
    }

    public static function sharedTreeLayouts(): iterable
    {
        yield 'horizontal bottom alignment' => [Direction::Horizontal, false, 2];
        yield 'vertical measured child' => [Direction::Vertical, false, 3];
        yield 'vertical fill child' => [Direction::Vertical, true, 3];
    }

    public function testRegionCacheDoesNotRetainAnInvalidatedWidgetsBuffer()
    {
        $renderer = new Renderer(null, null, true);
        foreach ([false, true] as $hidden) {
            $widget = new TextWidget('old buffer');
            $widget->setStyle((new Style())->withHidden($hidden));
            $buffer = \WeakReference::create($renderer->renderWidgetLines($widget, new RenderContext(40, 10)));
            $this->assertNotNull($buffer->get());
            $widget->invalidate();
            $this->assertNull($buffer->get());
        }
    }

    public function testRegionCacheMatchesTheExactRenderedBuffer()
    {
        $root = new ContainerWidget();
        $root->add($final = (new TextWidget("one\ntwo\nthree"))->finalize());
        $first = new Renderer(null, null, true);
        $second = new Renderer(null, null, true);
        $first->renderFrame($root, 40, 10);
        $this->assertSame(3, $first->getCommittedLineCount());
        $final->setText('short');
        $second->renderFrame($root, 40, 10);
        $this->assertCount(1, $first->renderFrame($root, 40, 10));
        $this->assertSame(1, $first->getCommittedLineCount());
    }

    public function testRegionsAreOnlyDerivedWhenEnabledAtConstruction()
    {
        $root = new ContainerWidget();
        $root->add((new TextWidget("A\nB"))->finalize());
        $root->add((new TextWidget('popup'))->transient());

        // Without committed regions nothing is derived: the flags alone cost no bookkeeping.
        $legacy = new Renderer();
        $legacy->renderFrame($root, 40, 10);
        $this->assertSame(0, $legacy->getCommittedLineCount());
        $this->assertSame(0, $legacy->getTransientRowCount());

        $renderer = new Renderer(null, null, true);
        $renderer->renderFrame($root, 40, 10);
        $this->assertSame(2, $renderer->getCommittedLineCount());
        $this->assertSame(1, $renderer->getTransientRowCount());
    }

    #[DataProvider('transientGapLayouts')]
    public function testOnlySpacingIntroducedByTransientChildrenIsTransient(array $flags, int $expected)
    {
        $root = new ContainerWidget();
        $root->setStyle((new Style())->withGap(1));
        foreach ($flags as $transient) {
            $root->add((new TextWidget('row'))->transient($transient));
        }
        $renderer = new Renderer(null, null, true);
        for ($i = 0; $i < 2; ++$i) {
            $renderer->renderFrame($root, 40, 10);
            $this->assertSame($expected, $renderer->getTransientRowCount());
        }
    }

    public static function transientGapLayouts(): iterable
    {
        yield 'first' => [[true, false], 2];
        yield 'first two' => [[true, true, false], 4];
        yield 'last two' => [[false, true, true], 4];
        yield 'both ends' => [[true, false, true], 4];
        yield 'only transient' => [[true, true], 3];
        yield 'middle' => [[false, true, false], 2];
    }

    public function testBoundariesUsePlacementsBeforeHooksChangeVisibility()
    {
        $root = new ContainerWidget();
        $head = new class extends AbstractWidget {
            public ?TextWidget $show = null;

            public function beforeRender(): void
            {
                $this->show?->setStyle((new Style())->withHidden(false));
            }

            public function render(RenderContext $context): array
            {
                return ['head'];
            }
        };
        $root->add($head);
        $root->add($final = new TextWidget('final'));
        $root->add(new TextWidget('editor'));
        $renderer = new Renderer(null, null, true);
        $renderer->renderFrame($root, 40, 10);
        $final->finalize()->setStyle((new Style())->withHidden());
        $head->show = $final;
        $lines = $renderer->renderFrame($root, 40, 10);
        $this->assertSame(['head', 'editor'], array_map('rtrim', $lines->toArray()));
        $this->assertSame(0, $renderer->getCommittedLineCount());
    }

    public function testEmptyNestedHorizontalLayoutForgetsDescendants()
    {
        $root = new ContainerWidget();
        $horizontal = new ContainerWidget();
        $horizontal->setStyle((new Style())->withDirection(Direction::Horizontal));
        $horizontal->add($child = (new TextWidget('A'))->finalize());
        $root->add($horizontal);
        $renderer = new Renderer();
        $renderer->renderFrame($root, 40, 10);
        $child->setText('');
        $renderer->renderFrame($root, 40, 10);
        $this->assertNull($renderer->getWidgetRect($horizontal));
        $this->assertNull($renderer->getWidgetRect($child));
    }

    public function testEmptyHorizontalLayoutForgetsChildRegions()
    {
        $root = new ContainerWidget();
        $root->setStyle((new Style(new Padding(1, 0, 1, 0)))->withDirection(Direction::Horizontal));
        $root->add($child = (new TextWidget('A'))->finalize());
        $renderer = new Renderer(null, null, true);
        $renderer->renderFrame($root, 40, 10);
        $this->assertSame(2, $renderer->getCommittedLineCount());
        $child->setText('');
        $renderer->renderFrame($root, 40, 10);
        $this->assertNull($renderer->getWidgetRect($child));
        $this->assertSame(0, $renderer->getCommittedLineCount());
    }

    public function testOmittedHorizontalChildrenDoNotContributeRegions()
    {
        $root = new ContainerWidget();
        $root->setStyle((new Style())->withDirection(Direction::Horizontal));
        $root->add(new TextWidget("A\nA"));
        $root->add((new TextWidget("B\nB"))->finalize()->transient());
        $renderer = new Renderer(null, null, true);
        $renderer->renderFrame($root, 3, 10);
        $this->assertSame(2, $renderer->getCommittedLineCount());
        $renderer->renderFrame($root, 1, 10);
        $this->assertSame(0, $renderer->getCommittedLineCount());
        $this->assertSame(0, $renderer->getTransientRowCount());
    }

    public function testCompositeDescendantFlagsAreIgnoredEvenWithAnOldLayoutRect()
    {
        $renderer = new Renderer(null, null, true);
        $tui = new Tui(null, new VirtualTerminal(40, 10), null, null, $renderer);
        $tui->add($content = (new TextWidget('content'))->finalize()->transient());
        $tui->requestRender();
        $tui->processRender();
        $this->assertSame(1, $renderer->getCommittedLineCount());
        $tui->remove($content);
        $composite = new CollapsibleWidget('Title', $content);
        $composite->expand();
        $tui->add($composite);
        $tui->requestRender();
        $tui->processRender();
        $this->assertSame(0, $renderer->getCommittedLineCount());
        $this->assertSame(0, $renderer->getTransientRowCount());
        $composite->finalize();
        $tui->requestRender();
        $tui->processRender();
        $this->assertSame(2, $renderer->getCommittedLineCount());
    }

    public function testPostRenderOverridesSuppressDescendantFlagsButNotTheirOwn()
    {
        $root = new class extends ContainerWidget {
            public function postRender(array $lines, RenderContext $context): array
            {
                return ['banner', ...$lines];
            }
        };
        $root->add((new TextWidget('final'))->finalize()->transient());
        $renderer = new Renderer(null, null, true);
        $renderer->renderFrame($root, 40, 10);
        $this->assertSame(0, $renderer->getCommittedLineCount());
        $this->assertSame(0, $renderer->getTransientRowCount());
        $root->transient();
        $renderer->renderFrame($root, 40, 10);
        $this->assertSame(2, $renderer->getTransientRowCount());
        $root->finalize();
        $renderer->renderFrame($root, 40, 10);
        $this->assertSame(2, $renderer->getCommittedLineCount());
        $this->assertSame(0, $renderer->getTransientRowCount());
    }

    public function testRegionCountsSurviveCachedSubtreesAndTheirMovement()
    {
        $renderer = new Renderer(null, null, true);
        $root = new ContainerWidget();
        $heading = new TextWidget('heading');
        $transcript = new ContainerWidget();
        $final = (new TextWidget('final'))->finalize();
        $transcript->add(new TextWidget('unflagged'));
        $transcript->add($final);
        $popup = (new TextWidget("popup\nsecond"))->transient();
        $root->add($heading);
        $root->add($transcript);
        $root->add($popup);
        $root->add(new TextWidget('footer'));

        foreach ([3, 3, 4] as $index => $committed) {
            if (2 === $index) {
                $heading->setText("heading\nextra");
            }
            $renderer->renderFrame($root, 40, 10);
            $this->assertSame($committed, $renderer->getCommittedLineCount());
            $this->assertSame(2, $renderer->getTransientRowCount());
        }
        $final->finalize(false);
        $popup->transient(false);
        $renderer->renderFrame($root, 40, 10);
        $this->assertSame(0, $renderer->getCommittedLineCount());
        $this->assertSame(0, $renderer->getTransientRowCount());
    }

    public function testRegionCountsIncludeChromeAndGapsAndExcludeHiddenWidgets()
    {
        $root = new ContainerWidget();
        $root->setStyle((new Style(Padding::all(1)))->withGap(2));
        $root->add(new TextWidget('heading'));
        $final = (new TextWidget('final'))->finalize();
        $final->setStyle(new Style(Padding::all(1)));
        $root->add($final);
        $hidden = (new TextWidget('hidden'))->finalize()->transient();
        $hidden->setStyle((new Style())->withHidden());
        $root->add($hidden);
        $root->add((new TextWidget('popup'))->transient());
        $root->add(new TextWidget('footer'));
        foreach ([new Renderer(null, null, true), new Renderer(null, null, true)] as $renderer) {
            $renderer->renderFrame($root, 40, 20);
            $this->assertSame(7, $renderer->getCommittedLineCount());
            $this->assertSame(3, $renderer->getTransientRowCount());
        }
    }

    public function testAnEmptyFinalWidgetDoesNotReuseItsPreviousBottomRow()
    {
        $final = new class extends AbstractWidget {
            public bool $empty = false;

            public function render(RenderContext $context): array
            {
                return $this->empty ? [] : ['final'];
            }
        };
        $root = new ContainerWidget();
        $root->add(new TextWidget('heading'));
        $root->add($final->finalize()->transient());
        $root->add(new TextWidget('footer'));
        $renderer = new Renderer(null, null, true);
        $renderer->renderFrame($root, 40, 10);
        $this->assertSame(2, $renderer->getCommittedLineCount());
        $final->empty = true;
        $final->invalidate();
        $renderer->renderFrame($root, 40, 10);
        $this->assertNull($renderer->getWidgetRect($final));
        $this->assertSame(0, $renderer->getCommittedLineCount());
        $this->assertSame(0, $renderer->getTransientRowCount());
    }

    public function testHorizontalRowsAreLastingUnlessTheContainerIsTransient()
    {
        $root = new ContainerWidget();
        $root->add((new TextWidget('final'))->finalize()->transient());
        $popup = (new ContainerWidget())->transient();
        $popup->setStyle((new Style())->withDirection(Direction::Horizontal));
        $popup->add((new TextWidget("one\ntwo"))->transient());
        $popup->add((new TextWidget('three'))->transient());
        $root->add($popup);
        $renderer = new Renderer(null, null, true);
        $renderer->renderFrame($root, 40, 10);
        $this->assertSame(1, $renderer->getCommittedLineCount());
        $this->assertSame(2, $renderer->getTransientRowCount());
        $popup->transient(false);
        $renderer->renderFrame($root, 40, 10);
        $this->assertSame(0, $renderer->getTransientRowCount());
    }

    // ---------------------------------------------------------------
    // Render caching
    // ---------------------------------------------------------------

    public function testRenderCacheInvalidatedWhenWidgetChanges()
    {
        $renderer = new Renderer();
        $text = new TextWidget('Before');
        $root = new ContainerWidget();
        $root->add($text);

        $before = $renderer->renderFrame($root, 40, 10)->toArray();
        $text->setText('After');
        $after = $renderer->renderFrame($root, 40, 10)->toArray();

        $this->assertNotSame($before, $after);
        $this->assertStringContainsString('Before', $before[0]);
        $this->assertStringContainsString('After', $after[0]);
    }

    public function testRenderCacheInvalidatedWhenDimensionsChange()
    {
        $renderer = new Renderer();
        $fill = new ContainerWidget();
        $fill->expandVertically(true);
        $fill->add(new TextWidget('A'));

        $root = new ContainerWidget();
        $root->add($fill);

        $small = $renderer->renderFrame($root, 40, 5)->toArray();
        $large = $renderer->renderFrame($root, 40, 10)->toArray();

        // The fill child expands differently with different rows
        $this->assertNotSame($small, $large);
        $this->assertCount(5, $small);
        $this->assertCount(10, $large);
    }

    public function testRenderCacheInvalidatedWhenChildrenChange()
    {
        $renderer = new Renderer();
        $root = new ContainerWidget();
        $root->add(new TextWidget('First'));

        $oneChild = $renderer->renderFrame($root, 40, 10)->toArray();

        $root->add(new TextWidget('Second'));
        $twoChildren = $renderer->renderFrame($root, 40, 10)->toArray();

        $this->assertCount(1, $oneChild);
        $this->assertCount(2, $twoChildren);
    }

    public function testRenderCacheInvalidatedWhenChildRemovedAfterFirstRender()
    {
        $renderer = new Renderer();
        $root = new ContainerWidget();
        $first = new TextWidget('First');
        $second = new TextWidget('Second');
        $root->add($first);
        $root->add($second);

        $before = $renderer->renderFrame($root, 40, 10)->toArray();

        $root->remove($second);
        $after = $renderer->renderFrame($root, 40, 10)->toArray();

        $this->assertCount(2, $before);
        $this->assertCount(1, $after);
        $this->assertStringContainsString('First', $after[0]);
    }

    // ---------------------------------------------------------------
    // Fill-height distribution with multiple fill children
    // ---------------------------------------------------------------

    public function testFillHeightDistributesEvenlyAmongTwoFillChildren()
    {
        $renderer = new Renderer();
        $root = new ContainerWidget();

        $fill1 = new ContainerWidget();
        $fill1->expandVertically(true);
        $fill1->add(new TextWidget('A'));

        $fill2 = new ContainerWidget();
        $fill2->expandVertically(true);
        $fill2->add(new TextWidget('B'));

        $root->add($fill1);
        $root->add($fill2);

        // 10 rows / 2 fill children = 5 each
        $result = $renderer->renderFrame($root, 20, 10)->toArray();
        $this->assertCount(10, $result);
    }

    public function testFillHeightWithGapBetweenFillChildren()
    {
        $renderer = new Renderer();
        $root = new ContainerWidget();
        $root->setStyle(new Style(gap: 2));

        $fill1 = new ContainerWidget();
        $fill1->expandVertically(true);
        $fill1->add(new TextWidget('A'));

        $fill2 = new ContainerWidget();
        $fill2->expandVertically(true);
        $fill2->add(new TextWidget('B'));

        $root->add($fill1);
        $root->add($fill2);

        // 10 rows - 2 gap = 8 remaining, 8 / 2 = 4 each, total = 4 + 2 + 4 = 10
        $result = $renderer->renderFrame($root, 20, 10)->toArray();
        $this->assertCount(10, $result);
    }

    public function testFillHeightDistributesRemainderToFirstChildren()
    {
        $renderer = new Renderer();
        $root = new ContainerWidget();

        $fill1 = new ContainerWidget();
        $fill1->expandVertically(true);
        $fill1->add(new TextWidget('A'));

        $fill2 = new ContainerWidget();
        $fill2->expandVertically(true);
        $fill2->add(new TextWidget('B'));

        $root->add($fill1);
        $root->add($fill2);

        // 11 rows / 2 = 5 base + 1 extra => first gets 6, second gets 5 = 11
        $result = $renderer->renderFrame($root, 20, 11)->toArray();
        $this->assertCount(11, $result, 'Remainder rows should be distributed');
    }

    // ---------------------------------------------------------------
    // Chrome application (borders + padding + background)
    // ---------------------------------------------------------------

    /**
     * @return iterable<string, array{Style, int}>
     */
    public static function chromeLineCountProvider(): iterable
    {
        yield 'padding only' => [new Style(padding: new Padding(1, 0, 1, 0)), 3];
        yield 'border only' => [new Style(border: Border::all(1, 'none')), 3];
        yield 'border and padding' => [new Style(padding: Padding::all(1), border: Border::all(1, 'none')), 5];
    }

    #[DataProvider('chromeLineCountProvider')]
    public function testChromeLineCount(Style $style, int $expectedLines)
    {
        $renderer = new Renderer();
        $root = new ContainerWidget();
        $root->setStyle($style);
        $root->add(new TextWidget('Content'));

        $result = $renderer->renderFrame($root, 40, 10)->toArray();

        $this->assertCount($expectedLines, $result);
    }

    public function testChromeWithBackgroundAppliesAnsiCodes()
    {
        $renderer = new Renderer();
        $root = new ContainerWidget();
        $root->setStyle(new Style(background: 'red'));
        $root->add(new TextWidget('BG'));

        $result = $renderer->renderFrame($root, 20, 10)->toArray();

        // Red background ANSI code (\e[41m) should be in the output
        $this->assertStringContainsString("\x1b[41m", $result[0]);
    }

    public function testChromeWithHorizontalPaddingReducesContentWidth()
    {
        $renderer = new Renderer();
        $root = new ContainerWidget();
        // 5 left + 5 right padding = 10 columns consumed
        $root->setStyle(new Style(padding: new Padding(0, 5, 0, 5)));
        // Text that would be wider than the inner area
        $root->add(new TextWidget('ABCDEFGHIJKLMNOPQRSTUVWXYZ'));

        $result = $renderer->renderFrame($root, 20, 10)->toArray();

        // Inner width = 20 - 10 = 10, text should wrap or be contained
        foreach ($result as $line) {
            $this->assertLessThanOrEqual(20, AnsiUtils::visibleWidth($line));
        }
    }

    // ---------------------------------------------------------------
    // Hidden widget filtering
    // ---------------------------------------------------------------

    public function testHiddenChildrenDoNotTakeLayoutSpace()
    {
        $renderer = new Renderer();
        $root = new ContainerWidget();
        $root->add(new TextWidget('Visible'));

        $hidden = new TextWidget('Hidden');
        $hidden->setStyle(new Style(hidden: true));
        $root->add($hidden);

        $root->add(new TextWidget('Also visible'));

        $result = $renderer->renderFrame($root, 40, 10)->toArray();

        // Only 2 visible children should produce lines
        $this->assertCount(2, $result);

        $visible = implode("\n", array_map(static fn (string $line) => AnsiUtils::stripAnsiCodes($line), $result));
        $this->assertStringContainsString('Visible', $visible);
        $this->assertStringContainsString('Also visible', $visible);
        $this->assertStringNotContainsString('Hidden', $visible);
    }

    public function testHiddenChildrenDoNotAffectGap()
    {
        $renderer = new Renderer();
        $root = new ContainerWidget();
        $root->setStyle(new Style(gap: 1));
        $root->add(new TextWidget('First'));

        $hidden = new TextWidget('Hidden');
        $hidden->setStyle(new Style(hidden: true));
        $root->add($hidden);

        $root->add(new TextWidget('Second'));

        $result = $renderer->renderFrame($root, 40, 10)->toArray();

        // Only 2 visible children + 1 gap = 3 lines
        $this->assertCount(3, $result);
    }

    public function testHiddenContainerRendersNothing()
    {
        $renderer = new Renderer();
        $root = new ContainerWidget();
        $root->setStyle(new Style(hidden: true));
        $root->add(new TextWidget('Should not render'));

        $result = $renderer->renderFrame($root, 40, 10)->toArray();
        $this->assertSame([], $result);
    }

    // ---------------------------------------------------------------
    // Outer style resolution (ancestor chain merging)
    // ---------------------------------------------------------------

    public function testOuterStylePropagatesThroughAncestors()
    {
        $renderer = new Renderer();
        $root = new ContainerWidget();
        $root->setStyle(new Style(background: 'blue'));

        $child = new ContainerWidget();
        $child->setStyle(new Style(border: Border::all(1, 'none')));

        $innerText = new TextWidget('Deep');
        $child->add($innerText);
        $root->add($child);

        $result = $renderer->renderFrame($root, 40, 10)->toArray();

        // The root's blue background (ANSI code \e[44m) should appear in the
        // child's border rows since border segments reset to the outer background
        $borderTopRow = $result[0];
        $this->assertStringContainsString("\x1b[44m", $borderTopRow, 'Outer blue background should propagate to child border');
    }

    public function testOuterStyleCloserAncestorOverridesDistant()
    {
        $renderer = new Renderer();

        // Grandparent sets red background
        $grandparent = new ContainerWidget();
        $grandparent->setStyle(new Style(background: 'red'));

        // Parent overrides with green background
        $parent = new ContainerWidget();
        $parent->setStyle(new Style(background: 'green'));

        // Child with a border will use outer style for border rendering
        $child = new ContainerWidget();
        $child->setStyle(new Style(border: Border::all(1, 'none')));
        $child->add(new TextWidget('Nested'));

        $grandparent->add($parent);
        $parent->add($child);

        $result = $renderer->renderFrame($grandparent, 40, 10)->toArray();

        // border-top + content + border-bottom = 3 lines
        $this->assertCount(3, $result);

        // The parent's green background (\e[42m) should appear in the child's
        // border rows: the outer style chain resolves green (closer ancestor)
        // as the outer background for border segment reset codes
        $this->assertStringContainsString("\x1b[42m", $result[0], 'Parent green background should propagate as outer style to child border');
    }

    // ---------------------------------------------------------------
    // Nested containers with conflicting styles
    // ---------------------------------------------------------------

    public function testNestedContainersWithDifferentDirections()
    {
        $renderer = new Renderer();

        // Outer: vertical
        $outer = new ContainerWidget();
        $outer->setStyle(new Style(direction: Direction::Vertical));

        // Inner: horizontal
        $inner = new ContainerWidget();
        $inner->setStyle(new Style(direction: Direction::Horizontal));
        $inner->add(new TextWidget('Left'));
        $inner->add(new TextWidget('Right'));

        $outer->add(new TextWidget('Top'));
        $outer->add($inner);

        $result = $renderer->renderFrame($outer, 40, 10)->toArray();

        // Top is on first line, inner's two children on one line
        $this->assertCount(2, $result);
        $this->assertStringContainsString('Top', AnsiUtils::stripAnsiCodes($result[0]));
        $innerLine = AnsiUtils::stripAnsiCodes($result[1]);
        $this->assertStringContainsString('Left', $innerLine);
        $this->assertStringContainsString('Right', $innerLine);
    }

    public function testNestedContainersWithConflictingPadding()
    {
        $renderer = new Renderer();

        $outer = new ContainerWidget();
        $outer->setStyle(new Style(padding: Padding::all(1)));

        $inner = new ContainerWidget();
        $inner->setStyle(new Style(padding: new Padding(0, 2, 0, 2)));
        $inner->add(new TextWidget('Content'));

        $outer->add($inner);

        $result = $renderer->renderFrame($outer, 40, 10)->toArray();

        // Outer: 1 top + 1 bottom padding
        // Inner: 0 top + 0 bottom but 2 left/right padding
        // Total: 1 top + 1 content + 1 bottom = 3
        $this->assertCount(3, $result);

        // Content line should have outer padding + inner padding
        foreach ($result as $line) {
            $this->assertLessThanOrEqual(40, AnsiUtils::visibleWidth($line));
        }
    }

    public function testNestedContainersWithBordersStack()
    {
        $renderer = new Renderer();

        $outer = new ContainerWidget();
        $outer->setStyle(new Style(border: Border::all(1, 'none')));

        $inner = new ContainerWidget();
        $inner->setStyle(new Style(border: Border::all(1, 'none')));
        $inner->add(new TextWidget('Deep'));

        $outer->add($inner);

        $result = $renderer->renderFrame($outer, 40, 10)->toArray();

        // Outer border top + inner border top + content + inner border bottom + outer border bottom = 5
        $this->assertCount(5, $result);
    }

    // ---------------------------------------------------------------
    // Edge cases
    // ---------------------------------------------------------------

    public function testContainerWithZeroWidthAfterChromeDeduction()
    {
        $renderer = new Renderer();
        $root = new ContainerWidget();
        // Border takes 2 columns (left + right), padding takes 8 columns, total chrome = 10
        // With width 10, inner width = max(1, 10 - 10) = 1
        $root->setStyle(new Style(
            padding: new Padding(0, 4, 0, 4),
            border: Border::all(1, 'none'),
        ));
        $root->add(new TextWidget('X'));

        $result = $renderer->renderFrame($root, 10, 10)->toArray();

        // Should render without error, content area is 1 column
        $this->assertStringContainsString('X', implode("\n", $result));
    }

    public function testManyChildrenExceedingAvailableVerticalSpace()
    {
        $renderer = new Renderer();
        $root = new ContainerWidget();

        for ($i = 0; $i < 50; ++$i) {
            $root->add(new TextWidget("Line $i"));
        }

        // Only 10 rows available but 50 children
        $result = $renderer->renderFrame($root, 40, 10)->toArray();

        // All 50 children still produce lines (no truncation at container level)
        $this->assertCount(50, $result);
    }

    public function testHorizontalLayoutWithMoreChildrenThanColumns()
    {
        $renderer = new Renderer();
        $root = new ContainerWidget();
        $root->setStyle(new Style(direction: Direction::Horizontal));

        // 10 children with only 5 columns: only the first 5 fit
        for ($i = 0; $i < 10; ++$i) {
            $root->add(new TextWidget((string) $i));
        }

        $result = $renderer->renderFrame($root, 5, 10)->toArray();

        // Only children 0–4 are rendered (one per column), each 1 column wide
        $visible = AnsiUtils::stripAnsiCodes($result[0]);
        $this->assertSame(5, AnsiUtils::visibleWidth($result[0]));
        $this->assertStringContainsString('0', $visible);
        $this->assertStringContainsString('4', $visible);
        // Child "5" and beyond are truncated away
        $this->assertStringNotContainsString('5', $visible);
    }

    /**
     * @return iterable<string, array{Style, int}>
     */
    public static function emptyContainerChromeProvider(): iterable
    {
        yield 'border only' => [new Style(border: Border::all(1, 'none')), 2];
        yield 'border and padding' => [new Style(padding: Padding::all(1), border: Border::all(1, 'none')), 4];
    }

    #[DataProvider('emptyContainerChromeProvider')]
    public function testEmptyContainerWithChrome(Style $style, int $expectedLines)
    {
        $renderer = new Renderer();
        $root = new ContainerWidget();
        $root->setStyle($style);

        $result = $renderer->renderFrame($root, 20, 10)->toArray();

        $this->assertCount($expectedLines, $result);
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function horizontalLayoutColumnsProvider(): iterable
    {
        yield 'equal distribution (30/3)' => [30];
        yield 'remainder distribution (31/3)' => [31];
    }

    #[DataProvider('horizontalLayoutColumnsProvider')]
    public function testHorizontalLayoutColumnDistribution(int $totalColumns)
    {
        $renderer = new Renderer();
        $root = new ContainerWidget();
        $root->setStyle(new Style(direction: Direction::Horizontal));

        $root->add(new TextWidget('A'));
        $root->add(new TextWidget('B'));
        $root->add(new TextWidget('C'));

        $result = $renderer->renderFrame($root, $totalColumns, 10)->toArray();

        $this->assertCount(1, $result);
        $this->assertSame($totalColumns, AnsiUtils::visibleWidth($result[0]));
    }

    public function testContainerWithOnlyHiddenChildrenProducesNoOutput()
    {
        $renderer = new Renderer();
        $root = new ContainerWidget();

        $h1 = new TextWidget('Hidden 1');
        $h1->setStyle(new Style(hidden: true));
        $h2 = new TextWidget('Hidden 2');
        $h2->setStyle(new Style(hidden: true));

        $root->add($h1);
        $root->add($h2);

        $result = $renderer->renderFrame($root, 40, 10)->toArray();
        $this->assertSame([], $result);
    }

    public function testStyleSheetRuleAppliedToWidget()
    {
        $styleSheet = new StyleSheet([
            TextWidget::class => new Style(bold: true),
        ]);
        $renderer = new Renderer($styleSheet);
        $root = new ContainerWidget();
        $root->add(new TextWidget('Bold text'));

        $result = $renderer->renderFrame($root, 40, 10)->toArray();

        // Bold ANSI code should be in the output
        $this->assertStringContainsString("\x1b[1m", $result[0]);
    }

    // ---------------------------------------------------------------
    // Inner dimension computation consistency
    // ---------------------------------------------------------------

    public function testContainerInnerDimensionsWithBorderAndPadding()
    {
        $renderer = new Renderer();
        $root = new ContainerWidget();
        // border=1 each side + padding=2 each side => 6 off each dimension
        $root->setStyle(new Style(
            border: Border::all(1, 'none'),
            padding: Padding::all(2),
        ));

        // outer=40 cols => inner = 40 - 2 (border) - 4 (padding) = 34 content width
        // 'X' * 34 fits exactly one content line
        $root->add(new TextWidget(str_repeat('X', 34)));

        $result = $renderer->renderFrame($root, 40, 10)->toArray();

        // Row count: border-top(1) + padding-top(2) + content(1) + padding-bottom(2) + border-bottom(1) = 7
        $this->assertCount(7, $result);

        // Every line should have visible width = 40 (full outer width with chrome)
        $this->assertSame(40, AnsiUtils::visibleWidth($result[3]));
    }

    public function testInnerDimensionsNeverBelowOne()
    {
        $renderer = new Renderer();
        $root = new ContainerWidget();
        // Huge padding that exceeds the available space
        $root->setStyle(new Style(
            padding: Padding::all(50),
        ));
        $root->add(new TextWidget('X'));

        // Even with 10x5 viewport and padding=50 each side, padding is clamped
        // so inner content gets at least 1 column and lines don't exceed width
        $result = $renderer->renderFrame($root, 10, 5)->toArray();

        // Content is rendered and no line exceeds the container width
        $this->assertStringContainsString('X', implode('', $result));
        foreach ($result as $line) {
            $this->assertLessThanOrEqual(10, AnsiUtils::visibleWidth($line));
        }
    }

    // ---------------------------------------------------------------
    // Widget position tracking
    // ---------------------------------------------------------------

    public function testWidgetPositionTrackingForRootWidget()
    {
        $renderer = new Renderer();
        $root = new ContainerWidget();
        $root->add(new TextWidget('Hello'));

        $result = $renderer->renderFrame($root, 40, 10)->toArray();
        $rect = $renderer->getWidgetRect($root);

        $this->assertSame(0, $rect->row);
        $this->assertSame(0, $rect->col);
        $this->assertSame(40, $rect->columns);
        $this->assertSame(\count($result), $rect->rows);
    }

    public function testWidgetPositionTrackingForVerticalChildren()
    {
        $renderer = new Renderer();
        $root = new ContainerWidget();
        $child1 = new TextWidget('Line 1');
        $child2 = new TextWidget('Line 2');
        $child3 = new TextWidget('Line 3');
        $root->add($child1);
        $root->add($child2);
        $root->add($child3);

        $renderer->renderFrame($root, 40, 10)->toArray();

        $rect1 = $renderer->getWidgetRect($child1);
        $rect2 = $renderer->getWidgetRect($child2);
        $rect3 = $renderer->getWidgetRect($child3);

        // Each child takes 1 row, no gap
        $this->assertSame(0, $rect1->row);
        $this->assertSame(1, $rect2->row);
        $this->assertSame(2, $rect3->row);

        // All children span the full width
        $this->assertSame(40, $rect1->columns);
        $this->assertSame(40, $rect2->columns);
        $this->assertSame(40, $rect3->columns);
    }

    public function testWidgetPositionTrackingWithGap()
    {
        $renderer = new Renderer();
        $root = new ContainerWidget();
        $root->setStyle(new Style(gap: 2));
        $child1 = new TextWidget('A');
        $child2 = new TextWidget('B');
        $root->add($child1);
        $root->add($child2);

        $renderer->renderFrame($root, 40, 20)->toArray();

        $rect1 = $renderer->getWidgetRect($child1);
        $rect2 = $renderer->getWidgetRect($child2);

        // First child at row 0, second at row 3 (1 row content + 2 gap)
        $this->assertSame(0, $rect1->row);
        $this->assertSame(3, $rect2->row);
    }

    public function testWidgetPositionTrackingWithPaddingAndBorder()
    {
        $renderer = new Renderer();
        $root = new ContainerWidget();
        $root->setStyle(new Style(
            padding: new Padding(2, 1, 0, 1),
            border: Border::all(1),
        ));
        $child = new TextWidget('Inside');
        $root->add($child);

        $renderer->renderFrame($root, 40, 20)->toArray();

        $rect = $renderer->getWidgetRect($child);

        // Chrome offset: border top (1) + padding top (2) = 3
        $this->assertSame(3, $rect->row);
        // Chrome offset: border left (1) + padding left (1) = 2
        $this->assertSame(2, $rect->col);
    }

    #[DataProvider('provideNarrowBoxStyles')]
    public function testWidgetPositionTrackingInABoxNarrowerThanItsChrome(Style $style)
    {
        for ($columns = 1; $columns <= 12; ++$columns) {
            $root = new ContainerWidget();
            $root->add($box = new ContainerWidget()->setStyle($style));
            $box->add($text = new TextWidget('x'));

            $renderer = new Renderer();
            $lines = $renderer->renderFrame($root, $columns, 10)->toArray();
            $rect = $renderer->getWidgetRect($text);

            $this->assertSame('x', mb_substr(AnsiUtils::stripAnsiCodes($lines[$rect->row]), $rect->col, 1), \sprintf('On %d columns, the text is not drawn at row %d, column %d.', $columns, $rect->row, $rect->col));
        }
    }

    /**
     * @return iterable<string, array{Style}>
     */
    public static function provideNarrowBoxStyles(): iterable
    {
        yield 'padding' => [new Style(padding: new Padding(0, 10, 0, 10))];
        yield 'left padding' => [new Style(padding: new Padding(0, 0, 0, 10))];
        yield 'right padding' => [new Style(padding: new Padding(0, 10, 0, 0))];
        yield 'border' => [new Style(border: Border::all(1))];
        yield 'left border' => [new Style(border: new Border(0, 0, 0, 3))];
        yield 'border and padding' => [new Style(padding: new Padding(1, 3, 1, 2), border: new Border(1, 2, 1, 2))];
    }

    public function testWidgetPositionTrackingForHorizontalChildren()
    {
        $renderer = new Renderer();
        $root = new ContainerWidget();
        $root->setStyle(new Style(direction: Direction::Horizontal));
        $child1 = new TextWidget('Left');
        $child2 = new TextWidget('Right');
        $root->add($child1);
        $root->add($child2);

        $renderer->renderFrame($root, 40, 10)->toArray();

        $rect1 = $renderer->getWidgetRect($child1);
        $rect2 = $renderer->getWidgetRect($child2);

        // Both at row 0
        $this->assertSame(0, $rect1->row);
        $this->assertSame(0, $rect2->row);

        // First child starts at col 0, second at col 20 (40 / 2 children)
        $this->assertSame(0, $rect1->col);
        $this->assertSame(20, $rect2->col);

        // Each gets half the width
        $this->assertSame(20, $rect1->columns);
        $this->assertSame(20, $rect2->columns);
    }

    public function testWidgetPositionTrackingForNestedContainers()
    {
        $renderer = new Renderer();
        $root = new ContainerWidget();
        $root->setStyle(new Style(padding: new Padding(1, 0, 0, 2)));

        $inner = new ContainerWidget();
        $inner->setStyle(new Style(padding: new Padding(1, 0, 0, 3)));
        $leaf = new TextWidget('Deep');
        $inner->add($leaf);
        $root->add($inner);

        $renderer->renderFrame($root, 40, 20)->toArray();

        $innerRect = $renderer->getWidgetRect($inner);
        $leafRect = $renderer->getWidgetRect($leaf);

        // Inner container: root padding-top=1, padding-left=2
        $this->assertSame(1, $innerRect->row);
        $this->assertSame(2, $innerRect->col);

        // Leaf: root padding(1,2) + inner padding(1,3) = row 2, col 5
        $this->assertSame(2, $leafRect->row);
        $this->assertSame(5, $leafRect->col);
    }

    public function testWidgetPositionTrackingReturnsNullForUnrenderedWidget()
    {
        $renderer = new Renderer();
        $root = new ContainerWidget();
        $root->add(new TextWidget('A'));

        $renderer->renderFrame($root, 40, 10)->toArray();

        // A widget that was not part of the tree
        $orphan = new TextWidget('Orphan');
        $this->assertNull($renderer->getWidgetRect($orphan));
    }

    public function testWidgetPositionTrackingForgetsChildrenOfAnEmptiedHorizontalLayout()
    {
        $renderer = new Renderer();
        $root = new ContainerWidget();
        $root->setStyle(new Style()->withDirection(Direction::Horizontal));
        $root->add($left = new TextWidget('Left'));
        $root->add($right = new TextWidget('Right'));

        $renderer->renderFrame($root, 40, 10);
        $left->setText('');
        $right->setText('');
        $renderer->renderFrame($root, 40, 10);

        $this->assertNull($renderer->getWidgetRect($left));
        $this->assertNull($renderer->getWidgetRect($right));
    }

    public function testWidgetPositionTrackingForgetsHorizontalChildrenThatNoLongerFit()
    {
        $renderer = new Renderer();
        $root = new ContainerWidget();
        $root->setStyle(new Style()->withDirection(Direction::Horizontal));
        $root->add(new TextWidget('A'));
        $root->add(new TextWidget('B'));
        $root->add($last = new TextWidget('C'));

        $renderer->renderFrame($root, 3, 10);
        $this->assertSame(2, $renderer->getWidgetRect($last)?->col);

        $renderer->renderFrame($root, 2, 10);
        $this->assertNull($renderer->getWidgetRect($last));
    }

    public function testWidgetPositionTrackingForNonFillChildAfterFillChild()
    {
        $renderer = new Renderer();
        $root = new ContainerWidget();

        // Fill child: expands to consume remaining vertical space
        $fillChild = new ContainerWidget();
        $fillChild->expandVertically(true);
        $fillLeaf = new TextWidget('Fill');
        $fillChild->add($fillLeaf);

        // Non-fill child: renders after the fill child
        $footer = new ContainerWidget();
        $footer->setStyle(new Style(padding: new Padding(0, 0, 0, 1)));
        $footerLeaf = new TextWidget('Footer');
        $footer->add($footerLeaf);

        $root->add($fillChild);
        $root->add($footer);

        $renderer->renderFrame($root, 40, 20)->toArray();

        $fillRect = $renderer->getWidgetRect($fillChild);
        $footerRect = $renderer->getWidgetRect($footer);
        $footerLeafRect = $renderer->getWidgetRect($footerLeaf);

        // Fill child starts at row 0
        $this->assertSame(0, $fillRect->row);

        // Footer starts after fill child (20 rows - 1 row footer = 19 rows fill)
        $this->assertSame(19, $footerRect->row);

        // Footer leaf accounts for footer's padding-left=1
        $this->assertSame(19, $footerLeafRect->row);
        $this->assertSame(1, $footerLeafRect->col);
    }

    public function testWidgetPositionTrackingForDescendantsInHorizontalLayout()
    {
        $renderer = new Renderer();
        $root = new ContainerWidget();
        $root->setStyle(new Style(direction: Direction::Horizontal));

        // Left pane with nested content
        $leftPane = new ContainerWidget();
        $leftPane->setStyle(new Style(padding: new Padding(1, 0, 0, 2)));
        $leftLeaf = new TextWidget('Left');
        $leftPane->add($leftLeaf);

        // Right pane with nested content
        $rightPane = new ContainerWidget();
        $rightPane->setStyle(new Style(padding: new Padding(1, 0, 0, 2)));
        $rightLeaf = new TextWidget('Right');
        $rightPane->add($rightLeaf);

        $root->add($leftPane);
        $root->add($rightPane);

        $renderer->renderFrame($root, 40, 10)->toArray();

        $leftLeafRect = $renderer->getWidgetRect($leftLeaf);
        $rightLeafRect = $renderer->getWidgetRect($rightLeaf);

        // Left leaf: pane padding top=1, left=2
        $this->assertSame(1, $leftLeafRect->row);
        $this->assertSame(2, $leftLeafRect->col);

        // Right leaf: pane starts at col 20 (40/2), padding top=1, left=2
        $this->assertSame(1, $rightLeafRect->row);
        $this->assertSame(22, $rightLeafRect->col);
    }

    public function testWidgetPositionTrackingForDescendantsOfHorizontalChildrenInVerticalLayout()
    {
        $renderer = new Renderer();
        $root = new ContainerWidget();
        $prefix = new TextWidget('Prefix');
        $row = new ContainerWidget();
        $row->setStyle(new Style(direction: Direction::Horizontal));

        $leftPane = new ContainerWidget();
        $leftLeaf = new TextWidget('Left');
        $leftCounter = new CountingLeafWidget();
        $leftPane->add($leftLeaf);
        $leftPane->add($leftCounter);
        $rightPane = new ContainerWidget();
        $rightLeaf = new TextWidget('Right');
        $rightPane->add($rightLeaf);
        $row->add($leftPane);
        $row->add($rightPane);

        $root->add($prefix);
        $root->add($row);

        $renderer->renderFrame($root, 40, 10)->toArray();

        $leftLeafRect = $renderer->getWidgetRect($leftLeaf);
        $this->assertNotNull($leftLeafRect);
        $this->assertSame(1, $leftLeafRect->row);
        $this->assertSame(0, $leftLeafRect->col);
        $rightLeafRect = $renderer->getWidgetRect($rightLeaf);
        $this->assertNotNull($rightLeafRect);
        $this->assertSame(1, $rightLeafRect->row);
        $this->assertSame(20, $rightLeafRect->col);

        // Shift the row down while the left pane stays cached
        $prefix->setText("First line\nSecond line");
        $rightLeaf->setText('Changed');
        $renderer->renderFrame($root, 40, 10)->toArray();

        $this->assertSame(1, $leftCounter->renderCount);
        $this->assertSame(2, $renderer->getWidgetRect($leftLeaf)->row);
        $this->assertSame(2, $renderer->getWidgetRect($rightLeaf)->row);
    }

    public function testWidgetPositionTrackingForDescendantsOfVerticallyAlignedHorizontalChildren()
    {
        $renderer = new Renderer(new StyleSheet([
            '.row' => new Style(direction: Direction::Horizontal, verticalAlign: VerticalAlign::Center),
        ]));

        $root = new ContainerWidget();
        $row = new ContainerWidget();
        $row->addStyleClass('row');

        $tall = new ContainerWidget();
        $tall->add(new TextWidget('top'));
        $tall->add(new TextWidget('mid'));
        $tall->add(new TextWidget('bot'));

        $shortPane = new ContainerWidget();
        $shortLeaf = new TextWidget('url');
        $shortPane->add($shortLeaf);

        $row->add($tall);
        $row->add($shortPane);
        $root->add($row);

        $renderer->renderFrame($root, 40, 10)->toArray();

        // shortPane is 1 line centered in 3: floor((3-1)/2) = 1, and its
        // descendant must carry the same cross-axis offset.
        $this->assertSame(1, $renderer->getWidgetRect($shortPane)->row);
        $this->assertSame(1, $renderer->getWidgetRect($shortLeaf)->row);
    }

    public function testWidgetPositionTrackingForHorizontalChildrenWithVerticalAlignCenter()
    {
        // Shorter children in a horizontal container with VerticalAlign::Center must have their
        // tracked row offset by floor((maxRows - childHeight) / 2) so mouse clicks land correctly.
        $renderer = new Renderer(new StyleSheet([
            '.row' => new Style(direction: Direction::Horizontal, verticalAlign: VerticalAlign::Center),
        ]));

        $root = new ContainerWidget();
        $row = new ContainerWidget();
        $row->addStyleClass('row');

        $tall = new ContainerWidget();
        $tall->add(new TextWidget('top'));
        $tall->add(new TextWidget('mid'));
        $tall->add(new TextWidget('bot'));

        $short = new TextWidget('url');

        $row->add($tall);
        $row->add($short);
        $root->add($row);

        $renderer->renderFrame($root, 40, 10)->toArray();

        $tallRect = $renderer->getWidgetRect($tall);
        $shortRect = $renderer->getWidgetRect($short);

        // tall is the tallest (3 lines) — no offset
        $this->assertSame(0, $tallRect->row);

        // short is 1 line, centered in 3: floor((3-1)/2) = 1
        $this->assertSame(1, $shortRect->row);
    }

    public function testFillChildExpandsToAllocatedRowsWithoutVerticalAlign()
    {
        // A fill child must pad its output to fill its allocated rows even without VerticalAlign,
        // so that chrome (background-color, border) covers the full height before layoutVertical
        // can append bare empty strings that bypass the chrome applier.
        $renderer = new Renderer();
        $root = new ContainerWidget();
        $root->expandVertically(true);

        $fill = new ContainerWidget();
        $fill->expandVertically(true);
        $fill->add(new TextWidget('Content'));

        $footer = new TextWidget('Footer');

        $root->add($fill);
        $root->add($footer);

        $lines = $renderer->renderFrame($root, 40, 10)->toArray();

        // fill gets 9 rows, footer gets 1 — total must be 10
        $this->assertCount(10, $lines);
        $this->assertStringContainsString('Footer', AnsiUtils::stripAnsiCodes($lines[9]));
        $this->assertStringContainsString('Content', AnsiUtils::stripAnsiCodes($lines[0]));
    }

    public function testVerticalLayoutDoesNotReRenderLeafChildrenInSecondPass()
    {
        $renderer = new Renderer();
        $root = new ContainerWidget();

        $first = new CountingLeafWidget();
        $second = new CountingLeafWidget();
        $root->add($first);
        $root->add($second);

        $renderer->renderFrame($root, 40, 10)->toArray();

        $this->assertSame(1, $first->renderCount);
        $this->assertSame(1, $second->renderCount);
    }

    public function testVerticalLayoutReusesCachedParentChildrenWhenSiblingChanges()
    {
        $renderer = new Renderer();
        $root = new ContainerWidget();

        $prefix = new TextWidget('Prefix');
        $childParent = new CountingParentWidget();
        $childParent->add(new TextWidget('Leaf'));
        $root->add($prefix);
        $root->add($childParent);

        $renderer->renderFrame($root, 40, 10)->toArray();
        $this->assertSame(2, $childParent->renderCount);
        $this->assertSame(1, $renderer->getWidgetRect($childParent)->row);

        $prefix->setText("First line\nSecond line");
        $renderer->renderFrame($root, 40, 10)->toArray();

        $this->assertSame(2, $childParent->renderCount);
        $this->assertSame(2, $renderer->getWidgetRect($childParent)->row);
    }

    // ---------------------------------------------------------------
    // Render cache
    // ---------------------------------------------------------------

    public function testRenderCacheSkipsReRenderForUnchangedWidget()
    {
        $renderer = new Renderer();
        $root = new ContainerWidget();

        $widget = new CountingLeafWidget();
        $root->add($widget);

        $renderer->renderFrame($root, 40, 10)->toArray();
        $this->assertSame(1, $widget->renderCount);

        // Second render with no changes: cache hit, render() not called again
        $renderer->renderFrame($root, 40, 10)->toArray();
        $this->assertSame(1, $widget->renderCount);
    }

    public function testRenderCacheInvalidatesOnWidgetChange()
    {
        $renderer = new Renderer();
        $root = new ContainerWidget();

        $widget = new CountingLeafWidget();
        $root->add($widget);

        $renderer->renderFrame($root, 40, 10)->toArray();
        $this->assertSame(1, $widget->renderCount);

        // Invalidate the widget: next render must call render() again
        $widget->invalidate();
        $renderer->renderFrame($root, 40, 10)->toArray();
        $this->assertSame(2, $widget->renderCount);
    }

    public function testRenderCacheInvalidatesOnDimensionChange()
    {
        $renderer = new Renderer();
        $root = new ContainerWidget();

        $widget = new CountingLeafWidget();
        $root->add($widget);

        $renderer->renderFrame($root, 40, 10)->toArray();
        $this->assertSame(1, $widget->renderCount);

        // Different columns: cache miss, render() called again
        $renderer->renderFrame($root, 60, 10)->toArray();
        $this->assertSame(2, $widget->renderCount);
    }

    /**
     * @param \Closure(ContainerWidget): mixed $change
     */
    #[DataProvider('provideAncestorColorChanges')]
    public function testBorderFollowsTheColorsOfAnAncestor(\Closure $change)
    {
        $build = static function (): ContainerWidget {
            $row = new ContainerWidget();
            $row->setStyle(new Style()->withDirection(Direction::Horizontal));
            $row->add(new TextWidget('Hello')->setStyle(new Style()->withBorder([1])));
            $box = new ContainerWidget();
            $box->setStyle(new Style()->withColor('red'));
            $box->add($row);
            $root = new ContainerWidget();
            $root->add($box);

            return $root;
        };
        $styleSheet = new StyleSheet(['.alert' => new Style()->withBackground('yellow')]);

        $root = $build();
        $renderer = new Renderer($styleSheet);
        $before = $renderer->renderFrame($root, 20, 5)->toArray();
        $change($root->all()[0]);
        $after = $renderer->renderFrame($root, 20, 5)->toArray();

        $expected = $build();
        $change($expected->all()[0]);
        $this->assertNotSame($before, $after);
        $this->assertSame(new Renderer($styleSheet)->renderFrame($expected, 20, 5)->toArray(), $after);
    }

    /**
     * @return iterable<string, array{\Closure(ContainerWidget): mixed}>
     */
    public static function provideAncestorColorChanges(): iterable
    {
        yield 'color' => [static fn (ContainerWidget $box) => $box->setStyle(new Style()->withColor('green'))];
        yield 'background' => [static fn (ContainerWidget $box) => $box->setStyle(new Style()->withColor('red')->withBackground('blue'))];
        yield 'class' => [static fn (ContainerWidget $box) => $box->addStyleClass('alert')];
    }

    public function testBorderFollowsColorsThatAreEqualAsNumbers()
    {
        $box = new ContainerWidget();
        $box->setStyle(new Style()->withBackground('#000000'));
        $box->add(new TextWidget('Hello')->setStyle(new Style()->withBorder([1])));
        $root = new ContainerWidget();
        $root->add($box);
        $renderer = new Renderer();
        $renderer->renderFrame($root, 20, 5)->toArray();

        $box->setStyle(new Style()->withBackground('#00e676'));

        $this->assertStringContainsString('48;2;0;230;118', $renderer->renderFrame($root, 20, 5)->toArray()[0]);
    }

    public function testBorderFollowsTheColorsOfANewParent()
    {
        $box = new ContainerWidget();
        $box->add(new TextWidget('Hello')->setStyle(new Style()->withBorder([1])));
        $red = new ContainerWidget();
        $red->setStyle(new Style()->withColor('red'));
        $green = new ContainerWidget();
        $green->setStyle(new Style()->withColor('green'));
        $root = new ContainerWidget();
        $root->add($red)->add($green);
        $renderer = new Renderer();

        $red->add($box);
        $before = $renderer->renderFrame($root, 20, 5)->toArray();
        $red->remove($box);
        $green->add($box);
        $after = $renderer->renderFrame($root, 20, 5)->toArray();

        $this->assertCount(3, $after);
        $this->assertNotSame($before, $after);
        $this->assertStringContainsString("\e[32m", $after[1]);
        $this->assertStringNotContainsString("\e[31m", implode('', $after));
    }

    public function testRenderCacheSkipsSiblingWhenOnlyOneChildChanges()
    {
        $renderer = new Renderer();
        $root = new ContainerWidget();

        $stable = new CountingLeafWidget();
        $changing = new CountingLeafWidget();
        $root->add($stable);
        $root->add($changing);

        $renderer->renderFrame($root, 40, 10)->toArray();
        $this->assertSame(1, $stable->renderCount);
        $this->assertSame(1, $changing->renderCount);

        // Only invalidate one child: the other should be cached
        $changing->invalidate();
        $renderer->renderFrame($root, 40, 10)->toArray();
        $this->assertSame(1, $stable->renderCount);
        $this->assertSame(2, $changing->renderCount);
    }

    public function testVerticalLayoutPreservesUnchangedChildBuffer()
    {
        $renderer = new Renderer();
        $root = new ContainerWidget();
        $transcript = new ContainerWidget();
        $transcript->add(new TextWidget("First\nSecond"));
        $footer = new TextWidget('Footer 1');
        $root->add($transcript);
        $root->add($footer);

        $firstFrame = $renderer->renderFrame($root, 40, 10);
        $transcriptLines = $renderer->renderWidgetLines($transcript, new RenderContext(40, 10));

        $this->assertTrue($this->containsBuffer($firstFrame, $transcriptLines));

        $footer->setText('Footer 2');
        $nextFrame = $renderer->renderFrame($root, 40, 10);

        $this->assertTrue($this->containsBuffer($nextFrame, $transcriptLines));
    }

    public function testRenderCachePreservesCorrectOutput()
    {
        $renderer = new Renderer();
        $root = new ContainerWidget();

        $widget = new TextWidget('Hello');
        $root->add($widget);

        $first = $renderer->renderFrame($root, 40, 10)->toArray();
        $second = $renderer->renderFrame($root, 40, 10)->toArray();

        $this->assertSame($first, $second);
    }

    public function testRenderCacheStillTracksDescendantPositions()
    {
        $renderer = new Renderer();
        $root = new ContainerWidget();

        $inner = new ContainerWidget();
        $inner->setStyle(new Style(padding: new Padding(1, 0, 0, 2)));
        $leaf = new TextWidget('Nested');
        $inner->add($leaf);
        $root->add($inner);

        // First render populates positions
        $renderer->renderFrame($root, 40, 20)->toArray();
        $leafRect = $renderer->getWidgetRect($leaf);
        $this->assertNotNull($leafRect);
        $this->assertSame(1, $leafRect->row);
        $this->assertSame(2, $leafRect->col);

        // Second render: inner + leaf unchanged, positions still tracked
        $renderer->renderFrame($root, 40, 20)->toArray();
        $leafRect2 = $renderer->getWidgetRect($leaf);
        $this->assertNotNull($leafRect2);
        $this->assertSame(1, $leafRect2->row);
        $this->assertSame(2, $leafRect2->col);
    }

    public function testCachedDescendantPositionsMoveWithTheirParent()
    {
        $renderer = new Renderer();
        $root = new ContainerWidget();
        $prefix = new TextWidget('Prefix');
        $inner = new ContainerWidget();
        $inner->setStyle(new Style(padding: new Padding(1, 0, 0, 2)));
        $leaf = new TextWidget('Nested');
        $inner->add($leaf);
        $root->add($prefix);
        $root->add($inner);

        $renderer->renderFrame($root, 40, 20)->toArray();
        $leafRect = $renderer->getWidgetRect($leaf);
        $this->assertSame(2, $leafRect->row);
        $this->assertSame(2, $leafRect->col);

        $prefix->setText("First line\nSecond line");
        $renderer->renderFrame($root, 40, 20)->toArray();
        $leafRect = $renderer->getWidgetRect($leaf);
        $this->assertSame(3, $leafRect->row);
        $this->assertSame(2, $leafRect->col);
    }

    public function testCachedFillChildDescendantPositionsMoveWithTheirParent()
    {
        $renderer = new Renderer();
        $root = new ContainerWidget();
        $prefix = new TextWidget('Prefix');
        $fill = new ContainerWidget()->expandVertically(true);
        $leaf = new CountingLeafWidget();
        $fill->add($leaf);
        $second = new ContainerWidget()->expandVertically(true);
        $second->add(new TextWidget('Other'));
        $root->add($prefix);
        $root->add($fill);
        $root->add($second);

        // 8 remaining rows split 4/4; after the prefix grows, 7 rows split
        // 4/3, so the first fill child keeps its rows (cache hit) but shifts.
        $renderer->renderFrame($root, 40, 9)->toArray();
        $this->assertSame(1, $leaf->renderCount);
        $this->assertSame(1, $renderer->getWidgetRect($leaf)->row);

        $prefix->setText("First line\nSecond line");
        $renderer->renderFrame($root, 40, 9)->toArray();

        $this->assertSame(1, $leaf->renderCount);
        $this->assertSame(2, $renderer->getWidgetRect($leaf)->row);
    }

    public function testPositionsFollowAChangeInANestedRow()
    {
        $renderer = new Renderer();
        $root = new ContainerWidget();
        $outer = new ContainerWidget();
        $row = new ContainerWidget()->setStyle(new Style(direction: Direction::Horizontal, gap: 1));
        $row->add($a = new TextWidget('a')->setStyle(new Style(flex: 0)));
        $row->add($b = new TextWidget('b')->setStyle(new Style(flex: 0)));
        $outer->add($row);
        $root->add($outer);

        $renderer->renderFrame($root, 40, 10);
        $this->assertSame(2, $renderer->getWidgetRect($b)->col);

        $a->setText('a longer text');
        $renderer->renderFrame($root, 40, 10);

        $this->assertSame(14, $renderer->getWidgetRect($b)->col);
        $this->assertSame(13, $renderer->getWidgetRect($a)->columns);
    }

    public function testPositionsFollowAChangeInAColumnOfARow()
    {
        $renderer = new Renderer();
        $root = new ContainerWidget();
        $row = new ContainerWidget()->setStyle(new Style(direction: Direction::Horizontal));
        $column = new ContainerWidget();
        $column->add($first = new TextWidget('first'));
        $column->add($second = new TextWidget('second'));
        $row->add($column);
        $root->add($row);

        $renderer->renderFrame($root, 40, 10);
        $this->assertSame(1, $renderer->getWidgetRect($second)->row);

        $first->setText("first\nnow on two rows");
        $renderer->renderFrame($root, 40, 10);

        $this->assertSame(2, $renderer->getWidgetRect($second)->row);
    }

    public function testAlignedPositionsAreShiftedOnEveryFrame()
    {
        $renderer = new Renderer();
        $root = new ContainerWidget();
        $root->setStyle(new Style(align: Align::Right));
        $prefix = new TextWidget('tick 0');
        $leaf = new TextWidget('abc');
        $root->add($prefix);
        $root->add($leaf);

        $renderer->renderFrame($root, 20, 5)->toArray();
        $this->assertSame(14, $renderer->getWidgetRect($leaf)->col);

        $prefix->setText('tick 1');
        $renderer->renderFrame($root, 20, 5)->toArray();

        $this->assertSame(14, $renderer->getWidgetRect($leaf)->col);
    }

    public function testAlignedPositionsFollowCachedChildrenThatStartUnshifted()
    {
        $renderer = new Renderer();
        $root = new ContainerWidget();
        $root->setStyle(new Style(align: Align::Right));
        $prefix = new TextWidget(str_repeat('x', 20));
        $inner = new ContainerWidget();
        $leaf = new TextWidget('ab');
        $inner->add($leaf);
        $root->add($prefix);
        $root->add($inner);

        // The prefix fills the width, so nothing is shifted on the first frame.
        $renderer->renderFrame($root, 20, 5)->toArray();
        $this->assertSame(0, $renderer->getWidgetRect($inner)->col);
        $this->assertSame(0, $renderer->getWidgetRect($leaf)->col);

        // Shrinking it introduces an offset while the inner container stays cached.
        $prefix->setText('x');
        $renderer->renderFrame($root, 20, 5)->toArray();

        $this->assertSame(18, $renderer->getWidgetRect($inner)->col);
        $this->assertSame(18, $renderer->getWidgetRect($leaf)->col);
    }

    #[DataProvider('provideTextAlignStyles')]
    public function testWidgetPositionTrackingInATextAlignedContainer(Style $style)
    {
        $renderer = new Renderer();
        $root = new ContainerWidget();
        $root->add($box = new ContainerWidget()->setStyle($style));
        $box->add($text = new TextWidget('a'));
        $box->add($nested = new ContainerWidget());
        $nested->add($nestedText = new TextWidget('xyz'));

        // The nested container is cached after the first frame
        foreach (['a', 'b', 'abcdef'] as $content) {
            $text->setText($content);
            $lines = array_map(AnsiUtils::stripAnsiCodes(...), $renderer->renderFrame($root, 16, 10)->toArray());

            $rect = $renderer->getWidgetRect($text);
            $this->assertSame($content, mb_substr($lines[$rect->row], $rect->col, \strlen($content)));
            $rect = $renderer->getWidgetRect($nestedText);
            $this->assertSame('xyz', mb_substr($lines[$rect->row], $rect->col, 3));
            $this->assertSame($rect->col, $renderer->getWidgetRect($nested)->col);
        }
    }

    /**
     * @return iterable<string, array{Style}>
     */
    public static function provideTextAlignStyles(): iterable
    {
        yield 'left' => [new Style(textAlign: TextAlign::Left)];
        yield 'center' => [new Style(textAlign: TextAlign::Center)];
        yield 'right' => [new Style(textAlign: TextAlign::Right)];
        yield 'center in a box' => [new Style(padding: new Padding(1, 2, 0, 1), border: Border::all(1), textAlign: TextAlign::Center)];
        yield 'with align' => [new Style(align: Align::Center, textAlign: TextAlign::Center)];
        yield 'horizontal' => [new Style(direction: Direction::Horizontal, textAlign: TextAlign::Right)];
    }

    public function testAlignmentAccountsForTextAroundImageSequences()
    {
        $renderer = new Renderer();
        $root = new ContainerWidget();
        $root->setStyle(new Style(align: Align::Right));
        $root->add(new class extends AbstractWidget {
            public function render(RenderContext $context): array
            {
                return ["a\x1b_Gdata\x1b\\b"];
            }
        });

        $lines = $renderer->renderFrame($root, 10, 5)->toArray();

        $this->assertSame(10, AnsiUtils::visibleWidth($lines[0]));
    }

    public function testWidgetLinesDoNotNeedToBeAList()
    {
        $renderer = new Renderer();
        $root = new ContainerWidget();
        $root->add(new class extends AbstractWidget {
            public function render(RenderContext $context): array
            {
                return [0 => 'a', 2 => 'c'];
            }
        });

        $lines = $renderer->renderFrame($root, 10, 5);

        $this->assertSame(['a', 'c'], $lines->toArray());
        $this->assertSame('c', $lines->getLine(1));
    }

    // ---------------------------------------------------------------
    // Width contract validation
    // ---------------------------------------------------------------

    public function testOverwideWidgetThrowsRenderExceptionWithWidgetContext()
    {
        $renderer = new Renderer();
        $root = new ContainerWidget();
        $root->add(new OverwideWidget(50));

        try {
            $renderer->renderFrame($root, 20, 10)->toArray();
            $this->fail('Expected RenderException');
        } catch (RenderException $e) {
            $this->assertStringContainsString('OverwideWidget', $e->getMessage());
            $this->assertSame(50, $e->getLineWidth());
            $this->assertSame(20, $e->getTerminalWidth());
        }
    }

    /**
     * @return iterable<string, array{int, int, int, int}>
     */
    public static function horizontalOverflowProvider(): iterable
    {
        // [childCount, gap, columns, expectedWidth]
        yield 'no gap, 20 children in 8 cols' => [20, 0, 8, 8];
        yield 'gap=1, 10 children in 7 cols' => [10, 1, 7, 7];
        yield 'gap=2, 10 children in 10 cols' => [10, 2, 10, 10];
    }

    #[DataProvider('horizontalOverflowProvider')]
    public function testHorizontalLayoutCapsChildrenToAvailableColumns(int $childCount, int $gap, int $columns, int $expectedWidth)
    {
        $renderer = new Renderer();
        $root = new ContainerWidget();
        $root->setStyle(new Style(direction: Direction::Horizontal, gap: $gap));

        for ($i = 0; $i < $childCount; ++$i) {
            $root->add(new TextWidget((string) $i));
        }

        $result = $renderer->renderFrame($root, $columns, 10)->toArray();
        $this->assertSame($expectedWidth, AnsiUtils::visibleWidth($result[0]));
    }

    public function testBorderedChildrenNarrowerThanTheirBorderStayWithinTheirColumns()
    {
        $renderer = new Renderer();
        $root = new ContainerWidget();
        $row = new ContainerWidget();
        $row->setStyle(new Style(direction: Direction::Horizontal));

        // 20 children in 40 columns leaves 2 columns each, which a left and a
        // right border alone would already exceed
        for ($i = 0; $i < 20; ++$i) {
            $cell = new ContainerWidget();
            $cell->setStyle(new Style(border: Border::all(1, 'none')));
            $cell->add(new TextWidget('x'));
            $row->add($cell);
        }
        $root->add($row);

        $result = $renderer->renderFrame($root, 40, 6)->toArray();

        foreach ($result as $line) {
            $this->assertLessThanOrEqual(40, AnsiUtils::visibleWidth($line));
        }
    }

    private function containsBuffer(LineBufferInterface $buffer, LineBufferInterface $expected): bool
    {
        if ($buffer === $expected) {
            return true;
        }
        if (!$buffer instanceof ConcatenatedLineBuffer) {
            return false;
        }

        foreach ($buffer->getBuffers() as $child) {
            if ($this->containsBuffer($child, $expected)) {
                return true;
            }
        }

        return false;
    }

    public function testStyleChangedDuringBeforeRenderIsApplied()
    {
        $styleSheet = new StyleSheet();
        $styleSheet->addRule('.highlighted', new Style()->withTextAlign(TextAlign::Right));

        $root = new ContainerWidget();
        $root->add($widget = new RestylingWidget());

        $lines = new Renderer($styleSheet)->renderFrame($root, 10, 3)->toArray();

        $this->assertSame('        hi', $lines[0]);
        $this->assertTrue($widget->beforeRenderRan);
    }
    // ---------------------------------------------------------------
    // postRender hook
    // ---------------------------------------------------------------

    private static function newPostRenderWidget(): AbstractWidget
    {
        return new class extends AbstractWidget {
            public array $seenLines = [];
            public int $calls = 0;

            public function render(RenderContext $context): array
            {
                return ['ab'];
            }

            public function postRender(array $lines, RenderContext $context): array
            {
                ++$this->calls;
                $this->seenLines = $lines;

                return array_map(strtoupper(...), $lines);
            }
        };
    }

    public function testPostRenderReceivesTheFinishedBoxAndItsResultIsRendered()
    {
        $renderer = new Renderer();
        $widget = self::newPostRenderWidget();
        $widget->setStyle(new Style(border: Border::all(1, 'none')));
        $root = new ContainerWidget();
        $root->add($widget);

        $frame = implode("\n", $renderer->renderFrame($root, 10, 5)->toArray());

        // The hook saw the box with its border already drawn, not the raw content
        $this->assertCount(3, $widget->seenLines);
        $this->assertStringContainsString('ab', $widget->seenLines[1]);
        $this->assertStringNotContainsString('ab', $widget->seenLines[0]);

        // What the hook returned is what the frame carries
        $this->assertStringContainsString('AB', $frame);
        $this->assertStringNotContainsString('ab', $frame);
    }

    public function testPostRenderResultIsCachedUntilTheWidgetIsInvalidated()
    {
        $renderer = new Renderer();
        $widget = self::newPostRenderWidget();
        $root = new ContainerWidget();
        $root->add($widget);

        $renderer->renderFrame($root, 10, 5);
        $renderer->renderFrame($root, 10, 5);
        $this->assertSame(1, $widget->calls);

        $widget->invalidate();
        $renderer->renderFrame($root, 10, 5);
        $this->assertSame(2, $widget->calls);
    }

    public function testPostRenderLinesKeepTheWidthContract()
    {
        $renderer = new Renderer();
        $widget = new class extends AbstractWidget {
            public function render(RenderContext $context): array
            {
                return ['ab'];
            }

            public function postRender(array $lines, RenderContext $context): array
            {
                return [str_repeat('x', 100)];
            }
        };
        $root = new ContainerWidget();
        $root->add($widget);

        $this->expectException(RenderException::class);

        $renderer->renderFrame($root, 10, 5);
    }
}

/**
 * Test widget that intentionally produces a line wider than the context allows.
 *
 * @internal
 */
class OverwideWidget extends AbstractWidget
{
    public function __construct(private readonly int $outputWidth)
    {
    }

    public function render(RenderContext $context): array
    {
        return [str_repeat('X', $this->outputWidth)];
    }
}

/**
 * @internal
 */
class CountingLeafWidget extends AbstractWidget
{
    public int $renderCount = 0;

    public function render(RenderContext $context): array
    {
        ++$this->renderCount;

        return ['leaf'];
    }
}

/**
 * Adds a style class from beforeRender(), which the Renderer must observe even
 * though the container already resolved this widget's style when filtering out
 * hidden children.
 */
class RestylingWidget extends AbstractWidget
{
    public bool $beforeRenderRan = false;

    public function beforeRender(): void
    {
        $this->beforeRenderRan = true;
        $this->addStyleClass('highlighted');
    }

    public function render(RenderContext $context): array
    {
        return ['hi'];
    }
}

/**
 * @internal
 */
class CountingParentWidget extends AbstractWidget implements ParentInterface
{
    public int $renderCount = 0;

    /** @var list<AbstractWidget> */
    private array $children = [];

    public function add(AbstractWidget $child): void
    {
        $child->setParent($this);
        $this->children[] = $child;
        $this->invalidate();
    }

    /**
     * @return list<AbstractWidget>
     */
    public function all(): array
    {
        return $this->children;
    }

    public function render(RenderContext $context): array
    {
        ++$this->renderCount;

        return ['parent'];
    }
}
