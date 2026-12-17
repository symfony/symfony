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
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\SignalRegistry\SignalRegistry;

#[RequiresPhpExtension('pcntl')]
class SignalRegistryTest extends TestCase
{
    protected function tearDown(): void
    {
        pcntl_async_signals(false);
        pcntl_alarm(0);
        // We reset all signals to their default value to avoid side effects
        pcntl_signal(\SIGINT, \SIG_DFL);
        pcntl_signal(\SIGTERM, \SIG_DFL);
        pcntl_signal(\SIGUSR1, \SIG_DFL);
        pcntl_signal(\SIGUSR2, \SIG_DFL);
        pcntl_signal(\SIGALRM, \SIG_DFL);
    }

    public function testOneCallbackForASignalSignalIsHandled()
    {
        $signalRegistry = new SignalRegistry();

        $isHandled = false;
        $signalRegistry->register(\SIGUSR1, static function () use (&$isHandled): void {
            $isHandled = true;
        });

        posix_kill(posix_getpid(), \SIGUSR1);

        $this->assertTrue($isHandled);
    }

    public function testTwoCallbacksForASignalBothCallbacksAreCalled()
    {
        $signalRegistry = new SignalRegistry();

        $isHandled1 = false;
        $signalRegistry->register(\SIGUSR1, static function () use (&$isHandled1): void {
            $isHandled1 = true;
        });

        $isHandled2 = false;
        $signalRegistry->register(\SIGUSR1, static function () use (&$isHandled2): void {
            $isHandled2 = true;
        });

        posix_kill(posix_getpid(), \SIGUSR1);

        $this->assertTrue($isHandled1);
        $this->assertTrue($isHandled2);
    }

    public function testTwoSignalsSignalsAreHandled()
    {
        $signalRegistry = new SignalRegistry();

        $isHandled1 = false;
        $isHandled2 = false;

        $signalRegistry->register(\SIGUSR1, static function () use (&$isHandled1): void {
            $isHandled1 = true;
        });

        posix_kill(posix_getpid(), \SIGUSR1);

        $this->assertTrue($isHandled1);
        $this->assertFalse($isHandled2);

        $signalRegistry->register(\SIGUSR2, static function () use (&$isHandled2): void {
            $isHandled2 = true;
        });

        posix_kill(posix_getpid(), \SIGUSR2);

        $this->assertTrue($isHandled2);
    }

    public function testTwoCallbacksForASignalPreviousAndRegisteredCallbacksWereCalled()
    {
        $signalRegistry = new SignalRegistry();

        $isHandled1 = false;
        pcntl_signal(\SIGUSR1, static function () use (&$isHandled1): void {
            $isHandled1 = true;
        });

        $isHandled2 = false;
        $signalRegistry->register(\SIGUSR1, static function () use (&$isHandled2): void {
            $isHandled2 = true;
        });

        posix_kill(posix_getpid(), \SIGUSR1);

        $this->assertTrue($isHandled1);
        $this->assertTrue($isHandled2);
    }

    public function testTwoCallbacksForASignalPreviousCallbackFromAnotherRegistry()
    {
        $signalRegistry1 = new SignalRegistry();

        $isHandled1 = false;
        $signalRegistry1->register(\SIGUSR1, static function () use (&$isHandled1): void {
            $isHandled1 = true;
        });

        $signalRegistry2 = new SignalRegistry();

        $isHandled2 = false;
        $signalRegistry2->register(\SIGUSR1, static function () use (&$isHandled2): void {
            $isHandled2 = true;
        });

        posix_kill(posix_getpid(), \SIGUSR1);

        $this->assertTrue($isHandled1);
        $this->assertTrue($isHandled2);
    }

    public function testPushPopIsolatesHandlers()
    {
        $registry = new SignalRegistry();

        $signal = \SIGUSR1;

        $handler1 = static function (): void {};
        $handler2 = static function (): void {};

        $registry->pushCurrentHandlers();
        $registry->register($signal, $handler1);

        $this->assertCount(1, $this->getHandlersForSignal($registry, $signal));

        $registry->pushCurrentHandlers();
        $registry->register($signal, $handler2);

        $this->assertCount(1, $this->getHandlersForSignal($registry, $signal));
        $this->assertSame([$handler2], $this->getHandlersForSignal($registry, $signal));

        $registry->popPreviousHandlers();

        $this->assertCount(1, $this->getHandlersForSignal($registry, $signal));
        $this->assertSame([$handler1], $this->getHandlersForSignal($registry, $signal));

        $registry->popPreviousHandlers();

        $this->assertCount(0, $this->getHandlersForSignal($registry, $signal));
    }

