<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Console\Tests\Output;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Helper\QuestionHelper;
use Symfony\Component\Console\Input\StreamableInputInterface;
use Symfony\Component\Console\Output\ConsoleSectionOutput;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Output\StreamOutput;
use Symfony\Component\Console\Question\Question;

class ConsoleSectionOutputTest extends TestCase
{
    /** @var resource */
    private $stream;
    private string|false $colSize;

    protected function setUp(): void
    {
        $this->stream = fopen('php://memory', 'r+', false);
        $this->colSize = getenv('COLUMNS');
    }

    protected function tearDown(): void
    {
        unset($this->stream);
        putenv($this->colSize ? 'COLUMNS='.$this->colSize : 'COLUMNS');
    }

    public function testClearAll()
    {
        $sections = [];
        $output = new ConsoleSectionOutput($this->stream, $sections, OutputInterface::VERBOSITY_NORMAL, true, new OutputFormatter());

        $output->writeln('Foo'.\PHP_EOL.'Bar');
        $output->clear();

        rewind($output->getStream());
        $this->assertEquals('Foo'.\PHP_EOL.'Bar'.\PHP_EOL.\sprintf("\x1b[%dA", 2)."\x1b[0J", stream_get_contents($output->getStream()));
    }

    public function testEscapedTagsAreNotFormattedAgain()
    {
        $sections = [];
        $output = new ConsoleSectionOutput($this->stream, $sections, OutputInterface::VERBOSITY_NORMAL, true, new OutputFormatter(true));

        $output->writeln(OutputFormatter::escape('<fg=red>Foo'));
        $output->writeln(OutputFormatter::escape('Bar</info>'));
        $output->writeln('Baz');

        rewind($output->getStream());
        $this->assertSame('<fg=red>Foo'.\PHP_EOL.'Bar</info>'.\PHP_EOL.'Baz'.\PHP_EOL, stream_get_contents($output->getStream()));
    }

    public function testClearNumberOfLines()
    {
        $sections = [];
        $output = new ConsoleSectionOutput($this->stream, $sections, OutputInterface::VERBOSITY_NORMAL, true, new OutputFormatter());

        $output->writeln("Foo\nBar\nBaz\nFooBar");
        $output->clear(2);

        rewind($output->getStream());
        $this->assertEquals("Foo\nBar\nBaz\nFooBar".\PHP_EOL.\sprintf("\x1b[%dA", 2)."\x1b[0J", stream_get_contents($output->getStream()));
    }

    public function testMaxHeightAfterClearingMoreLinesThanTheSectionContains()
    {
        $sections = [];
        $output = new ConsoleSectionOutput($this->stream, $sections, OutputInterface::VERBOSITY_NORMAL, true, new OutputFormatter());

        $output->writeln('Hello');
        $output->clear(2);
        $output->setMaxHeight(2);
        $output->writeln('Line1');
        $output->writeln('Line2');
        $output->writeln('Line3');

        $expected = 'Hello'.\PHP_EOL."\x1b[2A\x1b[0J".'Line1'.\PHP_EOL.'Line2'.\PHP_EOL."\x1b[2A\x1b[0J".'Line2'.\PHP_EOL.'Line3'.\PHP_EOL;

        rewind($output->getStream());
        $this->assertSame($expected, stream_get_contents($output->getStream()));
    }

    public function testClearNumberOfLinesWithMaxHeightRedrawsHiddenLines()
    {
        $sections = [];
        $output = new ConsoleSectionOutput($this->stream, $sections, OutputInterface::VERBOSITY_NORMAL, true, new OutputFormatter());
        $output->setMaxHeight(2);

        $output->writeln('One');
        $output->writeln('Two');
        $output->writeln('Three');
        $output->clear(1);

        $expected = 'One'.\PHP_EOL.'Two'.\PHP_EOL."\x1b[2A\x1b[0J".'Two'.\PHP_EOL.'Three'.\PHP_EOL."\x1b[2A\x1b[0J".'One'.\PHP_EOL.'Two'.\PHP_EOL;

        rewind($output->getStream());
        $this->assertSame($expected, stream_get_contents($output->getStream()));
    }

