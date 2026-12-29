<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Lock\Tests\Store;

use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Lock\Store\ZookeeperStore;

class ZookeeperStoreConnectionTest extends TestCase
{
    #[RunInSeparateProcess]
    public function testCreateConnectionPassesHostsAndPorts()
    {
        if (\extension_loaded('zookeeper')) {
            $this->markTestSkipped('The hosts cannot be read from the class of the "zookeeper" extension.');
        }

        class_alias((new class('') {
            public function __construct(public string $hosts)
            {
            }
        })::class, \Zookeeper::class);

        $this->assertSame('h1:2181', ZookeeperStore::createConnection('zookeeper://h1')->hosts);
        $this->assertSame('h1:2181,h2:2181', ZookeeperStore::createConnection('zookeeper://h1,h2')->hosts);
        $this->assertSame('h1:2181', ZookeeperStore::createConnection('zookeeper://h1:2181')->hosts);
        $this->assertSame('h1:2181,h2:2181', ZookeeperStore::createConnection('zookeeper://h1,h2:2181')->hosts);
        $this->assertSame('h1:2181,h2:2182,h3:2183', ZookeeperStore::createConnection('zookeeper://h1:2181,h2:2182,h3:2183')->hosts);
        $this->assertSame('h1:2181,h2:2182,h3:2182', ZookeeperStore::createConnection('zookeeper://h1:2181,h2,h3:2182')->hosts);
        $this->assertSame('[::1]:2182,[::2]:2181,[::3]:2182', ZookeeperStore::createConnection('zookeeper://[::1],[::2]:2181,[::3]:2182')->hosts);
    }
}
