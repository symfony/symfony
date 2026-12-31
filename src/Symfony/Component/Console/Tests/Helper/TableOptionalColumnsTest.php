<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Console\Tests\Helper;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Exception\InvalidArgumentException;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Helper\TableCell;
use Symfony\Component\Console\Helper\TableCellStyle;
use Symfony\Component\Console\Helper\TableSeparator;
use Symfony\Component\Console\Helper\TableStyle;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\ConsoleSectionOutput;
use Symfony\Component\Console\Output\StreamOutput;

class TableOptionalColumnsTest extends TestCase
{
    #[DataProvider('provideOptionalColumns')]
    public function testOptionalColumns(string|TableStyle $style, int $width, array $optional, array $expectedRows)
    {
        $output = new BufferedOutput();
        (new Table($output))
            ->setStyle($style)
            ->setRows([['aaa', 'bbbb', 'cc']])
            ->setOptionalColumns($optional, $width)
            ->render();

        $expected = new BufferedOutput();
        (new Table($expected))->setStyle($style)->setRows($expectedRows)->render();

        $this->assertSame($expected->fetch(), $output->fetch());
    }

    public static function provideOptionalColumns(): iterable
    {
        yield 'exact fit includes borders and padding' => ['default', 19, [1, 2], [['aaa', 'bbbb', 'cc']]];
        yield 'border formatting takes no space' => [(new TableStyle())->setBorderFormat('<info>%s</info>'), 19, [1, 2], [['aaa', 'bbbb', 'cc']]];
        yield 'horizontal borders wider than rows' => [(new TableStyle())->setVerticalBorderChars(''), 15, [1], [['aaa', 'cc']]];
        yield 'wide inner borders take extra space' => [(new TableStyle())->setVerticalBorderChars('|', '||')->setBorderFormat('<info>%s</info>'), 19, [1, 2], [['aaa', 'bbbb']]];
        yield 'prefer the leftmost column regardless of option order' => ['default', 18, [2, 1], [['aaa', 'bbbb']]];
        yield 'keep a later column if an earlier one does not fit' => ['default', 12, [1, 2], [['aaa', 'cc']]];
        yield 'drop middle column' => ['default', 12, [1], [['aaa', 'cc']]];
        yield 'mandatory columns may exceed the limit' => ['default', 1, [1], [['aaa', 'cc']]];
        yield 'all columns can be optional' => ['default', 1, [0, 1, 2], []];
        yield 'no optional columns' => ['default', 1, [], [['aaa', 'bbbb', 'cc']]];
        yield 'compact exact fit' => ['compact', 12, [1, 2], [['aaa', 'bbbb', 'cc']]];
        yield 'compact drop' => ['compact', 11, [1, 2], [['aaa', 'bbbb']]];
        yield 'unicode borders' => ['box', 18, [1, 2], [['aaa', 'bbbb']]];
        yield 'markdown' => ['markdown', 18, [1, 2], [['aaa', 'bbbb']]];
        yield 'unknown column has no effect' => ['default', 1, [10], [['aaa', 'bbbb', 'cc']]];
    }

    public function testSpanningCellsAndSeparators()
    {
        $cell = new TableCell('group', ['colspan' => 3, 'style' => new TableCellStyle(['align' => 'right'])]);
        $output = new BufferedOutput();
        $table = (new Table($output))
            ->setHeaders([[$cell], ['A', 'B', 'C']])
            ->setRows([['a', 'hidden', 'c'], new TableSeparator(), ['d', 'hidden', 'f']])
            ->setOptionalColumns([0, 1], 5);
        $table->render();

        $expected = new BufferedOutput();
        (new Table($expected))
            ->setHeaders([[new TableCell('group', ['style' => $cell->getStyle()])], ['C']])
            ->setRows([['c'], new TableSeparator(), ['f']])
            ->render();

        $this->assertSame($expected->fetch(), $output->fetch());
        $this->assertSame(3, $cell->getColspan());
    }

    public function testCellWrapsToTheRemainingWidthOfItsSpan()
    {
        $output = new BufferedOutput();
        (new Table($output))
            ->setRows([['aaaa', 'hidden', 'c'], [new TableCell('some long text here', ['colspan' => 2]), 'c']])
            ->setColumnMaxWidth(0, 6)
            ->setColumnMaxWidth(1, 6)
            ->setOptionalColumns([1], 14)
            ->render();

        $expected = new BufferedOutput();
        (new Table($expected))->setRows([['aaaa', 'c'], ['some long text here', 'c']])->setColumnMaxWidth(0, 6)->render();
        $this->assertSame($expected->fetch(), $output->fetch());
    }