    public function testClearLineAsWideAsTheTerminal()
    {
        putenv('COLUMNS=10');
        $sections = [];
        $output = new ConsoleSectionOutput($this->stream, $sections, OutputInterface::VERBOSITY_NORMAL, true, new OutputFormatter());

        $output->writeln('0123456789');
        $output->clear();

        rewind($output->getStream());
        $this->assertSame('0123456789'.\PHP_EOL."\x1b[1A\x1b[0J", stream_get_contents($output->getStream()));
    }

    public function testClearNumberOfLinesWiderThanTheTerminal()
    {
        putenv('COLUMNS=10');
        $sections = [];
        $output = new ConsoleSectionOutput($this->stream, $sections, OutputInterface::VERBOSITY_NORMAL, true, new OutputFormatter());

        $output->writeln('Foo');
        $output->writeln('0123456789abcde');
        $output->clear(1);
        $output->clear();

        rewind($output->getStream());
        $this->assertSame('Foo'.\PHP_EOL.'0123456789abcde'.\PHP_EOL."\x1b[2A\x1b[0J\x1b[1A\x1b[0J", stream_get_contents($output->getStream()));
    }

    public function testClearLineWithWideCharacters()
    {
        putenv('COLUMNS=5');
        $sections = [];
        $output = new ConsoleSectionOutput($this->stream, $sections, OutputInterface::VERBOSITY_NORMAL, true, new OutputFormatter());

        $output->writeln('Foo');
        $output->writeln('中中中中中');
        $output->clear(1);
        $output->clear();

        rewind($output->getStream());
        $this->assertSame('Foo'.\PHP_EOL.'中中中中中'.\PHP_EOL."\x1b[3A\x1b[0J\x1b[1A\x1b[0J", stream_get_contents($output->getStream()));
    }

    public function testClearLineWithEscapedTag()
    {
        putenv('COLUMNS=10');
        $sections = [];
        $output = new ConsoleSectionOutput($this->stream, $sections, OutputInterface::VERBOSITY_NORMAL, true, new OutputFormatter());

        $output->writeln(OutputFormatter::escape('<info>').'xxxxxxx');
        $output->clear();
        $output->writeln('Foo');

        rewind($output->getStream());
        $this->assertSame('<info>xxxxxxx'.\PHP_EOL."\x1b[2A\x1b[0J".'Foo'.\PHP_EOL, stream_get_contents($output->getStream()));
    }

    public function testClearLineWithTab()
    {
        putenv('COLUMNS=12');
        $sections = [];
        $output = new ConsoleSectionOutput($this->stream, $sections, OutputInterface::VERBOSITY_NORMAL, true, new OutputFormatter());

        $output->writeln('Foo');
        $output->writeln("abc\tdefg");
        $output->clear();

        rewind($output->getStream());
        $this->assertSame('Foo'.\PHP_EOL."abc\tdefg".\PHP_EOL."\x1b[2A\x1b[0J", stream_get_contents($output->getStream()));
    }

    public function testClearWithZeroColumns()
    {
        putenv('COLUMNS=0');
        $sections = [];
        $output = new ConsoleSectionOutput($this->stream, $sections, OutputInterface::VERBOSITY_NORMAL, true, new OutputFormatter());

        $output->writeln('Foo');
        $output->writeln('0123456789abcde');
        $output->clear();

        rewind($output->getStream());
        $this->assertSame('Foo'.\PHP_EOL.'0123456789abcde'.\PHP_EOL."\x1b[2A\x1b[0J", stream_get_contents($output->getStream()));
    }

    public function testClearNumberOfLinesWithMultipleSections()
    {
        $output = new StreamOutput($this->stream);
        $sections = [];
        $output1 = new ConsoleSectionOutput($output->getStream(), $sections, OutputInterface::VERBOSITY_NORMAL, true, new OutputFormatter());
        $output2 = new ConsoleSectionOutput($output->getStream(), $sections, OutputInterface::VERBOSITY_NORMAL, true, new OutputFormatter());

        $output2->writeln('Foo');
        $output2->writeln('Bar');
        $output2->clear(1);
        $output1->writeln('Baz');

        rewind($output->getStream());

        $this->assertEquals('Foo'.\PHP_EOL.'Bar'.\PHP_EOL."\x1b[1A\x1b[0J\e[1A\e[0J".'Baz'.\PHP_EOL.'Foo'.\PHP_EOL, stream_get_contents($output->getStream()));
    }

