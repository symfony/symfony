<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HttpKernel\Tests\DataCollector;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\ErrorHandler\Exception\SilencedErrorContext;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\DataCollector\LoggerDataCollector;
use Symfony\Component\HttpKernel\Log\DebugLoggerInterface;
use Symfony\Component\HttpKernel\Tests\Fixtures\WakingPayload;
use Symfony\Component\VarDumper\Cloner\Data;
use Symfony\Component\VarDumper\Dumper\CliDumper;

class LoggerDataCollectorTest extends TestCase
{
    public function testCollectWithUnexpectedFormat()
    {
        $logger = $this
            ->getMockBuilder(DebugLoggerInterface::class)
            ->onlyMethods(['countErrors', 'getLogs', 'clear'])
            ->getMock();
        $logger->expects($this->once())->method('countErrors')->willReturn(123);
        $logger->expects($this->exactly(2))->method('getLogs')->willReturn([]);

        $c = new LoggerDataCollector($logger, __DIR__.'/');
        $c->lateCollect();
        $compilerLogs = $c->getCompilerLogs()->getValue(true);

        $this->assertSame([
            ['message' => 'Removed service "Psr\Container\ContainerInterface"; reason: private alias.'],
            ['message' => 'Removed service "Symfony\Component\DependencyInjection\ContainerInterface"; reason: private alias.'],
        ], $compilerLogs['Symfony\Component\DependencyInjection\Compiler\RemovePrivateAliasesPass']);

        $this->assertSame([
            ['message' => 'Some custom logging message'],
            ['message' => 'With ending :'],
        ], $compilerLogs['Unknown Compiler Pass']);
    }

    public function testCollectFromDeprecationsLog()
    {
        $containerPathPrefix = sys_get_temp_dir().'/sf_http-kernel_'.hash('xxh32', __FILE__).'.';
        $path = $containerPathPrefix.'Deprecations.log';
        touch($path);
        file_put_contents($path, serialize([[
            'type' => 16384,
            'message' => 'The "Symfony\Bundle\FrameworkBundle\Controller\Controller" class is deprecated since Symfony 4.2, use Symfony\Bundle\FrameworkBundle\Controller\AbstractController instead.',
            'file' => '/home/hamza/project/contrib/sf/vendor/symfony/framework-bundle/Controller/Controller.php',
            'line' => 17,
            'trace' => [[
                'file' => '/home/hamza/project/contrib/sf/src/Controller/DefaultController.php',
                'line' => 9,
                'function' => 'spl_autoload_call',
            ]],
            'count' => 1,
        ]]));

        $logger = $this
            ->getMockBuilder(DebugLoggerInterface::class)
            ->onlyMethods(['countErrors', 'getLogs', 'clear'])
            ->getMock();

        $logger->expects($this->once())->method('countErrors')->willReturn(0);
        $logger->expects($this->exactly(2))->method('getLogs')->willReturn([]);

        $c = new LoggerDataCollector($logger, $containerPathPrefix);
        $c->lateCollect();

        $processedLogs = $c->getProcessedLogs();

        $this->assertCount(1, $processedLogs);

        $this->assertSame('deprecation', $processedLogs[0]['type']);
        $this->assertSame(1, $processedLogs[0]['errorCount']);
        $this->assertSame($processedLogs[0]['timestamp'], \DateTimeImmutable::createFromTimestamp(filemtime($path))->format(\DateTimeInterface::RFC3339_EXTENDED));
        $this->assertSame(100, $processedLogs[0]['priority']);
        $this->assertSame('DEBUG', $processedLogs[0]['priorityName']);
        $this->assertNull($processedLogs[0]['channel']);

        $this->assertInstanceOf(Data::class, $processedLogs[0]['message']);
        $this->assertInstanceOf(Data::class, $processedLogs[0]['context']);

        @unlink($path);
    }

