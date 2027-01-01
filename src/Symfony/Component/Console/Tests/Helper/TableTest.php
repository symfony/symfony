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
use Symfony\Component\Console\Exception\RuntimeException;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Helper\Helper;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Helper\TableCell;
use Symfony\Component\Console\Helper\TableCellStyle;
use Symfony\Component\Console\Helper\TableSeparator;
use Symfony\Component\Console\Helper\TableStyle;
use Symfony\Component\Console\Output\ConsoleSectionOutput;
use Symfony\Component\Console\Output\StreamOutput;

class TableTest extends TestCase
{
    /** @var resource */
    protected $stream;

    protected function setUp(): void
    {
        $this->stream = fopen('php://memory', 'r+');
    }

    protected function tearDown(): void
    {
        unset($this->stream);
    }

    #[DataProvider('renderProvider')]
    public function testRender($headers, $rows, $style, $expected, $decorated = false)
    {
        $table = new Table($output = $this->getOutputStream($decorated));
        $table
            ->setHeaders($headers)
            ->setRows($rows)
            ->setStyle($style)
        ;
        $table->render();

        $this->assertEquals($expected, $this->getOutputContent($output));
    }

    #[DataProvider('renderProvider')]
    public function testRenderAddRows($headers, $rows, $style, $expected, $decorated = false)
    {
        $table = new Table($output = $this->getOutputStream($decorated));
        $table
            ->setHeaders($headers)
            ->addRows($rows)
            ->setStyle($style)
        ;
        $table->render();

        $this->assertEquals($expected, $this->getOutputContent($output));
    }

    #[DataProvider('renderProvider')]
    public function testRenderAddRowsOneByOne($headers, $rows, $style, $expected, $decorated = false)
    {
        $table = new Table($output = $this->getOutputStream($decorated));
        $table
            ->setHeaders($headers)
            ->setStyle($style)
        ;
        foreach ($rows as $row) {
            $table->addRow($row);
        }
        $table->render();

        $this->assertEquals($expected, $this->getOutputContent($output));
    }

