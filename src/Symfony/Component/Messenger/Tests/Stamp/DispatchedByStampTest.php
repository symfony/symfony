<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Messenger\Tests\Stamp;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Messenger\Stamp\DispatchedByStamp;
use Symfony\Component\Messenger\Stamp\PropagatedStampInterface;

class DispatchedByStampTest extends TestCase
{
    public function testTheGivenIdentifiersAreKept()
    {
        $stamp = new DispatchedByStamp('alice', 'bob');

        $this->assertSame('alice', $stamp->getUserIdentifier());
        $this->assertSame('bob', $stamp->getImpersonatorIdentifier());
    }

    public function testThereIsNoImpersonatorByDefault()
    {
        $this->assertNull((new DispatchedByStamp('alice'))->getImpersonatorIdentifier());
    }

    public function testItIsPropagated()
    {
        $this->assertInstanceOf(PropagatedStampInterface::class, new DispatchedByStamp('alice'));
    }

    public function testItIsSerializable()
    {
        $stamp = new DispatchedByStamp('alice', 'bob');

        $this->assertEquals($stamp, unserialize(serialize($stamp)));
    }
}
