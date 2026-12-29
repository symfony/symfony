<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Console\Tests\Style;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\ConsoleEvents;
use Symfony\Component\Console\Event\QuestionAnsweredEvent;
use Symfony\Component\Console\Exception\RuntimeException;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Helper\Helper;
use Symfony\Component\Console\Helper\TreeHelper;
use Symfony\Component\Console\Helper\TreeNode;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\Input;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\ConsoleSectionOutput;
use Symfony\Component\Console\Output\NullOutput;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Output\StreamOutput;
use Symfony\Component\Console\Question\ConfirmationQuestion;
use Symfony\Component\Console\Question\Question;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Validator\Constraints\NotBlank;

class SymfonyStyleTest extends TestCase
{
    protected Command $command;
    protected CommandTester $tester;
    private string|false $colSize;

    protected function setUp(): void
    {
        $this->colSize = getenv('COLUMNS');
        putenv('COLUMNS=121');
        $this->command = new Command('sfstyle');
        $this->tester = new CommandTester($this->command);
    }

    protected function tearDown(): void
    {
        putenv($this->colSize ? 'COLUMNS='.$this->colSize : 'COLUMNS');
    }

    #[DataProvider('inputCommandToOutputFilesProvider')]
    public function testOutputs($inputCommandFilepath, $outputFilepath)
    {
        $code = require $inputCommandFilepath;
        $this->command->setCode($code);
        $this->tester->execute([], ['interactive' => false, 'decorated' => false]);
        $this->assertStringEqualsFile($outputFilepath, $this->tester->getDisplay(true));
    }

    #[DataProvider('inputInteractiveCommandToOutputFilesProvider')]
    public function testInteractiveOutputs($inputCommandFilepath, $outputFilepath)
    {
        $code = require $inputCommandFilepath;
        $this->command->setCode($code);
        $this->tester->execute([], ['interactive' => true, 'decorated' => false]);
        $this->assertStringEqualsFile($outputFilepath, $this->tester->getDisplay(true));
    }

    public static function inputInteractiveCommandToOutputFilesProvider()
    {
        $baseDir = __DIR__.'/../Fixtures/Style/SymfonyStyle';

        return \array_map(null, glob($baseDir.'/command/interactive_command_*.php'), glob($baseDir.'/output/interactive_output_*.txt'));
    }

    public static function inputCommandToOutputFilesProvider()
    {
        $baseDir = __DIR__.'/../Fixtures/Style/SymfonyStyle';

        return \array_map(null, glob($baseDir.'/command/command_*.php'), glob($baseDir.'/output/output_*.txt'));
    }

    public function testOutputProgressIterate()
    {
        $code = require __DIR__.'/../Fixtures/Style/SymfonyStyle/progress/command_progress_iterate.php';

        if ('\\' === \DIRECTORY_SEPARATOR || 'Hyper' === getenv('TERM_PROGRAM')) {
            $outputFilepath = __DIR__.'/../Fixtures/Style/SymfonyStyle/progress/output_progress_iterate_no_shade.txt';
        } else {
            $outputFilepath = __DIR__.'/../Fixtures/Style/SymfonyStyle/progress/output_progress_iterate_shade.txt';
        }

        $this->command->setCode($code);
        $this->tester->execute([], ['interactive' => false, 'decorated' => false]);
        $this->assertStringEqualsFile($outputFilepath, $this->tester->getDisplay(true));
    }

    public function testProgressIterateWithCustomFormat()
    {
        $code = static function (InputInterface $input, OutputInterface $output): int {
            $io = new SymfonyStyle($input, $output);

            foreach ($io->progressIterate(range(1, 3), null, ' %current%/%max% [%bar%] %memory:6s%') as $step) {
                // noop
            }

            return Command::SUCCESS;
        };

        $this->command->setCode($code);
        $this->tester->execute([], ['interactive' => false, 'decorated' => false]);

        $this->assertMatchesRegularExpression('/\d+(\.\d+)? (GiB|MiB|KiB|B)/', $this->tester->getDisplay(true));
    }

    public function testProgressStartWithCustomFormat()
    {
        $code = static function (InputInterface $input, OutputInterface $output): int {
            $io = new SymfonyStyle($input, $output);
            $io->progressStart(3, ' %current%/%max% [%bar%] %memory:6s%');
            $io->progressAdvance(3);
            $io->progressFinish();

            return Command::SUCCESS;
        };

        $this->command->setCode($code);
        $this->tester->execute([], ['interactive' => false, 'decorated' => false]);

        $this->assertMatchesRegularExpression('/\d+(\.\d+)? (GiB|MiB|KiB|B)/', $this->tester->getDisplay(true));
    }

