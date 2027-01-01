<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Process\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Exception\InvalidArgumentException;
use Symfony\Component\Process\Exception\LogicException;
use Symfony\Component\Process\Exception\ProcessFailedException;
use Symfony\Component\Process\Exception\ProcessSignaledException;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Exception\RuntimeException;
use Symfony\Component\Process\InputStream;
use Symfony\Component\Process\PhpExecutableFinder;
use Symfony\Component\Process\Pipes\PipesInterface;
use Symfony\Component\Process\Process;

/**
 * @author Robert Schönthal <seroscho@googlemail.com>
 */
class ProcessTest extends TestCase
{
    private static string $phpBin;
    private static ?Process $process = null;
    private static bool $sigchild;

    public static function setUpBeforeClass(): void
    {
        $phpBin = new PhpExecutableFinder();
        self::$phpBin = getenv('SYMFONY_PROCESS_PHP_TEST_BINARY') ?: ('phpdbg' === \PHP_SAPI ? 'php' : $phpBin->find());

        ob_start();
        phpinfo(\INFO_GENERAL);
        self::$sigchild = str_contains(ob_get_clean(), '--enable-sigchild');
    }

    protected function tearDown(): void
    {
        if (self::$process) {
            self::$process->stop(0);
            self::$process = null;
        }
    }

    public function testInvalidCwd()
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/The provided cwd ".*" does not exist\./');
        try {
            // Check that it works fine if the CWD exists
            $cmd = new Process(['echo', 'test'], __DIR__);
            $cmd->run();
        } catch (\Exception $e) {
            $this->fail($e);
        }