    public function testSeparatorSpanningAHiddenColumn()
    {
        $output = new BufferedOutput();
        (new Table($output))->setRows([['a', 'hidden', 'b'], [new TableSeparator(['colspan' => 2]), 'x']])->setOptionalColumns([1], 9)->render();

        $expected = new BufferedOutput();
        (new Table($expected))->setRows([['a', 'b'], [new TableSeparator(), 'x']])->render();
        $this->assertSame($expected->fetch(), $output->fetch());
    }

    public function testRowspans()
    {
        $output = new BufferedOutput();
        (new Table($output))
            ->setRows([[new TableCell('a', ['rowspan' => 2]), 'hidden', 'b'], ['hidden', 'c']])
            ->setOptionalColumns([1], 9)
            ->render();

        $expected = new BufferedOutput();
        (new Table($expected))->setRows([[new TableCell('a', ['rowspan' => 2]), 'b'], ['c']])->render();

        $this->assertSame($expected->fetch(), $output->fetch());
    }

    #[DataProvider('provideStyledRowspanValues')]
    public function testStyledMultilineRowspan(string $value, int $colspan)
    {
        $style = new TableCellStyle(['fg' => 'red', 'bg' => 'blue']);
        $output = new BufferedOutput(BufferedOutput::VERBOSITY_NORMAL, true);
        (new Table($output))
            ->setRows([[new TableCell($value, ['rowspan' => 2, 'colspan' => $colspan, 'style' => $style]), ...($colspan > 1 ? ['b'] : ['hidden', 'b'])], $colspan > 1 ? ['c'] : ['hidden', 'c']])
            ->setOptionalColumns([1], 14)
            ->render();

        $expected = new BufferedOutput(BufferedOutput::VERBOSITY_NORMAL, true);
        (new Table($expected))->setRows([[new TableCell($value, ['rowspan' => 2, 'style' => $style]), 'b'], ['c']])->render();
        $this->assertSame($expected->fetch(), $output->fetch());
    }

    public static function provideStyledRowspanValues(): iterable
    {
        yield 'plain' => ["first\nsecond", 1];
        yield 'tagged' => ["<info>first</info>\n<info>second</info>", 1];
        yield 'tagged with colspan' => ["<info>first</info>\n<info>second</info>", 2];
    }

    #[DataProvider('provideWideCells')]
    public function testOptionalColumnUsesTheRenderedWidth(string|TableCell $cell)
    {
        $output = new BufferedOutput();
        (new Table($output))->setRows([['a', $cell]])->setColumnMaxWidth(1, 1)->setOptionalColumns([1], 9)->render();

        $expected = new BufferedOutput();
        (new Table($expected))->setRows([['a']])->render();
        $this->assertSame($expected->fetch(), $output->fetch());
    }

    public static function provideWideCells(): iterable
    {
        yield 'a wide character cannot be split' => ['界'];
        yield 'formatting adds visible characters' => [new TableCell('b', ['style' => new TableCellStyle(['cellFormat' => '[%s]'])])];
    }

    public function testMaximumColumnWidthIsPreserved()
    {
        $output = new BufferedOutput();
        (new Table($output))->setRows([['a', 'hidden', 'long value']])->setColumnMaxWidth(2, 4)->setOptionalColumns([1], 12)->render();
        $expected = new BufferedOutput();
        (new Table($expected))->setRows([['a', 'long value']])->setColumnMaxWidth(1, 4)->render();
        $this->assertSame($expected->fetch(), $output->fetch());
    }

    public function testColumnConfigurationAndRowsSurviveRepeatedRendering()
    {
        $output = new BufferedOutput();
        $table = (new Table($output))
            ->setRows([['a', 'hidden', 'c']])
            ->setColumnWidth(2, 5)
            ->setColumnStyle(2, 'compact')
            ->setOptionalColumns([1], 12);
        $table->render();
        $narrow = $output->fetch();
        $table->render();
        $this->assertSame($narrow, $output->fetch());

        $expected = new BufferedOutput();
        (new Table($expected))->setRows([['a', 'c']])->setColumnWidth(1, 5)->setColumnStyle(1, 'compact')->render();
        $this->assertSame($expected->fetch(), $narrow);

        $table->setOptionalColumns([1], 80)->render();
        $expected = new BufferedOutput();
        (new Table($expected))->setRows([['a', 'hidden', 'c']])->setColumnWidth(2, 5)->setColumnStyle(2, 'compact')->render();
        $this->assertSame($expected->fetch(), $output->fetch());
    }