    public static function renderProvider()
    {
        $books = [
            ['99921-58-10-7', 'Divine Comedy', 'Dante Alighieri'],
            ['9971-5-0210-0', 'A Tale of Two Cities', 'Charles Dickens'],
            ['960-425-059-0', 'The Lord of the Rings', 'J. R. R. Tolkien'],
            ['80-902734-1-6', 'And Then There Were None', 'Agatha Christie'],
        ];

        return [
            [
                ['ISBN', 'Title', 'Author'],
                $books,
                'default',
                <<<'TABLE'
                    +---------------+--------------------------+------------------+
                    | ISBN          | Title                    | Author           |
                    +---------------+--------------------------+------------------+
                    | 99921-58-10-7 | Divine Comedy            | Dante Alighieri  |
                    | 9971-5-0210-0 | A Tale of Two Cities     | Charles Dickens  |
                    | 960-425-059-0 | The Lord of the Rings    | J. R. R. Tolkien |
                    | 80-902734-1-6 | And Then There Were None | Agatha Christie  |
                    +---------------+--------------------------+------------------+

                    TABLE,
            ],
            [
                ['ISBN', 'Title', 'Author'],
                $books,
                'markdown',
                <<<'TABLE'
                    | ISBN          | Title                    | Author           |
                    |---------------|--------------------------|------------------|
                    | 99921-58-10-7 | Divine Comedy            | Dante Alighieri  |
                    | 9971-5-0210-0 | A Tale of Two Cities     | Charles Dickens  |
                    | 960-425-059-0 | The Lord of the Rings    | J. R. R. Tolkien |
                    | 80-902734-1-6 | And Then There Were None | Agatha Christie  |

                    TABLE,
            ],
            [
                ['Name', 'Description'],
                [
                    ['pipe', 'A | B'],
                    ['newline', "Line 1\nLine 2"],
                    ['crlf', "Line 1\r\nLine 2"],
                    ['cr', "Line 1\rLine 2"],
                    ['backslash', "Line 1\\\nLine 2"],
                    [new TableCell('A | B', ['colspan' => 2])],
                ],
                'markdown',
                <<<'TABLE'
                    | Name      | Description        |
                    |-----------|--------------------|
                    | pipe      | A \| B             |
                    | newline   | Line 1<br>Line 2   |
                    | crlf      | Line 1<br>Line 2   |
                    | cr        | Line 1<br>Line 2   |
                    | backslash | Line 1\\<br>Line 2 |
                    | A \| B    |                    |

                    TABLE,
            ],
            [
                [],
                [
                    ['Divine Comedy', 'Dante Alighieri'],
                    ['A Tale of Two Cities', 'Charles Dickens'],
                ],
                'markdown',
                <<<'TABLE'
                    |                      |                 |
                    |----------------------|-----------------|
                    | Divine Comedy        | Dante Alighieri |
                    | A Tale of Two Cities | Charles Dickens |

                    TABLE,
            ],
            [
                ['ISBN', 'Title'],
                [],
                'markdown',
                <<<'TABLE'
                    | ISBN | Title |
                    |------|-------|

                    TABLE,
            ],
            [
                ['Title', 'Price'],
                [
                    ['Divine Comedy', '10'],
                    ['A Tale of Two Cities', '12'],
                    new TableSeparator(),
                    ['Total', '22'],
                ],
                'markdown',
                <<<'TABLE'
                    | Title                | Price |
                    |----------------------|-------|
                    | Divine Comedy        | 10    |
                    | A Tale of Two Cities | 12    |
                    | Total                | 22    |

                    TABLE,
            ],
            [
                [new TableCell('Books', ['colspan' => 2])],
                [
                    ['Divine Comedy', 'Dante Alighieri'],
                    ['A Tale of Two Cities', 'Charles Dickens'],
                ],
                'markdown',
                <<<'TABLE'
                    | Books                |                 |
                    |----------------------|-----------------|
                    | Divine Comedy        | Dante Alighieri |
                    | A Tale of Two Cities | Charles Dickens |

                    TABLE,
            ],
            [
                ['Col 1', 'Col 2', 'Col 3'],
                [
                    [new TableCell('spans two', ['colspan' => 2]), 'c'],
                    ['a', new TableCell('spans two', ['colspan' => 2])],
                    [new TableCell('two by two', ['rowspan' => 2, 'colspan' => 2]), 'c'],
                    ['c'],
                ],
                'markdown',
                <<<'TABLE'
                    | Col 1      | Col 2     | Col 3 |
                    |------------|-----------|-------|
                    | spans two  |           | c     |
                    | a          | spans two |       |
                    | two by two |           | c     |
                    |            |           | c     |

                    TABLE,
            ],
            [
                [
                    [new TableCell('Books', ['colspan' => 2])],
                    ['Title', 'Author'],
                ],
                [
                    ['Divine Comedy', 'Dante Alighieri'],
                    ['A Tale of Two Cities', 'Charles Dickens'],
                ],
                'markdown',
                <<<'TABLE'
                    | Books                |                 |
                    |----------------------|-----------------|
                    | Title                | Author          |
                    | Divine Comedy        | Dante Alighieri |
                    | A Tale of Two Cities | Charles Dickens |

                    TABLE,
            ],
            [
                [
                    [new TableCell('Main title', ['colspan' => 3])],
                    ['ISBN', 'Title', 'Author'],
                ],
                [],
                'markdown',
                <<<'TABLE'
                    | Main title |       |        |
                    |------------|-------|--------|
                    | ISBN       | Title | Author |

                    TABLE,
            ],
            [
                ['ISBN', 'Title', 'Author'],
                $books,
                'compact',
                implode("\n", [
                    'ISBN          Title                    Author           ',
                    '99921-58-10-7 Divine Comedy            Dante Alighieri  ',
                    '9971-5-0210-0 A Tale of Two Cities     Charles Dickens  ',
                    '960-425-059-0 The Lord of the Rings    J. R. R. Tolkien ',
                    '80-902734-1-6 And Then There Were None Agatha Christie  ',
                    '',
                ]),
            ],
            [
                ['ISBN', 'Title', 'Author'],
                $books,
                'borderless',
                implode("\n", [
                    ' =============== ========================== ================== ',
                    '  ISBN            Title                      Author            ',
                    ' =============== ========================== ================== ',
                    '  99921-58-10-7   Divine Comedy              Dante Alighieri   ',
                    '  9971-5-0210-0   A Tale of Two Cities       Charles Dickens   ',
                    '  960-425-059-0   The Lord of the Rings      J. R. R. Tolkien  ',
                    '  80-902734-1-6   And Then There Were None   Agatha Christie   ',
                    ' =============== ========================== ================== ',
                    '',
                ]),
            ],
            [
                ['ISBN', 'Title', 'Author'],
                $books,
                'box',
                <<<'TABLE'
                    ┌───────────────┬──────────────────────────┬──────────────────┐
                    │ ISBN          │ Title                    │ Author           │
                    ├───────────────┼──────────────────────────┼──────────────────┤
                    │ 99921-58-10-7 │ Divine Comedy            │ Dante Alighieri  │
                    │ 9971-5-0210-0 │ A Tale of Two Cities     │ Charles Dickens  │
                    │ 960-425-059-0 │ The Lord of the Rings    │ J. R. R. Tolkien │
                    │ 80-902734-1-6 │ And Then There Were None │ Agatha Christie  │
                    └───────────────┴──────────────────────────┴──────────────────┘

                    TABLE,
            ],
            [
                ['ISBN', 'Title', 'Author'],
                [
                    ['99921-58-10-7', 'Divine Comedy', 'Dante Alighieri'],
                    ['9971-5-0210-0', 'A Tale of Two Cities', 'Charles Dickens'],
                    new TableSeparator(),
                    ['960-425-059-0', 'The Lord of the Rings', 'J. R. R. Tolkien'],
                    ['80-902734-1-6', 'And Then There Were None', 'Agatha Christie'],
                ],
                'box-double',
                <<<'TABLE'
                    ╔═══════════════╤══════════════════════════╤══════════════════╗
                    ║ ISBN          │ Title                    │ Author           ║
                    ╠═══════════════╪══════════════════════════╪══════════════════╣
                    ║ 99921-58-10-7 │ Divine Comedy            │ Dante Alighieri  ║
                    ║ 9971-5-0210-0 │ A Tale of Two Cities     │ Charles Dickens  ║
                    ╟───────────────┼──────────────────────────┼──────────────────╢
                    ║ 960-425-059-0 │ The Lord of the Rings    │ J. R. R. Tolkien ║
                    ║ 80-902734-1-6 │ And Then There Were None │ Agatha Christie  ║
                    ╚═══════════════╧══════════════════════════╧══════════════════╝

                    TABLE,
            ],
            'box style without headers' => [
                [],
                [
                    ['A', '1'],
                    ['B', '2'],
                ],
                'box',
                <<<'TABLE'
                    ┌───┬───┐
                    │ A │ 1 │
                    │ B │ 2 │
                    └───┴───┘

                    TABLE,
            ],
            'box style with an empty header row' => [
                [[]],
                [
                    ['A', '1'],
                    ['B', '2'],
                ],
                'box',
                <<<'TABLE'
                    ┌───┬───┐
                    │ A │ 1 │
                    │ B │ 2 │
                    └───┴───┘

                    TABLE,
            ],
            // box-double defines no single-line ┬/┴, so colspan separators reuse the double-horizontal ╤/╧ junctions
            'box-double style with colspans' => [
                ['Col 1', 'Col 2', 'Col 3'],
                [
                    [new TableCell('spans two', ['colspan' => 2]), 'c'],
                    new TableSeparator(),
                    ['a', new TableCell('spans two', ['colspan' => 2])],
                ],
                'box-double',
                <<<'TABLE'
                    ╔═══════╤═══════╤═══════╗
                    ║ Col 1 │ Col 2 │ Col 3 ║
                    ╠═══════╧═══════╪═══════╣
                    ║ spans two     │ c     ║
                    ╟───────╤───────╧───────╢
                    ║ a     │ spans two     ║
                    ╚═══════╧═══════════════╝

                    TABLE,
            ],
            'box style with a header spanning all columns' => [
                [new TableCell('Books', ['colspan' => 2])],
                [
                    ['A', '1'],
                    ['B', '2'],
                ],
                'box',
                <<<'TABLE'
                    ┌──────────┐
                    │ Books    │
                    ├─────┬────┤
                    │ A   │ 1  │
                    │ B   │ 2  │
                    └─────┴────┘

                    TABLE,
            ],
            [
                ['ISBN', 'Title'],
                [
                    ['99921-58-10-7', 'Divine Comedy', 'Dante Alighieri'],
                    ['9971-5-0210-0'],
                    ['960-425-059-0', 'The Lord of the Rings', 'J. R. R. Tolkien'],
                    ['80-902734-1-6', 'And Then There Were None', 'Agatha Christie'],
                ],
                'default',
                <<<'TABLE'
                    +---------------+--------------------------+------------------+
                    | ISBN          | Title                    |                  |
                    +---------------+--------------------------+------------------+
                    | 99921-58-10-7 | Divine Comedy            | Dante Alighieri  |
                    | 9971-5-0210-0 |                          |                  |
                    | 960-425-059-0 | The Lord of the Rings    | J. R. R. Tolkien |
                    | 80-902734-1-6 | And Then There Were None | Agatha Christie  |
                    +---------------+--------------------------+------------------+

                    TABLE,
            ],
            [
                [],
                [
                    ['99921-58-10-7', 'Divine Comedy', 'Dante Alighieri'],
                    ['9971-5-0210-0'],
                    ['960-425-059-0', 'The Lord of the Rings', 'J. R. R. Tolkien'],
                    ['80-902734-1-6', 'And Then There Were None', 'Agatha Christie'],
                ],
                'default',
                <<<'TABLE'
                    +---------------+--------------------------+------------------+
                    | 99921-58-10-7 | Divine Comedy            | Dante Alighieri  |
                    | 9971-5-0210-0 |                          |                  |
                    | 960-425-059-0 | The Lord of the Rings    | J. R. R. Tolkien |
                    | 80-902734-1-6 | And Then There Were None | Agatha Christie  |
                    +---------------+--------------------------+------------------+

                    TABLE,
            ],
            [
                ['ISBN', 'Title', 'Author'],
                [
                    ['99921-58-10-7', "Divine\nComedy", 'Dante Alighieri'],
                    ['9971-5-0210-2', "Harry Potter\nand the Chamber of Secrets", "Rowling\nJoanne K."],
                    ['9971-5-0210-2', "Harry Potter\nand the Chamber of Secrets", "Rowling\nJoanne K."],
                    ['960-425-059-0', 'The Lord of the Rings', "J. R. R.\nTolkien"],
                ],
                'default',
                <<<'TABLE'
                    +---------------+----------------------------+-----------------+
                    | ISBN          | Title                      | Author          |
                    +---------------+----------------------------+-----------------+
                    | 99921-58-10-7 | Divine                     | Dante Alighieri |
                    |               | Comedy                     |                 |
                    | 9971-5-0210-2 | Harry Potter               | Rowling         |
                    |               | and the Chamber of Secrets | Joanne K.       |
                    | 9971-5-0210-2 | Harry Potter               | Rowling         |
                    |               | and the Chamber of Secrets | Joanne K.       |
                    | 960-425-059-0 | The Lord of the Rings      | J. R. R.        |
                    |               |                            | Tolkien         |
                    +---------------+----------------------------+-----------------+

                    TABLE,
            ],
            [
                ['ISBN', 'Title'],
                [],
                'default',
                <<<'TABLE'
                    +------+-------+
                    | ISBN | Title |
                    +------+-------+

                    TABLE,
            ],
            [
                [],
                [],
                'default',
                '',
            ],
            'Cell text with tags used for Output styling' => [
                ['ISBN', 'Title', 'Author'],
                [
                    ['<info>99921-58-10-7</info>', '<error>Divine Comedy</error>', '<fg=blue;bg=white>Dante Alighieri</fg=blue;bg=white>'],
                    ['9971-5-0210-0', 'A Tale of Two Cities', '<info>Charles Dickens</>'],
                ],
                'default',
                <<<'TABLE'
                    +---------------+----------------------+-----------------+
                    | ISBN          | Title                | Author          |
                    +---------------+----------------------+-----------------+
                    | 99921-58-10-7 | Divine Comedy        | Dante Alighieri |
                    | 9971-5-0210-0 | A Tale of Two Cities | Charles Dickens |
                    +---------------+----------------------+-----------------+

                    TABLE,
            ],
            'Cell text with tags not used for Output styling' => [
                ['ISBN', 'Title', 'Author'],
                [
                    ['<strong>99921-58-10-700</strong>', '<f>Divine Com</f>', 'Dante Alighieri'],
                    ['9971-5-0210-0', 'A Tale of Two Cities', 'Charles Dickens'],
                ],
                'default',
                <<<'TABLE'
                    +----------------------------------+----------------------+-----------------+
                    | ISBN                             | Title                | Author          |
                    +----------------------------------+----------------------+-----------------+
                    | <strong>99921-58-10-700</strong> | <f>Divine Com</f>    | Dante Alighieri |
                    | 9971-5-0210-0                    | A Tale of Two Cities | Charles Dickens |
                    +----------------------------------+----------------------+-----------------+

                    TABLE,
            ],
            'Cell with colspan' => [
                ['ISBN', 'Title', 'Author'],
                [
                    ['99921-58-10-7', 'Divine Comedy', 'Dante Alighieri'],
                    new TableSeparator(),
                    [new TableCell('Divine Comedy(Dante Alighieri)', ['colspan' => 3])],
                    new TableSeparator(),
                    [
                        new TableCell('Arduino: A Quick-Start Guide', ['colspan' => 2]),
                        'Mark Schmidt',
                    ],
                    new TableSeparator(),
                    [
                        '9971-5-0210-0',
                        new TableCell("A Tale of \nTwo Cities", ['colspan' => 2]),
                    ],
                    new TableSeparator(),
                    [
                        new TableCell('Cupìdĭtâte díctá âtquè pôrrò, tèmpórà exercitátìónèm mòdí ânìmí núllà nèmò vèl níhìl!', ['colspan' => 3]),
                    ],
                ],
                'default',
                <<<'TABLE'
                    +-------------------------------+-------------------------------+-----------------------------+
                    | ISBN                          | Title                         | Author                      |
                    +-------------------------------+-------------------------------+-----------------------------+
                    | 99921-58-10-7                 | Divine Comedy                 | Dante Alighieri             |
                    +-------------------------------+-------------------------------+-----------------------------+
                    | Divine Comedy(Dante Alighieri)                                                              |
                    +---------------------------------------------------------------+-----------------------------+
                    | Arduino: A Quick-Start Guide                                  | Mark Schmidt                |
                    +-------------------------------+-------------------------------+-----------------------------+
                    | 9971-5-0210-0                 | A Tale of                                                   |
                    |                               | Two Cities                                                  |
                    +-------------------------------+-------------------------------------------------------------+
                    | Cupìdĭtâte díctá âtquè pôrrò, tèmpórà exercitátìónèm mòdí ânìmí núllà nèmò vèl níhìl!       |
                    +---------------------------------------------------------------------------------------------+

                    TABLE,
            ],
            'Cell after colspan contains new line break' => [
                ['Foo', 'Bar', 'Baz'],
                [
                    [
                        new TableCell("foo\nbar", ['colspan' => 2]),
                        "baz\nqux",
                    ],
                ],
                'default',
                <<<'TABLE'
                    +-----+-----+-----+
                    | Foo | Bar | Baz |
                    +-----+-----+-----+
                    | foo       | baz |
                    | bar       | qux |
                    +-----------+-----+

                    TABLE,
            ],
            'Cell after colspan contains multiple new lines' => [
                ['Foo', 'Bar', 'Baz'],
                [
                    [
                        new TableCell("foo\nbar", ['colspan' => 2]),
                        "baz\nqux\nquux",
                    ],
                ],
                'default',
                <<<'TABLE'
                    +-----+-----+------+
                    | Foo | Bar | Baz  |
                    +-----+-----+------+
                    | foo       | baz  |
                    | bar       | qux  |
                    |           | quux |
                    +-----------+------+

                    TABLE,
            ],
            'Cell with rowspan' => [
                ['ISBN', 'Title', 'Author'],
                [
                    [
                        new TableCell('9971-5-0210-0', ['rowspan' => 3]),
                        new TableCell('Divine Comedy', ['rowspan' => 2]),
                        'Dante Alighieri',
                    ],
                    [],
                    ["The Lord of \nthe Rings", "J. R. \nR. Tolkien"],
                    new TableSeparator(),
                    ['80-902734-1-6', new TableCell("And Then \nThere \nWere None", ['rowspan' => 3]), 'Agatha Christie'],
                    ['80-902734-1-7', 'Test'],
                ],
                'default',
                <<<'TABLE'
                    +---------------+---------------+-----------------+
                    | ISBN          | Title         | Author          |
                    +---------------+---------------+-----------------+
                    | 9971-5-0210-0 | Divine Comedy | Dante Alighieri |
                    |               |               |                 |
                    |               | The Lord of   | J. R.           |
                    |               | the Rings     | R. Tolkien      |
                    +---------------+---------------+-----------------+
                    | 80-902734-1-6 | And Then      | Agatha Christie |
                    | 80-902734-1-7 | There         | Test            |
                    |               | Were None     |                 |
                    +---------------+---------------+-----------------+

                    TABLE,
            ],
            'Cell with rowspan and colspan' => [
                ['ISBN', 'Title', 'Author'],
                [
                    [
                        new TableCell('9971-5-0210-0', ['rowspan' => 2, 'colspan' => 2]),
                        'Dante Alighieri',
                    ],
                    ['Charles Dickens'],
                    new TableSeparator(),
                    [
                        'Dante Alighieri',
                        new TableCell('9971-5-0210-0', ['rowspan' => 3, 'colspan' => 2]),
                    ],
                    ['J. R. R. Tolkien'],
                    ['J. R. R'],
                ],
                'default',
                <<<'TABLE'
                    +------------------+---------+-----------------+
                    | ISBN             | Title   | Author          |
                    +------------------+---------+-----------------+
                    | 9971-5-0210-0              | Dante Alighieri |
                    |                            | Charles Dickens |
                    +------------------+---------+-----------------+
                    | Dante Alighieri  | 9971-5-0210-0             |
                    | J. R. R. Tolkien |                           |
                    | J. R. R          |                           |
                    +------------------+---------------------------+

                    TABLE,
            ],
            'Cell with rowspan and colspan contains new line break' => [
                ['ISBN', 'Title', 'Author'],
                [
                    [
                        new TableCell("9971\n-5-\n021\n0-0", ['rowspan' => 2, 'colspan' => 2]),
                        'Dante Alighieri',
                    ],
                    ['Charles Dickens'],
                    new TableSeparator(),
                    [
                        'Dante Alighieri',
                        new TableCell("9971\n-5-\n021\n0-0", ['rowspan' => 2, 'colspan' => 2]),
                    ],
                    ['Charles Dickens'],
                    new TableSeparator(),
                    [
                        new TableCell("9971\n-5-\n021\n0-0", ['rowspan' => 2, 'colspan' => 2]),
                        new TableCell("Dante \nAlighieri", ['rowspan' => 2, 'colspan' => 1]),
                    ],
                ],
                'default',
                <<<'TABLE'
                    +-----------------+-------+-----------------+
                    | ISBN            | Title | Author          |
                    +-----------------+-------+-----------------+
                    | 9971                    | Dante Alighieri |
                    | -5-                     | Charles Dickens |
                    | 021                     |                 |
                    | 0-0                     |                 |
                    +-----------------+-------+-----------------+
                    | Dante Alighieri | 9971                    |
                    | Charles Dickens | -5-                     |
                    |                 | 021                     |
                    |                 | 0-0                     |
                    +-----------------+-------+-----------------+
                    | 9971                    | Dante           |
                    | -5-                     | Alighieri       |
                    | 021                     |                 |
                    | 0-0                     |                 |
                    +-------------------------+-----------------+

                    TABLE,
            ],
            'Cell with rowspan and colspan without using TableSeparator' => [
                ['ISBN', 'Title', 'Author'],
                [
                    [
                        new TableCell("9971\n-5-\n021\n0-0", ['rowspan' => 2, 'colspan' => 2]),
                        'Dante Alighieri',
                    ],
                    ['Charles Dickens'],
                    [
                        'Dante Alighieri',
                        new TableCell("9971\n-5-\n021\n0-0", ['rowspan' => 2, 'colspan' => 2]),
                    ],
                    ['Charles Dickens'],
                ],
                'default',
                <<<'TABLE'
                    +-----------------+-------+-----------------+
                    | ISBN            | Title | Author          |
                    +-----------------+-------+-----------------+
                    | 9971                    | Dante Alighieri |
                    | -5-                     | Charles Dickens |
                    | 021                     |                 |
                    | 0-0                     |                 |
                    | Dante Alighieri | 9971                    |
                    | Charles Dickens | -5-                     |
                    |                 | 021                     |
                    |                 | 0-0                     |
                    +-----------------+-------------------------+

                    TABLE,
            ],
            'Cell with rowspan after a cell with colspan' => [
                ['ISBN', 'Title', 'Author'],
                [
                    [
                        new TableCell('Divine Comedy', ['colspan' => 2]),
                        new TableCell('Dante Alighieri', ['rowspan' => 2]),
                    ],
                    ['9971-5-0210-0', 'Inferno'],
                ],
                'default',
                <<<'TABLE'
                    +---------------+---------+-----------------+
                    | ISBN          | Title   | Author          |
                    +---------------+---------+-----------------+
                    | Divine Comedy           | Dante Alighieri |
                    | 9971-5-0210-0 | Inferno |                 |
                    +---------------+---------+-----------------+

                    TABLE,
            ],
            'Cell with rowspan and line breaks after a cell with colspan' => [
                ['ISBN', 'Title', 'Author'],
                [
                    [
                        new TableCell('Divine Comedy', ['colspan' => 2]),
                        new TableCell("Dante\nAlighieri\n1265-1321", ['rowspan' => 2]),
                    ],
                    ['9971-5-0210-0', 'Inferno'],
                ],
                'default',
                <<<'TABLE'
                    +---------------+---------+-----------+
                    | ISBN          | Title   | Author    |
                    +---------------+---------+-----------+
                    | Divine Comedy           | Dante     |
                    | 9971-5-0210-0 | Inferno | Alighieri |
                    |               |         | 1265-1321 |
                    +---------------+---------+-----------+

                    TABLE,
            ],
            'Cells with rowspan around a cell with colspan' => [
                ['ISBN', 'Title', 'Part', 'Author'],
                [
                    [
                        new TableCell('9971-5-0210-0', ['rowspan' => 2]),
                        new TableCell('Divine Comedy', ['colspan' => 2]),
                        new TableCell('Dante Alighieri', ['rowspan' => 2]),
                    ],
                    ['Inferno', 'Canto I'],
                ],
                'default',
                <<<'TABLE'
                    +---------------+---------+---------+-----------------+
                    | ISBN          | Title   | Part    | Author          |
                    +---------------+---------+---------+-----------------+
                    | 9971-5-0210-0 | Divine Comedy     | Dante Alighieri |
                    |               | Inferno | Canto I |                 |
                    +---------------+---------+---------+-----------------+

                    TABLE,
            ],
            'Cell with rowspan above a cell with colspan' => [
                ['ISBN', 'Title', 'Author', 'Year'],
                [
                    ['9971-5-0210-0', 'Divine Comedy', new TableCell('Dante Alighieri', ['rowspan' => 2]), '1320'],
                    [new TableCell('La Vita Nuova', ['colspan' => 2]), '1294'],
                ],
                'default',
                <<<'TABLE'
                    +---------------+---------------+-----------------+------+
                    | ISBN          | Title         | Author          | Year |
                    +---------------+---------------+-----------------+------+
                    | 9971-5-0210-0 | Divine Comedy | Dante Alighieri | 1320 |
                    | La Vita Nuova                 |                 | 1294 |
                    +-------------------------------+-----------------+------+

                    TABLE,
            ],
            'Cells with rowspan that start in consecutive rows' => [
                ['ISBN', 'Title', 'Author'],
                [
                    ['99921-58-10-7', new TableCell('Divine Comedy', ['rowspan' => 3]), 'Dante Alighieri'],
                    [new TableCell('9971-5-0210-0', ['rowspan' => 2]), 'Charles Dickens'],
                    ['J. R. R. Tolkien'],
                ],
                'default',
                <<<'TABLE'
                    +---------------+---------------+------------------+
                    | ISBN          | Title         | Author           |
                    +---------------+---------------+------------------+
                    | 99921-58-10-7 | Divine Comedy | Dante Alighieri  |
                    | 9971-5-0210-0 |               | Charles Dickens  |
                    |               |               | J. R. R. Tolkien |
                    +---------------+---------------+------------------+

                    TABLE,
            ],
            'Cell with rowspan and colspan with separator inside a rowspan' => [
                ['ISBN', 'Author'],
                [
                    [
                        new TableCell('9971-5-0210-0', ['rowspan' => 3, 'colspan' => 1]),
                        'Dante Alighieri',
                    ],
                    [new TableSeparator()],
                    ['Charles Dickens'],
                ],
                'default',
                <<<'TABLE'
                    +---------------+-----------------+
                    | ISBN          | Author          |
                    +---------------+-----------------+
                    | 9971-5-0210-0 | Dante Alighieri |
                    |               |-----------------|
                    |               | Charles Dickens |
                    +---------------+-----------------+

                    TABLE,
            ],
            'Multiple header lines' => [
                [
                    [new TableCell('Main title', ['colspan' => 3])],
                    ['ISBN', 'Title', 'Author'],
                ],
                [],
                'default',
                <<<'TABLE'
                    +-----------------------+
                    | Main title            |
                    +------+-------+--------+
                    | ISBN | Title | Author |
                    +------+-------+--------+

                    TABLE,
            ],
            'Row with multiple cells' => [
                [],
                [
                    [
                        new TableCell('1', ['colspan' => 3]),
                        new TableCell('2', ['colspan' => 2]),
                        new TableCell('3', ['colspan' => 2]),
                        new TableCell('4', ['colspan' => 2]),
                    ],
                ],
                'default',
                <<<'TABLE'
                    +---------+------+------+------+
                    | 1       | 2    | 3    | 4    |
                    +---------+------+------+------+

                    TABLE,
            ],
            'Coslpan and table cells with comment style' => [
                [
                    new TableCell('<comment>Long Title</comment>', ['colspan' => 3]),
                ],
                [
                    [
                        new TableCell('9971-5-0210-0', ['colspan' => 3]),
                    ],
                    new TableSeparator(),
                    [
                        'Dante Alighieri',
                        'J. R. R. Tolkien',
                        'J. R. R',
                    ],
                ],
                'default',
                <<<TABLE
                    +----------------------------------------------+
                    |\033[32m \033[39m\033[33mLong Title\033[39m\033[32m                                   \033[39m|
                    +----------------------------------------------+
                    | 9971-5-0210-0                                |
                    +-----------------+------------------+---------+
                    | Dante Alighieri | J. R. R. Tolkien | J. R. R |
                    +-----------------+------------------+---------+

                    TABLE,
                true,
            ],
            'Row with formatted cells containing a newline' => [
                [],
                [
                    [
                        new TableCell('<error>Dont break'."\n".'here</error>', ['colspan' => 2]),
                    ],
                    new TableSeparator(),
                    [
                        'foo',
                        new TableCell('<error>Dont break'."\n".'here</error>', ['rowspan' => 2]),
                    ],
                    [
                        'bar',
                    ],
                ],
                'default',
                <<<'TABLE'
                    +--------------------+
                    | [37;41mDont break[39;49m         |
                    | [37;41mhere[39;49m               |
                    +-------+------------+
                    | foo   | [37;41mDont break[39;49m |
                    | bar   | [37;41mhere[39;49m       |
                    +-------+------------+

                    TABLE,
                true,
            ],
            'TabeCellStyle with align. Also with rowspan and colspan > 1' => [
                [
                    new TableCell(
                        'ISBN',
                        [
                            'style' => new TableCellStyle([
                                'align' => 'right',
                            ]),
                        ]
                    ),
                    'Title',
                    new TableCell(
                        'Author',
                        [
                            'style' => new TableCellStyle([
                                'align' => 'center',
                            ]),
                        ]
                    ),
                ],
                [
                    [
                        new TableCell(
                            '<fg=red>978</>',
                            [
                                'style' => new TableCellStyle([
                                    'align' => 'center',
                                ]),
                            ]
                        ),
                        'De Monarchia',
                        new TableCell(
                            "Dante Alighieri \nspans multiple rows rows Dante Alighieri \nspans multiple rows rows",
                            [
                                'rowspan' => 2,
                                'style' => new TableCellStyle([
                                    'align' => 'center',
                                ]),
                            ]
                        ),
                    ],
                    [
                        '<info>99921-58-10-7</info>',
                        'Divine Comedy',
                    ],
                    new TableSeparator(),
                    [
                        new TableCell(
                            '<error>test</error>',
                            [
                                'colspan' => 2,
                                'style' => new TableCellStyle([
                                    'align' => 'center',
                                ]),
                            ]
                        ),
                        new TableCell(
                            'tttt',
                            [
                                'style' => new TableCellStyle([
                                    'align' => 'right',
                                ]),
                            ]
                        ),
                    ],
                ],
                'default',
                <<<'TABLE'
                    +---------------+---------------+-------------------------------------------+
                    |          ISBN | Title         |                  Author                   |
                    +---------------+---------------+-------------------------------------------+
                    |      978      | De Monarchia  |             Dante Alighieri               |
                    | 99921-58-10-7 | Divine Comedy | spans multiple rows rows Dante Alighieri  |
                    |               |               |         spans multiple rows rows          |
                    +---------------+---------------+-------------------------------------------+
                    |             test              |                                      tttt |
                    +-------------------------------+-------------------------------------------+

                    TABLE,
            ],
            'TabeCellStyle with fg,bg. Also with rowspan and colspan > 1' => [
                [],
                [
                    [
                        new TableCell(
                            '<fg=red>978</>',
                            [
                                'style' => new TableCellStyle([
                                    'fg' => 'black',
                                    'bg' => 'green',
                                ]),
                            ]
                        ),
                        'De Monarchia',
                        new TableCell(
                            "Dante Alighieri \nspans multiple rows rows Dante Alighieri \nspans multiple rows rows",
                            [
                                'rowspan' => 2,
                                'style' => new TableCellStyle([
                                    'fg' => 'red',
                                    'bg' => 'green',
                                    'align' => 'center',
                                ]),
                            ]
                        ),
                    ],

                    [
                        '<info>99921-58-10-7</info>',
                        'Divine Comedy',
                    ],
                    new TableSeparator(),
                    [
                        new TableCell(
                            '<error>test</error>',
                            [
                                'colspan' => 2,
                                'style' => new TableCellStyle([
                                    'fg' => 'red',
                                    'bg' => 'green',
                                    'align' => 'center',
                                ]),
                            ]
                        ),
                        new TableCell(
                            'tttt',
                            [
                                'style' => new TableCellStyle([
                                    'fg' => 'red',
                                    'bg' => 'green',
                                    'align' => 'right',
                                ]),
                            ]
                        ),
                    ],
                ],
                'default',
                <<<'TABLE'
                    +---------------+---------------+-------------------------------------------+
                    | [31m978[39m           | De Monarchia  |[31;42m             Dante Alighieri               [39;49m|
                    | [32m99921-58-10-7[39m | Divine Comedy |[31;42m spans multiple rows rows Dante Alighieri  [39;49m|
                    |               |               |[31;42m         spans multiple rows rows          [39;49m|
                    +---------------+---------------+-------------------------------------------+
                    |             [37;41mtest[39;49m              |[31;42m                                      tttt [39;49m|
                    +-------------------------------+-------------------------------------------+

                    TABLE,
                true,
            ],
            'TabeCellStyle with cellFormat. Also with rowspan and colspan > 1' => [
                [
                    new TableCell(
                        'ISBN',
                        [
                            'style' => new TableCellStyle([
                                'cellFormat' => '<fg=black;bg=cyan>%s</>',
                            ]),
                        ]
                    ),
                    'Title',
                    'Author',
                ],
                [
                    [
                        '978-0521567817',
                        'De Monarchia',
                        new TableCell(
                            "Dante Alighieri\nspans multiple rows",
                            [
                                'rowspan' => 2,
                                'style' => new TableCellStyle([
                                    'cellFormat' => '<info>%s</info>',
                                ]),
                            ]
                        ),
                    ],
                    ['978-0804169127', 'Divine Comedy'],
                    [
                        new TableCell(
                            'test',
                            [
                                'colspan' => 2,
                                'style' => new TableCellStyle([
                                    'cellFormat' => '<error>%s</error>',
                                ]),
                            ]
                        ),
                        'tttt',
                    ],
                ],
                'default',
                <<<'TABLE'
                    +----------------+---------------+---------------------+
                    |[30;46m ISBN           [39;49m|[32m Title         [39m|[32m Author              [39m|
                    +----------------+---------------+---------------------+
                    | 978-0521567817 | De Monarchia  |[32m Dante Alighieri     [39m|
                    | 978-0804169127 | Divine Comedy |[32m spans multiple rows [39m|
                    |[37;41m test                           [39;49m| tttt                |
                    +--------------------------------+---------------------+

                    TABLE,
                true,
            ],
        ];
    }

    public function testRenderMultiByte()
    {
        $table = new Table($output = $this->getOutputStream());
        $table
            ->setHeaders(['■■'])
            ->setRows([[1234]])
            ->setStyle('default')
        ;
        $table->render();

        $expected =
<<<'TABLE'
    +------+
    | ■■   |
    +------+
    | 1234 |
    +------+

    TABLE;

        $this->assertEquals($expected, $this->getOutputContent($output));
    }

    public function testTableCellWithNumericIntValue()
    {
        $table = new Table($output = $this->getOutputStream());

        $table->setRows([[new TableCell(12345)]]);
        $table->render();

        $expected =
<<<'TABLE'
    +-------+
    | 12345 |
    +-------+

    TABLE;

        $this->assertEquals($expected, $this->getOutputContent($output));
    }

    public function testTableCellWithNumericFloatValue()
    {
        $table = new Table($output = $this->getOutputStream());

        $table->setRows([[new TableCell(12345.01)]]);
        $table->render();

        $expected =
<<<'TABLE'
    +----------+
    | 12345.01 |
    +----------+

    TABLE;

        $this->assertEquals($expected, $this->getOutputContent($output));
    }

    public function testStyle()
    {
        $style = new TableStyle();
        $style
            ->setHorizontalBorderChars('.')
            ->setVerticalBorderChars('.')
            ->setDefaultCrossingChar('.')
        ;

        Table::setStyleDefinition('dotfull', $style);
        $table = new Table($output = $this->getOutputStream());
        $table
            ->setHeaders(['Foo'])
            ->setRows([['Bar']])
            ->setStyle('dotfull');
        $table->render();

        $expected =
<<<'TABLE'
    .......
    . Foo .
    .......
    . Bar .
    .......

    TABLE;

        $this->assertEquals($expected, $this->getOutputContent($output));
    }

    public function testRenderWithZeroPadding()
    {
        $style = (new TableStyle())
            ->setCellRowContentFormat('%s')
            ->setPaddingChar('0')
            ->setPadType(\STR_PAD_LEFT)
        ;

        $table = new Table($output = $this->getOutputStream());
        $table->setStyle($style)->setRows([['7'], ['123']]);
        $table->render();

        $this->assertSame("+---+\n|007|\n|123|\n+---+\n", $this->getOutputContent($output));
    }

    public function testStyleWithoutPaddingAfterACellEndingWithABackslash()
    {
        $style = new TableStyle();
        $style
            ->setHorizontalBorderChars('')
            ->setVerticalBorderChars('')
            ->setDefaultCrossingChar('')
            ->setCellRowContentFormat('%s')
            ->setPadType(\STR_PAD_LEFT)
        ;

        $table = new Table($output = $this->getOutputStream());
        $table
            ->setHeaders(['C:\\', 'D:\\'])
            ->setRows([['abcd', 'ef']])
            ->setStyle($style);
        $table->render();

        $this->assertSame(" C:\\D:\\\nabcd ef\n", $this->getOutputContent($output));
    }

    public function testRowSeparator()
    {
        $table = new Table($output = $this->getOutputStream());
        $table
            ->setHeaders(['Foo'])
            ->setRows([
                ['Bar1'],
                new TableSeparator(),
                ['Bar2'],
                new TableSeparator(),
                ['Bar3'],
            ]);
        $table->render();

        $expected =
<<<'TABLE'
    +------+
    | Foo  |
    +------+
    | Bar1 |
    +------+
    | Bar2 |
    +------+
    | Bar3 |
    +------+

    TABLE;

        $this->assertEquals($expected, $this->getOutputContent($output));

        $this->assertEquals($table, $table->addRow(new TableSeparator()), 'fluent interface on addRow() with a single TableSeparator() works');
    }

    public function testRenderMultiCalls()
    {
        $table = new Table($output = $this->getOutputStream());
        $table->setRows([
            [new TableCell('foo', ['colspan' => 2])],
        ]);
        $table->render();
        $table->render();
        $table->render();

        $expected =
<<<TABLE
    +--------+
    | foo    |
    +--------+
    +--------+
    | foo    |
    +--------+
    +--------+
    | foo    |
    +--------+

    TABLE;

        $this->assertEquals($expected, $this->getOutputContent($output));
    }

    public function testRenderHeaderCellWithRowspanWithNonListKeys()
    {
        $table = new Table($output = $this->getOutputStream());
        $table
            ->setHeaders([[1 => 'ISBN', 2 => new TableCell("Title\n(original)", ['rowspan' => 2]), 3 => 'Author']])
            ->setRows([['9971-5-0210-0', 'Divine Comedy', 'Dante Alighieri']])
        ;
        $table->render();

        $expected =
            <<<'TABLE'
                +---------------+---------------+-----------------+
                | ISBN          | Title         | Author          |
                +---------------+---------------+-----------------+
                |               | (original)    |                 |
                +---------------+---------------+-----------------+
                | 9971-5-0210-0 | Divine Comedy | Dante Alighieri |
                +---------------+---------------+-----------------+

                TABLE;

        $this->assertEquals($expected, $this->getOutputContent($output));
    }

    public function testRenderHeaderCellWithColspanWithNamedKeys()
    {
        $table = new Table($output = $this->getOutputStream());
        $table
            ->setHeaders([['book' => new TableCell('Book', ['colspan' => 2])], ['isbn' => 'ISBN', 'title' => 'Title']])
            ->setRows([['9971-5-0210-0', 'Divine Comedy']])
        ;
        $table->render();

        $expected =
            <<<'TABLE'
                +-------------------------------+
                | Book                          |
                +---------------+---------------+
                | ISBN          | Title         |
                +---------------+---------------+
                | 9971-5-0210-0 | Divine Comedy |
                +---------------+---------------+

                TABLE;

        $this->assertSame($expected, $this->getOutputContent($output));
    }

    public function testColumnStyle()
    {
        $table = new Table($output = $this->getOutputStream());
        $table
            ->setHeaders(['ISBN', 'Title', 'Author', 'Price'])
            ->setRows([
                ['99921-58-10-7', 'Divine Comedy', 'Dante Alighieri', '9.95'],
                ['9971-5-0210-0', 'A Tale of Two Cities', 'Charles Dickens', '139.25'],
            ]);

        $style = new TableStyle();
        $style->setPadType(\STR_PAD_LEFT);
        $table->setColumnStyle(3, $style);

        $table->render();

        $expected =
            <<<TABLE
                +---------------+----------------------+-----------------+--------+
                | ISBN          | Title                | Author          |  Price |
                +---------------+----------------------+-----------------+--------+
                | 99921-58-10-7 | Divine Comedy        | Dante Alighieri |   9.95 |
                | 9971-5-0210-0 | A Tale of Two Cities | Charles Dickens | 139.25 |
                +---------------+----------------------+-----------------+--------+

                TABLE;

        $this->assertEquals($expected, $this->getOutputContent($output));
    }

    public function testColumnStyleWithAnotherCellRowContentFormat()
    {
        $table = new Table($output = $this->getOutputStream());
        $table
            ->setHeaders(['Name', 'Value'])
            ->setRows([
                ['a', 'c'],
            ]);

        $style = new TableStyle();
        $style->setCellRowContentFormat('  %s  ');
        $table->setColumnStyle(1, $style);

        $table->render();

        $expected =
            <<<TABLE
                +------+---------+
                | Name |  Value  |
                +------+---------+
                | a    |  c      |
                +------+---------+

                TABLE;

        $this->assertEquals($expected, $this->getOutputContent($output));
    }

    public function testThrowsWhenTheCellInAnArray()
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('A cell must be a TableCell, a scalar or an object implementing "__toString()", "array" given.');
        $table = new Table($output = $this->getOutputStream());
        $table
            ->setHeaders(['ISBN', 'Title', 'Author', 'Price'])
            ->setRows([
                ['99921-58-10-7', [], 'Dante Alighieri', '9.95'],
            ]);

        $table->render();
    }

    public function testStyledCellKeepsItsAlignmentAcrossLines()
    {
        $table = new Table($output = $this->getOutputStream());
        $style = new TableCellStyle(['align' => 'right']);
        $table
            ->setHeaders(['Name', 'Amount'])
            ->setColumnMaxWidth(1, 6)
            ->addRow(['A', new TableCell("42\n7", ['style' => $style])])
            ->addRow(['B', new TableCell('12 34 56', ['style' => $style])])
        ;
        $table->render();

        $expected =
            <<<'TABLE'
                +------+--------+
                | Name | Amount |
                +------+--------+
                | A    |     42 |
                |      |      7 |
                | B    |  12 34 |
                |      |     56 |
                +------+--------+

                TABLE;

        $this->assertSame($expected, $this->getOutputContent($output));
    }

    public function testRenderWithNamedRows()
    {
        $table = new Table($output = $this->getOutputStream());
        $table
            ->setHeaders(['City', 'Store'])
            ->setRow('first', ['London', 'A'])
            ->setRow('second', ['Paris', 'B'])
            ->setRow('first', ['Oslo', "A\nC"])
        ;
        $table->render();

        $expected =
            <<<'TABLE'
                +-------+-------+
                | City  | Store |
                +-------+-------+
                | Oslo  | A     |
                |       | C     |
                | Paris | B     |
                +-------+-------+

                TABLE;

        $this->assertSame($expected, $this->getOutputContent($output));
    }

    public function testSetRowWithStringKeys()
    {
        $table = new Table($output = $this->getOutputStream());
        $table
            ->setHeaders(['ISBN', 'Title'])
            ->setRow(0, ['isbn' => '9971-5-0210-0', 'title' => 'Divine Comedy'])
        ;
        $table->render();

        $expected =
            <<<'TABLE'
                +---------------+---------------+
                | ISBN          | Title         |
                +---------------+---------------+
                | 9971-5-0210-0 | Divine Comedy |
                +---------------+---------------+

                TABLE;

        $this->assertEquals($expected, $this->getOutputContent($output));
    }

    public function testColumnWidth()
    {
        $table = new Table($output = $this->getOutputStream());
        $table
            ->setHeaders(['ISBN', 'Title', 'Author', 'Price'])
            ->setRows([
                ['99921-58-10-7', 'Divine Comedy', 'Dante Alighieri', '9.95'],
                ['9971-5-0210-0', 'A Tale of Two Cities', 'Charles Dickens', '139.25'],
            ])
            ->setColumnWidth(0, 15)
            ->setColumnWidth(3, 10);

        $style = new TableStyle();
        $style->setPadType(\STR_PAD_LEFT);
        $table->setColumnStyle(3, $style);

        $table->render();

        $expected =
            <<<TABLE
                +-----------------+----------------------+-----------------+------------+
                | ISBN            | Title                | Author          |      Price |
                +-----------------+----------------------+-----------------+------------+
                | 99921-58-10-7   | Divine Comedy        | Dante Alighieri |       9.95 |
                | 9971-5-0210-0   | A Tale of Two Cities | Charles Dickens |     139.25 |
                +-----------------+----------------------+-----------------+------------+

                TABLE;

        $this->assertEquals($expected, $this->getOutputContent($output));
    }

    public function testColumnWidths()
    {
        $table = new Table($output = $this->getOutputStream());
        $table
            ->setHeaders(['ISBN', 'Title', 'Author', 'Price'])
            ->setRows([
                ['99921-58-10-7', 'Divine Comedy', 'Dante Alighieri', '9.95'],
                ['9971-5-0210-0', 'A Tale of Two Cities', 'Charles Dickens', '139.25'],
            ])
            ->setColumnWidths([15, 0, -1, 10]);

        $style = new TableStyle();
        $style->setPadType(\STR_PAD_LEFT);
        $table->setColumnStyle(3, $style);

        $table->render();

        $expected =
            <<<TABLE
                +-----------------+----------------------+-----------------+------------+
                | ISBN            | Title                | Author          |      Price |
                +-----------------+----------------------+-----------------+------------+
                | 99921-58-10-7   | Divine Comedy        | Dante Alighieri |       9.95 |
                | 9971-5-0210-0   | A Tale of Two Cities | Charles Dickens |     139.25 |
                +-----------------+----------------------+-----------------+------------+

                TABLE;

        $this->assertEquals($expected, $this->getOutputContent($output));
    }

    public function testColumnWidthIsKeptWhenARowSpansColumns()
    {
        $table = new Table($output = $this->getOutputStream());
        $table
            ->setHeaders(['ISBN', 'Author'])
            ->setRows([
                ['9971-5-0210-0', 'Dante Alighieri'],
                [new TableCell('span', ['colspan' => 2])],
            ])
            ->setColumnWidth(0, 20);

        $table->render();

        $expected =
            <<<TABLE
                +----------------------+-----------------+
                | ISBN                 | Author          |
                +----------------------+-----------------+
                | 9971-5-0210-0        | Dante Alighieri |
                | span                                   |
                +----------------------------------------+

                TABLE;

        $this->assertEquals($expected, $this->getOutputContent($output));
    }

    public function testColumnMinWidthDoesNotInflateSiblingColumns()
    {
        $table = new Table($output = $this->getOutputStream());
        $table
            ->setHeaders(['A', 'B'])
            ->setRows([
                ['x', 'y'],
                [new TableCell('short span', ['colspan' => 2])],
            ])
            ->setColumnWidth(0, 20);

        $table->render();

        $expected =
            <<<TABLE
                +----------------------+-------+
                | A                    | B     |
                +----------------------+-------+
                | x                    | y     |
                | short span                   |
                +------------------------------+

                TABLE;

        $this->assertEquals($expected, $this->getOutputContent($output));
    }

    public function testColumnMinWidthDoesNotWrapSpanningCells()
    {
        $table = new Table($output = $this->getOutputStream());
        $table
            ->setHeaders(['ISBN', 'Title', 'Author'])
            ->setRows([
                ['99921-58-10-7', 'Divine Comedy', 'Dante Alighieri'],
                [new TableCell('This value spans 2 columns', ['colspan' => 2]), 'John'],
                ['John', new TableCell('This value spans 2 columns', ['colspan' => 2])],
            ])
            ->setColumnWidths([10, 10]);

        $table->render();

        $expected =
            <<<TABLE
                +---------------+---------------+-----------------+
                | ISBN          | Title         | Author          |
                +---------------+---------------+-----------------+
                | 99921-58-10-7 | Divine Comedy | Dante Alighieri |
                | This value spans 2 columns    | John            |
                | John          | This value spans 2 columns      |
                +---------------+---------------------------------+

                TABLE;

        $this->assertEquals($expected, $this->getOutputContent($output));
    }

    public function testColumnWidthComputedForASpanningRowIsNotReusedByTheNextOne()
    {
        $table = new Table($output = $this->getOutputStream());
        $table
            ->setHeaders(['H0', 'H1'])
            ->setRows([
                ['value0', 'value1'],
                [new TableCell('zzzzz', ['colspan' => 2])],
                [new TableCell('qq', ['colspan' => 2])],
            ])
            ->setColumnMaxWidth(1, 6);

        $table->render();

        $expected =
            <<<TABLE
                +--------+--------+
                | H0     | H1     |
                +--------+--------+
                | value0 | value1 |
                | zzzzz           |
                | qq              |
                +-----------------+

                TABLE;

        $this->assertEquals($expected, $this->getOutputContent($output));
    }

    public function testSectionOutput()
    {
        $sections = [];
        $stream = $this->getOutputStream(true);
        $output = new ConsoleSectionOutput($stream->getStream(), $sections, $stream->getVerbosity(), $stream->isDecorated(), new OutputFormatter());
        $table = new Table($output);
        $table
            ->setHeaders(['ISBN', 'Title', 'Author', 'Price'])
            ->setRows([
                ['99921-58-10-7', 'Divine Comedy', 'Dante Alighieri', '9.95'],
            ]);

        $table->render();

        $table->appendRow(['9971-5-0210-0', 'A Tale of Two Cities', 'Charles Dickens', '139.25']);

        $expected =
            <<<TABLE
                +---------------+---------------+-----------------+-------+
                |\033[32m ISBN          \033[39m|\033[32m Title         \033[39m|\033[32m Author          \033[39m|\033[32m Price \033[39m|
                +---------------+---------------+-----------------+-------+
                | 99921-58-10-7 | Divine Comedy | Dante Alighieri | 9.95  |
                +---------------+---------------+-----------------+-------+
                \x1b[5A\x1b[0J+---------------+----------------------+-----------------+--------+
                |\033[32m ISBN          \033[39m|\033[32m Title                \033[39m|\033[32m Author          \033[39m|\033[32m Price  \033[39m|
                +---------------+----------------------+-----------------+--------+
                | 99921-58-10-7 | Divine Comedy        | Dante Alighieri | 9.95   |
                | 9971-5-0210-0 | A Tale of Two Cities | Charles Dickens | 139.25 |
                +---------------+----------------------+-----------------+--------+

                TABLE;

        $this->assertEquals($expected, $this->getOutputContent($output));
    }

    public function testAppendRowOnlyRewritesTheLinesThatChanged()
    {
        $sections = [];
        $stream = $this->getOutputStream(true);
        $output = new ConsoleSectionOutput($stream->getStream(), $sections, $stream->getVerbosity(), $stream->isDecorated(), new OutputFormatter());
        $table = new Table($output);
        $table->setHeaders(['ISBN', 'Title']);

        $table->appendRow(['1', 'aa']);
        $table->appendRow(['2', 'bb']);

        $expected =
            <<<TABLE
                +------+-------+
                |\033[32m ISBN \033[39m|\033[32m Title \033[39m|
                +------+-------+
                | 1    | aa    |
                +------+-------+
                \x1b[1A\x1b[0J| 2    | bb    |
                +------+-------+

                TABLE;

        $this->assertEquals($expected, $this->getOutputContent($output));
    }

    public function testAppendRowRewritesTheTableWhenAColumnGetsWider()
    {
        $sections = [];
        $stream = $this->getOutputStream(true);
        $output = new ConsoleSectionOutput($stream->getStream(), $sections, $stream->getVerbosity(), $stream->isDecorated(), new OutputFormatter());
        $table = new Table($output);
        $table->setHeaders(['ISBN', 'Title']);

        $table->appendRow(['1', 'aa']);
        $table->appendRow(['2', 'bbbbbb']);

        $expected =
            <<<TABLE
                +------+-------+
                |\033[32m ISBN \033[39m|\033[32m Title \033[39m|
                +------+-------+
                | 1    | aa    |
                +------+-------+
                \x1b[5A\x1b[0J+------+--------+
                |\033[32m ISBN \033[39m|\033[32m Title  \033[39m|
                +------+--------+
                | 1    | aa     |
                | 2    | bbbbbb |
                +------+--------+

                TABLE;

        $this->assertEquals($expected, $this->getOutputContent($output));
    }

    public function testAppendRowAfterRenderOnlyRewritesTheLinesThatChanged()
    {
        $sections = [];
        $stream = $this->getOutputStream(true);
        $output = new ConsoleSectionOutput($stream->getStream(), $sections, $stream->getVerbosity(), $stream->isDecorated(), new OutputFormatter());
        $table = new Table($output);
        $table
            ->setHeaders(['ISBN', 'Title'])
            ->setRows([['0', 'zz']]);

        $table->render();
        $table->appendRow(['1', 'aa']);
        $table->appendRow(['2', 'bb']);

        $expected =
            <<<TABLE
                +------+-------+
                |\033[32m ISBN \033[39m|\033[32m Title \033[39m|
                +------+-------+
                | 0    | zz    |
                +------+-------+
                \x1b[1A\x1b[0J| 1    | aa    |
                +------+-------+
                \x1b[1A\x1b[0J| 2    | bb    |
                +------+-------+

                TABLE;

        $this->assertEquals($expected, $this->getOutputContent($output));
    }

    public function testAppendRowAfterRenderingAgainUpdatesTheLastRendering()
    {
        $sections = [];
        $stream = $this->getOutputStream(true);
        $output = new ConsoleSectionOutput($stream->getStream(), $sections, $stream->getVerbosity(), $stream->isDecorated(), new OutputFormatter());
        $table = new Table($output);
        $table->setHeaders(['ID']);

        $table->appendRow(['1']);
        $table->render();
        $table->appendRow(['2']);

        $expected =
            <<<TABLE
                +----+
                |\033[32m ID \033[39m|
                +----+
                | 1  |
                +----+
                +----+
                |\033[32m ID \033[39m|
                +----+
                | 1  |
                +----+
                \x1b[1A\x1b[0J| 2  |
                +----+

                TABLE;

        $this->assertEquals($expected, $this->getOutputContent($output));
    }

    public function testAppendRowKeepsWhatIsAboveTheTable()
    {
        $sections = [];
        $stream = $this->getOutputStream(true);
        $output = new ConsoleSectionOutput($stream->getStream(), $sections, $stream->getVerbosity(), $stream->isDecorated(), new OutputFormatter());
        $output->writeln('My Table');
        $table = new Table($output);
        $table->setHeaders(['ID']);

        $table->appendRow(['1']);
        $table->appendRow(['2']);

        $expected =
            <<<TABLE
                My Table
                +----+
                |\033[32m ID \033[39m|
                +----+
                | 1  |
                | 2  |
                +----+

                TABLE;

        $this->assertSame($expected, str_replace(\PHP_EOL, "\n", $output->getContent()));
    }

    public function testAppendRowKeepsTheSectionContentInSync()
    {
        $sections = [];
        $stream = $this->getOutputStream(true);
        $output = new ConsoleSectionOutput($stream->getStream(), $sections, $stream->getVerbosity(), $stream->isDecorated(), new OutputFormatter());
        $output->setMaxHeight(3);
        $table = new Table($output);
        $table->setHeaders(['ID']);

        foreach (['1', '2', '3', '4', '5'] as $id) {
            $table->appendRow([$id]);
        }

        $expected =
            <<<TABLE
                +----+
                |\033[32m ID \033[39m|
                +----+
                | 1  |
                | 2  |
                | 3  |
                | 4  |
                | 5  |
                +----+

                TABLE;

        $this->assertSame($expected, str_replace(\PHP_EOL, "\n", $output->getContent()));
    }

    public function testAppendRowAfterTheSectionWasClearedRendersTheWholeTable()
    {
        $sections = [];
        $stream = $this->getOutputStream(true);
        $output = new ConsoleSectionOutput($stream->getStream(), $sections, $stream->getVerbosity(), $stream->isDecorated(), new OutputFormatter());
        $table = new Table($output);
        $table->setHeaders(['ID']);

        $table->appendRow(['1']);
        $output->clear();
        $table->appendRow(['2']);

        $expected =
            <<<TABLE
                +----+
                |\033[32m ID \033[39m|
                +----+
                | 1  |
                +----+
                \x1b[5A\x1b[0J+----+
                |\033[32m ID \033[39m|
                +----+
                | 1  |
                | 2  |
                +----+

                TABLE;

        $this->assertEquals($expected, $this->getOutputContent($output));
    }

    public function testAppendRowAfterRenderWithARowspan()
    {
        $sections = [];
        $stream = $this->getOutputStream(true);
        $output = new ConsoleSectionOutput($stream->getStream(), $sections, $stream->getVerbosity(), $stream->isDecorated(), new OutputFormatter());
        $table = new Table($output);
        $table->setRows([[new TableCell('a', ['rowspan' => 2]), 'b'], ['c']]);

        $table->render();
        $table->appendRow(['d', 'e']);

        $expected =
            <<<TABLE
                +---+---+
                | a | b |
                |   | c |
                | d | e |
                +---+---+

                TABLE;

        $this->assertSame($expected, str_replace(\PHP_EOL, "\n", $output->getContent()));
    }

    public function testAppendRowAfterRenderKeepsWhatIsAboveAVerticalTable()
    {
        $sections = [];
        $stream = $this->getOutputStream(true);
        $output = new ConsoleSectionOutput($stream->getStream(), $sections, $stream->getVerbosity(), $stream->isDecorated(), new OutputFormatter());
        $output->writeln('My Table');
        $table = new Table($output);
        $table->setVertical()->setHeaders(['ID', 'Name'])->setRows([['1', 'one']]);

        $table->render();
        $table->appendRow(['2', 'two']);

        $expected =
            <<<TABLE
                My Table
                +-----------+
                | \033[33m  ID\033[39m: 1   |
                | \033[33mName\033[39m: one |
                |-----------|
                | \033[33m  ID\033[39m: 2   |
                | \033[33mName\033[39m: two |
                +-----------+

                TABLE;

        $this->assertSame($expected, str_replace(\PHP_EOL, "\n", $output->getContent()));
    }

    public function testAppendRowAfterRenderKeepsWhatIsAboveTheTableWhenRowsWereAddedInBetween()
    {
        $sections = [];
        $stream = $this->getOutputStream(true);
        $output = new ConsoleSectionOutput($stream->getStream(), $sections, $stream->getVerbosity(), $stream->isDecorated(), new OutputFormatter());
        $output->writeln('My Table');
        $table = new Table($output);
        $table->setHeaders(['ID'])->setRows([['1']]);

        $table->render();
        $table->addRow(['2']);
        $table->appendRow(['3']);

        $expected =
            <<<TABLE
                My Table
                +----+
                |\033[32m ID \033[39m|
                +----+
                | 1  |
                | 2  |
                | 3  |
                +----+

                TABLE;

        $this->assertSame($expected, str_replace(\PHP_EOL, "\n", $output->getContent()));
    }

    public function testSectionOutputDoesntClearIfTableIsntRendered()
    {
        $sections = [];
        $stream = $this->getOutputStream(true);
        $output = new ConsoleSectionOutput($stream->getStream(), $sections, $stream->getVerbosity(), $stream->isDecorated(), new OutputFormatter());
        $table = new Table($output);
        $table
            ->setHeaders(['ISBN', 'Title', 'Author', 'Price'])
            ->setRows([
                ['99921-58-10-7', 'Divine Comedy', 'Dante Alighieri', '9.95'],
            ]);

        $table->appendRow(['9971-5-0210-0', 'A Tale of Two Cities', 'Charles Dickens', '139.25']);

        $expected =
            <<<TABLE
                +---------------+----------------------+-----------------+--------+
                |\033[32m ISBN          \033[39m|\033[32m Title                \033[39m|\033[32m Author          \033[39m|\033[32m Price  \033[39m|
                +---------------+----------------------+-----------------+--------+
                | 99921-58-10-7 | Divine Comedy        | Dante Alighieri | 9.95   |
                | 9971-5-0210-0 | A Tale of Two Cities | Charles Dickens | 139.25 |
                +---------------+----------------------+-----------------+--------+

                TABLE;

        $this->assertEquals($expected, $this->getOutputContent($output));
    }

    public function testSectionOutputWithoutDecoration()
    {
        $sections = [];
        $stream = $this->getOutputStream();
        $output = new ConsoleSectionOutput($stream->getStream(), $sections, $stream->getVerbosity(), $stream->isDecorated(), new OutputFormatter());
        $table = new Table($output);
        $table
            ->setHeaders(['ISBN', 'Title', 'Author', 'Price'])
            ->setRows([
                ['99921-58-10-7', 'Divine Comedy', 'Dante Alighieri', '9.95'],
            ]);

        $table->render();

        $table->appendRow(['9971-5-0210-0', 'A Tale of Two Cities', 'Charles Dickens', '139.25']);

        $expected =
            <<<TABLE
                +---------------+---------------+-----------------+-------+
                | ISBN          | Title         | Author          | Price |
                +---------------+---------------+-----------------+-------+
                | 99921-58-10-7 | Divine Comedy | Dante Alighieri | 9.95  |
                +---------------+---------------+-----------------+-------+
                +---------------+----------------------+-----------------+--------+
                | ISBN          | Title                | Author          | Price  |
                +---------------+----------------------+-----------------+--------+
                | 99921-58-10-7 | Divine Comedy        | Dante Alighieri | 9.95   |
                | 9971-5-0210-0 | A Tale of Two Cities | Charles Dickens | 139.25 |
                +---------------+----------------------+-----------------+--------+

                TABLE;

        $this->assertEquals($expected, $this->getOutputContent($output));
    }

    public function testAppendRowWithoutSectionOutput()
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Output should be an instance of "Symfony\Component\Console\Output\ConsoleSectionOutput" when calling "Symfony\Component\Console\Helper\Table::appendRow".');
        $table = new Table($this->getOutputStream());

        $table->appendRow(['9971-5-0210-0', 'A Tale of Two Cities', 'Charles Dickens', '139.25']);
    }

    public function testSectionOutputHandlesZeroRowsAfterRender()
    {
        $sections = [];
        $stream = $this->getOutputStream(true);
        $output = new ConsoleSectionOutput($stream->getStream(), $sections, $stream->getVerbosity(), $stream->isDecorated(), new OutputFormatter());
        $output->writeln('My Table');
        $table = new Table($output);
        $table
            ->setHeaders(['ISBN', 'Title', 'Author', 'Price'])
            ->setRows([]);

        $table->render();

        $table->appendRow(['9971-5-0210-0', 'A Tale of Two Cities', 'Charles Dickens', '139.25']);

        $expected =
            <<<TABLE
                My Table
                +------+-------+--------+-------+
                |\033[32m ISBN \033[39m|\033[32m Title \033[39m|\033[32m Author \033[39m|\033[32m Price \033[39m|
                +------+-------+--------+-------+
                \x1b[3A\x1b[0J+---------------+----------------------+-----------------+--------+
                |\033[32m ISBN          \033[39m|\033[32m Title                \033[39m|\033[32m Author          \033[39m|\033[32m Price  \033[39m|
                +---------------+----------------------+-----------------+--------+
                | 9971-5-0210-0 | A Tale of Two Cities | Charles Dickens | 139.25 |
                +---------------+----------------------+-----------------+--------+

                TABLE;

        $this->assertEquals($expected, $this->getOutputContent($output));
    }

    public function testIsNotDefinedStyleException()
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Style "absent" is not defined.');
        $table = new Table($this->getOutputStream());
        $table->setStyle('absent');
    }

    public function testGetStyleDefinition()
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Style "absent" is not defined.');
        Table::getStyleDefinition('absent');
    }

    #[DataProvider('renderSetTitle')]
    public function testSetTitle($headerTitle, $footerTitle, $style, $expected)
    {
        (new Table($output = $this->getOutputStream()))
            ->setHeaderTitle($headerTitle)
            ->setFooterTitle($footerTitle)
            ->setHeaders(['ISBN', 'Title', 'Author'])
            ->setRows([
                ['99921-58-10-7', 'Divine Comedy', 'Dante Alighieri'],
                ['9971-5-0210-0', 'A Tale of Two Cities', 'Charles Dickens'],
                ['960-425-059-0', 'The Lord of the Rings', 'J. R. R. Tolkien'],
                ['80-902734-1-6', 'And Then There Were None', 'Agatha Christie'],
            ])
            ->setStyle($style)
            ->render()
        ;

        $this->assertEquals($expected, $this->getOutputContent($output));
    }

    public static function renderSetTitle()
    {
        return [
            [
                'Books',
                'Page 1/2',
                'default',
                <<<'TABLE'
                    +---------------+----------- Books --------+------------------+
                    | ISBN          | Title                    | Author           |
                    +---------------+--------------------------+------------------+
                    | 99921-58-10-7 | Divine Comedy            | Dante Alighieri  |
                    | 9971-5-0210-0 | A Tale of Two Cities     | Charles Dickens  |
                    | 960-425-059-0 | The Lord of the Rings    | J. R. R. Tolkien |
                    | 80-902734-1-6 | And Then There Were None | Agatha Christie  |
                    +---------------+--------- Page 1/2 -------+------------------+

                    TABLE,
            ],
            'markdown style' => [
                'Books',
                'Page 1/2',
                'markdown',
                <<<'TABLE'
                    | ISBN          | Title                    | Author           |
                    |---------------|--------------------------|------------------|
                    | 99921-58-10-7 | Divine Comedy            | Dante Alighieri  |
                    | 9971-5-0210-0 | A Tale of Two Cities     | Charles Dickens  |
                    | 960-425-059-0 | The Lord of the Rings    | J. R. R. Tolkien |
                    | 80-902734-1-6 | And Then There Were None | Agatha Christie  |

                    TABLE,
            ],
            'header contains multiple lines' => [
                'Multiline'."\n".'header'."\n".'here',
                'footer',
                'default',
                <<<'TABLE'
                    +---------------+--- Multiline
                    header
                    here +------------------+
                    | ISBN          | Title                    | Author           |
                    +---------------+--------------------------+------------------+
                    | 99921-58-10-7 | Divine Comedy            | Dante Alighieri  |
                    | 9971-5-0210-0 | A Tale of Two Cities     | Charles Dickens  |
                    | 960-425-059-0 | The Lord of the Rings    | J. R. R. Tolkien |
                    | 80-902734-1-6 | And Then There Were None | Agatha Christie  |
                    +---------------+---------- footer --------+------------------+

                    TABLE,
            ],
            [
                'Books',
                'Page 1/2',
                'box',
                <<<'TABLE'
                    ┌───────────────┬─────────── Books ────────┬──────────────────┐
                    │ ISBN          │ Title                    │ Author           │
                    ├───────────────┼──────────────────────────┼──────────────────┤
                    │ 99921-58-10-7 │ Divine Comedy            │ Dante Alighieri  │
                    │ 9971-5-0210-0 │ A Tale of Two Cities     │ Charles Dickens  │
                    │ 960-425-059-0 │ The Lord of the Rings    │ J. R. R. Tolkien │
                    │ 80-902734-1-6 │ And Then There Were None │ Agatha Christie  │
                    └───────────────┴───────── Page 1/2 ───────┴──────────────────┘

                    TABLE,
            ],
            [
                'Boooooooooooooooooooooooooooooooooooooooooooooooooooooooks',
                'Page 1/999999999999999999999999999999999999999999999999999',
                'default',
                <<<'TABLE'
                    +- Booooooooooooooooooooooooooooooooooooooooooooooooooooo... -+
                    | ISBN          | Title                    | Author           |
                    +---------------+--------------------------+------------------+
                    | 99921-58-10-7 | Divine Comedy            | Dante Alighieri  |
                    | 9971-5-0210-0 | A Tale of Two Cities     | Charles Dickens  |
                    | 960-425-059-0 | The Lord of the Rings    | J. R. R. Tolkien |
                    | 80-902734-1-6 | And Then There Were None | Agatha Christie  |
                    +- Page 1/99999999999999999999999999999999999999999999999... -+

                    TABLE,
            ],
            'long titles with wide characters' => [
                str_repeat('日本語', 20),
                'a'.str_repeat('日本語', 20),
                'default',
                <<<'TABLE'
                    +- 日本語日本語日本語日本語日本語日本語日本語日本語日本語... -+
                    | ISBN          | Title                    | Author           |
                    +---------------+--------------------------+------------------+
                    | 99921-58-10-7 | Divine Comedy            | Dante Alighieri  |
                    | 9971-5-0210-0 | A Tale of Two Cities     | Charles Dickens  |
                    | 960-425-059-0 | The Lord of the Rings    | J. R. R. Tolkien |
                    | 80-902734-1-6 | And Then There Were None | Agatha Christie  |
                    +- a日本語日本語日本語日本語日本語日本語日本語日本語日本... --+

                    TABLE,
            ],
            'long titles with tags' => [
                '<fg=blue;options=bold>'.str_repeat('Books ', 15).'</>',
                str_repeat('\<info>', 15),
                'default',
                <<<'TABLE'
                    +- Books Books Books Books Books Books Books Books Books ... -+
                    | ISBN          | Title                    | Author           |
                    +---------------+--------------------------+------------------+
                    | 99921-58-10-7 | Divine Comedy            | Dante Alighieri  |
                    | 9971-5-0210-0 | A Tale of Two Cities     | Charles Dickens  |
                    | 960-425-059-0 | The Lord of the Rings    | J. R. R. Tolkien |
                    | 80-902734-1-6 | And Then There Were None | Agatha Christie  |
                    +- <info><info><info><info><info><info><info><info><info>... -+

                    TABLE,
            ],
        ];
    }

    public function testStylesOfTitlesDoNotLeak()
    {
        $table = new Table($output = $this->getOutputStream(true));
        $table
            ->setHeaderTitle('Users of <info>acme/billing</info>, page 1/20')
            ->setFooterTitle('Page <info>1')
            ->setRows([['Ann', 'ann@example.com']])
            ->render();
        $output->write('Done');

        $expected = <<<TABLE
            +-\033[30;47;1m Users of acme/bi... \033[39;49;22m-+
            | Ann | ann@example.com |
            +-----+-\033[30;47;1m Page \033[39;49;22m\033[32m1\033[39m\033[30;47;1m \033[39;49;22m--------+
            Done
            TABLE;

        $this->assertSame($expected, $this->getOutputContent($output));
    }

    public function testSetTitleWithoutHeaders()
    {
        (new Table($output = $this->getOutputStream()))
            ->setHeaderTitle('Reproducer')
            ->setRows([
                ['Value', '123-456'],
                ['Some other value', '789-0'],
            ])
            ->render();

        $expected = <<<'TABLE'
            +-------- Reproducer --------+
            | Value            | 123-456 |
            | Some other value | 789-0   |
            +------------------+---------+

            TABLE;

        $this->assertSame($expected, $this->getOutputContent($output));
    }

    public function testColumnMaxWidthPreservesAnsiSequences()
    {
        $output = new StreamOutput($this->stream, StreamOutput::VERBOSITY_NORMAL, true);
        $table = new Table($output);
        $table->setColumnMaxWidth(0, 5);
        $table->setRows([["\e[0;38;5;208mhello world\e[m"]]);
        $table->render();
        $result = $this->getOutputContent($output);

        $this->assertStringContainsString("\e[0;38;5;208m", $result);
        $this->assertSame("+-------+\n| hello |\n| world |\n+-------+\n", Helper::removeDecoration($output->getFormatter(), $result));
    }

    public function testColumnMaxWidths()
    {
        $table = new Table($output = $this->getOutputStream());
        $table
            ->setRows([
                ['Divine Comedy', 'A Tale of Two Cities', 'The Lord of the Rings', 'And Then There Were None'],
            ])
            ->setColumnMaxWidth(1, 5)
            ->setColumnMaxWidth(2, 10)
            ->setColumnMaxWidth(3, 15);

        $table->render();

        $expected =
            <<<TABLE
                +---------------+-------+----------+----------------+
                | Divine Comedy | A     | The Lord | And Then There |
                |               | Tale  | of the   | Were None      |
                |               | of    | Rings    |                |
                |               | Two   |          |                |
                |               | Citie |          |                |
                |               | s     |          |                |
                +---------------+-------+----------+----------------+

                TABLE;

        $this->assertEquals($expected, $this->getOutputContent($output));
    }

    public function testEscapedCharacters()
    {
        $table = new Table($output = $this->getOutputStream());
        $table->setRows([[OutputFormatter::escape('a->b')], ['abcd']]);
        $table->render();

        $expected =
            <<<TABLE
                +------+
                | a->b |
                | abcd |
                +------+

                TABLE;

        $this->assertEquals($expected, $this->getOutputContent($output));
    }

    public function testColumnMaxWidthsHeaders()
    {
        $table = new Table($output = $this->getOutputStream());
        $table
            ->setHeaders([
                [
                    'Publication',
                    'Very long header with a lot of information',
                ],
            ])
            ->setRows([
                [
                    '1954',
                    'The Lord of the Rings, by J.R.R. Tolkien',
                ],
            ])
            ->setColumnMaxWidth(1, 30);

        $table->render();

        $expected =
            <<<TABLE
                +-------------+--------------------------------+
                | Publication | Very long header with a lot of |
                |             | information                    |
                +-------------+--------------------------------+
                | 1954        | The Lord of the Rings, by      |
                |             | J.R.R. Tolkien                 |
                +-------------+--------------------------------+

                TABLE;

        $this->assertEquals($expected, $this->getOutputContent($output));
    }

    public function testMixedLineEndingsInTableCell()
    {
        $cell = new TableCell("a\nb\r\nc", ['rowspan' => 3]);
        $table = new Table($output = $this->getOutputStream());
        $table->setRows([[$cell, 'x'], ['y'], ['z']])->render();
        $table->setVertical()->setHeaders(['Name'])->setRows([[$cell]])->render();

        $expected = <<<'TABLE'
            +---+---+
            | a | x |
            | b | y |
            | c | z |
            +---+---+
            +---------+
            | Name: a |
            |       b |
            |       c |
            +---------+

            TABLE;

        $this->assertSame($expected, $this->getOutputContent($output));
    }

    public function testColumnMaxWidthsWithWindowsLineEndings()
    {
        (new Table($output = $this->getOutputStream()))
            ->setColumnMaxWidth(0, 5)
            ->setRows([
                ["Lorem ipsum\r\ndolor sit amet", 'x'],
                ["foo\r\nbar\nbaz", 'y'],
                ["<info>ab</info>cde\r\nfgh", 'z'],
                ["abcde \r\n", 'w'],
            ])
            ->render()
        ;

        $expected =
            <<<'TABLE'
                +-------+---+
                | Lorem | x |
                | ipsum |   |
                | dolor |   |
                | sit   |   |
                | amet  |   |
                | foo   | y |
                | bar   |   |
                | baz   |   |
                | abcde | z |
                | fgh   |   |
                | abcde | w |
                |       |   |
                +-------+---+

                TABLE;

        $this->assertSame($expected, $this->getOutputContent($output));
    }

    public function testColumnMaxWidthsWithWideCharacters()
    {
        (new Table($output = $this->getOutputStream()))
            ->setColumnMaxWidth(0, 4)
            ->setRows([
                ['字字字字字', 'x'],
                ['ab 字字 c', 'y'],
                ['a字\<字', 'z'],
            ])
            ->render()
        ;

        $expected =
            <<<'TABLE'
                +------+---+
                | 字字 | x |
                | 字字 |   |
                | 字   |   |
                | ab   | y |
                | 字字 |   |
                | c    |   |
                | a字< | z |
                | 字   |   |
                +------+---+

                TABLE;

        $this->assertSame($expected, $this->getOutputContent($output));
    }

    public function testColumnMaxWidthsWithControlCharacters()
    {
        (new Table($output = $this->getOutputStream()))
            ->setColumnMaxWidth(0, 5)
            ->setRows([
                ["abcdefg\n\e[32m\t\e[39m", 'x'],
                ["12\\\n34567\n1\\\\", 'y'],
            ])
            ->render()
        ;

        $expected =
            <<<TABLE
                +-------+---+
                | abcde | x |
                | fg    |   |
                | \e[32m\t\e[39m     |   |
                | 12\\   | y |
                | 34567 |   |
                | 1\\\\   |   |
                +-------+---+

                TABLE;

        $this->assertSame($expected, $this->getOutputContent($output));
    }

    public function testColumnMaxWidthsWithTrailingWhitespace()
    {
        (new Table($output = $this->getOutputStream()))
            ->setColumnMaxWidth(0, 6)
            ->setRows([['abcdef ', 'x']])
            ->render()
        ;

        $expected =
            <<<'TABLE'
                +--------+---+
                | abcdef | x |
                +--------+---+

                TABLE;

        $this->assertSame($expected, $this->getOutputContent($output));
    }

    public function testColumnMaxWidthsWithStyledLineFollowedByWhitespace()
    {
        (new Table($output = $this->getOutputStream()))
            ->setColumnMaxWidth(0, 6)
            ->setRows([['<info>abcdef</info> ', 'x']])
            ->render()
        ;

        $expected =
            <<<'TABLE'
                +--------+---+
                | abcdef | x |
                |        |   |
                +--------+---+

                TABLE;

        $this->assertSame($expected, $this->getOutputContent($output));
    }

    public function testColumnMaxWidthsWithTrailingBackslash()
    {
        (new Table($output = $this->getOutputStream()))
            ->setColumnMaxWidth(0, 5)
            ->setRows([['1234\6']])
            ->render()
        ;

        $expected =
            <<<'TABLE'
                +-------+
                | 1234\ |
                | 6     |
                +-------+

                TABLE;

        $this->assertEquals($expected, $this->getOutputContent($output));
    }

    public function testColumnMaxWidthsWithMarkdownStyle()
    {
        (new Table($output = $this->getOutputStream()))
            ->setStyle('markdown')
            ->setHeaders(['Name', 'Value'])
            ->setColumnMaxWidth(1, 5)
            ->setRows([['pipe', 'abcd|efgh'], ['newline', "abc\ndefgh"], ['styled', new TableCell('ab cdefg', ['style' => new TableCellStyle(['align' => 'right'])])]])
            ->render()
        ;

        $expected =
            <<<'TABLE'
                | Name    | Value          |
                |---------|----------------|
                | pipe    | abcd\|<br>efgh |
                | newline | abc<br>defgh   |
                | styled  |    ab<br>cdefg |

                TABLE;

        $this->assertSame($expected, $this->getOutputContent($output));
    }

    public function testBoxedStyleWithColspan()
    {
        $boxed = new TableStyle();
        $boxed
            ->setHorizontalBorderChars('─')
            ->setVerticalBorderChars('│')
            ->setCrossingChars('┼', '┌', '┬', '┐', '┤', '┘', '┴', '└', '├')
        ;

        $table = new Table($output = $this->getOutputStream());
        $table->setStyle($boxed);
        $table
            ->setHeaders(['ISBN', 'Title', 'Author'])
            ->setRows([
                ['99921-58-10-7', 'Divine Comedy', 'Dante Alighieri'],
                new TableSeparator(),
                [new TableCell('This value spans 3 columns.', ['colspan' => 3])],
            ])
        ;
        $table->render();

        $expected =
            <<<TABLE
                ┌───────────────┬───────────────┬─────────────────┐
                │ ISBN          │ Title         │ Author          │
                ├───────────────┼───────────────┼─────────────────┤
                │ 99921-58-10-7 │ Divine Comedy │ Dante Alighieri │
                ├───────────────┴───────────────┴─────────────────┤
                │ This value spans 3 columns.                     │
                └─────────────────────────────────────────────────┘

                TABLE;

        $this->assertSame($expected, $this->getOutputContent($output));
    }

    public static function provideRenderHorizontalTests()
    {
        $headers = ['foo', 'bar', 'baz'];
        $rows = [['one', 'two', 'tree'], ['1', '2', '3']];
        $expected = <<<EOTXT
            +-----+------+---+
            | foo | one  | 1 |
            | bar | two  | 2 |
            | baz | tree | 3 |
            +-----+------+---+

            EOTXT;
        yield [$headers, $rows, $expected];

        $headers = ['foo', 'bar', 'baz'];
        $rows = [['one', 'two'], ['1']];
        $expected = <<<EOTXT
            +-----+-----+---+
            | foo | one | 1 |
            | bar | two |   |
            | baz |     |   |
            +-----+-----+---+

            EOTXT;
        yield [$headers, $rows, $expected];

        $headers = ['foo', 'bar', 'baz'];
        $rows = [['one', 'two', 'tree'], new TableSeparator(), ['1', '2', '3']];
        $expected = <<<EOTXT
            +-----+------+---+
            | foo | one  | 1 |
            | bar | two  | 2 |
            | baz | tree | 3 |
            +-----+------+---+

            EOTXT;
        yield [$headers, $rows, $expected];

        $headers = [['foo' => 'foo', 'bar' => 'bar']];
        $rows = [['one', 'two'], ['1', '2']];
        $expected = <<<EOTXT
            +-----+-----+---+
            | foo | one | 1 |
            | bar | two | 2 |
            +-----+-----+---+

            EOTXT;
        yield [$headers, $rows, $expected];
    }

    #[DataProvider('provideRenderHorizontalTests')]
    public function testRenderHorizontal(array $headers, array $rows, string $expected)
    {
        $table = new Table($output = $this->getOutputStream());
        $table
            ->setHeaders($headers)
            ->setRows($rows)
            ->setHorizontal()
        ;
        $table->render();

        $this->assertEquals($expected, $this->getOutputContent($output));
    }

    public function testRenderHorizontalWithMarkdownStyle()
    {
        (new Table($output = $this->getOutputStream()))
            ->setStyle('markdown')
            ->setHeaders(['foo', 'bar', 'baz'])
            ->setRows([['one', 'two', 'tree'], ['1', '2', '3']])
            ->setHorizontal()
            ->render()
        ;

        $expected =
            <<<'TABLE'
                |     |      |   |
                |-----|------|---|
                | foo | one  | 1 |
                | bar | two  | 2 |
                | baz | tree | 3 |

                TABLE;

        $this->assertSame($expected, $this->getOutputContent($output));
    }

    protected function getOutputStream($decorated = false)
    {
        return new StreamOutput($this->stream, StreamOutput::VERBOSITY_NORMAL, $decorated);
    }

    protected function getOutputContent(StreamOutput $output)
    {
        rewind($output->getStream());

        return str_replace(\PHP_EOL, "\n", stream_get_contents($output->getStream()));
    }

    public function testWithColspanAndMaxWith()
    {
        $table = new Table($output = $this->getOutputStream());

        $table->setColumnMaxWidth(0, 15);
        $table->setColumnMaxWidth(1, 15);
        $table->setColumnMaxWidth(2, 15);
        $table->setRows([
            [new TableCell('Lorem ipsum dolor sit amet, <fg=white;bg=green>consectetur</> adipiscing elit, <fg=white;bg=red>sed</> do <fg=white;bg=red>eiusmod</> tempor', ['colspan' => 3])],
            new TableSeparator(),
            [new TableCell('Lorem ipsum dolor sit amet, consectetur adipiscing elit, sed do eiusmod tempor', ['colspan' => 3])],
            new TableSeparator(),
            [new TableCell('Lorem ipsum <fg=white;bg=red>dolor</> sit amet, consectetur ', ['colspan' => 2]), 'hello world'],
            new TableSeparator(),
            ['hello <fg=white;bg=green>world</>', new TableCell('Lorem ipsum dolor sit amet, <fg=white;bg=green>consectetur</> adipiscing elit', ['colspan' => 2])],
            new TableSeparator(),
            ['hello ', new TableCell('world', ['colspan' => 1]), 'Lorem ipsum dolor sit amet, consectetur'],
            new TableSeparator(),
            ['Symfony ', new TableCell('Test', ['colspan' => 1]), 'Lorem <fg=white;bg=green>ipsum</> dolor sit amet, consectetur'],
        ])
        ;
        $table->render();

        $expected =
            <<<TABLE
                +-----------------------------------------------------+
                | Lorem ipsum dolor sit amet, consectetur adipiscing  |
                | elit, sed do eiusmod tempor                         |
                +-----------------------------------------------------+
                | Lorem ipsum dolor sit amet, consectetur adipiscing  |
                | elit, sed do eiusmod tempor                         |
                +-----------------------------------+-----------------+
                | Lorem ipsum dolor sit amet, conse | hello world     |
                | ctetur                            |                 |
                +-----------------+-----------------+-----------------+
                | hello world     | Lorem ipsum dolor sit amet, conse |
                |                 | ctetur adipiscing elit            |
                +-----------------+-----------------+-----------------+
                | hello           | world           | Lorem ipsum     |
                |                 |                 | dolor sit amet, |
                |                 |                 | consectetur     |
                +-----------------+-----------------+-----------------+
                | Symfony         | Test            | Lorem ipsum dol |
                |                 |                 | or sit amet,    |
                |                 |                 | consectetur     |
                +-----------------+-----------------+-----------------+

                TABLE;

        $this->assertSame($expected, $this->getOutputContent($output));
    }

    public function testColspanWithDecoratedBorders()
    {
        $table = new Table($output = $this->getOutputStream());
        $table
            ->setStyle((new TableStyle())->setBorderFormat('<info>%s</info>'))
            ->setHeaders([[new TableCell('A title', ['colspan' => 2])], ['foo', 'bar']])
            ->setRows([['1', '2']])
            ->render();

        $expected = <<<'TABLE'
            +------------+
            | A title    |
            +------+-----+
            | foo  | bar |
            +------+-----+
            | 1    | 2   |
            +------+-----+

            TABLE;

        $this->assertSame($expected, $this->getOutputContent($output));
    }

    public function testStyledCellRowContentFormat()
    {
        $table = new Table($output = $this->getOutputStream());
        $table
            ->setStyle((new TableStyle())->setCellRowContentFormat(' <info>%s</info> '))
            ->setHeaders(['foo', 'bar'])
            ->setRows([['1', 'C:\\'], [new TableCell('merged cells', ['colspan' => 2])]])
            ->setColumnMaxWidth(0, 3)
            ->setColumnMaxWidth(1, 3)
            ->render();

        $expected = <<<'TABLE'
            +-----+-----+
            | foo | bar |
            +-----+-----+
            | 1   | C:\ |
            | merged    |
            | cells     |
            +-----------+

            TABLE;

        $this->assertSame($expected, $this->getOutputContent($output));
    }

    public function testColumnMaxWidthOfCellAfterColspan()
    {
        $table = new Table($output = $this->getOutputStream());
        $table
            ->setHeaders(['ISBN', 'Title', 'Author'])
            ->setRows([[new TableCell('Divine Comedy', ['colspan' => 2]), 'Dante Alighieri']])
            ->setColumnMaxWidth(2, 9)
        ;
        $table->render();

        $expected =
            <<<'TABLE'
                +---------+--------+-----------+
                | ISBN    | Title  | Author    |
                +---------+--------+-----------+
                | Divine Comedy    | Dante     |
                |                  | Alighieri |
                +------------------+-----------+

                TABLE;

        $this->assertSame($expected, $this->getOutputContent($output));
    }

    public function testColumnMaxWidthOfCellWithColspanAfterColspan()
    {
        $table = new Table($output = $this->getOutputStream());
        $table
            ->setHeaders(['ISBN', 'Title', 'Author', 'Year'])
            ->setRows([[new TableCell('Divine Comedy', ['colspan' => 2]), new TableCell('Dante Alighieri, 1265-1321', ['colspan' => 2])]])
            ->setColumnMaxWidth(2, 8)
        ;
        $table->render();

        $expected =
            <<<'TABLE'
                +---------+--------+----------+----------+
                | ISBN    | Title  | Author   | Year     |
                +---------+--------+----------+----------+
                | Divine Comedy    | Dante Alighieri,    |
                |                  | 1265-1321           |
                +------------------+---------------------+

                TABLE;

        $this->assertSame($expected, $this->getOutputContent($output));
    }

    public static function provideRenderVerticalTests(): \Traversable
    {
        $books = [
            ['99921-58-10-7', 'Divine Comedy', 'Dante Alighieri', '9.95'],
            ['9971-5-0210-0', 'A Tale of Two Cities', 'Charles Dickens', '139.25'],
        ];

        yield 'With header for all' => [
            <<<EOTXT
                +------------------------------+
                |   ISBN: 99921-58-10-7        |
                |  Title: Divine Comedy        |
                | Author: Dante Alighieri      |
                |  Price: 9.95                 |
                |------------------------------|
                |   ISBN: 9971-5-0210-0        |
                |  Title: A Tale of Two Cities |
                | Author: Charles Dickens      |
                |  Price: 139.25               |
                +------------------------------+

                EOTXT,
            ['ISBN', 'Title', 'Author', 'Price'],
            $books,
        ];

        yield 'With header for none' => [
            <<<EOTXT
                +----------------------+
                | 99921-58-10-7        |
                | Divine Comedy        |
                | Dante Alighieri      |
                | 9.95                 |
                |----------------------|
                | 9971-5-0210-0        |
                | A Tale of Two Cities |
                | Charles Dickens      |
                | 139.25               |
                +----------------------+

                EOTXT,
            [],
            $books,
        ];

        yield 'With multibyte characters in some headers (the "í" in "Títle") and cells (the "í" in "Dívíne")' => [
            <<<EOTXT
                +-------------------------+
                |   ISBN: 99921-58-10-7   |
                |  Títle: Dívíne Comedy   |
                | Author: Dante Alighieri |
                |  Price: 9.95            |
                +-------------------------+

                EOTXT,
            ['ISBN', 'Títle', 'Author', 'Price'],
            [
                [
                    '99921-58-10-7',
                    'Dívíne Comedy',
                    'Dante Alighieri',
                    '9.95',
                ],
            ],
        ];

        yield 'With header for some' => [
            <<<EOTXT
                +------------------------------+
                |   ISBN: 99921-58-10-7        |
                |  Title: Divine Comedy        |
                | Author: Dante Alighieri      |
                |       : 9.95                 |
                |------------------------------|
                |   ISBN: 9971-5-0210-0        |
                |  Title: A Tale of Two Cities |
                | Author: Charles Dickens      |
                |       : 139.25               |
                +------------------------------+

                EOTXT,
            ['ISBN', 'Title', 'Author'],
            $books,
        ];

        yield 'With row for some headers' => [
            <<<EOTXT
                +----------+
                | foo: one |
                | bar: two |
                | baz:     |
                |----------|
                | foo: 1   |
                | bar:     |
                | baz:     |
                +----------+

                EOTXT,
            ['foo', 'bar', 'baz'],
            [
                ['one', 'two'],
                ['1'],
            ],
        ];

        yield 'With TableSeparator' => [
            <<<EOTXT
                +-----------+
                | foo: one  |
                | bar: two  |
                | baz: tree |
                |-----------|
                | foo: 1    |
                | bar: 2    |
                | baz: 3    |
                +-----------+

                EOTXT,
            ['foo', 'bar', 'baz'],
            [
                ['one', 'two', 'tree'],
                new TableSeparator(),
                ['1', '2', '3'],
            ],
        ];

        yield 'With breaking line' => [
            <<<EOTXT
                +-------------------------+
                |   ISBN: 99921-58-10-7   |
                |  Title: Divine Comedy   |
                | Author: Dante Alighieri |
                |  Price: 9.95            |
                |-------------------------|
                |   ISBN: 9971-5-0210-0   |
                |  Title: A Tale          |
                |         of Two Cities   |
                | Author: Charles Dickens |
                |  Price: 139.25          |
                +-------------------------+

                EOTXT,
            ['ISBN', 'Title', 'Author', 'Price'],
            [
                ['99921-58-10-7', 'Divine Comedy', 'Dante Alighieri', '9.95'],
                ['9971-5-0210-0', "A Tale\nof Two Cities", 'Charles Dickens', '139.25'],
            ],
        ];

        yield 'With text tag' => [
            <<<EOTXT
                +------------------------------+
                |   ISBN: 99921-58-10-7        |
                |  Title: Divine Comedy        |
                | Author: Dante Alighieri      |
                |------------------------------|
                |   ISBN: 9971-5-0210-0        |
                |  Title: A Tale of Two Cities |
                | Author: Charles Dickens      |
                +------------------------------+

                EOTXT,
            ['ISBN', 'Title', 'Author'],
            [
                ['<info>99921-58-10-7</info>', '<error>Divine Comedy</error>', '<fg=blue;bg=white>Dante Alighieri</fg=blue;bg=white>'],
                ['9971-5-0210-0', 'A Tale of Two Cities', '<info>Charles Dickens</>'],
            ],
        ];

        yield 'With colspan' => [
            <<<EOTXT
                +---------------------------------------------------------------------------------------+
                |   ISBN: 99921-58-10-7                                                                 |
                |  Title: Divine Comedy                                                                 |
                | Author: Dante Alighieri                                                               |
                |---------------------------------------------------------------------------------------|
                | Cupiditate dicta atque porro, tempora exercitationem modi animi nulla nemo vel nihil! |
                |---------------------------------------------------------------------------------------|
                |   ISBN: 9971-5-0210-0                                                                 |
                |  Title: A Tale of Two Cities                                                          |
                | Author: Charles Dickens                                                               |
                +---------------------------------------------------------------------------------------+

                EOTXT,
            ['ISBN', 'Title', 'Author'],
            [
                ['99921-58-10-7', 'Divine Comedy', 'Dante Alighieri'],
                [new TableCell('Cupiditate dicta atque porro, tempora exercitationem modi animi nulla nemo vel nihil!', ['colspan' => 3])],
                ['9971-5-0210-0', 'A Tale of Two Cities', 'Charles Dickens'],
            ],
        ];

        yield 'With colspans but no header' => [
            <<<EOTXT
                +--------------------------------------------------------------------------------+
                | Lorem ipsum dolor sit amet, consectetur adipiscing elit, sed do eiusmod tempor |
                |--------------------------------------------------------------------------------|
                | Lorem ipsum dolor sit amet, consectetur adipiscing elit, sed do eiusmod tempor |
                |--------------------------------------------------------------------------------|
                | Lorem ipsum dolor sit amet, consectetur                                        |
                | hello world                                                                    |
                |--------------------------------------------------------------------------------|
                | hello world                                                                    |
                | Lorem ipsum dolor sit amet, consectetur adipiscing elit                        |
                |--------------------------------------------------------------------------------|
                | hello                                                                          |
                | world                                                                          |
                | Lorem ipsum dolor sit amet, consectetur                                        |
                |--------------------------------------------------------------------------------|
                | Symfony                                                                        |
                | Test                                                                           |
                | Lorem ipsum dolor sit amet, consectetur                                        |
                +--------------------------------------------------------------------------------+

                EOTXT,
            [],
            [
                [new TableCell('Lorem ipsum dolor sit amet, <fg=white;bg=green>consectetur</> adipiscing elit, <fg=white;bg=red>sed</> do <fg=white;bg=red>eiusmod</> tempor', ['colspan' => 3])],
                new TableSeparator(),
                [new TableCell('Lorem ipsum dolor sit amet, consectetur adipiscing elit, sed do eiusmod tempor', ['colspan' => 3])],
                new TableSeparator(),
                [new TableCell('Lorem ipsum <fg=white;bg=red>dolor</> sit amet, consectetur ', ['colspan' => 2]), 'hello world'],
                new TableSeparator(),
                ['hello <fg=white;bg=green>world</>', new TableCell('Lorem ipsum dolor sit amet, <fg=white;bg=green>consectetur</> adipiscing elit', ['colspan' => 2])],
                new TableSeparator(),
                ['hello ', new TableCell('world', ['colspan' => 1]), 'Lorem ipsum dolor sit amet, consectetur'],
                new TableSeparator(),
                ['Symfony ', new TableCell('Test', ['colspan' => 1]), 'Lorem <fg=white;bg=green>ipsum</> dolor sit amet, consectetur'],
            ],
        ];

        yield 'Borderless style' => [
            <<<EOTXT
                 ============================== 
                    ISBN: 99921-58-10-7         
                   Title: Divine Comedy         
                  Author: Dante Alighieri       
                   Price: 9.95                  
                 ============================== 
                    ISBN: 9971-5-0210-0         
                   Title: A Tale of Two Cities  
                  Author: Charles Dickens       
                   Price: 139.25                
                 ============================== 

                EOTXT,
            ['ISBN', 'Title', 'Author', 'Price'],
            $books,
            'borderless',
        ];

        yield 'Compact style' => [
            <<<EOTXT
                  ISBN: 99921-58-10-7        
                 Title: Divine Comedy        
                Author: Dante Alighieri      
                 Price: 9.95                 

                  ISBN: 9971-5-0210-0        
                 Title: A Tale of Two Cities 
                Author: Charles Dickens      
                 Price: 139.25               

                EOTXT,
            ['ISBN', 'Title', 'Author', 'Price'],
            $books,
            'compact',
        ];

        yield 'Markdown style' => [
            <<<EOTXT
                |                              |
                |------------------------------|
                |   ISBN: 99921-58-10-7        |
                |  Title: Divine Comedy        |
                | Author: Dante Alighieri      |
                |  Price: 9.95                 |
                |------------------------------|
                |   ISBN: 9971-5-0210-0        |
                |  Title: A Tale of Two Cities |
                | Author: Charles Dickens      |
                |  Price: 139.25               |

                EOTXT,
            ['ISBN', 'Title', 'Author', 'Price'],
            $books,
            'markdown',
        ];

        yield 'symfony-style-guide style' => [
            <<<EOTXT
                 ------------------------------ 
                    ISBN: 99921-58-10-7         
                   Title: Divine Comedy         
                  Author: Dante Alighieri       
                   Price: 9.95                  
                 ------------------------------ 
                    ISBN: 9971-5-0210-0         
                   Title: A Tale of Two Cities  
                  Author: Charles Dickens       
                   Price: 139.25                
                 ------------------------------ 

                EOTXT,
            ['ISBN', 'Title', 'Author', 'Price'],
            $books,
            'symfony-style-guide',
        ];

        yield 'box style' => [
            <<<EOTXT
                ┌──────────────────────────────┐
                │   ISBN: 99921-58-10-7        │
                │  Title: Divine Comedy        │
                │ Author: Dante Alighieri      │
                │  Price: 9.95                 │
                │──────────────────────────────│
                │   ISBN: 9971-5-0210-0        │
                │  Title: A Tale of Two Cities │
                │ Author: Charles Dickens      │
                │  Price: 139.25               │
                └──────────────────────────────┘

                EOTXT,
            ['ISBN', 'Title', 'Author', 'Price'],
            $books,
            'box',
        ];

        yield 'box-double style' => [
            <<<EOTXT
                ╔══════════════════════════════╗
                ║   ISBN: 99921-58-10-7        ║
                ║  Title: Divine Comedy        ║
                ║ Author: Dante Alighieri      ║
                ║  Price: 9.95                 ║
                ║──────────────────────────────║
                ║   ISBN: 9971-5-0210-0        ║
                ║  Title: A Tale of Two Cities ║
                ║ Author: Charles Dickens      ║
                ║  Price: 139.25               ║
                ╚══════════════════════════════╝

                EOTXT,
            ['ISBN', 'Title', 'Author', 'Price'],
            $books,
            'box-double',
        ];

        yield 'With titles' => [
            <<<EOTXT
                +----------- Books ------------+
                |   ISBN: 99921-58-10-7        |
                |  Title: Divine Comedy        |
                | Author: Dante Alighieri      |
                |  Price: 9.95                 |
                |------------------------------|
                |   ISBN: 9971-5-0210-0        |
                |  Title: A Tale of Two Cities |
                | Author: Charles Dickens      |
                |  Price: 139.25               |
                +---------- Page 1/2 ----------+

                EOTXT,
            ['ISBN', 'Title', 'Author', 'Price'],
            $books,
            'default',
            'Books',
            'Page 1/2',
        ];

        yield 'With a trailing backslash in a header' => [
            <<<EOTXT
                +-----------+
                | Name: foo |
                |  C:\\: bar |
                +-----------+

                EOTXT,
            ['Name', 'C:\\'],
            [['foo', 'bar']],
        ];

        yield 'With named header cells' => [
            <<<EOTXT
                +-----------------------------+
                |  ISBN: 99921-58-10-7        |
                | Title: Divine Comedy        |
                |-----------------------------|
                |  ISBN: 9971-5-0210-0        |
                | Title: A Tale of Two Cities |
                +-----------------------------+

                EOTXT,
            [['isbn' => 'ISBN', 'title' => 'Title']],
            [['99921-58-10-7', 'Divine Comedy'], ['9971-5-0210-0', 'A Tale of Two Cities']],
        ];
    }

    #[DataProvider('provideRenderVerticalTests')]
    public function testVerticalRender(string $expectedOutput, array $headers, array $rows, string $style = 'default', string $headerTitle = '', string $footerTitle = '')
    {
        $table = new Table($output = $this->getOutputStream());
        $table
            ->setHeaders($headers)
            ->setRows($rows)
            ->setVertical()
            ->setStyle($style);

        if ('' !== $headerTitle) {
            $table->setHeaderTitle($headerTitle);
        }
        if ('' !== $footerTitle) {
            $table->setFooterTitle($footerTitle);
        }

        $table->render();

        $this->assertEquals($expectedOutput, $this->getOutputContent($output));
    }

    #[DataProvider('provideCellStyles')]
    public function testCellStyles(string $expected, array $headers, array $rows, bool $decorated, string $layout = 'default', int $maxWidth = 0)
    {
        $table = new Table($output = $this->getOutputStream($decorated));
        $table
            ->setHeaders($headers)
            ->setRows($rows)
        ;

        if ('vertical' === $layout) {
            $table->setVertical();
        } elseif ('horizontal' === $layout) {
            $table->setHorizontal();
        }
        if ($maxWidth) {
            $table->setColumnMaxWidth(0, $maxWidth);
        }

        $table->render();

        $this->assertSame($expected, $this->getOutputContent($output));
    }

    public static function provideCellStyles(): iterable
    {
        yield 'decorated' => [
            <<<TABLE
                +-----+---+
                | \033[32mfoo\033[39m | x |
                | \033[32mbar\033[39m |   |
                +-----+---+

                TABLE,
            [],
            [["<info>foo\nbar</info>", 'x']],
            true,
        ];

        yield 'hyperlink with a backreference in its URL' => [
            <<<TABLE
                +---+---+
                | a | x |
                | b |   |
                +---+---+

                TABLE,
            [],
            [["<href=https://example.com/\\2024/\$1>a\nb</>", 'x']],
            false,
        ];

        yield 'closed on the next line' => [
            <<<TABLE
                +----+---+
                | mq | x |
                |    |   |
                | sj |   |
                +----+---+

                TABLE,
            [],
            [["<fg=red>mq\n</><comment>\nsj</comment>", 'x']],
            false,
        ];

        yield 'closed on the next line, decorated' => [
            <<<TABLE
                +----+---+
                | \033[31mmq\033[39m | x |
                |    |   |
                | \033[33msj\033[39m |   |
                +----+---+

                TABLE,
            [],
            [["<fg=red>mq\n</><comment>\nsj</comment>", 'x']],
            true,
        ];

        yield 'closing tag inside the text of a tag' => [
            <<<TABLE
                +-----------+---+
                | <fg=red>x | y |
                | z         | w |
                +-----------+---+

                TABLE,
            [],
            [['<fg=re</>d>x<fg=default;bg=default>', 'y'], ['z', 'w']],
            true,
        ];

        yield 'cell with a style spanning rows' => [
            <<<TABLE
                +-----+---+
                |  a  | x |
                | bcd | y |
                +-----+---+

                TABLE,
            [],
            [[new TableCell("<info><comment>a\nbcd</comment></info>", ['rowspan' => 2, 'style' => new TableCellStyle(['align' => 'center'])]), 'x'], ['y']],
            false,
        ];

        yield 'cell with a style spanning rows and default colors left open' => [
            <<<TABLE
                +----+
                | a  |
                | bc |
                | x  |
                +----+

                TABLE,
            [],
            [[new TableCell("a\n<fg=default;bg=default>bc", ['rowspan' => 2, 'style' => new TableCellStyle(['align' => 'left'])])], ['x']],
            false,
        ];

        yield 'cell with a style spanning rows and a hyperlink left open' => [
            <<<TABLE
                +----+
                | a  |
                | bc |
                | x  |
                +----+

                TABLE,
            [],
            [[new TableCell("a\n<href=https://example.com/a\\<b>bc", ['rowspan' => 2, 'style' => new TableCellStyle(['align' => 'left'])])], ['x']],
            false,
        ];

        yield 'unclosed' => [
            <<<TABLE
                +-----+---+
                | \033[32mfoo\033[39m | x |
                | \033[32mbar\033[39m |   |
                | y   | z |
                +-----+---+

                TABLE,
            [],
            [["<info>foo\nbar", 'x'], ['y', 'z']],
            true,
        ];

        yield 'unclosed on a single line' => [
            <<<TABLE
                +-----+---+
                | \033[32mfoo\033[39m | x |
                | y   | z |
                +-----+---+

                TABLE,
            [],
            [['<info>foo', 'x'], ['y', 'z']],
            true,
        ];

        yield 'unclosed with max width' => [
            <<<TABLE
                +-----+---+
                | \033[32mfoo\033[39m | x |
                | \033[32mbar\033[39m |   |
                | y   | z |
                +-----+---+

                TABLE,
            [],
            [['<info>foobar', 'x'], ['y', 'z']],
            true,
            'default',
            3,
        ];

        yield 'closing tag that closes nothing in its cell' => [
            <<<TABLE
                +-----+
                | \033[32mfoo\033[39m |
                | \033[32mbar\033[39m |
                | \033[33mx\033[39m   |
                |     |
                +-----+

                TABLE,
            [],
            [["<info>foo\nbar"], ['<comment>x'], ['</info>']],
            true,
        ];

        yield 'horizontal, unclosed header' => [
            <<<TABLE
                +---+---+---+
                |\033[32m \033[39m\033[32ma\033[39m\033[32m \033[39m| b | c |
                +---+---+---+

                TABLE,
            ['<info>a'],
            [['b'], ['c']],
            true,
            'horizontal',
        ];

        yield 'vertical, unclosed header' => [
            <<<TABLE
                +--------+
                | \033[32mfoo\033[39m: x |
                +--------+

                TABLE,
            ['<info>foo'],
            [['x']],
            true,
            'vertical',
        ];

        yield 'vertical, decorated' => [
            <<<TABLE
                +-----+
                | \033[32mfoo\033[39m |
                | \033[32mbar\033[39m |
                | x   |
                +-----+

                TABLE,
            [],
            [["<info>foo\nbar</info>", 'x']],
            true,
            'vertical',
        ];

        yield 'trailing backslash' => [
            <<<TABLE
                +----+
                | \033[32ma\033[39m\\ |
                | \033[32mb\033[39m  |
                +----+

                TABLE,
            [],
            [["<info>a\\\nb</info>"]],
            true,
        ];

        yield 'vertical, trailing backslash' => [
            <<<TABLE
                +----+
                | \033[32ma\033[39m\\ |
                | \033[32mb\033[39m  |
                +----+

                TABLE,
            [],
            [["<info>a\\\nb</info>"]],
            true,
            'vertical',
        ];

        yield 'vertical, multi-line header' => [
            <<<TABLE
                +--------+
                | \033[33mfoo\033[39m    |
                | \033[33mbar\033[39m: x |
                +--------+

                TABLE,
            ["foo\nbar"],
            [['x']],
            true,
            'vertical',
        ];

        yield 'vertical with max width' => [
            <<<TABLE
                +-------------------+
                |                   |
                | https://example.c |
                | om/doc            |
                |-------------------|
                | abcdefghijklmnopq |
                | rstuvwxyz         |
                | ab                |
                +-------------------+

                TABLE,
            [],
            [["<error>\nhttps://example.com/doc</error>"], ["abcdefghijklmnopqrstuvwxyz<info>\nab</info>"]],
            false,
            'vertical',
            17,
        ];

        yield 'header spanning rows, starting with an empty line' => [
            <<<TABLE
                +-------+---+
                |       | b |
                +-------+---+
                | Title |   |
                +-------+---+
                | x     | y |
                +-------+---+

                TABLE,
            [new TableCell("\nTitle", ['rowspan' => 2]), 'b'],
            [['x', 'y']],
            false,
        ];

        yield 'header spanning rows, with an empty line' => [
            <<<TABLE
                +---+---+
                | a | b |
                +---+---+
                |   |   |
                +---+---+
                | c |   |
                +---+---+
                | x | y |
                +---+---+

                TABLE,
            [new TableCell("a\n\nc", ['rowspan' => 2]), 'b'],
            [['x', 'y']],
            false,
        ];

        yield 'header spanning rows, decorated' => [
            <<<TABLE
                +---+---+
                |\033[32m a \033[39m|\033[32m b \033[39m|
                +---+---+
                |\033[32m c \033[39m|\033[32m   \033[39m|
                +---+---+
                | x | y |
                +---+---+

                TABLE,
            [new TableCell("a\nc", ['rowspan' => 2]), 'b'],
            [['x', 'y']],
            true,
        ];

        yield 'cell with a style and a tag spanning rows, decorated' => [
            <<<TABLE
                +---+---+
                |\033[39;44m \033[39;49m\033[32ma\033[39m\033[39;44m \033[39;49m| x |
                |\033[39;44m \033[39;49m\033[32mb\033[39m\033[39;44m \033[39;49m| y |
                +---+---+

                TABLE,
            [],
            [[new TableCell("<info>a\nb</info>", ['rowspan' => 2, 'style' => new TableCellStyle(['bg' => 'blue'])]), 'x'], ['y']],
            true,
        ];

        yield 'cell with a style and a tag on several lines, decorated' => [
            <<<TABLE
                +---+---+
                |\033[39;44m \033[39;49m\033[32ma\033[39m\033[39;44m \033[39;49m| x |
                |\033[39;44m \033[39;49m\033[32mb\033[39m\033[39;44m \033[39;49m|   |
                +---+---+

                TABLE,
            [],
            [[new TableCell("<info>a\nb</info>", ['style' => new TableCellStyle(['bg' => 'blue'])]), 'x']],
            true,
        ];

        yield 'escaped closing tag in a cell spanning rows' => [
            <<<TABLE
                +----------+---+
                | </info>a | x |
                | b        | y |
                +----------+---+

                TABLE,
            [],
            [[new TableCell("\\</info>a\nb", ['rowspan' => 2]), 'x'], ['y']],
            false,
        ];

        yield 'escaped tag in a cell spanning columns' => [
            <<<TABLE
                +-------------------+
                | <info>abcdefgh    |
                | x       | y       |
                +---------+---------+

                TABLE,
            [],
            [[new TableCell('\\<info>abcdefgh', ['colspan' => 2])], ['x', 'y']],
            true,
        ];

        yield 'escaped tag in a cell without options' => [
            <<<TABLE
                +-----------+---+
                | <info>abc | x |
                | y         | z |
                +-----------+---+

                TABLE,
            [],
            [[new TableCell('\\<info>abc'), 'x'], ['y', 'z']],
            false,
        ];

        yield 'escaped tag in a cell with a style' => [
            <<<TABLE
                +-----------+---+
                | <info>abc | x |
                | y         | z |
                +-----------+---+

                TABLE,
            [],
            [[new TableCell('\\<info>abc', ['style' => new TableCellStyle(['align' => 'right'])]), 'x'], ['y', 'z']],
            false,
        ];
    }

    public function testClosingTagDoesNotCloseStyleOfAnotherCell()
    {
        $table = new Table($this->getOutputStream());
        // the style of the second cell is open around its content
        $table->setRows([['<comment>a', new TableCell('</comment>b', ['style' => new TableCellStyle(['fg' => 'red'])])]]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Incorrectly nested style tag found.');

        $table->render();
    }

    public function testDefaultColorsOpenedInStyledCellSpanningRows()
    {
        $table = new Table($this->getOutputStream());
        $table->setRows([[new TableCell("<fg=default;bg=default>a\nb", ['rowspan' => 2, 'style' => new TableCellStyle(['bg' => 'blue'])]), 'x'], ['y']]);

        $this->expectNotToPerformAssertions();

        $table->render();
    }

    public function testStyleOpenedAfterLongRunsOfEscapedTagDelimitersIsClosed()
    {
        $table = new Table($output = $this->getOutputStream(true));
        $table->setRows([[OutputFormatter::escape(str_repeat('array<int> ', 10000)).'<info>foo', 'bar']]);
        $table->render();

        $this->assertStringContainsString("\033[32mfoo\033[39m | bar |\n", $this->getOutputContent($output));
    }

    public function testWithHyperlinkAndMaxWidth()
    {
        $table = new Table($output = $this->getOutputStream(true));
        $table
            ->setRows([
                ['<href=Lorem>Lorem ipsum dolor sit amet, consectetur adipiscing elit, sed do eiusmod tempor</>'],
            ])
        ;
        $table->setColumnMaxWidth(0, 20);
        $table->render();

        $expected =
            <<<TABLE
                +----------------------+
                | \033]8;;Lorem\033\\Lorem ipsum dolor\033]8;;\033\\    |
                | \033]8;;Lorem\033\\sit amet,\033]8;;\033\\            |
                | \033]8;;Lorem\033\\consectetur\033]8;;\033\\          |
                | \033]8;;Lorem\033\\adipiscing elit, sed\033]8;;\033\\ |
                | \033]8;;Lorem\033\\do eiusmod tempor\033]8;;\033\\    |
                +----------------------+

                TABLE;

        $this->assertSame($expected, $this->getOutputContent($output));
    }

    public function testWithHyperlinkAndEscapedLessThanAndMaxWidth()
    {
        $table = new Table($output = $this->getOutputStream(true));
        $table->setRows([['<href=Lorem>abcd\<x</>']]);
        $table->setColumnMaxWidth(0, 4);
        $table->render();

        $expected =
            <<<TABLE
                +------+
                | \033]8;;Lorem\033\\abcd\033]8;;\033\\ |
                | \033]8;;Lorem\033\\<x\033]8;;\033\\   |
                +------+

                TABLE;

        $this->assertSame($expected, $this->getOutputContent($output));
    }

    public function testGithubIssue52101HorizontalTrue()
    {
        $tableStyle = (new TableStyle())
            ->setHorizontalBorderChars('─')
            ->setVerticalBorderChars('│')
            ->setCrossingChars('┼', '┌', '┬', '┐', '┤', '┘', '┴', '└', '├')
        ;

        $table = (new Table($output = $this->getOutputStream()))
            ->setStyle($tableStyle)
            ->setHeaderTitle('Title')
            ->setHeaders(['Hello', 'World'])
            ->setRows([[1, 2], [3, 4]])
            ->setHorizontal(true)
        ;
        $table->render();

        $this->assertSame(<<<TABLE
            ┌──── Title ┬───┐
            │ Hello │ 1 │ 3 │
            │ World │ 2 │ 4 │
            └───────┴───┴───┘

            TABLE,
            $this->getOutputContent($output)
        );
    }

    public function testGithubIssue52101HorizontalFalse()
    {
        $tableStyle = (new TableStyle())
            ->setHorizontalBorderChars('─')
            ->setVerticalBorderChars('│')
            ->setCrossingChars('┼', '┌', '┬', '┐', '┤', '┘', '┴', '└', '├')
        ;

        $table = (new Table($output = $this->getOutputStream()))
            ->setStyle($tableStyle)
            ->setHeaderTitle('Title')
            ->setHeaders(['Hello', 'World'])
            ->setRows([[1, 2], [3, 4]])
            ->setHorizontal(false)
        ;
        $table->render();

        $this->assertSame(<<<TABLE
            ┌──── Title ────┐
            │ Hello │ World │
            ├───────┼───────┤
            │ 1     │ 2     │
            │ 3     │ 4     │
            └───────┴───────┘

            TABLE,
            $this->getOutputContent($output)
        );
    }

    public function testGithubIssue60038WidthOfCellWithEmoji()
    {
        $table = (new Table($output = $this->getOutputStream()))
            ->setHeaderTitle('Test Title')
            ->setHeaders(['Title', 'Author'])
            ->setRows([
                ['🎭 💫 ☯ Divine Comedy', 'Dante Alighieri'],
                // the snowflake in text style (e2 9d 84 ef b8 8e) has a variant selector
                ['❄︎❄︎❄︎ snowflake in text style ❄︎❄︎❄︎', ''],
                ['And a very long line to show difference in previous lines', ''],
            ])
        ;
        $table->render();

        $this->assertSame(<<<TABLE
            +-------------------------------- Test Title ---------------+-----------------+
            | Title                                                     | Author          |
            +-----------------------------------------------------------+-----------------+
            | 🎭 💫 ☯ Divine Comedy                                     | Dante Alighieri |
            | ❄︎❄︎❄︎ snowflake in text style ❄︎❄︎❄︎                           |                 |
            | And a very long line to show difference in previous lines |                 |
            +-----------------------------------------------------------+-----------------+

            TABLE,
            $this->getOutputContent($output)
        );
    }

    #[DataProvider('provideTableCellsWithGraphemes')]
    public function testWidthOfTableCellWithGraphemes(array $rows, string $expected)
    {
        $table = (new Table($output = $this->getOutputStream()))->setRows($rows);
        $table->render();

        $this->assertSame($expected, $this->getOutputContent($output));
    }

    public static function provideTableCellsWithGraphemes()
    {
        yield 'decomposed accents' => [
            [
                [new TableCell("re\u{301}sume\u{301}.pdf", ['rowspan' => 2]), 'a'],
                ['b'],
            ],
            <<<TABLE
                +------------+---+
                | re\u{301}sume\u{301}.pdf | a |
                |            | b |
                +------------+---+

                TABLE,
        ];

        yield 'wide characters in a cell that spans columns' => [
            [
                [new TableCell('日本語日本語日本語', ['colspan' => 3])],
                ['a', 'b', 'c'],
            ],
            <<<TABLE
                +--------------------------+
                | 日本語日本語日本語       |
                | a      | b      | c      |
                +--------+--------+--------+

                TABLE,
        ];
    }
}