    public function testDeprecationsLogIsReadWithoutInstantiatingObjects()
    {
        WakingPayload::reset();

        $containerPathPrefix = sys_get_temp_dir().'/sf_http-kernel_'.hash('xxh32', __FILE__).'.';
        $path = $containerPathPrefix.'Deprecations.log';
        file_put_contents($path, serialize([[
            'type' => 16384,
            'message' => 'The "Foo" class is deprecated.',
            'file' => '/app/src/Controller/DefaultController.php',
            'line' => 9,
            'trace' => [['file' => '/app/src/Kernel.php', 'line' => 9, 'args' => [new WakingPayload()]]],
            'count' => 1,
        ]]));

        $logger = $this
            ->getMockBuilder(DebugLoggerInterface::class)
            ->onlyMethods(['countErrors', 'getLogs', 'clear'])
            ->getMock();

        $logger->expects($this->once())->method('countErrors')->willReturn(0);
        $logger->expects($this->exactly(2))->method('getLogs')->willReturn([]);

        $c = new LoggerDataCollector($logger, $containerPathPrefix);

        try {
            $c->lateCollect();

            // the log file holds scalars and plain arrays; an attacker who can write to the cache directory must not be able to have an object built out of it
            $this->assertCount(1, $c->getProcessedLogs());
            $this->assertFalse(WakingPayload::$awoken);
        } finally {
            @unlink($path);
        }
    }

    public function testWithMainRequest()
    {
        $mainRequest = new Request();
        $stack = new RequestStack();
        $stack->push($mainRequest);

        $logger = $this
            ->getMockBuilder(DebugLoggerInterface::class)
            ->onlyMethods(['countErrors', 'getLogs', 'clear'])
            ->getMock();
        $logger->expects($this->once())->method('countErrors')->with(null);
        $logger->expects($this->exactly(2))->method('getLogs')->with(null)->willReturn([]);

        $c = new LoggerDataCollector($logger, __DIR__.'/', $stack);

        $c->collect($mainRequest, new Response());
        $c->lateCollect();
    }

    public function testWithSubRequest()
    {
        $mainRequest = new Request();
        $subRequest = new Request();
        $stack = new RequestStack();
        $stack->push($mainRequest);
        $stack->push($subRequest);

        $logger = $this
            ->getMockBuilder(DebugLoggerInterface::class)
            ->onlyMethods(['countErrors', 'getLogs', 'clear'])
            ->getMock();
        $logger->expects($this->once())->method('countErrors')->with($subRequest);
        $logger->expects($this->exactly(2))->method('getLogs')->with($subRequest)->willReturn([]);

        $c = new LoggerDataCollector($logger, __DIR__.'/', $stack);

        $c->collect($subRequest, new Response());
        $c->lateCollect();
    }

    #[DataProvider('getCollectTestData')]
    public function testCollect($nb, $logs, $expectedLogs, $expectedDeprecationCount, $expectedScreamCount, $expectedPriorities = null)
    {
        $logger = $this
            ->getMockBuilder(DebugLoggerInterface::class)
            ->onlyMethods(['countErrors', 'getLogs', 'clear'])
            ->getMock();
        $logger->expects($this->once())->method('countErrors')->willReturn($nb);
        $logger->expects($this->exactly(2))->method('getLogs')->willReturn($logs);

        $c = new LoggerDataCollector($logger);
        $c->lateCollect();

        $this->assertEquals('logger', $c->getName());
        $this->assertEquals($nb, $c->countErrors());

        $logs = \array_map(static function ($v) {
            if (isset($v['context']['exception'])) {
                $e = &$v['context']['exception'];
                $e = isset($e["\0*\0message"]) ? [$e["\0*\0message"], $e["\0*\0severity"]] : [$e["\0Symfony\Component\ErrorHandler\Exception\SilencedErrorContext\0severity"]];
            }

            return $v;
        }, $c->getLogs()->getValue(true));
        $this->assertEquals($expectedLogs, $logs);
        $this->assertEquals($expectedDeprecationCount, $c->countDeprecations());
        $this->assertEquals($expectedScreamCount, $c->countScreams());

        if (isset($expectedPriorities)) {
            $this->assertSame($expectedPriorities, $c->getPriorities()->getValue(true));
        }
    }