    public function testBlockWithWindowsLineEndings()
    {
        $code = static function (InputInterface $input, OutputInterface $output) {
            $io = new SymfonyStyle($input, $output);
            $io->block("First line.\r\nSecond line.", 'INFO', 'fg=white;bg=blue', ' ', true);

            return Command::SUCCESS;
        };

        $this->command->setCode($code);
        $this->tester->execute([], ['interactive' => false, 'decorated' => false]);

        $display = $this->tester->getDisplay(true);
        $this->assertStringNotContainsString("\r", $display);
        $this->assertStringContainsString('First line.', $display);
        $this->assertStringContainsString('Second line.', $display);
    }

    public function testStyledBlockUsesEchPaddingWhenDecorated()
    {
        $output = new StreamOutput(fopen('php://memory', 'w', false), decorated: true);
        $io = new SymfonyStyle(new ArrayInput([]), $output);
        $io->block('msg', null, 'fg=white;bg=blue', ' ', false);

        rewind($output->getStream());
        $display = stream_get_contents($output->getStream());

        $this->assertMatchesRegularExpression("/\e\[\d+X\e\[\d+C/", $display);
    }

    public function testStyledBlockKeepsSpacePaddingWhenNotDecorated()
    {
        $output = new StreamOutput(fopen('php://memory', 'w', false), decorated: false);
        $io = new SymfonyStyle(new ArrayInput([]), $output);
        $io->block('msg', null, 'fg=white;bg=blue', ' ', false);

        rewind($output->getStream());
        $display = stream_get_contents($output->getStream());

        $this->assertStringNotContainsString("\e[", $display);
    }

    public function testUnstyledBlockKeepsSpacePaddingEvenWhenDecorated()
    {
        $output = new StreamOutput(fopen('php://memory', 'w', false), decorated: true);
        $io = new SymfonyStyle(new ArrayInput([]), $output);
        $io->block('msg', null, null, ' ', false);

        rewind($output->getStream());
        $display = stream_get_contents($output->getStream());

        $this->assertStringNotContainsString("\e[", $display);
    }

    public function testOutlineBlockKeepsTheBackslashThatEndsAFullLine()
    {
        $this->command->setCode(static function (InputInterface $input, OutputInterface $output) {
            (new SymfonyStyle($input, $output))->outlineError(str_repeat('a', 114).'\b');

            return Command::SUCCESS;
        });

        $this->tester->execute([], ['interactive' => false, 'decorated' => true]);

        $lines = explode("\n", $this->tester->getDisplay(true));

        $this->assertSame("\e[31m │ \e[39m".str_repeat('a', 114)."\\\e[31m │\e[39m", $lines[3]);
    }

    public function testErrorWithMalformedUtf8()
    {
        $message = "Cannot read the log file at /var/log/app/deep/path.log: \xB3 check the file permissions, then retry the command and report the result";
        $this->command->setCode(static function (InputInterface $input, OutputInterface $output) use ($message) {
            (new SymfonyStyle($input, $output))->error($message);

            return Command::SUCCESS;
        });

        $this->tester->execute([], ['interactive' => false, 'decorated' => false]);

        $display = $this->tester->getDisplay(true);
        $lines = array_filter(explode("\n", $display), static fn (string $line): bool => '' !== trim($line));

        $this->assertStringContainsString("\u{FFFD}", $display);
        $this->assertSame(str_replace([' ', "\xB3"], ['', "\u{FFFD}"], $message), str_replace(' ', '', implode('', \array_map(static fn (string $line): string => substr($line, 9), $lines))));
        $this->assertGreaterThan(1, \count($lines), 'The message is wrapped over several lines.');
        $this->assertCount(1, array_unique(\array_map(Helper::width(...), $lines)), 'Every line of the block is padded to the same width.');
    }

    public function testBlockWithWideCharactersFitsInTheLineLength()
    {
        $this->command->setCode(static function (InputInterface $input, OutputInterface $output) {
            (new SymfonyStyle($input, $output))->error(str_repeat('日本語のエラーメッセージ', 30));

            return Command::SUCCESS;
        });

        $this->tester->execute([], ['interactive' => false, 'decorated' => false]);

        $lines = array_filter(explode("\n", $this->tester->getDisplay(true)), static fn (string $line): bool => '' !== trim($line));

        $this->assertGreaterThan(1, \count($lines), 'The message is wrapped over several lines.');
        $this->assertSame([120], array_values(array_unique(\array_map(Helper::width(...), $lines))), 'Every line of the block uses the line length.');
    }