    public function testClearPreservingEmptyLines()
    {
        $output = new StreamOutput($this->stream);
        $sections = [];
        $output1 = new ConsoleSectionOutput($output->getStream(), $sections, OutputInterface::VERBOSITY_NORMAL, true, new OutputFormatter());
        $output2 = new ConsoleSectionOutput($output->getStream(), $sections, OutputInterface::VERBOSITY_NORMAL, true, new OutputFormatter());

        $output2->writeln(\PHP_EOL.'foo');
        $output2->clear(1);
        $output1->writeln('bar');

        rewind($output->getStream());

        $this->assertEquals(\PHP_EOL.'foo'.\PHP_EOL."\x1b[1A\x1b[0J\x1b[1A\x1b[0J".'bar'.\PHP_EOL.\PHP_EOL, stream_get_contents($output->getStream()));
    }

    public function testOverwrite()
    {
        $sections = [];
        $output = new ConsoleSectionOutput($this->stream, $sections, OutputInterface::VERBOSITY_NORMAL, true, new OutputFormatter());

        $output->writeln('Foo');
        $output->overwrite('Bar');

        rewind($output->getStream());
        $this->assertEquals('Foo'.\PHP_EOL."\x1b[1A\x1b[0JBar".\PHP_EOL, stream_get_contents($output->getStream()));
    }

    public function testMaxHeight()
    {
        $expected = '';
        $sections = [];
        $output = new ConsoleSectionOutput($this->stream, $sections, OutputInterface::VERBOSITY_NORMAL, true, new OutputFormatter());
        $output->setMaxHeight(3);

        // fill the section
        $output->writeln(['One', 'Two', 'Three']);
        $expected .= 'One'.\PHP_EOL.'Two'.\PHP_EOL.'Three'.\PHP_EOL;

        // cause overflow (redraw whole section, without first line)
        $output->writeln('Four');
        $expected .= "\x1b[3A\x1b[0J";
        $expected .= 'Two'.\PHP_EOL.'Three'.\PHP_EOL.'Four'.\PHP_EOL;

        // cause overflow with multiple new lines at once
        $output->writeln('Five'.\PHP_EOL.'Six');
        $expected .= "\x1b[3A\x1b[0J";
        $expected .= 'Four'.\PHP_EOL.'Five'.\PHP_EOL.'Six'.\PHP_EOL;

        // reset line height (redraw whole section, displaying all lines)
        $output->setMaxHeight(0);
        $expected .= "\x1b[3A\x1b[0J";
        $expected .= 'One'.\PHP_EOL.'Two'.\PHP_EOL.'Three'.\PHP_EOL.'Four'.\PHP_EOL.'Five'.\PHP_EOL.'Six'.\PHP_EOL;

        rewind($output->getStream());
        $this->assertEquals($expected, stream_get_contents($output->getStream()));
    }

    public function testMaxHeightMultipleSections()
    {
        $expected = '';
        $sections = [];

        $firstSection = new ConsoleSectionOutput($this->stream, $sections, OutputInterface::VERBOSITY_NORMAL, true, new OutputFormatter());
        $firstSection->setMaxHeight(3);

        $secondSection = new ConsoleSectionOutput($this->stream, $sections, OutputInterface::VERBOSITY_NORMAL, true, new OutputFormatter());
        $secondSection->setMaxHeight(3);

        // fill the first section
        $firstSection->writeln(['One', 'Two', 'Three']);
        $expected .= 'One'.\PHP_EOL.'Two'.\PHP_EOL.'Three'.\PHP_EOL;

        // fill the second section
        $secondSection->writeln(['One', 'Two', 'Three']);
        $expected .= 'One'.\PHP_EOL.'Two'.\PHP_EOL.'Three'.\PHP_EOL;

        // cause overflow of second section (redraw whole section, without first line)
        $secondSection->writeln('Four');
        $expected .= "\x1b[3A\x1b[0J";
        $expected .= 'Two'.\PHP_EOL.'Three'.\PHP_EOL.'Four'.\PHP_EOL;

        // cause overflow of first section (redraw whole section, without first line)
        $firstSection->writeln('Four'.\PHP_EOL.'Five'.\PHP_EOL.'Six');
        $expected .= "\x1b[6A\x1b[0J";
        $expected .= 'Four'.\PHP_EOL.'Five'.\PHP_EOL.'Six'.\PHP_EOL;
        $expected .= 'Two'.\PHP_EOL.'Three'.\PHP_EOL.'Four'.\PHP_EOL;

        rewind($this->stream);
        $this->assertEquals(escapeshellcmd($expected), escapeshellcmd(stream_get_contents($this->stream)));
    }

