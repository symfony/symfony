<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Tui\Tests\Terminal;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Revolt\EventLoop;
use Symfony\Component\Tui\Terminal\Terminal;

class TerminalTest extends TestCase
{
    /** @var array<string, string|false> */
    private array $env = [];

    protected function setUp(): void
    {
        if ('\\' === \DIRECTORY_SEPARATOR) {
            $this->markTestSkipped('fireAndForget uses Unix shell syntax and is only invoked on macOS.');
        }

        foreach (['COLUMNS', 'LINES'] as $name) {
            $this->env[$name] = getenv($name);
            putenv($name);
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->env as $name => $value) {
            putenv(false === $value ? $name : $name.'='.$value);
        }
    }

    public function testFireAndForgetDoesNotBlock()
    {
        $terminal = new Terminal();
        $method = new \ReflectionMethod($terminal, 'fireAndForget');

        $start = microtime(true);
        $method->invoke($terminal, ['sleep', '10']);
        $elapsed = microtime(true) - $start;

        // Should return nearly instantly, not wait 10 seconds
        $this->assertLessThan(1.0, $elapsed);
    }

    public function testFireAndForgetProcessSurvivesCallerScope()
    {
        $marker = tempnam(sys_get_temp_dir(), 'faf_');
        unlink($marker);

        $terminal = new Terminal();
        $method = new \ReflectionMethod($terminal, 'fireAndForget');

        // Start a background command that creates a marker file after a short delay
        $method->invoke($terminal, ['sh', '-c', \sprintf('sleep 1 && touch %s', escapeshellarg($marker))]);

        // The process must still be running after fireAndForget returns
        $this->assertFileDoesNotExist($marker);

        // Wait for the background process to finish
        $deadline = microtime(true) + 5;
        while (!file_exists($marker) && microtime(true) < $deadline) {
            usleep(100_000);
        }

        $this->assertFileExists($marker);
        @unlink($marker);
    }

    /**
     * A pseudo-terminal whose window size was never set makes "stty size"
     * report "0 0". A zero size means the size is unknown, not that the
     * terminal is zero cells wide.
     */
    public function testZeroDimensionsFallBackToTheDefaultSize()
    {
        $terminal = new Terminal();
        $columns = new \ReflectionProperty($terminal, 'cachedColumns');
        $rows = new \ReflectionProperty($terminal, 'cachedRows');

        $columns->setValue($terminal, 0);
        $rows->setValue($terminal, 0);

        $this->assertSame(80, $terminal->getColumns());
        $this->assertSame(24, $terminal->getRows());

        // Only zero is special-cased: a reported size is returned as is
        $columns->setValue($terminal, 120);
        $rows->setValue($terminal, 40);

        $this->assertSame(120, $terminal->getColumns());
        $this->assertSame(40, $terminal->getRows());
    }

    public function testUsesTheSizeFromTheEnvironmentWhenSttyCannotTell()
    {
        $terminal = new Terminal();
        (new \ReflectionProperty($terminal, 'cachedColumns'))->setValue($terminal, 0);
        (new \ReflectionProperty($terminal, 'cachedRows'))->setValue($terminal, 0);

        putenv('COLUMNS=132');
        putenv('LINES=40');

        $this->assertSame(132, $terminal->getColumns());
        $this->assertSame(40, $terminal->getRows());

        foreach (['0', '-1', 'wide', ''] as $invalid) {
            putenv('COLUMNS='.$invalid);
            $this->assertSame(80, $terminal->getColumns(), $invalid);
        }
    }

    public function testStartForgetsTheSizeReadBefore()
    {
        $process = proc_open([\PHP_BINARY, \dirname(__DIR__).'/Fixtures/size_after_start.php'], [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['redirect', 1],
        ], $pipes, null, ['COLUMNS' => '50', 'LINES' => '30'] + getenv());
        fclose($pipes[0]);
        $output = stream_get_contents($pipes[1]);
        fclose($pipes[1]);

        $this->assertSame(0, proc_close($process), $output);
        $this->assertStringContainsString('[before 80x24]', $output);
        $this->assertStringContainsString('[after 50x30]', $output);
    }