    public function testListingIndentsTheLinesOfAnItem()
    {
        $output = new BufferedOutput();
        (new SymfonyStyle(new ArrayInput([]), $output))->listing(["first\n  nested\n\nsecond", 'third']);

        $this->assertSame(" * first\n     nested\n\n   second\n * third\n\n", str_replace(\PHP_EOL, "\n", $output->fetch()));
    }

    public function testListingKeepsTheItemsThatAreIndentedAlready()
    {
        $output = new BufferedOutput();
        (new SymfonyStyle(new ArrayInput([]), $output))->listing(["first\n     * nested\n", 'second']);

        $this->assertSame(" * first\n     * nested\n\n * second\n\n", str_replace(\PHP_EOL, "\n", $output->fetch()));
    }

    public function testErrorKeepsAnEscapedTagThatIsWrappedAsText()
    {
        // the escaped "<" falls right where the block wraps the message
        $message = str_repeat('a', 110).'<fg=red;x>y';
        $this->command->setCode(static function (InputInterface $input, OutputInterface $output) use ($message) {
            (new SymfonyStyle($input, $output))->error($message);

            return Command::SUCCESS;
        });

        $this->tester->execute([], ['interactive' => false, 'decorated' => false]);

        $lines = array_filter(explode("\n", $this->tester->getDisplay(true)), static fn (string $line): bool => '' !== trim($line));

        $this->assertSame($message, implode('', \array_map(static fn (string $line): string => trim(substr($line, 9)), $lines)));
    }

    #[DataProvider('provideChoiceDefaults')]
    public function testChoiceReturnsTheDefault(array $choices, mixed $default, bool $multiSelect, mixed $expected, string $prompt)
    {
        $answer = null;
        $this->command->setCode(static function (InputInterface $input, OutputInterface $output) use ($choices, $default, $multiSelect, &$answer): int {
            $answer = (new SymfonyStyle($input, $output))->choice('Pick', $choices, $default, $multiSelect);

            return Command::SUCCESS;
        });

        $this->tester->setInputs(['']);
        $this->tester->execute([], ['interactive' => true]);

        $this->assertSame($expected, $answer);
        $this->assertStringContainsString('Pick ['.$prompt.']:', $this->tester->getDisplay());

        $answer = null;
        $this->tester->execute([], ['interactive' => false]);

        $this->assertSame($expected, $answer);
    }

    public static function provideChoiceDefaults(): iterable
    {
        yield 'value that is not a key' => [['a', 'b'], 'b', false, 'b', 'b'];
        yield 'key' => [['a', 'b'], 1, false, 'b', 'b'];
        yield 'value whose key is another value' => [[1, 2, 4, 8], 2, false, 2, '2'];
        yield 'string value whose key is another value' => [['1', '2', '3'], '3', false, '3', '3'];
        yield 'value whose string key is another value' => [['a' => 'b', 'b' => 'a'], 'b', false, 'a', 'b'];
        yield 'multiselect value whose key is another value' => [['1', '2', '3'], '2', true, ['2'], '2'];
        yield 'multiselect number whose key is another value' => [[1, 2, 4, 8], '2', true, [2], '2'];
        yield 'multiselect values that are keys' => [['1', '2', '3'], '1,2', true, ['1', '2'], '1, 2'];
        yield 'multiselect value with a comma' => [['a, b', 'c'], 'a, b', true, ['a, b'], 'a, b'];
        yield 'duplicated value' => [['a', 'a', 'b'], 'a', false, 'a', 'a'];
        yield 'false for a zero whose key is a value' => [[0, 1], false, false, 0, '0'];
        yield 'float that truncates to another value' => [['1', '0.5', '1.5'], 1.5, false, '1.5', '1.5'];
    }