    public function testMaxHeightWithoutNewLine()
    {
        $expected = '';
        $sections = [];
        $output = new ConsoleSectionOutput($this->stream, $sections, OutputInterface::VERBOSITY_NORMAL, true, new OutputFormatter());
        $output->setMaxHeight(3);

        // fill the section
        $output->writeln(['One', 'Two']);
        $output->write('Three');
        $expected .= 'One'.\PHP_EOL.'Two'.\PHP_EOL.'Three'.\PHP_EOL;

        // append text to the last line
        $output->write(' and Four');
        $expected .= "\x1b[1A\x1b[0J".'Three and Four'.\PHP_EOL;

        rewind($output->getStream());
        $this->assertEquals($expected, stream_get_contents($output->getStream()));
    }

    public function testMaxHeightWithSeveralLinesInOneWrite()
    {
        $sections = [];
        $output = new ConsoleSectionOutput($this->stream, $sections, OutputInterface::VERBOSITY_NORMAL, true, new OutputFormatter());
        $output->setMaxHeight(3);

        $output->writeln('One');
        $output->writeln('Two'.\PHP_EOL.'Three'.\PHP_EOL.'Four'.\PHP_EOL.'Five');

        rewind($output->getStream());
        $this->assertSame('One'.\PHP_EOL."\x1b[1A\x1b[0J".'Three'.\PHP_EOL.'Four'.\PHP_EOL.'Five'.\PHP_EOL, stream_get_contents($output->getStream()));
    }

    public function testMaxHeightWithLinesWiderThanTheTerminal()
    {
        putenv('COLUMNS=10');
        $sections = [];
        $log = new ConsoleSectionOutput($this->stream, $sections, OutputInterface::VERBOSITY_NORMAL, true, new OutputFormatter());
        $log->setMaxHeight(3);
        $status = new ConsoleSectionOutput($this->stream, $sections, OutputInterface::VERBOSITY_NORMAL, true, new OutputFormatter());

        $log->writeln('0123456789a');
        $status->writeln('Status');
        $expected = '0123456789a'.\PHP_EOL.'Status'.\PHP_EOL;

        // both lines need 4 rows, only the last one is still visible
        $log->writeln('0123456789b');
        $expected .= "\x1b[3A\x1b[0J".'0123456789b'.\PHP_EOL.'Status'.\PHP_EOL;

        $log->writeln('Foo');
        $expected .= "\x1b[3A\x1b[0J".'0123456789b'.\PHP_EOL.'Foo'.\PHP_EOL.'Status'.\PHP_EOL;

        $status->overwrite('Done');
        $expected .= "\x1b[1A\x1b[0J".'Done'.\PHP_EOL;

        $log->overwrite('Bar');
        $expected .= "\x1b[4A\x1b[0J".'Bar'.\PHP_EOL.'Done'.\PHP_EOL;

        rewind($this->stream);
        $this->assertSame($expected, stream_get_contents($this->stream));
    }

    public function testMaxHeightWithALineHigherThanTheSection()
    {
        putenv('COLUMNS=10');
        $sections = [];
        $output = new ConsoleSectionOutput($this->stream, $sections, OutputInterface::VERBOSITY_NORMAL, true, new OutputFormatter());
        $output->setMaxHeight(1);

        $output->writeln('0123456789a');
        $output->writeln('Foo');

        rewind($output->getStream());
        $this->assertSame('0123456789a'.\PHP_EOL."\x1b[2A\x1b[0J".'Foo'.\PHP_EOL, stream_get_contents($output->getStream()));
    }

    public function testSetMaxHeightAfterWriteWithoutNewLine()
    {
        $sections = [];
        $output = new ConsoleSectionOutput($this->stream, $sections, OutputInterface::VERBOSITY_NORMAL, true, new OutputFormatter());

        $output->write('One');
        $output->setMaxHeight(2);
        $output->writeln('Two');

        rewind($output->getStream());
        $this->assertSame('One'.\PHP_EOL."\x1b[1A\x1b[0J".'One'.\PHP_EOL."\x1b[1A\x1b[0J".'OneTwo'.\PHP_EOL, stream_get_contents($output->getStream()));
    }