    public function testAnEscapeSequenceThatNeverCompletesStopsHoldingInputBack()
    {
        [$terminal, $processInput, $received] = $this->startInputProcessing();

        // A legacy terminal sends Alt+] as ESC ], which opens an OSC sequence
        $processInput->invoke($terminal, "\x1b]");
        $processInput->invoke($terminal, "abc\x03");

        $this->assertSame([], $received->getArrayCopy());

        EventLoop::run();

        $this->assertSame(["\x1b]", 'a', 'b', 'c', "\x03"], $received->getArrayCopy());
    }

    public function testTheStartOfASplitSequenceIsDroppedWhenItsEndNeverComes()
    {
        [$terminal, $processInput, $received] = $this->startInputProcessing();

        $processInput->invoke($terminal, "\x1b[1;5");

        EventLoop::run();

        $processInput->invoke($terminal, '2a');

        $this->assertSame(['2', 'a'], $received->getArrayCopy());
    }

    public function testLeavesNoCallbackBehindWhenAPendingKeyStopsTheTerminal()
    {
        $process = proc_open([\PHP_BINARY, \dirname(__DIR__).'/Fixtures/stop_on_escape.php'], [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ], $pipes);

        $this->readUntil($pipes[1], "\x1b[?u");
        fwrite($pipes[0], "\x1b");
        $this->readUntil($pipes[1], "\x1b[?2004l");
        $output = stream_get_contents($pipes[1]);
        fclose($pipes[0]);
        fclose($pipes[1]);
        $errors = stream_get_contents($pipes[2]);
        fclose($pipes[2]);

        $this->assertSame(0, proc_close($process), $errors);
        $this->assertSame('[no callback left]', $output);
    }

    public function testAnEscapeSequenceSplitAcrossReadsIsNotTakenForTheEscapeKey()
    {
        [$terminal, $processInput, $received] = $this->startInputProcessing();

        $processInput->invoke($terminal, "\x1b");
        $processInput->invoke($terminal, '[A');

        $this->assertSame(["\x1b[A"], $received->getArrayCopy());
    }

    public function testALoneEscapeIsTheEscapeKeyOnceNothingFollows()
    {
        [$terminal, $processInput, $received] = $this->startInputProcessing();

        $processInput->invoke($terminal, "\x1b");

        $this->assertSame([], $received->getArrayCopy());

        EventLoop::run();

        $this->assertSame(["\x1b"], $received->getArrayCopy());
    }

    public function testALoneEscapeWaitsLongerOverSsh()
    {
        $terminal = new Terminal();
        $getEscapeTimeout = new \ReflectionMethod($terminal, 'getEscapeTimeout');
        $sshConnection = getenv('SSH_CONNECTION');
        $sshTty = getenv('SSH_TTY');

        try {
            putenv('SSH_CONNECTION');
            putenv('SSH_TTY');
            $this->assertSame(0.01, $getEscapeTimeout->invoke($terminal));

            putenv('SSH_CONNECTION=192.0.2.1 50000 192.0.2.2 22');
            $this->assertSame(0.1, $getEscapeTimeout->invoke($terminal));

            putenv('SSH_CONNECTION');
            putenv('SSH_TTY=/dev/ttys001');
            $this->assertSame(0.1, $getEscapeTimeout->invoke($terminal));
        } finally {
            putenv(false === $sshConnection ? 'SSH_CONNECTION' : 'SSH_CONNECTION='.$sshConnection);
            putenv(false === $sshTty ? 'SSH_TTY' : 'SSH_TTY='.$sshTty);
        }
    }

    public function testWritesTheWholeStringWhenStdoutIsNonBlocking()
    {
        // More than a pipe buffer holds, so the child has to wait for the reader
        $length = 1_000_000;

        $process = proc_open([\PHP_BINARY, \dirname(__DIR__).'/Fixtures/write_to_non_blocking_stdout.php', (string) $length], [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ], $pipes);
        fclose($pipes[0]);
        $output = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        $errors = stream_get_contents($pipes[2]);
        fclose($pipes[2]);

        $this->assertSame(0, proc_close($process), $errors);
        $this->assertSame($length + 5, \strlen($output));
        $this->assertStringEndsWith('[end]', $output);
    }