    public static function getCollectTestData()
    {
        yield 'simple log' => [
            1,
            [['message' => 'foo', 'context' => [], 'priority' => 100, 'priorityName' => 'DEBUG']],
            [['message' => 'foo', 'context' => [], 'priority' => 100, 'priorityName' => 'DEBUG']],
            0,
            0,
        ];

        yield 'log with a context' => [
            1,
            [['message' => 'foo', 'context' => ['foo' => 'bar'], 'priority' => 100, 'priorityName' => 'DEBUG']],
            [['message' => 'foo', 'context' => ['foo' => 'bar'], 'priority' => 100, 'priorityName' => 'DEBUG']],
            0,
            0,
        ];

        yield 'logs with some deprecations' => [
            1,
            [
                ['message' => 'foo3', 'context' => ['exception' => new \ErrorException('warning', 0, \E_USER_WARNING)], 'priority' => 100, 'priorityName' => 'DEBUG'],
                ['message' => 'foo', 'context' => ['exception' => new \ErrorException('deprecated', 0, \E_DEPRECATED)], 'priority' => 100, 'priorityName' => 'DEBUG'],
                ['message' => 'foo2', 'context' => ['exception' => new \ErrorException('deprecated', 0, \E_USER_DEPRECATED)], 'priority' => 100, 'priorityName' => 'DEBUG'],
            ],
            [
                ['message' => 'foo3', 'context' => ['exception' => ['warning', \E_USER_WARNING]], 'priority' => 100, 'priorityName' => 'DEBUG'],
                ['message' => 'foo', 'context' => ['exception' => ['deprecated', \E_DEPRECATED]], 'priority' => 100, 'priorityName' => 'DEBUG', 'errorCount' => 1, 'scream' => false],
                ['message' => 'foo2', 'context' => ['exception' => ['deprecated', \E_USER_DEPRECATED]], 'priority' => 100, 'priorityName' => 'DEBUG', 'errorCount' => 1, 'scream' => false],
            ],
            2,
            0,
            [100 => ['count' => 3, 'name' => 'DEBUG']],
        ];

        yield 'logs with some silent errors' => [
            1,
            [
                ['message' => 'foo3', 'context' => ['exception' => new \ErrorException('warning', 0, \E_USER_WARNING)], 'priority' => 100, 'priorityName' => 'DEBUG'],
                ['message' => 'foo3', 'context' => ['exception' => new SilencedErrorContext(\E_USER_WARNING, __FILE__, __LINE__)], 'priority' => 100, 'priorityName' => 'DEBUG'],
                ['message' => '0', 'context' => ['exception' => new SilencedErrorContext(\E_USER_WARNING, __FILE__, __LINE__)], 'priority' => 100, 'priorityName' => 'DEBUG'],
            ],
            [
                ['message' => 'foo3', 'context' => ['exception' => ['warning', \E_USER_WARNING]], 'priority' => 100, 'priorityName' => 'DEBUG'],
                ['message' => 'foo3', 'context' => ['exception' => [\E_USER_WARNING]], 'priority' => 100, 'priorityName' => 'DEBUG', 'errorCount' => 1, 'scream' => true],
                ['message' => '0', 'context' => ['exception' => [\E_USER_WARNING]], 'priority' => 100, 'priorityName' => 'DEBUG', 'errorCount' => 1, 'scream' => true],
            ],
            0,
            2,
        ];
    }