    public function testGetErrorStyle()
    {
        $input = $this->createStub(InputInterface::class);

        $errorOutput = $this->createMock(OutputInterface::class);
        $errorOutput
            ->method('getFormatter')
            ->willReturn(new OutputFormatter());
        $errorOutput
            ->expects($this->once())
            ->method('write');

        $output = $this->createMock(ConsoleOutputInterface::class);
        $output
            ->method('getFormatter')
            ->willReturn(new OutputFormatter());
        $output
            ->expects($this->once())
            ->method('getErrorOutput')
            ->willReturn($errorOutput);

        $io = new SymfonyStyle($input, $output);
        $io->getErrorStyle()->write('');
    }

    public function testGetErrorStyleKeepsTheEventDispatcher()
    {
        $dispatcher = new EventDispatcher();
        $answers = [];
        $dispatcher->addListener(ConsoleEvents::QUESTION_ANSWERED, static function (QuestionAnsweredEvent $event) use (&$answers) {
            $answers[] = $event->value;
        });

        $input = new ArrayInput([]);
        $stream = fopen('php://memory', 'r+');
        fwrite($stream, "foo\n");
        rewind($stream);
        $input->setStream($stream);

        $question = (new Question('Name?'))->setConstraints([new NotBlank()]);

        $io = new SymfonyStyle($input, new NullOutput(), $dispatcher);

        $this->assertSame('foo', $io->getErrorStyle()->askQuestion($question));
        $this->assertSame(['foo'], $answers);
    }

    public function testCreateTableWithConsoleOutput()
    {
        $input = $this->createStub(InputInterface::class);
        $output = $this->createMock(ConsoleOutputInterface::class);
        $output
            ->method('getFormatter')
            ->willReturn(new OutputFormatter());
        $output
            ->expects($this->once())
            ->method('section')
            ->willReturn($this->createStub(ConsoleSectionOutput::class));

        $style = new SymfonyStyle($input, $output);

        $style->createTable();
    }

    public function testCreateTableWithoutConsoleOutput()
    {
        $input = $this->createStub(InputInterface::class);
        $output = $this->createStub(OutputInterface::class);
        $output
            ->method('getFormatter')
            ->willReturn(new OutputFormatter());

        $style = new SymfonyStyle($input, $output);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Output should be an instance of "Symfony\Component\Console\Output\ConsoleSectionOutput"');

        $style->createTable()->appendRow(['row']);
    }

    public function testCreateTree()
    {
        $output = $this->createStub(OutputInterface::class);
        $output
            ->method('getFormatter')
            ->willReturn(new OutputFormatter());

        $style = new SymfonyStyle($this->createStub(InputInterface::class), $output);

        $tree = $style->createTree([]);
        $this->assertInstanceOf(TreeHelper::class, $tree);
    }

    public function testTreeWithExistingNode()
    {
        $input = $this->createStub(InputInterface::class);
        $output = new BufferedOutput();
        $style = new SymfonyStyle($input, $output);

        $style->tree(['A', 'B' => [new TreeNode('B1', ['B11', 'B12']), 'B2'], 'C'], 'root');

        $this->assertSame(<<<TREE
            root
            ├── A
            ├── B
            │   ├── B1
            │   │   ├── B11
            │   │   └── B12
            │   └── B2
            └── C
            TREE,
            self::normalizeLineBreaks(trim($output->fetch()))
        );
    }

    public function testCreateTreeWithArray()
    {
        $input = $this->createStub(InputInterface::class);
        $output = new BufferedOutput();
        $style = new SymfonyStyle($input, $output);

        $tree = $style->createTree(['A', 'B' => ['B1' => ['B11', 'B12'], 'B2'], 'C'], 'root');
        $tree->render();

        $this->assertSame($tree = <<<TREE
            root
            ├── A
            ├── B
            │   ├── B1
            │   │   ├── B11
            │   │   └── B12
            │   └── B2
            └── C
            TREE,
            self::normalizeLineBreaks(trim($output->fetch()))
        );
    }

    public function testCreateTreeWithIterable()
    {
        $input = $this->createStub(InputInterface::class);
        $output = new BufferedOutput();
        $style = new SymfonyStyle($input, $output);

        $tree = $style->createTree(new \ArrayIterator(['A', 'B' => ['B1' => ['B11', 'B12'], 'B2'], 'C']), 'root');
        $tree->render();

        $this->assertSame(<<<TREE
            root
            ├── A
            ├── B
            │   ├── B1
            │   │   ├── B11
            │   │   └── B12
            │   └── B2
            └── C
            TREE,
            self::normalizeLineBreaks(trim($output->fetch()))
        );
    }

