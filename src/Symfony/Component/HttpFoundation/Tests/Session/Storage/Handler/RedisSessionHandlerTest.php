<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HttpFoundation\Tests\Session\Storage\Handler;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\HttpFoundation\Session\Storage\Handler\SessionHandlerFactory;

#[Group('integration')]
class RedisSessionHandlerTest extends AbstractRedisSessionHandlerTestCase
{
    public function testShutdownClosesALazyConnection()
    {
        $handler = SessionHandlerFactory::createHandler('redis://'.getenv('REDIS_HOST'), ['prefix' => self::PREFIX]);
        $redis = (new \ReflectionProperty($handler, 'redis'))->getValue($handler);
        $handler->read('id');

        $this->assertTrue($redis->isLazyObjectInitialized());

        $handler->shutdown();

        $this->assertFalse($redis->isLazyObjectInitialized());
        $this->assertTrue($handler->write('id', 'data'));
        $this->assertSame('data', $handler->read('id'));
    }

    public function testShutdownKeepsAConnectionThatIsNotLazy()
    {
        $this->storage->read('id');
        $this->storage->shutdown();

        $this->assertTrue($this->redisClient->isConnected());
    }

    #[TestWith([null])]
    #[TestWith(['app_'])]
    #[TestWith(['app_', true])]
    #[TestWith(['app[1]_'])]
    public function testClear(?string $clientPrefix, bool $scanPrefix = false)
    {
        $this->redisClient->set('app_other', 'data');
        $this->redisClient->setOption(\Redis::OPT_PREFIX, $clientPrefix);

        if ($scanPrefix) {
            $this->redisClient->setOption(\Redis::OPT_SCAN, \Redis::SCAN_PREFIX);
        }

        $this->storage->write('id', 'data');
        $this->storage->clear();

        $this->assertSame('', $this->storage->read('id'));
        $this->redisClient->setOption(\Redis::OPT_PREFIX, null);
        $this->assertSame(1, $this->redisClient->del('app_other'));
    }

    protected function createRedisClient(string $host): \Redis
    {
        $client = new \Redis();
        $client->connect(...explode(':', $host));

        return $client;
    }
}