    #[DataProvider('provideDeprecations')]
    public function testDeprecationTracesHaveNoSourceExcerpts(\ErrorException|SilencedErrorContext $deprecation)
    {
        $logger = $this->createStub(DebugLoggerInterface::class);
        $logger->method('getLogs')->willReturn([
            ['message' => 'deprecated', 'context' => ['exception' => $deprecation], 'priority' => 100, 'priorityName' => 'DEBUG'],
            ['message' => 'warning', 'context' => ['exception' => new \ErrorException('warning', 0, \E_USER_WARNING, __FILE__, __LINE__)], 'priority' => 300, 'priorityName' => 'WARNING'],
        ]);

        $c = new LoggerDataCollector($logger);
        $c->lateCollect();

        $dumper = new CliDumper();
        $dumper->setColors(false);
        $traces = [];
        foreach ($c->getLogs()->getValue() as $log) {
            $traces[$log['message']] = $dumper->dump($log['context']['exception']['trace'], true);
        }

        $this->assertStringMatchesFormat("{\n  %sLoggerDataCollectorTest.php:%d\n%A}\n", $traces['deprecated']);
        $this->assertStringNotContainsString('›', $traces['deprecated']);
        $this->assertStringContainsString('›', $traces['warning']);
    }

    public static function provideDeprecations(): iterable
    {
        yield 'ErrorException' => [new \ErrorException('deprecated', 0, \E_USER_DEPRECATED, __FILE__, __LINE__)];
        yield 'SilencedErrorContext' => [new SilencedErrorContext(\E_USER_DEPRECATED, __FILE__, __LINE__, [['file' => __FILE__, 'line' => __LINE__, 'function' => 'provideDeprecations', 'class' => self::class, 'type' => '::']])];
    }

    public function testWarningCount()
    {
        $logger = $this->createStub(DebugLoggerInterface::class);
        $logger->method('getLogs')->willReturn([
            ['message' => 'Monolog warning record', 'priority' => 300, 'priorityName' => 'WARNING'],
            ['message' => 'HttpKernel logger warning record', 'priority' => 300, 'priorityName' => 'warning'],
            ['message' => 'Monolog debug record', 'priority' => 100, 'priorityName' => 'DEBUG'],
            ['message' => 'HttpKernel logger debug record', 'priority' => 100, 'priorityName' => 'debug'],
        ]);

        $c = new LoggerDataCollector($logger);
        $c->lateCollect();

        $this->assertSame(2, $c->countWarnings());
    }

    public function testResetClearsProcessedLogsAndCurrentRequest()
    {
        $requestStack = new RequestStack();
        $requestStack->push(new Request());
        $subRequest = new Request();

        $seenRequests = [];
        $logs = [
            [
                'timestamp_rfc3339' => '2026-01-01T00:00:00.000+00:00',
                'priority' => 200,
                'priorityName' => 'INFO',
                'channel' => 'app',
                'message' => 'first',
                'context' => [],
            ],
        ];

        $logger = $this->createStub(DebugLoggerInterface::class);
        $logger->method('getLogs')->willReturnCallback(static function (?Request $request) use (&$seenRequests, &$logs) {
            $seenRequests[] = $request;

            return $logs;
        });

        $c = new LoggerDataCollector($logger, null, $requestStack);
        $c->collect($subRequest, new Response());
        $c->lateCollect();

        $this->assertSame('first', $c->getProcessedLogs()[0]['message']->getValue());
        $this->assertSame($subRequest, $seenRequests[0]);

        $c->reset();

        $this->assertSame([], $c->getProcessedLogs());

        $logs = [
            [
                'timestamp_rfc3339' => '2026-01-01T00:00:01.000+00:00',
                'priority' => 200,
                'priorityName' => 'INFO',
                'channel' => 'app',
                'message' => 'second',
                'context' => [],
            ],
        ];
        $seenRequests = [];

        $c->collect($subRequest, new Response());
        $c->reset();
        $this->assertSame([], $c->getProcessedLogs());
        $c->lateCollect();

        $this->assertNull($seenRequests[0]);
        $this->assertSame('second', $c->getProcessedLogs()[0]['message']->getValue());
    }
}
