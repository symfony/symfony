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
use Symfony\Component\Console\Output\Output;
use Symfony\Component\Console\Output\StreamOutput;
use Symfony\Component\Process\Process;

class StreamOutputTest extends TestCase
{
    /** @var resource */
    protected $stream;

    protected function setUp(): void
    {
        $this->stream = fopen('php://memory', 'a', false);
    }

    protected function tearDown(): void
    {
        unset($this->stream);
    }

    public function testConstructor()
    {
        $output = new StreamOutput($this->stream, Output::VERBOSITY_QUIET, true);
        $this->assertEquals(Output::VERBOSITY_QUIET, $output->getVerbosity(), '__construct() takes the verbosity as its first argument');
        $this->assertTrue($output->isDecorated(), '__construct() takes the decorated flag as its second argument');
    }

    public function testStreamIsRequired()
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('The StreamOutput class needs a stream as its first argument.');
        new StreamOutput('foo');
    }

    public function testGetStream()
    {
        $output = new StreamOutput($this->stream);
        $this->assertEquals($this->stream, $output->getStream(), '->getStream() returns the current stream');
    }

    public function testDoWrite()
    {
        $output = new StreamOutput($this->stream);
        $output->writeln('foo');
        rewind($output->getStream());
        $this->assertEquals('foo'.\PHP_EOL, stream_get_contents($output->getStream()), '->doWrite() writes to the stream');
    }

    public function testDoWriteOnFailure()
    {
        $resource = fopen(__DIR__.'/../Fixtures/stream_output_file.txt', 'r', false);
        $output = new StreamOutput($resource);
        rewind($output->getStream());
        $this->assertEquals('', stream_get_contents($output->getStream()));
    }

    public function testRawOutputPreservesNewlinesInContent()
    {
        $process = new Process(['php', __DIR__.'/../Fixtures/binary_output.php']);
        $process->run();

        $this->assertSame("HELLO\nWORLD", $process->getOutput(), 'Raw output must not convert LF in binary content');
    }

    public function testDoWriteWritesTheWholeMessageToANonBlockingStream()
    {
        // More than a pipe buffer can contain, so the child has to wait for the reader
        $length = 1_000_000;

        $process = new Process([\PHP_BINARY, __DIR__.'/../Fixtures/stream_output_non_blocking.php', (string) $length]);
        $process->setTimeout(10);
        $process->run();

        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        $this->assertSame($length + 5, \strlen($process->getOutput()));
        $this->assertStringEndsWith('[end]', $process->getOutput());
    }

    public function testDoWriteGivesUpWhenNothingReadsTheStreamAnymore()
    {
        $process = proc_open([\PHP_BINARY, __DIR__.'/../Fixtures/stream_output_non_blocking.php', '1000000'], [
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

    public function testDoWriteGivesUpWhenTheStreamCannotBeWaitedFor()
    {
        ShortWriteStreamWrapper::$writes = [];
        stream_wrapper_register('console-short-write', ShortWriteStreamWrapper::class);

        try {
            (new StreamOutput(fopen('console-short-write://', 'w'), StreamOutput::VERBOSITY_NORMAL, false))->write('foo');
        } finally {
            stream_wrapper_unregister('console-short-write');
        }

        $this->assertSame(['foo'], ShortWriteStreamWrapper::$writes);
    }
}

class ShortWriteStreamWrapper
{
    public static array $writes = [];

    /** @var resource|null */
    public $context;

    public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
    {
        return true;
    }

    public function stream_write(string $data): int
    {
        if (10 < \count(self::$writes)) {
            throw new \LogicException('The write keeps retrying.');
        }

        self::$writes[] = $data;

        return 0;
    }
}