    public function testPushCurrentHandlersRestoresOriginalHandler()
    {
        $registry = new SignalRegistry();

        $previousHandlerCalled = false;
        pcntl_signal(\SIGUSR1, static function () use (&$previousHandlerCalled): void {
            $previousHandlerCalled = true;
        });

        $registeredHandlerCalled = false;
        $registry->register(\SIGUSR1, static function () use (&$registeredHandlerCalled): void {
            $registeredHandlerCalled = true;
        });

        $registry->pushCurrentHandlers();

        posix_kill(posix_getpid(), \SIGUSR1);

        $this->assertTrue($previousHandlerCalled);
        $this->assertFalse($registeredHandlerCalled);
    }

    public function testPopPreviousHandlersRestoresPreviousOsHandler()
    {
        $registry = new SignalRegistry();

        $outerHandlerCalled = false;
        $registry->register(\SIGUSR1, static function () use (&$outerHandlerCalled): void {
            $outerHandlerCalled = true;
        });

        $registry->pushCurrentHandlers();

        $innerHandlerCalled = false;
        $registry->register(\SIGUSR2, static function () use (&$innerHandlerCalled): void {
            $innerHandlerCalled = true;
        });

        $registry->popPreviousHandlers();

        posix_kill(posix_getpid(), \SIGUSR1);

        $this->assertTrue($outerHandlerCalled);
        $this->assertFalse($innerHandlerCalled);
    }

    public function testPopPreviousHandlersRestoresPreviousOsHandlerForSameSignal()
    {
        $registry = new SignalRegistry();

        $outerHandlerCalled = false;
        $registry->register(\SIGUSR1, static function () use (&$outerHandlerCalled): void {
            $outerHandlerCalled = true;
        });

        $registry->pushCurrentHandlers();

        $innerHandlerCalled = false;
        $registry->register(\SIGUSR1, static function () use (&$innerHandlerCalled): void {
            $innerHandlerCalled = true;
        });

        $registry->popPreviousHandlers();

        posix_kill(posix_getpid(), \SIGUSR1);

        $this->assertTrue($outerHandlerCalled);
        $this->assertFalse($innerHandlerCalled);
    }

    public function testRestoreOriginalOnEmptyAfterPop()
    {
        if (!\extension_loaded('pcntl')) {
            $this->markTestSkipped('PCNTL extension required');
        }

        $registry = new SignalRegistry();

        $signal = \SIGUSR2;

        $original = pcntl_signal_get_handler($signal);

        $handler = static function (): void {};

        $registry->pushCurrentHandlers();
        $registry->register($signal, $handler);

        $this->assertNotEquals($original, pcntl_signal_get_handler($signal));

        $registry->popPreviousHandlers();

        $this->assertEquals($original, pcntl_signal_get_handler($signal));
    }

    public function testPopPreviousHandlersCancelsThePendingAlarm()
    {
        $registry = new SignalRegistry();
        $registry->pushCurrentHandlers();
        $registry->register(\SIGALRM, static function (): void {});
        $registry->scheduleAlarm(600);

        $registry->popPreviousHandlers();

        $this->assertSame(\SIG_DFL, pcntl_signal_get_handler(\SIGALRM));
        $this->assertSame(0, pcntl_alarm(0));
    }

    public function testPopPreviousHandlersKeepsThePendingAlarmOfTheOuterScope()
    {
        $registry = new SignalRegistry();
        $registry->pushCurrentHandlers();
        $registry->register(\SIGALRM, static function (): void {});
        $registry->scheduleAlarm(600);

        $registry->pushCurrentHandlers();
        $registry->register(\SIGALRM, static function (): void {});
        $registry->popPreviousHandlers();

        $this->assertGreaterThan(0, pcntl_alarm(0));
    }

    public function testPopPreviousHandlersKeepsThePendingAlarmOfAScopeFurtherOut()
    {
        $registry = new SignalRegistry();
        $registry->pushCurrentHandlers();
        $registry->register(\SIGALRM, static function (): void {});
        $registry->scheduleAlarm(600);

        $registry->pushCurrentHandlers();
        $registry->register(\SIGUSR1, static function (): void {});

        $registry->pushCurrentHandlers();
        $registry->register(\SIGALRM, static function (): void {});
        $registry->popPreviousHandlers();

        $this->assertGreaterThan(0, pcntl_alarm(0));
    }

