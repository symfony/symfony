<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Console\Tests\SignalRegistry;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresOperatingSystemFamily;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Exception\RuntimeException;
use Symfony\Component\Console\Helper\QuestionHelper;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;
use Symfony\Component\Console\Question\Question;
use Symfony\Component\Console\SignalRegistry\SignalMap;
use Symfony\Component\Console\SignalRegistry\SignalRegistry;

#[RequiresOperatingSystemFamily('Windows')]
class SignalRegistryWindowsTest extends TestCase
{
    private const STATUS_CONTROL_C_EXIT = -1073741510;

    public function testOnlySigintIsSupported()
    {
        $this->assertTrue(SignalRegistry::isSupported(2));
        $this->assertFalse(SignalRegistry::isSupported(15));
        $this->assertFalse(SignalRegistry::isSupported());
        $this->assertSame('SIGINT', SignalMap::getSignalName(2));
        $this->assertNull(SignalMap::getSignalName(15));
    }

    public function testRegisteringAnotherSignalThrows()
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Signal "15" is not supported.');

        (new SignalRegistry())->register(15, static fn () => null);
    }

    public function testAlarmsAreNotSupported()
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Alarms are not supported.');

        (new Application())->setAlarmInterval(1);
    }

    public function testHandlersAreScoped()
    {
        $outer = new SignalRegistry();
        $inner = new SignalRegistry();

        $outer->pushCurrentHandlers();
        $outer->register(2, static fn () => null);
        $this->assertSame([$outer, 'handle'], SignalRegistry::getHandler(2));

        $inner->pushCurrentHandlers();
        $inner->register(2, static fn () => null);
        $this->assertSame([$inner, 'handle'], SignalRegistry::getHandler(2));

        $inner->popPreviousHandlers();
        $this->assertSame([$outer, 'handle'], SignalRegistry::getHandler(2));

        $outer->popPreviousHandlers();
        $this->assertSame(0, SignalRegistry::getHandler(2));
    }

    public function testHandlerIsSuspendedWhileAskingAQuestion()
    {
        $registry = new SignalRegistry();
        $registry->pushCurrentHandlers();
        $registry->register(2, static fn () => null);

        $stream = fopen('php://memory', 'r+');
        fwrite($stream, "foo\n");
        rewind($stream);
        $input = new ArrayInput([]);
        $input->setStream($stream);

        $handler = null;
        $question = (new Question('?'))->setNormalizer(static function ($answer) use (&$handler) {
            $handler = SignalRegistry::getHandler(2);

            return $answer;
        });

        try {
            $this->assertSame('foo', (new QuestionHelper())->ask($input, new NullOutput(), $question));
            $this->assertSame(0, $handler);
            $this->assertSame([$registry, 'handle'], SignalRegistry::getHandler(2));
        } finally {
            $registry->popPreviousHandlers();
        }
    }

    #[DataProvider('provideModes')]
    public function testCtrlBreak(string $mode, int $expectedExitCode, string $expectedOutput)
    {
        // Ctrl+C can only be sent to all the processes of a console, Ctrl+Break can target the group of the child process
        $process = proc_open([\PHP_BINARY, __DIR__.'/../Fixtures/application_windows_ctrl_c.php', $mode], [1 => ['pipe', 'w']], $pipes, null, null, ['create_process_group' => true]);
        $output = '';

        while (!str_contains($output, 'READY') && false !== $line = fgets($pipes[1])) {
            $output .= $line;
        }

        $this->assertTrue(sapi_windows_generate_ctrl_event(\PHP_WINDOWS_EVENT_CTRL_BREAK, proc_get_status($process)['pid']));

        $output .= stream_get_contents($pipes[1]);
        fclose($pipes[1]);

        $this->assertSame($expectedExitCode, proc_close($process));
        $this->assertSame($expectedOutput, preg_replace('/\s+/', ' ', trim($output)));
    }

    public static function provideModes(): iterable
    {
        yield 'the command handles the signal and goes on' => ['handle', 0, 'READY received 1'];
        yield 'the command exits' => ['exit', 130, 'READY'];
        yield 'the command does not subscribe' => ['not-subscribed', self::STATUS_CONTROL_C_EXIT, 'READY'];
        yield 'the command is finished' => ['after', self::STATUS_CONTROL_C_EXIT, 'received 0 READY'];
    }
}
