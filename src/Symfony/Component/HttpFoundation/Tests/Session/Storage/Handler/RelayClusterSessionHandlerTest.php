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
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\TestWith;
use Relay\Cluster as RelayCluster;
use Relay\Relay;

#[RequiresPhpExtension('relay')]
#[Group('integration')]
class RelayClusterSessionHandlerTest extends AbstractRedisSessionHandlerTestCase
{
    public static function setUpBeforeClass(): void
    {
        if (!getenv('REDIS_CLUSTER_HOSTS')) {
            self::markTestSkipped('REDIS_CLUSTER_HOSTS env var is not defined.');
        }
    }

    #[TestWith([null])]
    #[TestWith(['app_'])]
    #[TestWith(['app_', true])]
    public function testClear(?string $clientPrefix, bool $scanPrefix = false)
    {
        $this->redisClient->setOption(Relay::OPT_PREFIX, $clientPrefix);

        if ($scanPrefix) {
            $this->redisClient->setOption(Relay::OPT_SCAN, Relay::SCAN_PREFIX);
        }

        // The keys of these sessions are on different nodes
        foreach (['a', 'b', 'c', 'd', 'e', 'f'] as $id) {
            $this->storage->write($id, 'data');
        }

        $this->storage->clear();

        foreach (['a', 'b', 'c', 'd', 'e', 'f'] as $id) {
            $this->assertSame('', $this->storage->read($id));
        }

        $this->assertSame($scanPrefix ? Relay::SCAN_PREFIX : 0, $this->redisClient->getOption(Relay::OPT_SCAN) & Relay::SCAN_PREFIX);
    }

    protected function createRedisClient(string $host): RelayCluster
    {
        return new RelayCluster(null, explode(' ', getenv('REDIS_CLUSTER_HOSTS')));
    }
}