    public function testCreateTreeWithConsoleOutput()
    {
        $input = $this->createStub(InputInterface::class);
        $output = $this->createMock(ConsoleOutputInterface::class);
        $output
            ->method('getFormatter')
            ->willReturn(new OutputFormatter());
        $output
            ->expects($this->once())
            ->method('section')
            ->willReturn($this->createStub(ConsoleSectionOutput::class));

        $style = new SymfonyStyle($input, $output);

        $style->createTree([]);
    }

    public function testGetErrorStyleUsesTheCurrentOutputIfNoErrorOutputIsAvailable()
    {
        $output = $this->createStub(OutputInterface::class);
        $output
            ->method('getFormatter')
            ->willReturn(new OutputFormatter());

        $style = new SymfonyStyle($this->createStub(InputInterface::class), $output);

        $this->assertInstanceOf(SymfonyStyle::class, $style->getErrorStyle());
    }

    public function testTextSpacingFollowsVerbosityChanges()
    {
        $output = new BufferedOutput();
        $style = new SymfonyStyle(new ArrayInput([]), $output);

        $style->setVerbosity(OutputInterface::VERBOSITY_DEBUG);
        $style->write('debug', false, OutputInterface::VERBOSITY_DEBUG);
        $style->text('first');
        $output->setVerbosity(OutputInterface::VERBOSITY_NORMAL);
        $style->write('hidden', false, OutputInterface::VERBOSITY_DEBUG);
        $style->text('second');

        $this->assertSame("debug\n first\n second\n", self::normalizeLineBreaks($output->fetch()));
    }

    public function testSectionSpacingAfterChangingQuietOutputToNormal()
    {
        $output = new BufferedOutput(OutputInterface::VERBOSITY_QUIET);
        $style = new SymfonyStyle(new ArrayInput([]), $output);

        $output->setVerbosity(OutputInterface::VERBOSITY_NORMAL);
        $style->newLine(2);
        $style->section('Next');

        $this->assertSame("\n\nNext\n----\n\n", self::normalizeLineBreaks($output->fetch()));
    }

    public function testTitleAndSectionUnderlineTheLongestLine()
    {
        $output = new BufferedOutput();
        $style = new SymfonyStyle(new ArrayInput([]), $output);

        $style->title("Long title\nend");
        $style->section("<info>ab</info>\nabcd");
        $style->section('Åland');

        $this->assertSame("\nLong title\nend\n==========\n\nab\nabcd\n----\n\nÅland\n-----\n\n", self::normalizeLineBreaks($output->fetch()));
    }

    public function testMemoryConsumption()
    {
        $io = new SymfonyStyle(new ArrayInput([]), new NullOutput());
        $str = 'teststr';
        $io->writeln($str, SymfonyStyle::VERBOSITY_QUIET);
        $io->writeln($str, SymfonyStyle::VERBOSITY_QUIET);
        $io->writeln($str, SymfonyStyle::VERBOSITY_QUIET);
        $start = memory_get_usage();
        for ($i = 0; $i < 100; ++$i) {
            $io->writeln($str, SymfonyStyle::VERBOSITY_QUIET);
        }

        $this->assertSame(0, memory_get_usage() - $start);
    }

    public function testBlockKeepsTheBackslashThatEndsAFullLine()
    {
        $this->command->setCode(static function (InputInterface $input, OutputInterface $output) {
            $io = new SymfonyStyle($input, $output);
            $io->error(str_repeat('a', 110).'\b');
            $io->writeln('after');

            return Command::SUCCESS;
        });

        $this->tester->execute([], ['interactive' => false, 'decorated' => true]);

        $lines = explode("\n", $this->tester->getDisplay(true));

        $this->assertSame("\e[37;41m [ERROR] ".str_repeat('a', 110)."\\\e[39;49m", $lines[2]);
        $this->assertSame('after', $lines[6]);
    }

    public function testAskPreservesUtf8Input()
    {
        $this->command->setCode(static function (InputInterface $input, OutputInterface $output): int {
            $io = new SymfonyStyle($input, $output);

            return 'نعم' === $io->ask('Continue?') ? Command::SUCCESS : Command::FAILURE;
        });

        $this->tester->setInputs(['نعم']);

        $codePage = \function_exists('sapi_windows_cp_get') ? sapi_windows_cp_get() : null;

        try {
            if (null !== $codePage) {
                sapi_windows_cp_set(65001);
            }

            $this->assertSame(Command::SUCCESS, $this->tester->execute([], ['interactive' => true]));
        } finally {
            if (null !== $codePage) {
                sapi_windows_cp_set($codePage);
            }
        }
    }