    public function testUnicodeAndFormattingDoNotCountAsExtraColumns()
    {
        $output = new BufferedOutput();
        (new Table($output))->setRows([['<info>界</info>', 'b']])->setOptionalColumns([1], 10)->render();

        $expected = new BufferedOutput();
        (new Table($expected))->setRows([['<info>界</info>', 'b']])->render();
        $this->assertSame($expected->fetch(), $output->fetch());
    }

    public function testRedirectedOutputKeepsAllColumnsUnlessAWidthIsGiven()
    {
        $columns = getenv('COLUMNS');
        try {
            putenv('COLUMNS=5');
            $stream = fopen('php://memory', 'r+');
            $output = new StreamOutput($stream);
            $table = (new Table($output))->setRows([['a', 'details']])->setOptionalColumns([1]);
            $table->render();
            $this->assertStringContainsString('details', stream_get_contents($stream, -1, 0));

            $offset = ftell($stream);
            $table->setOptionalColumns([1], 5)->render();
            $this->assertStringNotContainsString('details', stream_get_contents($stream, -1, $offset));
        } finally {
            putenv(false === $columns ? 'COLUMNS' : 'COLUMNS='.$columns);
        }
    }

    public function testEmptyTable()
    {
        $output = new BufferedOutput();
        (new Table($output))->setOptionalColumns([0], 1)->render();
        $this->assertSame('', $output->fetch());
    }

    public function testRowsWithOnlyHiddenCells()
    {
        $output = new BufferedOutput();
        (new Table($output))->setRows([['hidden', 'a'], ['hidden']])->setOptionalColumns([0], 5)->render();
        $expected = new BufferedOutput();
        (new Table($expected))->setRows([['a'], ['']])->render();
        $this->assertSame($expected->fetch(), $output->fetch());
    }

    public function testPartialColspan()
    {
        $output = new BufferedOutput();
        (new Table($output))
            ->setHeaders(['A', 'B', 'C'])
            ->setRows([[new TableCell('abc', ['colspan' => 2]), 'c']])
            ->setOptionalColumns([0], 11)
            ->render();

        $expected = new BufferedOutput();
        (new Table($expected))->setHeaders(['B', 'C'])->setRows([['abc', 'c']])->render();
        $this->assertSame($expected->fetch(), $output->fetch());
    }

    public function testHorizontalTableUsesRenderedColumnIndices()
    {
        $output = new BufferedOutput();
        (new Table($output))->setHeaders(['A', 'B'])->setRows([['a', 'b'], ['hidden', 'hidden']])->setHorizontal()->setOptionalColumns([2], 9)->render();
        $expected = new BufferedOutput();
        (new Table($expected))->setHeaders(['A', 'B'])->setRows([['a', 'b']])->setHorizontal()->render();
        $this->assertSame($expected->fetch(), $output->fetch());
    }

    public function testAppendRowCanHidePreviouslyVisibleColumns()
    {
        $stream = fopen('php://memory', 'r+');
        $sections = [];
        $output = new ConsoleSectionOutput($stream, $sections, BufferedOutput::VERBOSITY_NORMAL, true, new OutputFormatter());
        $output->setDecorated(true);
        $table = (new Table($output))->setRows([['a', 'b']])->setOptionalColumns([1], 9);
        $table->render();
        $table->appendRow(['c', 'hidden']);

        $this->assertSame(str_replace("\n", \PHP_EOL, "+---+\n| a |\n| c |\n+---+\n"), $output->getContent());
    }

    public function testMaxWidthMustBePositive()
    {
        $this->expectException(InvalidArgumentException::class);
        (new Table(new BufferedOutput()))->setOptionalColumns([1], 0);
    }

    public function testOptionalColumnIndicesMustBeNonNegativeIntegers()
    {
        $this->expectException(InvalidArgumentException::class);
        (new Table(new BufferedOutput()))->setOptionalColumns([-1]);
    }
}