        $cmd = new Process(['echo', 'test'], __DIR__.'/notfound/');
        $cmd->run();
    }

    #[DataProvider('invalidProcessProvider')]
    public function testInvalidCommand(Process $process)
    {
        // An invalid command should not fail during start
        $this->assertSame('\\' === \DIRECTORY_SEPARATOR ? 1 : 127, $process->run());
    }

    public static function invalidProcessProvider(): array
    {
        return [
            [new Process(['invalid'])],
            [Process::fromShellCommandline('invalid')],
        ];
    }

    #[Group('transient-on-windows')]
    public function testThatProcessDoesNotThrowWarningDuringRun()
    {
        @trigger_error('Test Error', \E_USER_NOTICE);
        $process = $this->getProcessForCode('sleep(3)');
        $process->run();
        $actualError = error_get_last();
        $this->assertEquals('Test Error', $actualError['message']);
        $this->assertEquals(\E_USER_NOTICE, $actualError['type']);
    }

    public function testPipesWithHighFileDescriptors()
    {
        if ('\\' === \DIRECTORY_SEPARATOR) {
            $this->markTestSkipped('This test requires Unix pipes.');
        }

        $files = [];
        for ($i = 0; $i < 1100; ++$i) {
            if (false === $file = @fopen('/dev/null', 'r')) {
                unset($files);
                $this->markTestSkipped('The open file limit is too low to allocate high file descriptors.');
            }
            $files[] = $file;
        }

        // Leave room for proc_open() to create the pipes above the select limit.
        array_splice($files, 1024);

        $input = str_repeat('hello', 30000);
        $process = new Process([self::$phpBin, '-r', 'stream_copy_to_stream(STDIN, STDOUT); fwrite(STDERR, str_repeat("e", 131072));'], null, null, $input, 3);

        $this->assertSame(0, $process->run());
        $this->assertSame($input, $process->getOutput());
        $this->assertSame(str_repeat('e', 131072), $process->getErrorOutput());
    }

    public function testNegativeTimeoutFromConstructor()
    {
        $this->expectException(InvalidArgumentException::class);
        $this->getProcess('', null, null, null, -1);
    }

    public function testNegativeTimeoutFromSetter()
    {
        $this->expectException(InvalidArgumentException::class);
        $p = $this->getProcess('');
        $p->setTimeout(-1);
    }

    public function testFloatAndNullTimeout()
    {
        $p = $this->getProcess('');

        $p->setTimeout(10);
        $this->assertSame(10.0, $p->getTimeout());

        $p->setTimeout(null);
        $this->assertNull($p->getTimeout());

        $p->setTimeout(0.0);
        $this->assertNull($p->getTimeout());
    }

    #[RequiresPhpExtension('pcntl')]
    public function testStopWithTimeoutIsActuallyWorking()
    {
        $p = $this->getProcess([self::$phpBin, __DIR__.'/NonStopableProcess.php', 30]);
        $p->start();

        while ($p->isRunning() && !str_contains($p->getOutput(), 'received')) {
            usleep(1000);
        }

        if (!$p->isRunning()) {
            throw new \LogicException('Process is not running: '.$p->getErrorOutput());
        }

        $start = microtime(true);
        $p->stop(0.1);

        $p->wait();

        $this->assertLessThan(15, microtime(true) - $start);
    }

    public function testWaitUntilSpecificOutput()
    {
        $p = $this->getProcess([self::$phpBin, __DIR__.'/KillableProcessWithOutput.php']);
        $p->start();

        $start = microtime(true);

        $completeOutput = '';
        $result = $p->waitUntil(static function ($type, $output) use (&$completeOutput) {
            return str_contains($completeOutput .= $output, 'One more');
        });
        $this->assertTrue($result);
        $this->assertLessThan(20, microtime(true) - $start);
        $this->assertStringStartsWith("First iteration output\nSecond iteration output\nOne more", $completeOutput);
        $p->stop();
    }

    public function testWaitUntilCanReturnFalse()
    {
        $p = $this->getProcess('echo foo');
        $p->start();
        $this->assertFalse($p->waitUntil(static fn () => false));
    }

    public function testWaitWithCallbackDoesNotRestartIterationAfterTermination()
    {
        $p = $this->getProcessForCode('exit(0);');
        $p->run();

        $this->assertSame(0, $p->wait(static function () {}));

        $iterations = 0;
        foreach ($p->getIterator(Process::ITER_NON_BLOCKING) as $chunk) {
            $this->assertLessThan(10, ++$iterations, 'The iterator should end once the process is terminated.');
        }
    }

    public function testWaitCallbackReceivesPendingOutput()
    {
        $marker = tempnam(sys_get_temp_dir(), 'sf_process_');
        $p = $this->getProcessForCode('while (file_exists(getenv("MARKER"))) { clearstatcache(); usleep(1000); } echo "ready"; touch(getenv("MARKER"));', null, ['MARKER' => $marker]);
        $p->start();
        unlink($marker);

        $limit = microtime(true) + 30;
        while (!is_file($marker) && microtime(true) < $limit) {
            usleep(10000);
        }
        $this->assertFileExists($marker);

        $output = '';
        $p->wait(static function (string $type, string $data) use (&$output) {
            $output .= $data;
        });
        unlink($marker);

        $this->assertSame('ready', $output);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testCallbackReceivesOutputReadByStartOnce(bool $startWithCallback)
    {
        $marker = tempnam(sys_get_temp_dir(), 'sf_process_');
        unlink($marker);

        // start() launches the process, iterates over the input, then reads the output: have some output written in between
        $input = (static function () use ($marker) {
            yield '';

            $limit = microtime(true) + 30;
            while (!is_file($marker) && microtime(true) < $limit) {
                usleep(10000);
            }
        })();

        $output = '';
        $callback = static function (string $type, string $data) use (&$output) {
            $output .= $data;
        };

        $p = $this->getProcessForCode('echo "ready"; touch(getenv("MARKER"));', null, ['MARKER' => $marker], $input);
        $p->start($startWithCallback ? $callback : null);
        $this->assertFileExists($marker);
        $p->wait($callback);
        unlink($marker);

        $this->assertSame('ready', $output);
    }

    public function testWaitUntilSeesOutputWrittenBeforeItIsCalled()
    {
        $marker = tempnam(sys_get_temp_dir(), 'sf_process_');
        unlink($marker);

        $p = $this->getProcessForCode('echo "ready"; touch(getenv("MARKER")); sleep(1);', null, ['MARKER' => $marker]);
        $p->start();

        $limit = microtime(true) + 30;
        while (!is_file($marker) && microtime(true) < $limit) {
            usleep(10000);
        }
        $this->assertFileExists($marker);

        $this->assertTrue($p->waitUntil(static fn (string $type, string $output): bool => str_contains($output, 'ready')));

        $p->stop();
        // touch() creates the file before setting its times, so removing the file in between can fail
        unlink($marker);
    }

    public function testWaitUntilSeesOutputReadByStart()
    {
        $marker = tempnam(sys_get_temp_dir(), 'sf_process_');
        unlink($marker);

        // start() launches the process, iterates over the input, then reads the output: have some output written in between
        $input = (static function () use ($marker) {
            yield '';

            $limit = microtime(true) + 30;
            while (!is_file($marker) && microtime(true) < $limit) {
                usleep(10000);
            }
        })();

        $p = $this->getProcessForCode('echo "ready"; touch(getenv("MARKER")); sleep(1);', null, ['MARKER' => $marker], $input);
        $startOutput = '';
        $p->start(static function (string $type, string $output) use (&$startOutput): void {
            $startOutput .= $output;
        });
        $this->assertFileExists($marker);
        $this->assertSame('ready', $startOutput);

        $waitUntilOutput = '';
        $this->assertTrue($p->waitUntil(static function (string $type, string $output) use (&$waitUntilOutput): bool {
            return str_contains($waitUntilOutput .= $output, 'ready');
        }));
        $this->assertSame('ready', $waitUntilOutput);
        $this->assertSame('ready', $startOutput);
        $this->assertSame('ready', $p->getOutput());

        $p->stop();
        // touch() creates the file before setting its times, so removing the file in between can fail
        unlink($marker);
    }

    public function testWaitUntilAfterWaitDoesNotSeeOutputReadByStart()
    {
        $marker = tempnam(sys_get_temp_dir(), 'sf_process_');
        unlink($marker);

        $input = (static function () use ($marker) {
            yield '';

            $limit = microtime(true) + 30;
            while (!is_file($marker) && microtime(true) < $limit) {
                usleep(10000);
            }
        })();

        $p = $this->getProcessForCode('echo "ready"; touch(getenv("MARKER"));', null, ['MARKER' => $marker], $input);
        $p->start();
        $p->wait();

        $this->assertSame('ready', $p->getOutput());
        $this->assertFalse($p->waitUntil(static fn (): bool => true));

        unlink($marker);
    }

    public function testStartCallbackSeesOutputReadByWaitUntil()
    {
        $p = $this->getProcessForCode('echo "a"; usleep(300000); echo "b"; usleep(300000); echo "c"; usleep(300000);');

        $startOutput = '';
        $p->start(static function (string $type, string $output) use (&$startOutput): void {
            $startOutput .= $output;
        });

        $waitUntilOutput = '';
        $this->assertTrue($p->waitUntil(static function (string $type, string $output) use (&$waitUntilOutput): bool {
            return str_contains($waitUntilOutput .= $output, 'c');
        }));
        $this->assertSame('abc', $waitUntilOutput);
        $this->assertSame('abc', $startOutput);
        $this->assertSame('abc', $p->getIncrementalOutput());

        $p->wait();
        $this->assertSame('abc', $startOutput);
        $this->assertSame('abc', $p->getOutput());
    }

    public function testWaitUntilSeesOutputWrittenWhileItsCallbackRuns()
    {
        $p = $this->getProcessForCode('echo "first"; usleep(500000); echo "second"; sleep(1);');
        $p->start();

        $this->assertTrue($p->waitUntil(static function (string $type, string $output): bool {
            if (str_contains($output, 'first')) {
                usleep(1000000);
            }

            return str_contains($output, 'second');
        }));

        $p->stop();
    }

    public function testWaitUntilCallbackIsNotCalledAnymoreAfterItThrew()
    {
        $marker = tempnam(sys_get_temp_dir(), 'sf_process_');
        unlink($marker);

        $p = $this->getProcessForCode('echo "foo"; touch(getenv("MARKER")); usleep(500000); echo "bar";', null, ['MARKER' => $marker]);
        $p->start();

        $limit = microtime(true) + 30;
        while (!is_file($marker) && microtime(true) < $limit) {
            usleep(10000);
        }
        $this->assertFileExists($marker);

        $calls = 0;
        try {
            $p->waitUntil(static function () use (&$calls): bool {
                ++$calls;

                throw new \RuntimeException('Callback failure.');
            });
            $this->fail('The exception thrown by the callback should be propagated.');
        } catch (\RuntimeException $e) {
            $this->assertSame('Callback failure.', $e->getMessage());
        }

        $p->wait();
        // touch() creates the file before setting its times, and fails when the file is removed in between
        unlink($marker);

        $this->assertSame(1, $calls);
        $this->assertSame('foobar', $p->getOutput());
    }

    public function testIteratorEndsAfterWaitUntilTimedOut()
    {
        $p = $this->getProcessForCode('sleep(5);');
        $p->start();
        $p->setTimeout(0.5);

        try {
            $p->waitUntil(static fn (): bool => false);
            $this->fail('A ProcessTimedOutException should have been thrown.');
        } catch (ProcessTimedOutException) {
        }

        $iterations = 0;
        foreach ($p->getIterator($p::ITER_NON_BLOCKING) as $data) {
            $this->assertLessThan(10, ++$iterations, 'The iterator should end once the process is terminated.');
        }
    }

    public function testAllOutputIsActuallyReadOnTermination()
    {
        // this code will result in a maximum of 2 reads of 8192 bytes by calling
        // start() and isRunning().  by the time getOutput() is called the process
        // has terminated so the internal pipes array is already empty. normally
        // the call to start() will not read any data as the process will not have
        // generated output, but this is non-deterministic so we must count it as
        // a possibility.  therefore we need 2 * PipesInterface::CHUNK_SIZE plus
        // another byte which will never be read.
        $expectedOutputSize = PipesInterface::CHUNK_SIZE * 2 + 2;

        $code = \sprintf('echo str_repeat(\'*\', %d);', $expectedOutputSize);
        $p = $this->getProcessForCode($code);

        $p->start();

        // Don't call Process::run nor Process::wait to avoid any read of pipes
        $h = new \ReflectionProperty($p, 'process');
        $h = $h->getValue($p);
        $s = @proc_get_status($h);

        while (!empty($s['running'])) {
            usleep(1000);
            $s = proc_get_status($h);
        }

        $o = $p->getOutput();

        $this->assertEquals($expectedOutputSize, \strlen($o));
    }

    public function testCallbacksAreExecutedWithStart()
    {
        $process = $this->getProcess('echo foo');
        $process->start(static function ($type, $buffer) use (&$data) {
            $data .= $buffer;
        });

        $process->wait();

        $this->assertSame('foo'.\PHP_EOL, $data);
    }

    public function testReadSupportIsDisabledWithoutCallback()
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Pass the callback to the "Process::start" method or call enableOutput to use a callback with "Process::wait".');

        $process = $this->getProcess('echo foo');
        // disabling output + not passing a callback to start() => read support disabled
        $process->disableOutput();
        $process->start();
        $process->wait(static function ($type, $buffer) use (&$data) {
            $data .= $buffer;
        });
    }

    /**
     * tests results from sub processes.
     */
    #[DataProvider('responsesCodeProvider')]
    public function testProcessResponses($expected, $getter, $code)
    {
        $p = $this->getProcessForCode($code);
        $p->run();

        $this->assertSame($expected, $p->$getter());
    }

    /**
     * tests results from sub processes.
     */
    #[DataProvider('pipesCodeProvider')]
    public function testProcessPipes($code, $size)
    {
        $expected = str_repeat(str_repeat('*', 1024), $size).'!';
        $expectedLength = (1024 * $size) + 1;

        $p = $this->getProcessForCode($code);
        $p->setInput($expected);
        $p->run();

        $this->assertEquals($expectedLength, \strlen($p->getOutput()));
        $this->assertEquals($expectedLength, \strlen($p->getErrorOutput()));
    }

    #[DataProvider('pipesCodeProvider')]
    public function testSetStreamAsInput($code, $size)
    {
        $expected = str_repeat(str_repeat('*', 1024), $size).'!';
        $expectedLength = (1024 * $size) + 1;

        $stream = fopen('php://temporary', 'w+');
        fwrite($stream, $expected);
        rewind($stream);

        $p = $this->getProcessForCode($code);
        $p->setInput($stream);
        $p->run();

        fclose($stream);

        $this->assertEquals($expectedLength, \strlen($p->getOutput()));
        $this->assertEquals($expectedLength, \strlen($p->getErrorOutput()));
    }

    public function testLargeStringInputIsNotCopiedOnEachWrite()
    {
        $size = 16 << 20;
        $process = $this->getProcessForCode('echo strlen(stream_get_contents(STDIN));');
        $process->setInput(str_repeat('*', $size));

        memory_reset_peak_usage();
        $memory = memory_get_usage();
        $process->run();

        $this->assertSame((string) $size, $process->getOutput());
        $this->assertLessThan($size, memory_get_peak_usage() - $memory);
    }

    public function testLiveStreamAsInput()
    {
        $stream = fopen('php://memory', 'r+');
        fwrite($stream, 'hello');
        rewind($stream);

        $p = $this->getProcessForCode('stream_copy_to_stream(STDIN, STDOUT);');
        $p->setInput($stream);
        $p->start(static function ($type, $data) use ($stream) {
            if ('hello' === $data) {
                fclose($stream);
            }
        });
        $p->wait();

        $this->assertSame('hello', $p->getOutput());
    }

    public function testSetInputWhileRunningThrowsAnException()
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Input cannot be set while the process is running.');
        $process = $this->getProcessForCode('sleep(30);');
        $process->start();
        try {
            $process->setInput('foobar');
            $process->stop();
            $this->fail('A LogicException should have been raised.');
        } catch (LogicException $e) {
        }
        $process->stop();

        throw $e;
    }

    #[DataProvider('provideInvalidInputValues')]
    public function testInvalidInput(array|object $value)
    {
        $process = $this->getProcess('foo');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('"Symfony\Component\Process\Process::setInput" only accepts strings, Traversable objects or stream resources.');

        $process->setInput($value);
    }

    public static function provideInvalidInputValues()
    {
        return [
            [[]],
            [new NonStringifiable()],
        ];
    }

    #[DataProvider('provideInputValues')]
    public function testValidInput(?string $expected, float|string|null $value)
    {
        $process = $this->getProcess('foo');
        $process->setInput($value);
        $this->assertSame($expected, $process->getInput());
    }

    public static function provideInputValues()
    {
        return [
            [null, null],
            ['24.5', 24.5],
            ['input data', 'input data'],
        ];
    }

    public static function chainedCommandsOutputProvider()
    {
        if ('\\' === \DIRECTORY_SEPARATOR) {
            return [
                ["2 \r\n2\r\n", '&&', '2'],
            ];
        }

        return [
            ["1\n1\n", ';', '1'],
            ["2\n2\n", '&&', '2'],
        ];
    }

    #[DataProvider('chainedCommandsOutputProvider')]
    public function testChainedCommandsOutput($expected, $operator, $input)
    {
        $process = $this->getProcess(\sprintf('echo %s %s echo %s', $input, $operator, $input));
        $process->run();
        $this->assertEquals($expected, $process->getOutput());
    }

    public function testCallbackIsExecutedForOutput()
    {
        $p = $this->getProcessForCode('echo \'foo\';');

        $called = false;
        $p->run(static function ($type, $buffer) use (&$called) {
            $called = 'foo' === $buffer;
        });

        $this->assertTrue($called, 'The callback should be executed with the output');
    }

    public function testCallbackIsExecutedForOutputWheneverOutputIsDisabled()
    {
        $p = $this->getProcessForCode('echo \'foo\';');
        $p->disableOutput();

        $called = false;
        $p->run(static function ($type, $buffer) use (&$called) {
            $called = 'foo' === $buffer;
        });

        $this->assertTrue($called, 'The callback should be executed with the output');
    }

    public function testGetErrorOutput()
    {
        $p = $this->getProcessForCode('$n = 0; while ($n < 3) { file_put_contents(\'php://stderr\', \'ERROR\'); $n++; }');

        $p->run();
        $this->assertEquals(3, preg_match_all('/ERROR/', $p->getErrorOutput(), $matches));
    }

    public function testFlushErrorOutput()
    {
        $p = $this->getProcessForCode('$n = 0; while ($n < 3) { file_put_contents(\'php://stderr\', \'ERROR\'); $n++; }');

        $p->run();
        $p->clearErrorOutput();
        $this->assertSame('', $p->getErrorOutput());
    }

    #[DataProvider('provideIncrementalOutput')]
    public function testIncrementalOutput($getOutput, $getIncrementalOutput, $uri)
    {
        $lock = tempnam(sys_get_temp_dir(), __FUNCTION__);

        $p = $this->getProcessForCode('file_put_contents($s = \''.$uri.'\', \'foo\'); flock(fopen('.var_export($lock, true).', \'r\'), LOCK_EX); file_put_contents($s, \'bar\');');

        $h = fopen($lock, 'w');
        flock($h, \LOCK_EX);

        $p->start();

        foreach (['foo', 'bar'] as $s) {
            while (!str_contains($p->$getOutput(), $s)) {
                usleep(1000);
            }

            $this->assertSame($s, $p->$getIncrementalOutput());
            $this->assertSame('', $p->$getIncrementalOutput());

            flock($h, \LOCK_UN);
        }

        fclose($h);
    }

    public static function provideIncrementalOutput()
    {
        return [
            ['getOutput', 'getIncrementalOutput', 'php://stdout'],
            ['getErrorOutput', 'getIncrementalErrorOutput', 'php://stderr'],
        ];
    }

    #[RequiresPhpExtension('pcntl')]
    #[RequiresPhpExtension('posix')]
    #[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
    #[\PHPUnit\Framework\Attributes\PreserveGlobalState(false)]
    #[TestWith(['STDOUT'])]
    #[TestWith(['STDERR'])]
    public function testIncompleteOutputIsReported(string $stream)
    {
        pcntl_signal(\SIGXFSZ, \SIG_IGN);
        if (!posix_setrlimit(\POSIX_RLIMIT_FSIZE, 65536, 65536)) {
            $this->markTestSkipped('Cannot limit the size of files.');
        }

        $process = $this->getProcessForCode('fwrite('.$stream.', str_repeat("a", 3 * 1024 * 1024));');
        try {
            $process->run();
            $this->fail('The incomplete write should have failed.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('Unable to write process output', $e->getMessage());
        }

        $process->stop(0);
        $this->assertFalse($process->isRunning());
    }

    public function testGetOutput()
    {
        $p = $this->getProcessForCode('$n = 0; while ($n < 3) { echo \' foo \'; $n++; }');

        $p->run();
        $this->assertEquals(3, preg_match_all('/foo/', $p->getOutput(), $matches));
    }

    public function testFlushOutput()
    {
        $p = $this->getProcessForCode('$n=0;while ($n<3) {echo \' foo \';$n++;}');

        $p->run();
        $p->clearOutput();
        $this->assertSame('', $p->getOutput());
    }

    public function testZeroAsOutput()
    {
        if ('\\' === \DIRECTORY_SEPARATOR) {
            // see http://stackoverflow.com/questions/7105433/windows-batch-echo-without-new-line
            $p = $this->getProcess('echo | set /p dummyName=0');
        } else {
            $p = $this->getProcess('printf 0');
        }

        $p->run();
        $this->assertSame('0', $p->getOutput());
    }

    public function testExitCodeCommandFailed()
    {
        if ('\\' === \DIRECTORY_SEPARATOR) {
            $this->markTestSkipped('Windows does not support POSIX exit code');
        }

        // such command run in bash return an exitcode 127
        $process = $this->getProcess('nonexistingcommandIhopeneversomeonewouldnameacommandlikethis');
        $process->run();

        $this->assertGreaterThan(0, $process->getExitCode());
    }

    public function testTTYCommand()
    {
        if ('\\' === \DIRECTORY_SEPARATOR) {
            $this->markTestSkipped('Windows does not have /dev/tty support');
        }

        if (!Process::isTtySupported()) {
            $this->markTestSkipped('There is no TTY support');
        }

        $process = $this->getProcess('echo "foo" >> /dev/null && '.$this->getProcessForCode('usleep(100000);')->getCommandLine());
        $process->setTty(true);
        $process->start();
        $this->assertTrue($process->isRunning());
        $process->wait();

        $this->assertSame(Process::STATUS_TERMINATED, $process->getStatus());
    }

    public function testTTYCommandExitCode()
    {
        if ('\\' === \DIRECTORY_SEPARATOR) {
            $this->markTestSkipped('Windows does have /dev/tty support');
        }

        if (!Process::isTtySupported()) {
            $this->markTestSkipped('There is no TTY support');
        }

        $process = $this->getProcess('echo "foo" >> /dev/null');
        $process->setTty(true);
        $process->run();

        $this->assertTrue($process->isSuccessful());
    }

    public function testTTYInWindowsEnvironment()
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('TTY mode is not supported on Windows platform.');
        if ('\\' !== \DIRECTORY_SEPARATOR) {
            $this->markTestSkipped('This test is for Windows platform only');
        }

        $process = $this->getProcess('echo "foo" >> /dev/null');
        $process->setTty(false);
        $process->setTty(true);
    }

    public function testInheritStdio()
    {
        $process = $this->getProcess([self::$phpBin, __DIR__.'/InheritStdioProcess.php', '-e', self::$phpBin, '-c', 'echo "out: ".stream_get_contents(STDIN); fwrite(STDERR, "err"); exit(3);'], null, null, 'stdin of the parent');
        $process->run();

        $this->assertSame('out: stdin of the parent'.\PHP_EOL.'exit code: 3'.\PHP_EOL.'captured output: ""', $process->getOutput());
        $this->assertSame('err', $process->getErrorOutput());
    }

    public function testInheritStdioWithInput()
    {
        $process = $this->getProcess([self::$phpBin, __DIR__.'/InheritStdioProcess.php', '-e', self::$phpBin, '-c', 'echo "out: ".stream_get_contents(STDIN);', '-i', 'input of the child'], null, null, 'stdin of the parent');
        $process->run();

        $this->assertSame('out: input of the child'.\PHP_EOL.'exit code: 0'.\PHP_EOL.'captured output: ""', $process->getOutput());
    }

    public function testInheritStdioKeepsTheTerminal()
    {
        if (!Process::isPtySupported()) {
            $this->markTestSkipped('PTY is not supported on this operating system.');
        }

        $process = $this->getProcess([self::$phpBin, __DIR__.'/InheritStdioProcess.php', '-e', self::$phpBin, '-c', 'echo stream_isatty(STDOUT) ? "STDOUT is a TTY" : "STDOUT is not a TTY";']);
        $process->setPty(true);
        $process->run();

        $this->assertStringContainsString('STDOUT is a TTY', $process->getOutput());
    }

    public function testInheritStdioWritesAfterWhatTheCurrentProcessWroteToAFile()
    {
        $file = tempnam(sys_get_temp_dir(), 'sf_process_');

        try {
            $process = $this->getProcess('"${:php}" "${:script}" -e "${:php}" -c "echo 1;" -c "echo 2;" > "${:file}"');
            $process->run(null, ['php' => self::$phpBin, 'script' => __DIR__.'/InheritStdioProcess.php', 'file' => $file]);

            $this->assertSame('1'.\PHP_EOL.'exit code: 0'.\PHP_EOL.'captured output: ""2'.\PHP_EOL.'exit code: 0'.\PHP_EOL.'captured output: ""', file_get_contents($file));
        } finally {
            unlink($file);
        }
    }

    public function testInheritStdioDoesNotReadAnInputFileTwice()
    {
        $file = tempnam(sys_get_temp_dir(), 'sf_process_');
        file_put_contents($file, 'input file');

        try {
            $process = $this->getProcess('"${:php}" "${:script}" -e "${:php}" -c "echo stream_get_contents(STDIN);" -c "echo stream_get_contents(STDIN);" < "${:file}"');
            $process->run(null, ['php' => self::$phpBin, 'script' => __DIR__.'/InheritStdioProcess.php', 'file' => $file]);

            $this->assertSame('input file'.\PHP_EOL.'exit code: 0'.\PHP_EOL.'captured output: ""'.\PHP_EOL.'exit code: 0'.\PHP_EOL.'captured output: ""', $process->getOutput());
        } finally {
            unlink($file);
        }
    }

    public function testStdioIsNotInheritedByDefault()
    {
        $process = $this->getProcess('foo');
        $this->assertFalse($process->isStdioInherited());
        $this->assertSame($process, $process->inheritStdio());
        $this->assertTrue($process->isStdioInherited());
    }

    public function testInheritStdioWhileRunning()
    {
        $process = $this->getProcessForCode('sleep(30);');
        $process->start();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Inheriting the standard streams while the process is running is not possible.');

        $process->inheritStdio();
    }

    public function testGetIteratorWhileStdioIsInherited()
    {
        $process = $this->getProcessForCode('sleep(30);');
        $process->inheritStdio();
        $process->start();

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('The output cannot be read while the standard streams are inherited.');

        foreach ($process as $output) {
        }
    }

    public function testWaitUntilWhileStdioIsInherited()
    {
        $process = $this->getProcessForCode('sleep(30);');
        $process->inheritStdio();
        $process->start();

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('The output cannot be read while the standard streams are inherited.');

        $process->waitUntil(static fn (): bool => true);
    }

    public function testInheritStdioWhileTtyIsEnabled()
    {
        if (!Process::isTtySupported()) {
            $this->markTestSkipped('There is no TTY support');
        }

        $process = $this->getProcess('foo');
        $process->setTty(true);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('The standard streams cannot be inherited while the TTY mode is enabled.');

        $process->inheritStdio();
    }

    public function testTtyWhileStdioIsInherited()
    {
        if ('\\' === \DIRECTORY_SEPARATOR) {
            $this->markTestSkipped('Windows does not have /dev/tty support');
        }

        $process = $this->getProcess('foo');
        $process->inheritStdio();

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('TTY mode cannot be enabled while the standard streams are inherited.');

        $process->setTty(true);
    }

    public function testInheritStdioWhileIdleTimeoutIsSet()
    {
        $process = $this->getProcess('foo');
        $process->setIdleTimeout(1);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('The standard streams cannot be inherited while an idle timeout is set.');

        $process->inheritStdio();
    }

    public function testSetIdleTimeoutWhileStdioIsInherited()
    {
        $process = $this->getProcess('foo');
        $process->inheritStdio();
        $this->assertSame($process, $process->setIdleTimeout(null));

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Idle timeout cannot be set while the standard streams are inherited.');

        $process->setIdleTimeout(1);
    }

    public function testStandardInputIsTheNullDeviceWithoutInput()
    {
        if ('\\' === \DIRECTORY_SEPARATOR) {
            $this->markTestSkipped('/dev/null does not exist on Windows.');
        }

        $code = '$s = fstat(STDIN); echo 0020000 === ($s["mode"] & 0170000) && $s["rdev"] === stat("/dev/null")["rdev"] ? "null device" : "not the null device";';

        $process = $this->getProcessForCode($code);
        $process->run();
        $this->assertSame('null device', $process->getOutput());

        $process->setInput('');
        $process->run();
        $this->assertSame('not the null device', $process->getOutput());
    }

    public function testStandardInputIsTheNullDeviceWithoutInputWhileOutputIsDisabled()
    {
        if ('\\' === \DIRECTORY_SEPARATOR) {
            $this->markTestSkipped('/dev/null does not exist on Windows.');
        }

        $process = $this->getProcessForCode('$s = fstat(STDIN); exit(0020000 === ($s["mode"] & 0170000) && $s["rdev"] === stat("/dev/null")["rdev"] ? 0 : 1);');
        $process->disableOutput();

        $this->assertSame(0, $process->run());
    }

    public function testStandardInputIsEmptyWithoutInput()
    {
        $process = $this->getProcessForCode('echo json_encode(stream_get_contents(STDIN));');
        $process->run();

        $this->assertSame(0, $process->getExitCode());
        $this->assertSame('""', $process->getOutput());
    }

    public function testExitCodeTextIsNullWhenExitCodeIsNull()
    {
        $process = $this->getProcess('');
        $this->assertNull($process->getExitCodeText());
    }

    public function testStderrNotMixedWithStdout()
    {
        if (!Process::isPtySupported()) {
            $this->markTestSkipped('PTY is not supported on this operating system.');
        }

        $process = $this->getProcess('echo "foo" && echo "bar" >&2');
        $process->setPty(true);
        $process->run();

        $this->assertSame("foo\r\n", $process->getOutput());
        $this->assertSame("bar\n", $process->getErrorOutput());
    }

    public function testPTYCommand()
    {
        if (!Process::isPtySupported()) {
            $this->markTestSkipped('PTY is not supported on this operating system.');
        }

        $process = $this->getProcess('echo "foo"');
        $process->setPty(true);
        $process->run();

        $this->assertSame(Process::STATUS_TERMINATED, $process->getStatus());
        $this->assertEquals("foo\r\n", $process->getOutput());
    }

    public function testMustRun()
    {
        $process = $this->getProcess('echo foo');

        $this->assertSame($process, $process->mustRun());
        $this->assertEquals('foo'.\PHP_EOL, $process->getOutput());
    }

    public function testSuccessfulMustRunHasCorrectExitCode()
    {
        $process = $this->getProcess('echo foo')->mustRun();
        $this->assertEquals(0, $process->getExitCode());
    }

    public function testMustRunThrowsException()
    {
        $process = $this->getProcess('exit 1');

        $this->expectException(ProcessFailedException::class);

        $process->mustRun();
    }

    public function testExitCodeText()
    {
        $process = $this->getProcess('');
        $r = new \ReflectionObject($process);
        $p = $r->getProperty('exitcode');

        $p->setValue($process, 2);
        $this->assertEquals('Misuse of shell builtins', $process->getExitCodeText());
    }

    public function testStartIsNonBlocking()
    {
        $process = $this->getProcessForCode('sleep(10);');
        $start = microtime(true);
        $process->start();
        $end = microtime(true);
        $this->assertLessThan(5, $end - $start);
        $process->stop();
    }

    public function testUpdateStatus()
    {
        $process = $this->getProcess('echo foo');
        $process->run();
        $this->assertGreaterThan(0, \strlen($process->getOutput()));
    }

    public function testGetExitCodeIsNullOnStart()
    {
        $process = $this->getProcessForCode('usleep(100000);');
        $this->assertNull($process->getExitCode());
        $process->start();
        $this->assertNull($process->getExitCode());
        $process->wait();
        $this->assertEquals(0, $process->getExitCode());
    }

    public function testGetExitCodeIsNullOnWhenStartingAgain()
    {
        $process = $this->getProcessForCode('usleep(100000);');
        $process->run();
        $this->assertEquals(0, $process->getExitCode());
        $process->start();
        $this->assertNull($process->getExitCode());
        $process->wait();
        $this->assertEquals(0, $process->getExitCode());
    }

    public function testGetExitCode()
    {
        $process = $this->getProcess('echo foo');
        $process->run();
        $this->assertSame(0, $process->getExitCode());
    }

    public function testStatus()
    {
        $process = $this->getProcessForCode('usleep(100000);');
        $this->assertFalse($process->isRunning());
        $this->assertFalse($process->isStarted());
        $this->assertFalse($process->isTerminated());
        $this->assertSame(Process::STATUS_READY, $process->getStatus());
        $process->start();
        $this->assertTrue($process->isRunning());
        $this->assertTrue($process->isStarted());
        $this->assertFalse($process->isTerminated());
        $this->assertSame(Process::STATUS_STARTED, $process->getStatus());
        $process->wait();
        $this->assertFalse($process->isRunning());
        $this->assertTrue($process->isStarted());
        $this->assertTrue($process->isTerminated());
        $this->assertSame(Process::STATUS_TERMINATED, $process->getStatus());
    }

    public function testStop()
    {
        $process = $this->getProcessForCode('sleep(31);');
        $process->start();
        $this->assertTrue($process->isRunning());
        $process->stop();
        $this->assertFalse($process->isRunning());
    }

    #[RequiresPhpExtension('posix')]
    #[RequiresPhpExtension('pcntl')]
    #[TestWith([false])]
    #[TestWith([true])]
    public function testStopChildrenStopsDescendantsEvenIfTheParentExitsFirst(bool $ignoreTerm)
    {
        $lock = tmpfile();
        $process = $this->getProcess([self::$phpBin, '-r', <<<'PHP'
            if (pcntl_fork()) {
                sleep(10);
                exit;
            }
            if (pcntl_fork()) {
                sleep(10);
                exit;
            }
            if ($argv[2]) {
                pcntl_signal(SIGTERM, SIG_IGN);
            }
            flock($lock = fopen($argv[1], 'r+'), LOCK_EX);
            echo 'ready';
            sleep(10);
            PHP, stream_get_meta_data($lock)['uri'], (int) $ignoreTerm]);
        $process->setOptions(['stop_children' => true]);
        $process->start();
        $this->assertTrue($process->waitUntil(static fn ($type, $output) => str_contains($output, 'ready')), $process->getErrorOutput());
        $this->assertFalse(flock($lock, \LOCK_EX | \LOCK_NB));
        $this->assertSame($process->getPid(), posix_getpgid($process->getPid()));
        $this->assertNotSame(posix_getpgrp(), $process->getPid());

        $process->stop(0.1);
        $deadline = microtime(true) + 2;
        while (!flock($lock, \LOCK_EX | \LOCK_NB) && microtime(true) < $deadline) {
            usleep(1000);
        }

        $this->assertTrue(flock($lock, \LOCK_EX | \LOCK_NB));
        $this->assertFalse($process->isRunning());
    }

    #[RequiresPhpExtension('posix')]
    #[RequiresPhpExtension('pcntl')]
    #[TestWith([false])]
    #[TestWith([true])]
    public function testStopChildrenSendsTheFinalSignalToDescendants(bool $lateGroup)
    {
        $file = tmpfile();
        $process = $this->getProcess([self::$phpBin, '-r', <<<'PHP'
            if ($argv[2]) {
                pcntl_async_signals(true);
                pcntl_signal(SIGTERM, static function () {
                    if (-1 === posix_setsid()) {
                        exit(1);
                    }
                });
                echo 'ready';
                while (posix_getpgrp() !== getmypid()) {
                    usleep(1000);
                }
            }
            if (pcntl_fork()) {
                sleep(10);
                exit;
            }
            pcntl_async_signals(true);
            pcntl_signal(SIGTERM, SIG_IGN);
            pcntl_signal(SIGUSR1, static function () use ($argv) {
                file_put_contents($argv[1], 'stopped');
                exit;
            });
            if (!$argv[2]) {
                echo 'ready';
            }
            sleep(10);
            PHP, stream_get_meta_data($file)['uri'], (int) $lateGroup]);
        if (!$lateGroup) {
            $process->setOptions(['stop_children' => true]);
        }
        $process->start();
        $this->assertTrue($process->waitUntil(static fn ($type, $output) => str_contains($output, 'ready')));
        if ($lateGroup) {
            // Simulate a launcher that only creates its session after stop() sends SIGTERM.
            (new \ReflectionProperty(Process::class, 'options'))->setValue($process, ['stop_children' => true]);
        }

        $process->stop($lateGroup ? 1 : 0.1, \SIGUSR1);
        $deadline = microtime(true) + 2;
        while (!fstat($file)['size'] && microtime(true) < $deadline) {
            usleep(1000);
        }

        $this->assertSame('stopped', stream_get_contents($file));
    }

    #[RequiresPhpExtension('posix')]
    public function testStopChildrenOnlyAffectsTheSelectedGroup()
    {
        $sibling = $this->getProcessForCode('echo "ready"; sleep(10);');
        $sibling->start();
        $this->assertTrue($sibling->waitUntil(static fn ($type, $output) => str_contains($output, 'ready')));
        $this->assertSame(posix_getpgrp(), posix_getpgid($sibling->getPid()));

        $process = new Process([self::$phpBin, '-r', 'echo "ready"; sleep(10);']);
        $process->setOptions(['stop_children' => true]);
        $process->start();
        $this->assertTrue($process->waitUntil(static fn ($type, $output) => str_contains($output, 'ready')));
        $process->stop(0);

        $this->assertTrue($sibling->isRunning());
    }

    #[RequiresPhpExtension('posix')]
    public function testStopChildrenPreservesArgumentsAndInput()
    {
        $argument = 'a "$b" ; *';
        $process = $this->getProcess([basename(self::$phpBin), '-r', 'echo $argv[1], stream_get_contents(STDIN);', $argument], null, ['PATH' => \dirname(self::$phpBin)], 'input');
        $process->setOptions(['stop_children' => true]);
        $process->mustRun();

        $this->assertSame($argument.'input', $process->getOutput());
    }

    #[RequiresPhpExtension('posix')]
    public function testStopChildrenRunsExecutableScriptWithoutShebang()
    {
        $script = tempnam(sys_get_temp_dir(), 'process');
        try {
            file_put_contents($script, 'printf "%s" "$1"');
            chmod($script, 0o700);
            $process = $this->getProcess([$script, 'a "$b" ; *']);
            $process->setOptions(['stop_children' => true]);
            $process->mustRun();

            $this->assertSame('a "$b" ; *', $process->getOutput());
            $this->assertSame('', $process->getErrorOutput());
        } finally {
            unlink($script);
        }
    }

    #[RequiresPhpExtension('posix')]
    #[TestWith(['missing-process-command'])]
    #[TestWith([__DIR__.'/missing-process-command'])]
    public function testStopChildrenReportsMissingCommandOnStderr(string $command)
    {
        $process = $this->getProcess([$command]);
        $process->setOptions(['stop_children' => true]);

        $this->assertNotSame(0, $process->run());
        $this->assertSame('', $process->getOutput());
        $this->assertStringContainsString($command, $process->getErrorOutput());
    }

    #[RequiresPhpExtension('posix')]
    public function testStopChildrenWithShellCommand()
    {
        $process = Process::fromShellCommandline('printf "%s" "$$"; exec sleep 10');
        $process->setOptions(['stop_children' => true]);
        $process->start();
        $this->assertTrue($process->waitUntil(static fn ($type, $output) => '' !== $output));
        $this->assertSame($process->getPid(), (int) $process->getOutput());
        $this->assertSame($process->getPid(), posix_getpgid($process->getPid()));
        $process->stop(0);
        $this->assertFalse($process->isRunning());
    }

    public function testStopDoesNotThrowAfterBrokenPipe()
    {
        if ('\\' === \DIRECTORY_SEPARATOR) {
            $this->markTestSkipped('Broken pipe notices are specific to Unix-like platforms.');
        }

        $process = $this->getProcess([self::$phpBin, '-r', 'exit(0);'], null, null, str_repeat('*', PipesInterface::CHUNK_SIZE * 32));

        $process->run();
        $this->assertSame(0, $process->getExitCode());

        $process->stop(0);

        // __destruct() should not trigger a broken pipe notice
        self::$process = $process = null;
        gc_collect_cycles();
    }

    public function testIsSuccessful()
    {
        $process = $this->getProcess('echo foo');
        $process->run();
        $this->assertTrue($process->isSuccessful());
    }

    public function testIsSuccessfulOnlyAfterTerminated()
    {
        $process = $this->getProcessForCode('usleep(100000);');
        $process->start();

        $this->assertFalse($process->isSuccessful());

        $process->wait();

        $this->assertTrue($process->isSuccessful());
    }

    public function testIsNotSuccessful()
    {
        $process = $this->getProcessForCode('throw new \Exception(\'BOUM\');');
        $process->run();
        $this->assertFalse($process->isSuccessful());
    }

    public function testProcessIsNotSignaled()
    {
        if ('\\' === \DIRECTORY_SEPARATOR) {
            $this->markTestSkipped('Windows does not support POSIX signals');
        }

        $process = $this->getProcess('echo foo');
        $process->run();
        $this->assertFalse($process->hasBeenSignaled());
    }

    public function testProcessWithoutTermSignal()
    {
        if ('\\' === \DIRECTORY_SEPARATOR) {
            $this->markTestSkipped('Windows does not support POSIX signals');
        }

        $process = $this->getProcess('echo foo');
        $process->run();
        $this->assertEquals(0, $process->getTermSignal());
    }

    public function testProcessIsSignaledIfStopped()
    {
        if ('\\' === \DIRECTORY_SEPARATOR) {
            $this->markTestSkipped('Windows does not support POSIX signals');
        }

        $process = $this->getProcessForCode('sleep(32);');
        $process->start();
        $process->stop();
        $this->assertTrue($process->hasBeenSignaled());
        $this->assertEquals(15, $process->getTermSignal()); // SIGTERM
    }

    public function testProcessThrowsExceptionWhenExternallySignaled()
    {
        $this->expectException(ProcessSignaledException::class);
        $this->expectExceptionMessage('The process has been signaled with signal "9".');
        if (!\function_exists('posix_kill')) {
            $this->markTestSkipped('Function posix_kill is required.');
        }

        if (self::$sigchild) {
            $this->markTestSkipped('PHP is compiled with --enable-sigchild.');
        }

        $process = $this->getProcessForCode('sleep(32.1);');
        $process->start();
        posix_kill($process->getPid(), 9); // SIGKILL

        $process->wait();
    }

    public function testRestart()
    {
        $process1 = $this->getProcessForCode('echo getmypid();');
        $process1->run();
        $process2 = $process1->restart();

        $process2->wait(); // wait for output

        // Ensure that both processed finished and the output is numeric
        $this->assertFalse($process1->isRunning());
        $this->assertFalse($process2->isRunning());
        $this->assertIsNumeric($process1->getOutput());
        $this->assertIsNumeric($process2->getOutput());

        // Ensure that restart returned a new process by check that the output is different
        $this->assertNotEquals($process1->getOutput(), $process2->getOutput());
    }

    public function testRunProcessWithTimeout()
    {
        $this->expectException(ProcessTimedOutException::class);
        $this->expectExceptionMessage('exceeded the timeout of 0.1 seconds.');
        $process = $this->getProcessForCode('sleep(30);');
        $process->setTimeout(0.1);
        $start = microtime(true);
        try {
            $process->run();
            $this->fail('A RuntimeException should have been raised');
        } catch (RuntimeException $e) {
        }

        $this->assertLessThan(15, microtime(true) - $start);

        throw $e;
    }

    public function testIterateOverProcessWithTimeout()
    {
        $this->expectException(ProcessTimedOutException::class);
        $this->expectExceptionMessage('exceeded the timeout of 0.1 seconds.');
        $process = $this->getProcessForCode('sleep(30);');
        $process->setTimeout(0.1);
        $start = microtime(true);
        try {
            $process->start();
            foreach ($process as $buffer) {
            }
            $this->fail('A RuntimeException should have been raised');
        } catch (RuntimeException $e) {
        }

        $this->assertLessThan(15, microtime(true) - $start);

        throw $e;
    }

    public function testCheckTimeoutOnNonStartedProcess()
    {
        $process = $this->getProcess('echo foo');
        $this->assertNull($process->checkTimeout());
    }

    public function testCheckTimeoutOnTerminatedProcess()
    {
        $process = $this->getProcess('echo foo');
        $process->run();
        $this->assertNull($process->checkTimeout());
    }

    public function testCheckTimeoutOnStartedProcess()
    {
        $this->expectException(ProcessTimedOutException::class);
        $this->expectExceptionMessage('exceeded the timeout of 0.1 seconds.');
        $process = $this->getProcessForCode('sleep(33);');
        $process->setTimeout(0.1);

        $process->start();
        $start = microtime(true);

        try {
            while ($process->isRunning()) {
                $process->checkTimeout();
                usleep(100000);
            }
            $this->fail('A ProcessTimedOutException should have been raised');
        } catch (ProcessTimedOutException $e) {
        }

        $this->assertLessThan(15, microtime(true) - $start);

        throw $e;
    }

    public function testIdleTimeout()
    {
        $process = $this->getProcessForCode('sleep(34);');
        $process->setTimeout(60);
        $process->setIdleTimeout(0.1);

        try {
            $process->run();

            $this->fail('A timeout exception was expected.');
        } catch (ProcessTimedOutException $e) {
            $this->assertTrue($e->isIdleTimeout());
            $this->assertFalse($e->isGeneralTimeout());
            $this->assertEquals(0.1, $e->getExceededTimeout());
        }
    }

    public function testIdleTimeoutNotExceededWhenOutputIsSent()
    {
        $process = $this->getProcessForCode('while (true) {echo \'foo \'; usleep(1000);}');
        $process->start();

        while (!str_contains($process->getOutput(), 'foo')) {
            usleep(1000);
        }

        // the general timeout ends just after the idle one, so that only a stall that starts in between can exceed the latter
        $timeout = $process->getLastOutputTime() - $process->getStartTime() + 1.1;
        $process->setTimeout($timeout);
        $process->setIdleTimeout(1);

        try {
            $process->wait();
            $this->fail('A timeout exception was expected.');
        } catch (ProcessTimedOutException $e) {
            $this->assertTrue($e->isGeneralTimeout(), 'A general timeout is expected.');
            $this->assertFalse($e->isIdleTimeout(), 'No idle timeout is expected.');
            $this->assertEquals($timeout, $e->getExceededTimeout());
        }
    }

    public function testStartAfterATimeout()
    {
        $this->expectException(ProcessTimedOutException::class);
        $this->expectExceptionMessage('exceeded the timeout of 0.1 seconds.');
        $process = $this->getProcessForCode('sleep(35);');
        $process->setTimeout(0.1);

        try {
            $process->run();
            $this->fail('A ProcessTimedOutException should have been raised.');
        } catch (ProcessTimedOutException $e) {
        }
        $this->assertFalse($process->isRunning());
        $process->start();
        $this->assertTrue($process->isRunning());
        $process->stop(0);

        throw $e;
    }

    public function testGetPid()
    {
        $process = $this->getProcessForCode('sleep(36);');
        $process->start();
        $this->assertGreaterThan(0, $process->getPid());
        $process->stop(0);
    }

    public function testGetPidIsNullBeforeStart()
    {
        $process = $this->getProcess('foo');
        $this->assertNull($process->getPid());
    }

    public function testGetPidIsNullAfterRun()
    {
        $process = $this->getProcess('echo foo');
        $process->run();
        $this->assertNull($process->getPid());
    }

    #[RequiresPhpExtension('pcntl')]
    public function testSignal()
    {
        $process = $this->getProcess([self::$phpBin, __DIR__.'/SignalListener.php']);
        $process->start();

        while (!str_contains($process->getOutput(), 'Caught')) {
            usleep(1000);
        }
        $process->signal(\SIGUSR1);
        $process->wait();

        $this->assertEquals('Caught SIGUSR1', $process->getOutput());
    }

    #[RequiresPhpExtension('pcntl')]
    #[RequiresPhpExtension('posix')]
    public function testInterruptedPollWithHighFileDescriptors()
    {
        if (!class_exists(\Io\Poll\Context::class, false)) {
            $this->markTestSkipped('Native polling requires PHP 8.6 or later.');
        }

        $files = [];
        for ($i = 0; $i < 1100; ++$i) {
            if (false === $file = @fopen('/dev/null', 'r')) {
                unset($files);
                $this->markTestSkipped('The open file limit is too low to allocate high file descriptors.');
            }
            $files[] = $file;
        }
        array_splice($files, 1024);

        $process = $this->getProcessForCode(\sprintf('usleep(100000); posix_kill(%d, SIGUSR1); usleep(50000); @fwrite(STDOUT, "after");', getmypid()));
        $previousSignalHandler = pcntl_signal_get_handler(\SIGUSR1);
        $previousAsync = pcntl_async_signals(true);
        $signaled = false;
        pcntl_signal(\SIGUSR1, static function () use (&$signaled) {
            $signaled = true;
        });
        set_error_handler(static fn (int $type, string $message) => throw new \ErrorException($message, 0, $type));

        try {
            $this->assertSame(0, $process->run());
            $this->assertTrue($signaled);
            $this->assertSame('after', $process->getOutput());
        } finally {
            restore_error_handler();
            pcntl_async_signals($previousAsync);
            pcntl_signal(\SIGUSR1, $previousSignalHandler);
        }
    }

    #[RequiresPhpExtension('pcntl')]
    public function testExitCodeIsAvailableAfterSignal()
    {
        $process = $this->getProcess('sleep 4');
        $process->start();
        $process->signal(\SIGKILL);

        while ($process->isRunning()) {
            usleep(10000);
        }

        $this->assertFalse($process->isRunning());
        $this->assertTrue($process->hasBeenSignaled());
        $this->assertFalse($process->isSuccessful());
        $this->assertEquals(137, $process->getExitCode());
    }

    public function testSignalProcessNotRunning()
    {
        $process = $this->getProcess('foo');

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Cannot send signal on a non running process.');

        $process->signal(1); // SIGHUP
    }

    #[DataProvider('provideMethodsThatNeedARunningProcess')]
    public function testMethodsThatNeedARunningProcess($method)
    {
        $process = $this->getProcess('foo');

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage(\sprintf('Process must be started before calling "%s()".', $method));

        $process->{$method}();
    }

    public static function provideMethodsThatNeedARunningProcess()
    {
        return [
            ['getOutput'],
            ['getIncrementalOutput'],
            ['getErrorOutput'],
            ['getIncrementalErrorOutput'],
            ['wait'],
        ];
    }

    #[DataProvider('provideMethodsThatNeedATerminatedProcess')]
    public function testMethodsThatNeedATerminatedProcess($method)
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Process must be terminated before calling');
        $process = $this->getProcessForCode('sleep(37);');
        $process->start();
        try {
            $process->{$method}();
            $process->stop(0);
            $this->fail('A LogicException must have been thrown');
        } catch (\Exception $e) {
        }
        $process->stop(0);

        throw $e;
    }

    public static function provideMethodsThatNeedATerminatedProcess()
    {
        return [
            ['hasBeenSignaled'],
            ['getTermSignal'],
            ['hasBeenStopped'],
            ['getStopSignal'],
        ];
    }

    public function testWrongSignal()
    {
        if ('\\' === \DIRECTORY_SEPARATOR) {
            $this->markTestSkipped('POSIX signals do not work on Windows');
        }

        $this->expectException(RuntimeException::class);

        $process = $this->getProcessForCode('sleep(38);');
        $process->start();
        try {
            $process->signal(-4);
            $this->fail('A RuntimeException must have been thrown');
        } finally {
            $process->stop(0);
        }
    }

    public function testDisableOutputDisablesTheOutput()
    {
        $p = $this->getProcess('foo');
        $this->assertFalse($p->isOutputDisabled());
        $p->disableOutput();
        $this->assertTrue($p->isOutputDisabled());
        $p->enableOutput();
        $this->assertFalse($p->isOutputDisabled());
    }

    public function testDisableOutputWithOpenBasedir()
    {
        if ('\\' === \DIRECTORY_SEPARATOR) {
            $this->markTestSkipped('Windows opens the null device as a file, which open_basedir restricts.');
        }

        if (\ini_get('open_basedir')) {
            $this->markTestSkipped('Cannot test when open_basedir is set');
        }

        $process = new Process([\PHP_BINARY, '-d', 'open_basedir='.\dirname(__DIR__), __DIR__.'/Fixtures/disabled_output_open_basedir.php']);
        $process->run();

        $this->assertSame('0', $process->getOutput(), $process->getErrorOutput());
    }

    public function testDisableOutputWhileRunningThrowsException()
    {
        $p = $this->getProcessForCode('sleep(39);');
        $p->start();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Disabling output while the process is running is not possible.');

        $p->disableOutput();
    }

    public function testEnableOutputWhileRunningThrowsException()
    {
        $p = $this->getProcessForCode('sleep(40);');
        $p->disableOutput();
        $p->start();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Enabling output while the process is running is not possible.');

        $p->enableOutput();
    }

    public function testEnableOrDisableOutputAfterRunDoesNotThrowException()
    {
        $p = $this->getProcess('echo foo');
        $p->disableOutput();
        $p->run();
        $p->enableOutput();
        $p->disableOutput();
        $this->assertTrue($p->isOutputDisabled());
    }

    public function testDisableOutputWhileIdleTimeoutIsSet()
    {
        $process = $this->getProcess('foo');
        $process->setIdleTimeout(1);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Output cannot be disabled while an idle timeout is set.');

        $process->disableOutput();
    }

    public function testSetIdleTimeoutWhileOutputIsDisabled()
    {
        $process = $this->getProcess('foo');
        $process->disableOutput();

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('timeout cannot be set while the output is disabled.');

        $process->setIdleTimeout(1);
    }

    public function testSetNullIdleTimeoutWhileOutputIsDisabled()
    {
        $process = $this->getProcess('foo');
        $process->disableOutput();
        $this->assertSame($process, $process->setIdleTimeout(null));
    }

    #[DataProvider('provideOutputFetchingMethods')]
    public function testGetOutputWhileDisabled($fetchMethod)
    {
        $p = $this->getProcessForCode('sleep(41);');
        $p->disableOutput();
        $p->start();

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Output has been disabled.');

        $p->{$fetchMethod}();
    }

    public static function provideOutputFetchingMethods()
    {
        return [
            ['getOutput'],
            ['getIncrementalOutput'],
            ['getErrorOutput'],
            ['getIncrementalErrorOutput'],
        ];
    }

    public function testStopTerminatesProcessCleanly()
    {
        $process = $this->getProcessForCode('echo 123; sleep(42);');
        $process->run(static function () use ($process) {
            $process->stop();
        });
        $this->assertTrue(true, 'A call to stop() is not expected to cause wait() to throw a RuntimeException');
    }

    public function testKillSignalTerminatesProcessCleanly()
    {
        $process = $this->getProcessForCode('echo 123; sleep(43);');
        $process->run(static function () use ($process) {
            $process->signal(9); // SIGKILL
        });
        $this->assertTrue(true, 'A call to signal() is not expected to cause wait() to throw a RuntimeException');
    }

    public function testTermSignalTerminatesProcessCleanly()
    {
        $process = $this->getProcessForCode('echo 123; sleep(44);');
        $process->run(static function () use ($process) {
            $process->signal(15); // SIGTERM
        });
        $this->assertTrue(true, 'A call to signal() is not expected to cause wait() to throw a RuntimeException');
    }

    #[RequiresPhpExtension('pcntl')]
    #[RequiresPhpExtension('posix')]
    public function testWaitDoesNotThrowWhenTheProcessDiesFromAnEarlierSignal()
    {
        if (self::$sigchild) {
            $this->markTestSkipped('PHP is compiled with --enable-sigchild.');
        }

        $input = new InputStream();
        $process = $this->getProcessForCode('pcntl_sigprocmask(SIG_BLOCK, [SIGUSR2]); pcntl_signal(SIGUSR1, SIG_IGN); echo "ready"; fgets(STDIN); pcntl_sigprocmask(SIG_UNBLOCK, [SIGUSR2]); sleep(34);');
        $process->setInput($input);
        $process->start();
        $process->waitUntil(static fn ($type, $output) => str_contains($output, 'ready'));

        $process->signal(\SIGUSR2);
        $process->signal(\SIGUSR1);
        $input->write("\n");
        $process->wait();

        $this->assertSame(\SIGUSR2, $process->getTermSignal());
    }

    public static function responsesCodeProvider()
    {
        return [
            // expected output / getter / code to execute
            // [1,'getExitCode','exit(1);'],
            // [true,'isSuccessful','exit();'],
            ['output', 'getOutput', 'echo \'output\';'],
        ];
    }

    public static function pipesCodeProvider()
    {
        $variations = [
            'fwrite(STDOUT, $in = file_get_contents(\'php://stdin\')); fwrite(STDERR, $in);',
            'include \''.__DIR__.'/PipeStdinInStdoutStdErrStreamSelect.php\';',
        ];

        if ('\\' === \DIRECTORY_SEPARATOR) {
            // Avoid XL buffers on Windows because of https://bugs.php.net/65650
            $sizes = [1, 2, 4, 8];
        } else {
            $sizes = [1, 16, 64, 1024, 4096];
        }

        $codes = [];
        foreach ($sizes as $size) {
            foreach ($variations as $code) {
                $codes[] = [$code, $size];
            }
        }

        return $codes;
    }

    #[DataProvider('provideVariousIncrementals')]
    public function testIncrementalOutputDoesNotRequireAnotherCall($stream, $method)
    {
        $process = $this->getProcessForCode('$n = 0; while ($n < 3) { file_put_contents(\''.$stream.'\', $n, 1); $n++; usleep(1000); }', null, null, null, null);
        $process->start();
        $result = '';
        $limit = microtime(true) + 30;
        $expected = '012';

        while ($result !== $expected && microtime(true) < $limit) {
            $result .= $process->$method();
        }

        $this->assertSame($expected, $result);
        $process->stop();
    }

    public static function provideVariousIncrementals()
    {
        return [
            ['php://stdout', 'getIncrementalOutput'],
            ['php://stderr', 'getIncrementalErrorOutput'],
        ];
    }

    public function testIteratorInput()
    {
        $input = static function () {
            yield 'ping';
            yield 'pong';
        };

        $process = $this->getProcessForCode('stream_copy_to_stream(STDIN, STDOUT);', null, null, $input());
        $process->run();
        $this->assertSame('pingpong', $process->getOutput());
    }

    public function testIteratorStreamIsNotReopenedAfterPartialWrites()
    {
        $input = new class([str_repeat('12345678', 262144)]) extends \ArrayIterator {
            public function current(): mixed
            {
                $stream = fopen('php://memory', 'w+');
                fwrite($stream, parent::current());
                rewind($stream);

                return $stream;
            }
        };

        // Stop after one extra byte so reopening the stream cannot feed the child indefinitely.
        $process = $this->getProcessForCode('echo strlen(stream_get_contents(STDIN, 2097153));', null, null, $input);
        $process->mustRun();

        $this->assertSame('2097152', $process->getOutput());
    }

    public function testCheckingProcessStatusWhileReadingInputDoesNotSkipOrRepeatChunks()
    {
        $input = new class(['a', 'b', 'c']) extends \ArrayIterator {
            public ?Process $process = null;

            public function current(): mixed
            {
                $value = parent::current();
                if ($process = $this->process) {
                    $this->process = null;
                    $process->isRunning();
                }

                return $value;
            }
        };
        $process = $this->getProcessForCode('stream_copy_to_stream(STDIN, STDOUT);', null, null, $input);
        $input->process = $process;
        $process->mustRun();

        $this->assertSame('abc', $process->getOutput());
    }

    public function testIteratorInputDoesNotWaitForOutput()
    {
        $writes = [];
        $input = static function () use (&$writes) {
            for ($i = 0; $i < 20; ++$i) {
                $writes[] = microtime(true);
                yield 'x';
            }
        };

        $process = $this->getProcessForCode('while (!feof(STDIN)) { fread(STDIN, 1024); }', null, null, $input());
        $process->run();

        $this->assertCount(20, $writes);

        $waits = 0;
        for ($i = 1; $i < 20; ++$i) {
            if ($writes[$i] - $writes[$i - 1] >= 0.75 * Process::TIMEOUT_PRECISION) {
                ++$waits;
            }
        }
        $this->assertLessThan(4, $waits);
    }

    public function testInputReadFailureIsNotTreatedAsEndOfInput()
    {
        $stream = fopen('php://temp', 'w+');
        fwrite($stream, 'data');
        rewind($stream);
        $filter = new class extends \php_user_filter {
            public function filter($in, $out, &$consumed, bool $closing): int
            {
                while ($bucket = stream_bucket_make_writeable($in)) {
                    $consumed += $bucket->datalen;
                }

                return \PSFS_ERR_FATAL;
            }
        };
        stream_filter_register('process.read.failure', $filter::class);
        stream_filter_append($stream, 'process.read.failure', \STREAM_FILTER_READ);

        $process = $this->getProcessForCode('stream_get_contents(STDIN);', null, null, $stream);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Failed to read the process input stream.');
        $process->run();
    }

    public function testUnreadableInputDoesNotPreventRunningTheProcess()
    {
        $file = tempnam(sys_get_temp_dir(), 'sf_process_');
        $stream = fopen($file, 'w');

        set_error_handler(static fn () => true, \E_NOTICE);
        try {
            $process = $this->getProcessForCode('echo "done";', null, null, $stream);
            $process->run();
        } finally {
            restore_error_handler();
            fclose($stream);
            unlink($file);
        }

        $this->assertSame('done', $process->getOutput());
    }

    public function testSimpleInputStream()
    {
        $input = new InputStream();

        $process = $this->getProcessForCode('echo \'ping\'; echo fread(STDIN, 4); echo fread(STDIN, 4);');
        $process->setInput($input);

        $process->start(static function ($type, $data) use ($input) {
            if ('ping' === $data) {
                $input->write('pang');
            } elseif (!$input->isClosed()) {
                $input->write('pong');
                $input->close();
            }
        });

        $process->wait();
        $this->assertSame('pingpangpong', $process->getOutput());
    }

    public function testInputStreamRefilledWhileDraining()
    {
        $input = new InputStream();
        $input->write('first');
        $input->write('second');
        $input->write('third');
        $input->onEmpty(static function (InputStream $stream) {
            $stream->close();
        });

        $received = [];
        foreach ($input as $chunk) {
            $this->assertIsString($chunk);
            $received[] = $chunk;
            if ('second' === $chunk) {
                $input->write('fourth');
                $input->write('fifth');
            }
        }

        $this->assertSame(['first', 'second', 'third', 'fourth', 'fifth'], $received);
    }

    public function testInputStreamCanResumeAfterPartialConsumption()
    {
        $input = new InputStream();
        $input->write('first');
        $input->write('second');
        $input->write('third');
        $input->onEmpty(static function (InputStream $stream) {
            $stream->close();
        });

        foreach ($input as $chunk) {
            $this->assertSame('first', $chunk);
            break;
        }

        $iterator = $input->getIterator();
        $this->assertSame('second', $iterator->current());
        $iterator->next();
        $this->assertSame('third', $iterator->current());
        $iterator->next();
        $this->assertFalse($iterator->valid());
    }

    public function testInputStreamWithCallable()
    {
        $i = 0;
        $stream = fopen('php://memory', 'w+');
        $stream = static function () use ($stream, &$i) {
            if ($i < 3) {
                rewind($stream);
                fwrite($stream, ++$i);
                rewind($stream);

                return $stream;
            }

            return null;
        };

        $input = new InputStream();
        $input->onEmpty($stream);
        $input->write($stream());

        $process = $this->getProcessForCode('echo fread(STDIN, 3);');
        $process->setInput($input);
        $process->start(static function ($type, $data) use ($input) {
            $input->close();
        });

        $process->wait();
        $this->assertSame('123', $process->getOutput());
    }

    public function testInputStreamWithGenerator()
    {
        $input = new InputStream();
        $input->onEmpty(static function ($input) {
            yield 'pong';
            $input->close();
        });

        $process = $this->getProcessForCode('stream_copy_to_stream(STDIN, STDOUT);');
        $process->setInput($input);
        $process->start();
        $input->write('ping');
        $process->wait();
        $this->assertSame('pingpong', $process->getOutput());
    }

    public function testInputStreamClosedBeforeTheProcessStarts()
    {
        $input = new InputStream();
        $input->write('ping');
        $input->write('pong');
        $input->close();

        $process = $this->getProcessForCode('stream_copy_to_stream(STDIN, STDOUT);', null, null, $input, 10);
        $process->run();

        $this->assertSame('pingpong', $process->getOutput());
    }

    public function testInputStreamCanFeedAnotherProcess()
    {
        $input = new InputStream();

        foreach (['ping', 'pong'] as $data) {
            $process = $this->getProcessForCode('stream_copy_to_stream(STDIN, STDOUT);', null, null, $input, 10);
            $process->start();
            $input->write($data);
            $input->close();
            $process->wait();

            $this->assertSame($data, $process->getOutput());
        }
    }

    public function testProcessExitsDuringInputCallback()
    {
        $input = new InputStream();
        $process = $this->getProcessForCode('echo "done";', null, null, $input);
        $input->write('ping');
        $input->onEmpty(static function () use ($process) {
            while ($process->isRunning()) {
                usleep(1000);
            }
        });

        $process->mustRun();

        $this->assertSame('done', $process->getOutput());
    }

    public function testInputStreamOnEmpty()
    {
        $i = 0;
        $input = new InputStream();
        $input->onEmpty(static function () use (&$i) { ++$i; });

        $process = $this->getProcessForCode('echo 123; echo fread(STDIN, 1); echo 456;');
        $process->setInput($input);
        $process->start(static function ($type, $data) use ($input) {
            if ('123' === $data) {
                $input->close();
            }
        });
        $process->wait();

        $this->assertSame(0, $i, 'InputStream->onEmpty callback should be called only when the input *becomes* empty');
        $this->assertSame('123456', $process->getOutput());
    }

    #[DataProvider('provideOnEmptyResultsWithoutInput')]
    public function testTimeoutWhenInputStreamOnEmptyProvidesNoInput(\Closure $onEmpty)
    {
        $calls = 0;
        $input = new InputStream();
        $input->onEmpty(static function () use (&$calls, $onEmpty) {
            if (++$calls > 1000) {
                throw new \LogicException('The onEmpty callback is called in a busy loop.');
            }

            return $onEmpty();
        });
        $input->write('ping');

        $process = $this->getProcessForCode('echo fread(STDIN, 4); fread(STDIN, 1);');
        $process->setInput($input);
        $process->start();
        $process->waitUntil(static fn () => true);
        // Don't count the time that the child took to start
        $process->setTimeout(microtime(true) - $process->getStartTime() + 0.5);

        try {
            $process->wait();
            $this->fail('A ProcessTimedOutException should have been thrown.');
        } catch (ProcessTimedOutException) {
        }

        $this->assertSame('ping', $process->getOutput());
    }

    public static function provideOnEmptyResultsWithoutInput(): iterable
    {
        yield 'empty iterator' => [static fn () => new \ArrayIterator([])];
        yield 'empty generator' => [static fn () => yield from []];
        yield 'empty string' => [static fn () => ''];
        yield 'null' => [static fn () => null];
    }

    public function testReadingBothOutputsDoesNotConsumeTheIterator()
    {
        $process = $this->getProcessForCode('echo "result"; fwrite(STDERR, "warning");');
        $process->run();

        $this->assertSame('result', $process->getOutput());
        $this->assertSame('warning', $process->getErrorOutput());
        $this->assertSame([Process::OUT => 'result', Process::ERR => 'warning'], iterator_to_array($process));
        $this->assertSame([], iterator_to_array($process));
    }

    public function testIteratorOutput()
    {
        $input = new InputStream();

        $process = $this->getProcessForCode('fwrite(STDOUT, 123); fwrite(STDERR, 234); flush(); usleep(10000); fwrite(STDOUT, fread(STDIN, 3)); fwrite(STDERR, 456);');
        $process->setInput($input);
        $process->start();
        $output = [];

        foreach ($process as $type => $data) {
            $output[] = [$type, $data];
            break;
        }
        $this->assertCount(1, $output);

        $input->write(345);

        foreach ($process as $type => $data) {
            $output[] = [$type, $data];
        }

        $this->assertSame('', $process->getOutput());
        $this->assertFalse($process->isRunning());

        if ('\\' === \DIRECTORY_SEPARATOR) {
            // Output files are polled on Windows, so the order of chunks across stdout and stderr is not preserved
            $streams = [$process::OUT => '', $process::ERR => ''];
            foreach ($output as [$type, $data]) {
                $streams[$type] .= $data;
            }
            $this->assertSame([$process::OUT => '123345', $process::ERR => '234456'], $streams);

            return;
        }

        $expectedOutput = [
            [$process::OUT, '123'],
            [$process::ERR, '234'],
            [$process::OUT, '345'],
            [$process::ERR, '456'],
        ];
        $this->assertSame($expectedOutput, $output);
    }

    public function testIteratorOutputComesInBoundedPiecesWhenWrittenFasterThanRead()
    {
        if ('\\' === \DIRECTORY_SEPARATOR) {
            $this->markTestSkipped('Output files are polled on Windows, so the size of a piece depends on the time between two polls.');
        }

        $process = $this->getProcessForCode('echo str_repeat("*", 8 << 20);');
        $process->start();

        $total = $max = 0;
        foreach ($process as $data) {
            $total += \strlen($data);
            $max = max($max, \strlen($data));
        }

        $this->assertSame(8 << 20, $total);
        // a piece stops growing once it reaches 1 MiB, the read that crosses that size can add up to one chunk
        $this->assertLessThan((1 << 20) + PipesInterface::CHUNK_SIZE, $max);
    }

    public function testNonBlockingNorClearingIteratorOutput()
    {
        $input = new InputStream();

        $process = $this->getProcessForCode('fwrite(STDOUT, fread(STDIN, 3));');
        $process->setInput($input);
        $process->start();
        $output = [];

        foreach ($process->getIterator($process::ITER_NON_BLOCKING | $process::ITER_KEEP_OUTPUT) as $type => $data) {
            $output[] = [$type, $data];
            break;
        }
        $expectedOutput = [
            [$process::OUT, ''],
        ];
        $this->assertSame($expectedOutput, $output);

        $input->write(123);

        foreach ($process->getIterator($process::ITER_NON_BLOCKING | $process::ITER_KEEP_OUTPUT) as $type => $data) {
            if ('' !== $data) {
                $output[] = [$type, $data];
            }
        }

        $this->assertSame('123', $process->getOutput());
        $this->assertFalse($process->isRunning());

        $expectedOutput = [
            [$process::OUT, ''],
            [$process::OUT, '123'],
        ];
        $this->assertSame($expectedOutput, $output);
    }

    public function testChainedProcesses()
    {
        $p1 = $this->getProcessForCode('fwrite(STDERR, 123); fwrite(STDOUT, 456);');
        $p2 = $this->getProcessForCode('stream_copy_to_stream(STDIN, STDOUT);');
        $p2->setInput($p1);

        $p1->start();
        $p2->run();

        $this->assertSame('123', $p1->getErrorOutput());
        $this->assertSame('', $p1->getOutput());
        $this->assertSame('', $p2->getErrorOutput());
        $this->assertSame('456', $p2->getOutput());
    }

    public function testSetBadEnv()
    {
        $process = $this->getProcess('echo hello');
        $process->setEnv(['bad%%' => '123']);

        $process->run();

        $this->assertSame('hello'.\PHP_EOL, $process->getOutput());
        $this->assertSame('', $process->getErrorOutput());
    }

    public function testEnvBackupDoesNotDeleteExistingVars()
    {
        putenv('existing_var=foo');
        $_ENV['existing_var'] = 'foo';
        $process = $this->getProcess('php -r "echo getenv(\'new_test_var\');"');
        $process->setEnv(['existing_var' => 'bar', 'new_test_var' => 'foo']);

        $process->run();

        $this->assertSame('foo', $process->getOutput());
        $this->assertSame('foo', getenv('existing_var'));
        $this->assertFalse(getenv('new_test_var'));

        putenv('existing_var');
        unset($_ENV['existing_var']);
    }

    public function testEnvIsInherited()
    {
        $process = $this->getProcessForCode('echo serialize($_SERVER);', null, ['BAR' => 'BAZ', 'EMPTY' => '']);

        putenv('FOO=BAR');
        $_ENV['FOO'] = 'BAR';

        $process->run();

        $expected = ['BAR' => 'BAZ', 'EMPTY' => '', 'FOO' => 'BAR'];
        $env = array_intersect_key(unserialize($process->getOutput()), $expected);

        $this->assertEquals($expected, $env);

        putenv('FOO');
        unset($_ENV['FOO']);
    }

    #[DataProvider('provideSymfonyDotenvVarsPassedToSubprocess')]
    public function testSymfonyDotenvVarsDoesNotListExplicitlyPassedVars(?array $constructorEnv, array $startEnv, string|false $expected)
    {
        putenv('SYMFONY_DOTENV_VARS=FOO,BAR,BAZ');
        $_ENV['SYMFONY_DOTENV_VARS'] = 'FOO,BAR,BAZ';

        try {
            $process = $this->getProcessForCode('echo var_export(getenv("SYMFONY_DOTENV_VARS"), true);', null, $constructorEnv);
            $process->start(null, $startEnv);
            $process->wait();

            $this->assertTrue($process->isSuccessful(), $process->getErrorOutput());
            $this->assertSame(var_export($expected, true), $process->getOutput());
        } finally {
            putenv('SYMFONY_DOTENV_VARS');
            unset($_ENV['SYMFONY_DOTENV_VARS']);
        }
    }

    public static function provideSymfonyDotenvVarsPassedToSubprocess()
    {
        yield 'inherited as is' => [null, [], 'FOO,BAR,BAZ'];
        yield 'var passed to the constructor' => [['FOO' => 'explicit'], [], 'BAR,BAZ'];
        yield 'var passed to start()' => [null, ['BAR' => 'explicit'], 'FOO,BAZ'];
        yield 'var removed explicitly' => [['BAZ' => false], [], 'FOO,BAR'];
        yield 'unrelated var' => [['QUX' => 'explicit'], [], 'FOO,BAR,BAZ'];
        yield 'all vars passed' => [['FOO' => 'a', 'BAR' => 'b', 'BAZ' => 'c'], [], ''];
        yield 'SYMFONY_DOTENV_VARS passed explicitly' => [['FOO' => 'explicit', 'SYMFONY_DOTENV_VARS' => 'FOO'], [], 'FOO'];
        yield 'SYMFONY_DOTENV_VARS removed explicitly' => [['SYMFONY_DOTENV_VARS' => false], [], false];
    }

    public function testGetCommandLine()
    {
        $p = new Process(['/usr/bin/php']);

        $expected = '\\' === \DIRECTORY_SEPARATOR ? '/usr/bin/php' : "'/usr/bin/php'";
        $this->assertSame($expected, $p->getCommandLine());

        $p = new Process(['cd', '/d']);

        $expected = '\\' === \DIRECTORY_SEPARATOR ? 'cd /d' : "'cd' '/d'";
        $this->assertSame($expected, $p->getCommandLine());
    }

    #[DataProvider('provideEscapeArgument')]
    public function testEscapeArgument($arg)
    {
        $p = new Process([self::$phpBin, '-r', 'echo $argv[1];', $arg]);
        $p->run();

        $this->assertSame((string) $arg, $p->getOutput());
    }

    public function testRawCommandLine()
    {
        $p = Process::fromShellCommandline(\sprintf('"%s" -r %s "a" "" "b"', self::$phpBin, escapeshellarg('print_r($argv);')));
        $p->run();

        $expected = "Array\n(\n    [0] => -\n    [1] => a\n    [2] => \n    [3] => b\n)\n";
        $this->assertSame($expected, str_replace('Standard input code', '-', $p->getOutput()));
    }

    public static function provideEscapeArgument()
    {
        yield ['a"b%c%'];
        yield ['a"b^c^'];
        yield ["a\nb'c"];
        yield ['a^b c!'];
        yield ["a!b\tc"];
        yield ['a\\\\"\\"'];
        yield ['éÉèÈàÀöä'];
        yield [null];
        yield [1];
        yield [1.1];
    }

    public function testMsysEscapingOnWindows()
    {
        if ('\\' !== \DIRECTORY_SEPARATOR) {
            $this->markTestSkipped('This test is for Windows platform only');
        }

        file_put_contents('=foo.txt', 'This is a test file.');

        try {
            $p = $this->getProcess(['type', substr_replace(getcwd(), '=foo.txt', 2)]);
            $p->mustRun();

            $this->assertSame('This is a test file.', $p->getOutput());
        } finally {
            unlink('=foo.txt');
        }

        $this->assertSame(\sprintf('type "%s=foo.txt"', substr(getcwd(), 0, 2)), $p->getCommandLine());
    }

    public function testPreparedCommand()
    {
        $p = Process::fromShellCommandline('echo "${:abc}"DEF');
        $p->run(null, ['abc' => 'ABC']);

        $this->assertSame('ABCDEF', rtrim($p->getOutput()));
    }

    public function testPreparedCommandMulti()
    {
        $p = Process::fromShellCommandline('echo "${:abc}""${:def}"');
        $p->run(null, ['abc' => 'ABC', 'def' => 'DEF']);

        $this->assertSame('ABCDEF', rtrim($p->getOutput()));
    }

    public function testPreparedCommandWithQuoteInIt()
    {
        $p = Process::fromShellCommandline('php -r "${:code}" "${:def}"');
        $p->run(null, ['code' => 'echo $argv[1];', 'def' => '"DEF"']);

        $this->assertSame('"DEF"', rtrim($p->getOutput()));
    }

    public function testPreparedCommandWithMissingValue()
    {
        $p = Process::fromShellCommandline('echo "${:abc}"');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Command line is missing a value for parameter "abc": echo "${:abc}"');

        $p->run(null, ['bcd' => 'BCD']);
    }

    public function testPreparedCommandWithNoValues()
    {
        $p = Process::fromShellCommandline('echo "${:abc}"');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Command line is missing a value for parameter "abc": echo "${:abc}"');

        $p->run(null, []);
    }

    public function testEnvArgument()
    {
        $cmd = '\\' === \DIRECTORY_SEPARATOR ? 'echo !FOO! !BAR! !BAZ!' : 'echo $FOO $BAR $BAZ';
        $p = Process::fromShellCommandline($cmd);
        $this->assertSame([], $p->getEnv());

        $env = ['FOO' => 'Foo', 'BAR' => 'Bar'];
        $p = Process::fromShellCommandline($cmd, null, $env);
        $p->run(null, ['BAR' => 'baR', 'BAZ' => 'baZ']);

        $this->assertSame('Foo baR baZ', rtrim($p->getOutput()));
        $this->assertSame($env, $p->getEnv());
    }

    public function testEnvNonScalarValuesAreIgnored()
    {
        $_ENV['BAD_ARRAY_ENV'] = ['foo', 'bar'];
        $_ENV['BAD_OBJECT_ENV'] = new \stdClass();

        try {
            $process = $this->getProcessForCode('echo "OK";');
            $process->mustRun();

            $this->assertSame('OK', $process->getOutput());
        } finally {
            unset($_ENV['BAD_ARRAY_ENV'], $_ENV['BAD_OBJECT_ENV']);
        }
    }

    public function testEnvVarNamesCastToString()
    {
        $process = $this->getProcess('echo hello');
        $process->setEnv([123 => 'value']);

        $process->run();

        $this->assertSame('hello'.\PHP_EOL, $process->getOutput());
    }

    public function testEnvVarNamesWithEqualsSigns()
    {
        $process = $this->getProcess('echo hello');
        $process->setEnv(['VAR=NAME' => 'value']);

        $process->run();

        $this->assertSame('hello'.\PHP_EOL, $process->getOutput());
    }

    public function testEnvVarNamesWithNullBytes()
    {
        $process = $this->getProcess('echo hello');
        $process->setEnv(["VAR\0NAME" => 'value']);

        $process->run();

        $this->assertSame('hello'.\PHP_EOL, $process->getOutput());
    }

    public function testEnvVarNamesEmpty()
    {
        $process = $this->getProcess('echo hello');
        $process->setEnv(['' => 'value']);

        $process->run();

        $this->assertSame('hello'.\PHP_EOL, $process->getOutput());
    }

    public function testWaitStoppedDeadProcess()
    {
        $process = $this->getProcess(self::$phpBin.' '.__DIR__.'/ErrorProcessInitiator.php -e '.self::$phpBin);
        $process->start();
        $process->setTimeout(20);
        $process->wait();
        $this->assertFalse($process->isRunning());

        if ('\\' !== \DIRECTORY_SEPARATOR && !\Closure::bind(fn () => $this->isSigchildEnabled(), $process, $process)()) {
            $this->assertSame(0, $process->getExitCode());
        }
    }

    public function testEnvCaseInsensitiveOnWindows()
    {
        $p = $this->getProcessForCode('print_r([$_SERVER[\'PATH\'] ?? 1, $_SERVER[\'Path\'] ?? 2]);', null, ['PATH' => 'bar/baz']);
        $p->run(null, ['Path' => 'foo/bar']);

        if ('\\' === \DIRECTORY_SEPARATOR) {
            $this->assertSame('Array ( [0] => 1 [1] => foo/bar )', preg_replace('/\s++/', ' ', trim($p->getOutput())));
        } else {
            $this->assertSame('Array ( [0] => bar/baz [1] => foo/bar )', preg_replace('/\s++/', ' ', trim($p->getOutput())));
        }
    }

    public function testMultipleCallsToProcGetStatus()
    {
        $process = $this->getProcess('echo foo');
        $process->start(static fn () => $process->isRunning());
        while ($process->isRunning()) {
            usleep(1000);
        }
        $this->assertSame(0, $process->getExitCode());
    }

    public function testFailingProcessWithMultipleCallsToProcGetStatus()
    {
        $process = $this->getProcess('exit 123');
        $process->start(static fn () => $process->isRunning());
        while ($process->isRunning()) {
            usleep(1000);
        }
        $this->assertSame(123, $process->getExitCode());
    }

    #[Group('slow')]
    public function testLongRunningProcessWithMultipleCallsToProcGetStatus()
    {
        $process = $this->getProcess('sleep 1 && echo "done" && php -r "exit(0);"');
        $process->start(static fn () => $process->isRunning());
        while ($process->isRunning()) {
            usleep(1000);
        }
        $this->assertSame(0, $process->getExitCode());
    }

    #[Group('slow')]
    public function testLongRunningProcessWithMultipleCallsToProcGetStatusError()
    {
        $process = $this->getProcess('sleep 1 && echo "failure" && php -r "exit(123);"');
        $process->start(static fn () => $process->isRunning());
        while ($process->isRunning()) {
            usleep(1000);
        }
        $this->assertSame(123, $process->getExitCode());
    }

    #[Group('transient-on-windows')]
    public function testNotTerminableInputPipe()
    {
        $process = $this->getProcess('echo foo');
        $process->setInput(\STDIN);
        $process->start();
        $process->setTimeout(2);
        $process->wait();
        $this->assertFalse($process->isRunning());
    }

    public function testIgnoringSignal()
    {
        if (!\function_exists('pcntl_signal')) {
            $this->markTestSkipped('pnctl extension is required.');
        }

        $process = $this->getProcess(['sleep', '10']);
        $process->setIgnoredSignals([\SIGTERM]);

        $process->start();
        $process->stop(0.2);

        $this->assertNotSame(\SIGTERM, $process->getTermSignal());
    }

    // This test ensure that the previous test is reliable, in case of the sleep command ignoring the SIGTERM signal
    public function testNotIgnoringSignal()
    {
        if (!\function_exists('pcntl_signal')) {
            $this->markTestSkipped('pnctl extension is required.');
        }

        $process = $this->getProcess(['sleep', '10']);

        $process->start();
        $process->stop(0.2);

        $this->assertSame(\SIGTERM, $process->getTermSignal());
    }

    #[RequiresPhpExtension('pcntl')]
    #[RequiresPhpExtension('posix')]
    #[TestWith([false])]
    #[TestWith([true])]
    public function testOutputAfterSignalInterruptsWait(bool $stop)
    {
        $process = $this->getProcessForCode(\sprintf('usleep(100000); posix_kill(%d, SIGUSR1); usleep(500000); echo "done";', getmypid()));
        $previousSignalHandler = pcntl_signal_get_handler(\SIGUSR1);
        $previousAsync = pcntl_async_signals(true);
        $signaled = false;
        pcntl_signal(\SIGUSR1, static function () use ($process, $stop, &$signaled) {
            $signaled = true;
            if ($stop) {
                $process->stop(0);
            }
        });

        try {
            $process->run();
            $this->assertTrue($signaled);
            $this->assertSame($stop ? '' : 'done', $process->getOutput());
        } finally {
            pcntl_async_signals($previousAsync);
            pcntl_signal(\SIGUSR1, $previousSignalHandler);
        }
    }

    #[RequiresPhpExtension('pcntl')]
    #[RequiresPhpExtension('posix')]
    public function testErrorHandlerIsRestoredWhenWaitIsInterruptedByException()
    {
        $process = $this->getProcessForCode(\sprintf('usleep(100000); posix_kill(%d, SIGUSR1); sleep(5);', getmypid()));

        $expectedHandler = static fn () => false;
        set_error_handler($expectedHandler);
        $previousSignalHandler = pcntl_signal_get_handler(\SIGUSR1);
        $previousAsync = pcntl_async_signals(true);
        pcntl_signal(\SIGUSR1, static function () {
            throw new \RuntimeException('Signal interrupted wait.');
        });

        try {
            $process->run();
            $this->fail('Expected RuntimeException from signal handler.');
        } catch (\RuntimeException $e) {
            $this->assertSame('Signal interrupted wait.', $e->getMessage());
            $activeHandler = set_error_handler(null);
            restore_error_handler();
            $this->assertSame($expectedHandler, $activeHandler);
        } finally {
            pcntl_async_signals($previousAsync);
            pcntl_signal(\SIGUSR1, $previousSignalHandler);
            restore_error_handler();
        }
    }

    public function testPathResolutionOnWindows()
    {
        if ('\\' !== \DIRECTORY_SEPARATOR) {
            $this->markTestSkipped('This test is for Windows platform only');
        }

        $process = $this->getProcess(['where']);

        $this->assertSame('C:\\Windows\\system32\\where.EXE', $process->getCommandLine());
    }

    public function testDestructUnstartedProcessWithCreateNewConsole()
    {
        $process = new Process([self::$phpBin, '-r', 'echo "ok";']);
        $process->setOptions(['create_new_console' => true]);
        unset($process);

        $this->addToAssertionCount(1);
    }

    private function getProcess(string|array $commandline, ?string $cwd = null, ?array $env = null, mixed $input = null, ?int $timeout = 60): Process
    {
        if (\is_string($commandline)) {
            $process = Process::fromShellCommandline($commandline, $cwd, $env, $input, $timeout);
        } else {
            $process = new Process($commandline, $cwd, $env, $input, $timeout);
        }

        self::$process?->stop(0);

        return self::$process = $process;
    }

    private function getProcessForCode(string $code, ?string $cwd = null, ?array $env = null, $input = null, ?int $timeout = 60): Process
    {
        return $this->getProcess([self::$phpBin, '-r', $code], $cwd, $env, $input, $timeout);
    }
}

class NonStringifiable
{
}
