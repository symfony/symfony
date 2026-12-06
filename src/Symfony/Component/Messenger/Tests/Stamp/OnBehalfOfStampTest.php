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
use Symfony\Component\Messenger\Stamp\OnBehalfOfStamp;
use Symfony\Component\Messenger\Stamp\PropagatedStampInterface;

class OnBehalfOfStampTest extends TestCase
{
    public function testTheGivenIdentifiersAreKept()
    {
        $stamp = new OnBehalfOfStamp('alice', 'bob');

        $this->assertSame('alice', $stamp->getUserIdentifier());
        $this->assertSame('bob', $stamp->getImpersonatorIdentifier());
    }

    public function testThereIsNoImpersonatorByDefault()
    {
        $this->assertNull((new OnBehalfOfStamp('alice'))->getImpersonatorIdentifier());
    }

    public function testItIsPropagated()
    {
        $this->assertInstanceOf(PropagatedStampInterface::class, new OnBehalfOfStamp('alice'));
    }

    public function testItIsSerializable()
    {
        $stamp = new OnBehalfOfStamp('alice', 'bob');

        $this->assertEquals($stamp, unserialize(serialize($stamp)));
    }
}
