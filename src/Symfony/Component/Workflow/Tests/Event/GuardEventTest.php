<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Workflow\Tests\Event;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Workflow\Event\GuardEvent;
use Symfony\Component\Workflow\Marking;
use Symfony\Component\Workflow\Transition;
use Symfony\Component\Workflow\TransitionBlocker;

class GuardEventTest extends TestCase
{
    public function testBlockerCodesAreMatchedExactly()
    {
        $event = new GuardEvent(new \stdClass(), new Marking(), new Transition('publish', 'draft', 'published'));
        $event->setBlocked(true, 'Review required.');
        $event->addTransitionBlocker(new TransitionBlocker('Missing title.', '01'));

        $blockers = $event->getTransitionBlockerList();
        $this->assertTrue($blockers->has(TransitionBlocker::UNKNOWN));
        $this->assertTrue($blockers->has('01'));
        $this->assertFalse($blockers->has('1'));
    }

    public function testUnblockingClearsAllTransitionBlockers()
    {
        $event = new GuardEvent(new \stdClass(), new Marking(), new Transition('publish', 'draft', 'published'));
        $event->addTransitionBlocker(new TransitionBlocker('Missing title.', 'missing_title'));
        $event->setBlocked(true, 'Review required.');
        $this->assertTrue($event->isBlocked());

        $event->setBlocked(false);

        $this->assertFalse($event->isBlocked());
        $this->assertCount(0, $event->getTransitionBlockerList());

        $blocker = new TransitionBlocker('Missing author.', 'missing_author');
        $event->addTransitionBlocker($blocker);

        $this->assertTrue($event->isBlocked());
        $this->assertSame([$blocker], iterator_to_array($event->getTransitionBlockerList()));
    }
}