    #[DataProvider('localizedConfirmationProvider')]
    public function testLocalizedConfirmation(string $answer, bool $default, bool $expected)
    {
        $this->command->setCode(static function (InputInterface $input, OutputInterface $output) use ($default): int {
            $io = new SymfonyStyle($input, $output);

            return $io->askQuestion(new ConfirmationQuestion('Continuer ?', $default, null, 'oui', 'non')) ? Command::SUCCESS : Command::FAILURE;
        });

        $this->tester->setInputs([$answer]);
        $this->assertSame($expected ? Command::SUCCESS : Command::FAILURE, $this->tester->execute([], ['interactive' => true, 'decorated' => false]));
        $this->assertStringContainsString('Continuer ? (oui/non) ['.($default ? 'oui' : 'non').']:', $this->tester->getDisplay());
    }

    public static function localizedConfirmationProvider(): iterable
    {
        yield ['oui', false, true];
        yield ['y', false, true];
        yield ['yes', false, true];
        yield ['YES', false, true];
        yield ['non', true, false];
        yield ['no', true, false];
        yield ['', true, true];
        yield ['', false, false];
    }

    public function testAskAndClearExpectFullSectionCleared()
    {
        $answer = 'Answer';
        $inputStream = fopen('php://memory', 'r+');
        fwrite($inputStream, $answer.\PHP_EOL);
        rewind($inputStream);
        $input = $this->createStub(Input::class);
        $sections = [];
        $output = new ConsoleSectionOutput(fopen('php://memory', 'r+', false), $sections, StreamOutput::VERBOSITY_NORMAL, true, new OutputFormatter());
        $input
            ->method('isInteractive')
            ->willReturn(true);
        $input
            ->method('getStream')
            ->willReturn($inputStream);

        $style = new SymfonyStyle($input, $output);

        $style->writeln('start');
        $style->write('foo');
        $style->writeln(' and bar');
        $givenAnswer = $style->ask('Dummy question?');
        $style->write('foo2'.\PHP_EOL);
        $output->write('bar2');
        $output->clear();

        rewind($output->getStream());
        $this->assertEquals($answer, $givenAnswer);
        $this->assertEquals(escapeshellcmd(
            'start'.\PHP_EOL. // write start
            'foo'.\PHP_EOL. // write foo
            "\x1b[1A\x1b[0Jfoo and bar".\PHP_EOL. // complete line
            \PHP_EOL." \033[32mDummy question?\033[39m:".\PHP_EOL.' > '.\PHP_EOL. // question
            'foo2'.\PHP_EOL. // write foo2
            'bar2'.\PHP_EOL. // write bar
            "\033[8A\033[0J"), // clear 8 lines (7 output lines and one from the answer input return)
            escapeshellcmd(stream_get_contents($output->getStream()))
        );
    }

    public function testAskQuestionInSectionMatchesNonSectionOutput()
    {
        // asking a question inside a ConsoleSectionOutput must not leave an extra
        // blank line below the answer: the output must match a regular StreamOutput.
        $render = function (StreamOutput $output): string {
            $inputStream = fopen('php://memory', 'r+');
            fwrite($inputStream, 'Answer'.\PHP_EOL);
            rewind($inputStream);
            $input = $this->createStub(Input::class);
            $input->method('isInteractive')->willReturn(true);
            $input->method('getStream')->willReturn($inputStream);

            $style = new SymfonyStyle($input, $output);
            $style->writeln('before');
            $style->ask('Dummy question?');
            $style->writeln('after');

            rewind($output->getStream());

            return stream_get_contents($output->getStream());
        };

        $sections = [];
        $sectionOutput = $render(new ConsoleSectionOutput(fopen('php://memory', 'r+', false), $sections, StreamOutput::VERBOSITY_NORMAL, true, new OutputFormatter()));
        $streamOutput = $render(new StreamOutput(fopen('php://memory', 'r+', false), StreamOutput::VERBOSITY_NORMAL, true, new OutputFormatter()));

        $this->assertSame($streamOutput, $sectionOutput);
        $this->assertStringNotContainsString(' > '.\PHP_EOL.\PHP_EOL, $sectionOutput);
    }

    private static function normalizeLineBreaks($text)
    {
        return str_replace(\PHP_EOL, "\n", $text);
    }
}