    /**
     * @param array<string, string> $env
     */
    #[DataProvider('provideColorModes')]
    public function testWritesTheColorsThatTheTerminalSupports(array $env, ?string $colorMode, string $expected)
    {
        $process = proc_open([\PHP_BINARY, \dirname(__DIR__).'/Fixtures/write_colors.php', ...(array) $colorMode], [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ], $pipes, null, $env + array_diff_key(getenv(), ['COLORTERM' => true, 'TERM' => true]));
        fclose($pipes[0]);
        $output = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        $errors = stream_get_contents($pipes[2]);
        fclose($pipes[2]);

        $this->assertSame(0, proc_close($process), $errors);
        $this->assertSame($expected, $output);
    }

    /**
     * @return iterable<string, array{array<string, string>, ?string, string}>
     */
    public static function provideColorModes(): iterable
    {
        yield 'true colors' => [['COLORTERM' => 'truecolor', 'TERM' => 'xterm-256color'], null, "\x1b[1;38;2;255;136;0mx\x1b[0m"];
        yield '256 colors' => [['TERM' => 'xterm-256color'], null, "\x1b[1;38;5;208mx\x1b[0m"];
        yield '16 colors' => [['TERM' => 'xterm'], null, "\x1b[1;33mx\x1b[0m"];
        yield 'forced' => [['TERM' => 'xterm'], 'Ansi24', "\x1b[1;38;2;255;136;0mx\x1b[0m"];
    }

    public function testStopsWatchingStdinOnceItReachedEof()
    {
        $process = proc_open([\PHP_BINARY, \dirname(__DIR__).'/Fixtures/stdin_at_eof.php'], [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ], $pipes);
        fclose($pipes[0]);
        $output = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        $errors = stream_get_contents($pipes[2]);
        fclose($pipes[2]);

        $this->assertSame(0, proc_close($process), $errors);
        $this->assertStringEndsWith('[stdin no longer watched]', $output);
    }

    public function testLeavesNoCallbackBehindOnceStoppedAfterStdinReachedEof()
    {
        $process = proc_open([\PHP_BINARY, \dirname(__DIR__).'/Fixtures/stop_after_stdin_eof.php'], [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ], $pipes);
        fclose($pipes[0]);
        $output = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        $errors = stream_get_contents($pipes[2]);
        fclose($pipes[2]);

        $this->assertSame(0, proc_close($process), $errors);
        $this->assertStringContainsString('[kept alive]', $output);
        $this->assertStringEndsWith('[no callback left]', $output);
    }

    public function testWriteGivesUpWhenNothingReadsStdoutAnymore()
    {
        $process = proc_open([\PHP_BINARY, \dirname(__DIR__).'/Fixtures/write_to_non_blocking_stdout.php', '1000000'], [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ], $pipes);
        fclose($pipes[0]);
        fclose($pipes[1]);

        $deadline = hrtime(true) + 10_000_000_000;
        while (($status = proc_get_status($process))['running'] && hrtime(true) < $deadline) {
            usleep(10_000);
        }
        if ($status['running']) {
            proc_terminate($process, 9);
        }
        $errors = stream_get_contents($pipes[2]);
        fclose($pipes[2]);
        proc_close($process);

        $this->assertFalse($status['running'], 'The write keeps retrying after the reader went away.');
        $this->assertSame(0, $status['exitcode'], $errors);
    }

    public function testDiscardsTheKeyReleasesStillOnTheirWayWhenStopping()
    {
        $process = proc_open([\PHP_BINARY, \dirname(__DIR__).'/Fixtures/stop_on_ctrl_c.php'], [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ], $pipes);

        $this->readUntil($pipes[1], "\x1b[?u");
        fwrite($pipes[0], "\x1b[?0u");
        $this->readUntil($pipes[1], "\x1b[>7u");
        fwrite($pipes[0], "\x1b[99;5u");

        // The key was released before the terminal got the sequence that disables the protocol
        $this->readUntil($pipes[1], "\x1b[<u\x1b[?u");
        fwrite($pipes[0], "\x1b[99;5:3u");
        usleep(50_000);
        // The reply can be split across reads
        fwrite($pipes[0], "\x1b[?");
        usleep(50_000);
        fwrite($pipes[0], '0ufor the shell');
        fclose($pipes[0]);

        $this->readUntil($pipes[1], '[stopped]');
        $output = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        $errors = stream_get_contents($pipes[2]);
        fclose($pipes[2]);

        $this->assertSame(0, proc_close($process), $errors);
        $this->assertSame('for the shell', $output);
    }

