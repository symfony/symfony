<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Cache\Tests\Traits;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Predis\Client;
use Predis\Cluster\RedisStrategy;
use Predis\Command\CommandInterface;
use Predis\Connection\ConnectionException;
use Predis\Connection\Factory;
use Predis\Connection\NodeConnectionInterface;
use Predis\Connection\Parameters;
use Predis\Connection\Resource\Exception\StreamInitException;
use Predis\Response\Error;
use Symfony\Component\Cache\Adapter\RedisAdapter;

/**
 * Uses the cluster connection of Predis with two fake nodes: "one" owns the slots 0-8191 and "two" the slots 8192-16383.
 */
class PredisClusterPipelineTest extends TestCase
{
    private array $events = [];
    private array $errors = [];
    private ?\Throwable $failure = null;
    private ?string $pipelining = null;
    private bool $asking = false;

    public function testReadsUseOnePipelinePerNode()
    {
        $cache = $this->createCache('one:1', 'two:2');

        $this->assertValues($cache, ['a', 'b', 'c', 'd', 'a']);
        $this->assertSame(['two pipeline', 'one pipeline'], $this->events);
    }

    public function testSingleReadsDoNotUseAPipeline()
    {
        $cache = $this->createCache('one:1', 'two:2');

        $this->assertValues($cache, ['a']);
        $this->assertSame(['two GET'], $this->events);
    }

    public function testMovedKeysAreReadWithASecondRoundOfPipelines()
    {
        $cache = $this->createCache('one:1');

        $this->assertValues($cache, ['a', 'b', 'c', 'd', 'e', 'f']);
        $this->assertSame(['one pipeline', 'one CLUSTER', 'two pipeline'], $this->events);

        $this->events = [];
        $this->assertValues($cache, ['a', 'b', 'c', 'd', 'e', 'f']);
        $this->assertSame(['two pipeline', 'one pipeline'], $this->events);
    }

    #[DataProvider('provideTemporaryErrors')]
    public function testTemporaryErrorsAreHandledByTheClusterConnection(string $error, array $expectedEvents)
    {
        $this->errors['a'] = $error;
        $cache = $this->createCache('one:1', 'two:2');

        $this->assertValues($cache, ['a', 'b', 'c', 'd']);
        $this->assertSame(['two pipeline', 'one pipeline', ...$expectedEvents], $this->events);
    }

    public static function provideTemporaryErrors(): iterable
    {
        yield ['ASK 15495 one:1', ['two GET', 'one ASKING', 'one GET']];
        yield ['CLUSTERDOWN The cluster is down', ['two GET']];
    }

    #[DataProvider('provideConnectionFailures')]
    public function testConnectionFailuresAreHandledByTheClusterConnection(string $exception)
    {
        $cache = $this->createCache('one:1', 'two:2');
        $this->failure = ConnectionException::class === $exception ? new ConnectionException($this->createNode('one'), 'Connection refused') : new $exception('Connection refused');

        $this->assertValues($cache, ['a', 'b', 'c', 'd']);
        $this->assertSame(['one disconnect', 'two disconnect', 'two GET', 'one GET', 'one GET', 'two GET'], $this->events);
    }

    public static function provideConnectionFailures(): iterable
    {
        yield [ConnectionException::class];

        if (class_exists(StreamInitException::class)) {
            yield [StreamInitException::class];
        }
    }

    public function testOtherFailuresCloseTheConnections()
    {
        $cache = $this->createCache('one:1', 'two:2');
        $this->failure = new \LogicException('Interrupted');

        foreach ($cache->getItems(['a', 'b']) as $item) {
            $this->assertFalse($item->isHit());
        }
        $this->assertSame(['one disconnect', 'two disconnect'], $this->events);
    }

    private function assertValues(RedisAdapter $cache, array $keys): void
    {
        $values = [];
        foreach ($cache->getItems($keys) as $key => $item) {
            $values[$key] = $item->get();
        }

        $expected = [];
        foreach ($keys as $key) {
            $expected[$key] = 'value of prefix_'.$key;
        }

        $this->assertSame($expected, $values);
    }

    private function createCache(string ...$seeds): RedisAdapter
    {
        $factory = new class($this->createNode(...)) extends Factory {
            private array $nodes = [];

            public function __construct(private \Closure $createNode)
            {
            }

            public function create($parameters)
            {
                $name = \is_array($parameters) ? $parameters['host'] : parse_url('tcp://'.$parameters, \PHP_URL_HOST);

                return $this->nodes[$name] ??= ($this->createNode)($name);
            }
        };

        return new RedisAdapter(new Client($seeds, ['cluster' => 'redis', 'connections' => $factory, 'prefix' => 'prefix_']));
    }

    private function createNode(string $name): NodeConnectionInterface
    {
        $port = 'one' === $name ? 1 : 2;
        $write = function () use ($name) {
            if ($failure = $this->failure) {
                $this->failure = null;
                throw $failure;
            }
            if ($name !== $this->pipelining) {
                $this->events[] = $name.' pipeline';
            }
            $this->pipelining = $name;
        };

        $node = $this->createStub(NodeConnectionInterface::class);
        $node->method('__toString')->willReturn("$name:$port");
        $node->method('getParameters')->willReturn(new Parameters(['host' => $name, 'port' => $port]));
        $node->method('writeRequest')->willReturnCallback($write);
        if (method_exists(NodeConnectionInterface::class, 'write')) {
            $node->method('write')->willReturnCallback($write);
        }
        $node->method('readResponse')->willReturnCallback(function ($command) use ($name) {
            $this->pipelining = null;

            return $this->reply($name, $command);
        });
        $node->method('executeCommand')->willReturnCallback(function ($command) use ($name) {
            $this->events[] = $name.' '.$command->getId();

            return $this->reply($name, $command);
        });
        $node->method('disconnect')->willReturnCallback(function () use ($name) {
            $this->events[] = $name.' disconnect';
        });

        return $node;
    }

    private function reply(string $name, CommandInterface $command): mixed
    {
        if ('CLUSTER' === $command->getId()) {
            return [[0, 8191, ['one', 1]], [8192, 16383, ['two', 2]]];
        }

        if ('ASKING' === $command->getId()) {
            $this->asking = true;

            return 'OK';
        }

        $key = $command->getArgument(0);
        $slot = (new RedisStrategy())->getSlotByKey($key);
        $owner = $slot < 8192 ? 'one:1' : 'two:2';

        if ($error = $this->errors[substr($key, 7)] ?? null) {
            if (!str_starts_with($error, 'ASK')) {
                $this->errors = [];
            } elseif ($this->asking) {
                return serialize('value of '.$key);
            }

            return new Error($error);
        }

        return str_starts_with($owner, $name) ? serialize('value of '.$key) : new Error("MOVED $slot $owner");
    }
}