    public function testPopPreviousHandlersKeepsThePendingAlarmOfAnotherRegistry()
    {
        $outerRegistry = new SignalRegistry();
        $outerRegistry->pushCurrentHandlers();
        $outerRegistry->register(\SIGALRM, static function (): void {});
        $outerRegistry->scheduleAlarm(600);

        $innerRegistry = new SignalRegistry();
        $innerRegistry->pushCurrentHandlers();
        $innerRegistry->register(\SIGALRM, static function (): void {});
        $innerRegistry->scheduleAlarm(600);
        $innerRegistry->popPreviousHandlers();

        $this->assertSame([$outerRegistry, 'handle'], pcntl_signal_get_handler(\SIGALRM));
        $this->assertGreaterThan(0, pcntl_alarm(0));
    }

    public function testPopPreviousHandlersKeepsAnAlarmItDidNotSchedule()
    {
        pcntl_alarm(600);

        $registry = new SignalRegistry();
        $registry->pushCurrentHandlers();
        $registry->register(\SIGALRM, static function (): void {});
        $registry->popPreviousHandlers();

        $this->assertGreaterThan(0, pcntl_alarm(0));
    }

    #[DataProvider('provideAutoloaders')]
    public function testAlarmInterruptingAnAutoloadIsRetried(callable $autoloader, string $trigger)
    {
        $signalRegistry = new SignalRegistry();

        $isHandled = false;
        $signalRegistry->register(\SIGALRM, static function () use (&$isHandled): void {
            $isHandled = true;
        });

        $class = __NAMESPACE__.'\\AutoloadedDuringAlarm'.bin2hex(random_bytes(4));
        spl_autoload_register($autoloader);
        try {
            $trigger($class);

            $this->assertFalse($isHandled);
            $this->assertSame(1, pcntl_alarm(0));
        } finally {
            spl_autoload_unregister($autoloader);
            pcntl_alarm(0);
        }
        $this->assertTrue(class_exists($class, false));
    }

    public static function provideAutoloaders(): iterable
    {
        yield 'object method' => [[new class {
            public function loadClass(string $class): void
            {
                SignalRegistryTest::loadClassDuringAlarm($class);
            }
        }, 'loadClass'], 'class_exists'];

        yield 'static method' => [[self::class, 'loadClassDuringAlarm'], 'class_exists'];

        yield 'invokable object' => [new class {
            public function __invoke(string $class): void
            {
                SignalRegistryTest::loadClassDuringAlarm($class);
            }
        }, 'class_exists'];

        yield 'spl_autoload_call()' => [static function (string $class): void {
            self::loadClassDuringAlarm($class);
        }, 'spl_autoload_call'];

        yield 'closure' => [static function (string $class): void {
            self::loadClassDuringAlarm($class);
        }, 'class_exists'];
    }

    public function testAlarmInterruptingAnEngineCallbackIsHandled()
    {
        $signalRegistry = new SignalRegistry();

        $isHandled = false;
        $signalRegistry->register(\SIGALRM, static function () use (&$isHandled): void {
            $isHandled = true;
        });

        $autoloader = static function (string $class): void {};
        spl_autoload_register($autoloader);
        try {
            $values = [2, 1];
            usort($values, static function (int $a, int $b): int {
                posix_kill(posix_getpid(), \SIGALRM);

                return $a <=> $b;
            });
        } finally {
            spl_autoload_unregister($autoloader);
        }

        $this->assertTrue($isHandled);
    }

    public static function loadClassDuringAlarm(string $class): void
    {
        if (str_starts_with($class, __NAMESPACE__.'\\AutoloadedDuringAlarm')) {
            posix_kill(posix_getpid(), \SIGALRM);
            eval('namespace '.__NAMESPACE__.'; final class '.substr($class, strrpos($class, '\\') + 1).' {}');
        }
    }

    private function getHandlersForSignal(SignalRegistry $registry, int $signal): array
    {
        $ref = new \ReflectionClass($registry);
        $prop = $ref->getProperty('signalHandlers');
        $handlers = $prop->getValue($registry);

        return $handlers[$signal] ?? [];
    }
}