    public function testOverwriteFormatsMessage()
    {
        $sections = [];
        $output = new ConsoleSectionOutput($this->stream, $sections, OutputInterface::VERBOSITY_NORMAL, true, new OutputFormatter());

        $output->writeln('Foo');
        $output->overwrite('<info>Bar</>');

        rewind($output->getStream());
        $this->assertEquals('Foo'.\PHP_EOL."\x1b[1A\x1b[0J\x1b[32mBar\x1b[39m".\PHP_EOL, stream_get_contents($output->getStream()));
    }

    public function testOverwriteMultipleLines()
    {
        $sections = [];
        $output = new ConsoleSectionOutput($this->stream, $sections, OutputInterface::VERBOSITY_NORMAL, true, new OutputFormatter());

        $output->writeln('Foo'.\PHP_EOL.'Bar'.\PHP_EOL.'Baz');
        $output->overwrite('Bar');

        rewind($output->getStream());
        $this->assertEquals('Foo'.\PHP_EOL.'Bar'.\PHP_EOL.'Baz'.\PHP_EOL.\sprintf("\x1b[%dA", 3)."\x1b[0J".'Bar'.\PHP_EOL, stream_get_contents($output->getStream()));
    }

    public function testOverwriteWithMaxHeightOverflow()
    {
        $sections = [];
        $output = new ConsoleSectionOutput($this->stream, $sections, OutputInterface::VERBOSITY_NORMAL, true, new OutputFormatter());
        $output->setMaxHeight(2);

        $output->writeln(['One', 'Two']);
        // overwrite with more lines than the max height: only the last lines stay visible
        $output->overwrite('A'.\PHP_EOL.'B'.\PHP_EOL.'C');

        rewind($output->getStream());
        $this->assertEquals('One'.\PHP_EOL.'Two'.\PHP_EOL."\x1b[2A\x1b[0J".'B'.\PHP_EOL.'C'.\PHP_EOL, stream_get_contents($output->getStream()));
    }

    public function testAddingMultipleSections()
    {
        $sections = [];
        new ConsoleSectionOutput($this->stream, $sections, OutputInterface::VERBOSITY_NORMAL, true, new OutputFormatter());
        new ConsoleSectionOutput($this->stream, $sections, OutputInterface::VERBOSITY_NORMAL, true, new OutputFormatter());

        $this->assertCount(2, $sections);
    }

    public function testMultipleSectionsOutput()
    {
        $output = new StreamOutput($this->stream);
        $sections = [];
        $output1 = new ConsoleSectionOutput($output->getStream(), $sections, OutputInterface::VERBOSITY_NORMAL, true, new OutputFormatter());
        $output2 = new ConsoleSectionOutput($output->getStream(), $sections, OutputInterface::VERBOSITY_NORMAL, true, new OutputFormatter());

        $output1->writeln('Foo');
        $output2->writeln('Bar');

        $output1->overwrite('Baz');
        $output2->overwrite('Foobar');

        rewind($output->getStream());
        $this->assertEquals('Foo'.\PHP_EOL.'Bar'.\PHP_EOL."\x1b[2A\x1b[0JBaz".\PHP_EOL.'Bar'.\PHP_EOL."\x1b[1A\x1b[0JFoobar".\PHP_EOL, stream_get_contents($output->getStream()));
    }

    public function testMultipleSectionsOutputWithoutNewline()
    {
        $expected = '';
        $output = new StreamOutput($this->stream);
        $sections = [];
        $output1 = new ConsoleSectionOutput($this->stream, $sections, OutputInterface::VERBOSITY_NORMAL, true, new OutputFormatter());
        $output2 = new ConsoleSectionOutput($this->stream, $sections, OutputInterface::VERBOSITY_NORMAL, true, new OutputFormatter());

        $output1->write('Foo');
        $expected .= 'Foo'.\PHP_EOL;
        $output2->writeln('Bar');
        $expected .= 'Bar'.\PHP_EOL;

        $output1->writeln(' is not foo.');
        $expected .= "\x1b[2A\x1b[0JFoo is not foo.".\PHP_EOL.'Bar'.\PHP_EOL;

        $output2->write('Baz');
        $expected .= 'Baz'.\PHP_EOL;
        $output2->write('bar');
        $expected .= "\x1b[1A\x1b[0JBazbar".\PHP_EOL;
        $output2->writeln('');
        $expected .= "\x1b[1A\x1b[0JBazbar".\PHP_EOL;
        $output2->writeln('');
        $expected .= \PHP_EOL;
        $output2->writeln('Done.');
        $expected .= 'Done.'.\PHP_EOL;

        rewind($output->getStream());
        $this->assertSame($expected, stream_get_contents($output->getStream()));
    }

