<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Bridge\Monolog\Tests\Handler;

use Monolog\Formatter\JsonFormatter;
use Monolog\Level;
use Monolog\Processor\ProcessIdProcessor;
use PHPUnit\Framework\TestCase;
use Symfony\Bridge\Monolog\Formatter\VarDumperFormatter;
use Symfony\Bridge\Monolog\Handler\ServerLogHandler;
use Symfony\Bridge\Monolog\Tests\RecordFactory;
use Symfony\Component\VarDumper\Cloner\Data;
use Symfony\Component\VarDumper\Cloner\Stub;

/**
 * Tests the ServerLogHandler.
 */
class ServerLogHandlerTest extends TestCase
{
    public function testFormatter()
    {
        $handler = new ServerLogHandler('tcp://127.0.0.1:9999');
        $this->assertInstanceOf(VarDumperFormatter::class, $handler->getFormatter());

        $formatter = new JsonFormatter();
        $handler->setFormatter($formatter);
        $this->assertSame($formatter, $handler->getFormatter());
    }

    public function testIsHandling()
    {
        $handler = new ServerLogHandler('tcp://127.0.0.1:9999', Level::Info);
        $this->assertFalse($handler->isHandling(RecordFactory::create(Level::Debug)), '->isHandling returns false when no output is set');
    }

    public function testGetFormatter()
    {
        $handler = new ServerLogHandler('tcp://127.0.0.1:9999');
        $this->assertInstanceOf(VarDumperFormatter::class, $handler->getFormatter(),
            '->getFormatter returns VarDumperFormatter by default'
        );
    }

    public function testWritingAndFormatting()
    {
        $host = 'tcp://127.0.0.1:9999';
        $handler = new ServerLogHandler($host, Level::Info, false);
        $handler->pushProcessor(new ProcessIdProcessor());

        $infoRecord = RecordFactory::create(Level::Info, 'My info message', 'app', datetime: new \DateTimeImmutable('2013-05-29 16:21:54'));

        $socket = stream_socket_server($host, $errno, $errstr);
        $this->assertIsResource($socket, \sprintf('Server start failed on "%s": %s %s.', $host, $errstr, $errno));

        $this->assertTrue($handler->handle($infoRecord), 'The handler finished handling the log as bubble is false.');

        $sockets = [(int) $socket => $socket];
        $write = [];

        for ($i = 0; $i < 10; ++$i) {
            $read = $sockets;
            stream_select($read, $write, $write, null);

            foreach ($read as $stream) {
                if ($socket === $stream) {
                    $stream = stream_socket_accept($socket);
                    $sockets[(int) $stream] = $stream;
                } elseif (feof($stream)) {
                    unset($sockets[(int) $stream]);
                    fclose($stream);
                } else {
                    $message = fgets($stream);
                    fclose($stream);

                    $record = unserialize(base64_decode($message), [
                        'allowed_classes' => [Data::class, Stub::class],
                    ]);
                    $this->assertIsArray($record);

                    $this->assertArrayHasKey('message', $record);
                    $this->assertEquals('My info message', $record['message']);

                    $this->assertArrayHasKey('datetime', $record);
                    $this->assertIsString($record['datetime']);
                    $datetime = \DateTimeImmutable::createFromFormat('Y-m-d\TH:i:s.uP', $record['datetime']);
                    $this->assertInstanceOf(\DateTimeImmutable::class, $datetime);
                    $this->assertSame('2013-05-29 16:21:54', $datetime->format('Y-m-d H:i:s'));

                    $this->assertArrayHasKey('extra', $record);
                    $this->assertInstanceOf(Data::class, $record['extra']);
                    $extra = $record['extra']->getValue(true);
                    $this->assertIsArray($extra);
                    $this->assertArrayHasKey('process_id', $extra);
                    $this->assertSame(getmypid(), $extra['process_id']);

                    return;
                }
            }
            usleep(100000);
        }
        $this->fail('Fail to read message from server');
    }

    public function testRecordsLargerThanTheBufferOfTheConnection()
    {
        $code = <<<'PHP'
            $server = stream_socket_server('tcp://127.0.0.1:0');
            echo stream_socket_get_name($server, false), "\n";

            $streams = [$server];
            $lines = $write = $except = [];
            while (!in_array(10485760, $lines) && ($read = $streams) && stream_select($read, $write, $except, 2)) {
                foreach ($read as $stream) {
                    if ($server === $stream) {
                        $streams[] = $client = stream_socket_accept($server);
                        stream_set_timeout($client, 1);
                    } elseif (false === $line = fgets($stream)) {
                        unset($streams[array_search($stream, $streams, true)]);
                    } else {
                        $lines[] = strlen(unserialize(base64_decode($line), ['allowed_classes' => false])['message'] ?? '');
                    }
                }
            }
            echo json_encode($lines);
            PHP;
        $process = proc_open([\PHP_BINARY, '-r', $code], [1 => ['pipe', 'w']], $pipes);
        $handler = new ServerLogHandler('tcp://'.trim(fgets($pipes[1])));

        foreach ([0, 1, 2, 10] as $size) {
            $handler->handle(RecordFactory::create(Level::Info, str_repeat('x', $size * 1024 * 1024)));
            usleep(20000);
        }

        // The first record only opens the connection, it can be lost
        $this->assertStringEndsWith('1048576,2097152,10485760]', stream_get_contents($pipes[1]));

        fclose($pipes[1]);
        proc_close($process);
    }

    public function testStuckServerIsWaitedForOnlyOnce()
    {
        $server = stream_socket_server('tcp://127.0.0.1:0');
        $handler = new ServerLogHandler('tcp://'.stream_socket_get_name($server, false));
        $handler->handle(RecordFactory::create(Level::Info, 'connect'));
        usleep(20000);

        $start = microtime(true);
        for ($i = 0; $i < 5; ++$i) {
            $handler->handle(RecordFactory::create(Level::Info, str_repeat('x', 10 * 1024 * 1024)));
        }

        $this->assertLessThan(5, microtime(true) - $start);
    }
}