    #[DataProvider('provideTerminalsThatDoNotReply')]
    public function testStopsWithoutAReplyOfTheTerminal(bool $closed)
    {
        $process = proc_open([\PHP_BINARY, \dirname(__DIR__).'/Fixtures/stop_on_ctrl_c.php'], [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ], $pipes);

        $this->readUntil($pipes[1], "\x1b[?u");
        fwrite($pipes[0], "\x1b[?0u");
        $this->readUntil($pipes[1], "\x1b[>7u");
        fwrite($pipes[0], "\x1b[99;5u");
        $this->readUntil($pipes[1], "\x1b[<u\x1b[?u");

        if ($closed) {
            fclose($pipes[0]);
            $this->readUntil($pipes[1], '[stopped]');
        } else {
            $this->readUntil($pipes[1], '[stopped]');
            fclose($pipes[0]);
        }

        fclose($pipes[1]);
        $errors = stream_get_contents($pipes[2]);
        fclose($pipes[2]);

        $this->assertSame(0, proc_close($process), $errors);
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function provideTerminalsThatDoNotReply(): iterable
    {
        yield 'closed' => [true];
        yield 'silent' => [false];
    }

    /**
     * @param string[] $steps
     */
    #[DataProvider('provideTitles')]
    public function testRestoresTheTitleWhenStopping(array $steps, string $expected)
    {
        $process = proc_open([\PHP_BINARY, \dirname(__DIR__).'/Fixtures/terminal_title.php', ...$steps], [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ], $pipes);
        fclose($pipes[0]);
        $output = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        $errors = stream_get_contents($pipes[2]);
        fclose($pipes[2]);

        $this->assertSame(0, proc_close($process), $errors);
        $output = strtr($output, ["\x1b[?2004h\x1b[?u" => '<start>', "\x1b[?2004h" => '<start>', "\x1b[?u" => '', "\x1b[?2004l" => '<stop>', "\x1b[22;0t" => '<save>', "\x1b[23;0t" => '<restore>', "\x1b]0;" => '', "\x07" => '']);
        $this->assertSame($expected, $output);
    }

    /**
     * @return iterable<string, array{string[], string}>
     */
    public static function provideTitles(): iterable
    {
        yield 'no title' => [['start', 'stop'], '<start><stop>'];
        yield 'several titles' => [['start', 'A', 'B', 'stop'], '<start><save>AB<stop><restore>'];
        yield 'stopped twice' => [['start', 'A', 'stop', 'stop'], '<start><save>A<stop><restore>'];
        yield 'set before the start' => [['A', 'start', 'stop'], '<save>A<start><stop><restore>'];
        yield 'started again' => [['start', 'A', 'stop', 'start', 'stop'], '<start><save>A<stop><restore><start><save>A<stop><restore>'];
        yield 'set after the stop' => [['start', 'A', 'stop', 'B'], '<start><save>A<stop><restore><save>B'];
    }

    /**
     * @param resource $stream
     */
    private function readUntil($stream, string $end): void
    {
        $output = '';
        $deadline = hrtime(true) + 10_000_000_000;

        while (!str_ends_with($output, $end)) {
            $read = [$stream];
            $write = $except = null;
            if (hrtime(true) > $deadline || !stream_select($read, $write, $except, 10) || false === ($char = fgetc($stream))) {
                $this->fail(\sprintf('Expected "%s", got "%s".', addcslashes($end, "\x1b"), addcslashes($output, "\x1b")));
            }
            $output .= $char;
        }
    }

    /**
     * @return array{Terminal, \ReflectionMethod, \ArrayObject<int, string>}
     */
    private function startInputProcessing(): array
    {
        $terminal = new Terminal();
        $received = new \ArrayObject();
        (new \ReflectionProperty($terminal, 'onInput'))->setValue($terminal, static function (string $data) use ($received) { $received[] = $data; });
        (new \ReflectionProperty($terminal, 'started'))->setValue($terminal, true);
        (new \ReflectionMethod($terminal, 'setupStdinBuffer'))->invoke($terminal);

        return [$terminal, new \ReflectionMethod($terminal, 'processInput'), $received];
    }
}