    public function testClearAfterOverwriteClearsCorrectNumberOfLines()
    {
        $expected = '';
        $sections = [];
        $output = new ConsoleSectionOutput($this->stream, $sections, OutputInterface::VERBOSITY_NORMAL, true, new OutputFormatter());

        $output->overwrite('foo');
        $expected .= 'foo'.\PHP_EOL;
        $output->clear();
        $expected .= "\x1b[1A\x1b[0J";

        rewind($output->getStream());
        $this->assertSame($expected, stream_get_contents($output->getStream()));
    }

    public function testClearSectionContainingQuestion()
    {
        $inputStream = fopen('php://memory', 'r+', false);
        fwrite($inputStream, "Batman & Robin\n");
        rewind($inputStream);

        $input = $this->createMock(StreamableInputInterface::class);
        $input->expects($this->once())->method('isInteractive')->willReturn(true);
        $input->expects($this->once())->method('getStream')->willReturn($inputStream);

        $sections = [];
        $output = new ConsoleSectionOutput($this->stream, $sections, OutputInterface::VERBOSITY_NORMAL, true, new OutputFormatter());

        (new QuestionHelper())->ask($input, $output, new Question('What\'s your favorite super hero?'));
        $output->clear();

        rewind($output->getStream());
        $this->assertSame('What\'s your favorite super hero?'.\PHP_EOL."\x1b[2A\x1b[0J", stream_get_contents($output->getStream()));
    }

    public function testWriteWithoutNewLine()
    {
        $sections = [];
        $output = new ConsoleSectionOutput($this->stream, $sections, OutputInterface::VERBOSITY_NORMAL, true, new OutputFormatter());

        $output->write('Foo'.\PHP_EOL);
        $output->write('Bar');

        rewind($output->getStream());
        $this->assertEquals(escapeshellcmd('Foo'.\PHP_EOL.'Bar'.\PHP_EOL), escapeshellcmd(stream_get_contents($output->getStream())));
    }

    public function testWriteWithoutNewLineContinuesLastLine()
    {
        $sections = [];
        $output = new ConsoleSectionOutput($this->stream, $sections, OutputInterface::VERBOSITY_NORMAL, true, new OutputFormatter());

        $output->writeln('Foo');
        $output->write('Bar');
        $output->write('Baz');
        $output->writeln('Qux');

        $this->assertSame('Foo'.\PHP_EOL.'BarBazQux'.\PHP_EOL, $output->getContent());
    }

    public function testWriteWithoutNewLineContinuesWrappedLine()
    {
        putenv('COLUMNS=10');
        $sections = [];
        $output = new ConsoleSectionOutput($this->stream, $sections, OutputInterface::VERBOSITY_NORMAL, true, new OutputFormatter());

        $output->write('012345678901234');
        $output->write('5');

        rewind($output->getStream());
        $this->assertSame('012345678901234'.\PHP_EOL."\x1b[2A\x1b[0J".'0123456789012345'.\PHP_EOL, stream_get_contents($output->getStream()));
    }

    public function testWriteEmptyString()
    {
        $sections = [];
        $output = new ConsoleSectionOutput($this->stream, $sections, OutputInterface::VERBOSITY_NORMAL, true, new OutputFormatter());

        $output->write('');
        $output->overwrite('One');

        rewind($output->getStream());
        $this->assertSame('One'.\PHP_EOL, stream_get_contents($output->getStream()));
    }

    public function testClearZeroOrNegativeLinesDoesNothing()
    {
        $sections = [];
        $output = new ConsoleSectionOutput($this->stream, $sections, OutputInterface::VERBOSITY_NORMAL, true, new OutputFormatter());

        $output->writeln('First');
        $output->writeln('Second');
        $output->clear(0);
        $output->clear(-2);

        $this->assertSame('First'.\PHP_EOL.'Second'.\PHP_EOL, $output->getContent());
        rewind($output->getStream());
        $this->assertSame('First'.\PHP_EOL.'Second'.\PHP_EOL, stream_get_contents($output->getStream()));
    }
}
