<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Messenger\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Symfony\Component\Messenger\Stamp\StampInterface;
use Symfony\Component\Messenger\Stamp\ValidationStamp;
use Symfony\Component\Messenger\Tests\Fixtures\DummyMessage;

/**
 * @author Maxime Steinhausser <maxime.steinhausser@gmail.com>
 */
class EnvelopeTest extends TestCase
{
    public function testConstruct()
    {
        $receivedStamp = new ReceivedStamp('transport');
        $envelope = new Envelope($dummy = new DummyMessage('dummy'), [$receivedStamp]);

        $this->assertSame($dummy, $envelope->getMessage());
        $this->assertArrayHasKey(ReceivedStamp::class, $stamps = $envelope->all());
        $this->assertSame($receivedStamp, $stamps[ReceivedStamp::class][0]);
    }

    public function testWithAppendsStampsToANewEnvelope()
    {
        $first = new ReceivedStamp('first');
        $second = new ReceivedStamp('second');
        $validation = new ValidationStamp(['foo']);
        $envelope = (new Envelope(new DummyMessage('dummy')))->with($first);

        $updated = $envelope->with($validation, $second);

        $this->assertNotSame($envelope, $updated);
        $this->assertSame([ReceivedStamp::class => [$first]], $envelope->all());
        $this->assertSame([
            ReceivedStamp::class => [$first, $second],
            ValidationStamp::class => [$validation],
        ], $updated->all());
        $this->assertSame([$first, $second], $updated->all(ReceivedStamp::class));
    }

    public function testWithoutAll()
    {
        $first = new DummyImplementsFooBarStamp();
        $second = new DummyImplementsFooBarStamp();
        $child = new DummyExtendsFooBarStamp();
        $envelope = new Envelope(new DummyMessage('dummy'), [$first, $child, $second]);

        $updated = $envelope->withoutAll(DummyImplementsFooBarStamp::class);

        $this->assertSame([DummyExtendsFooBarStamp::class => [$child]], $updated->all());
        $this->assertSame([$first, $second], $envelope->all(DummyImplementsFooBarStamp::class));
    }

    public function testWithoutStampsOfType()
    {
        $received = new ReceivedStamp('transport');
        $parent = new DummyImplementsFooBarStamp();
        $child = new DummyExtendsFooBarStamp();
        $envelope = new Envelope(new DummyMessage('dummy'), [$received, $parent, $child]);

        $this->assertEquals($envelope, $envelope->withoutStampsOfType(DummyNothingImplementsMeStampInterface::class));
        $this->assertSame([
            DummyImplementsFooBarStamp::class => [$parent],
            DummyExtendsFooBarStamp::class => [$child],
        ], $envelope->withoutStampsOfType(ReceivedStamp::class)->all());

        $expected = [ReceivedStamp::class => [$received]];
        $this->assertSame($expected, $envelope->withoutStampsOfType(DummyImplementsFooBarStamp::class)->all());
        $this->assertSame($expected, $envelope->withoutStampsOfType(DummyFooBarStampInterface::class)->all());
    }

    public function testLast()
    {
        $last = new ReceivedStamp('second');
        $envelope = new Envelope(new DummyMessage('dummy'), [new ReceivedStamp('first'), $last, new DelayStamp(5)]);

        $this->assertSame($last, $envelope->last(ReceivedStamp::class));
        $this->assertNull($envelope->last(ValidationStamp::class));
    }

    public function testNonExistentStampClass()
    {
        $stamp = new ReceivedStamp('transport');
        $envelope = new Envelope(new DummyMessage('dummy'), [$stamp]);

        $this->assertNull($envelope->last(NonExistentStamp::class));
        $this->assertSame([], $envelope->all(NonExistentStamp::class));

        $expected = [ReceivedStamp::class => [$stamp]];
        $this->assertSame($expected, $envelope->withoutAll(NonExistentStamp::class)->all());
        $this->assertSame($expected, $envelope->withoutStampsOfType(NonExistentStamp::class)->all());
    }

    public function testWrapWithMessage()
    {
        $message = new \stdClass();
        $stamp = new ReceivedStamp('transport');
        $envelope = Envelope::wrap($message, [$stamp]);

        $this->assertSame($message, $envelope->getMessage());
        $this->assertSame([ReceivedStamp::class => [$stamp]], $envelope->all());
    }

    public function testWrapWithEnvelope()
    {
        $message = new \stdClass();
        $delay = new DelayStamp(5);
        $received = new ReceivedStamp('transport');
        $newDelay = new DelayStamp(10);
        $envelope = new Envelope($message, [$delay]);

        $wrapped = Envelope::wrap($envelope, [$received, $newDelay]);

        $this->assertSame($message, $wrapped->getMessage());
        $this->assertSame([DelayStamp::class => [$delay]], $envelope->all());
        $this->assertSame([$delay, $newDelay], $wrapped->all(DelayStamp::class));
        $this->assertSame([$received], $wrapped->all(ReceivedStamp::class));
    }

    public function testUnserializeKeepsWellFormedEnvelopes()
    {
        $envelope = new Envelope(new DummyMessage('dummy'));

        $this->assertEquals($envelope, unserialize(serialize($envelope)));

        $envelope = new Envelope(new DummyMessage('dummy'), [new ReceivedStamp('a'), new DelayStamp(5), new ReceivedStamp('b')]);
        $unserialized = unserialize(serialize($envelope));

        $this->assertEquals($envelope, $unserialized);
        $this->assertSame([ReceivedStamp::class, DelayStamp::class], array_keys($unserialized->all()));
    }

    public function testUnserializeKeepsStampsOfMissingClasses()
    {
        $serialized = serialize(new Envelope(new DummyMessage('dummy'), [new DelayStamp(5)]));
        // simulate a stamp class that was removed from the code base
        $serialized = str_replace('DelayStamp', 'DelayStomp', $serialized);

        $envelope = unserialize($serialized);

        $this->assertInstanceOf(\__PHP_Incomplete_Class::class, $envelope->all('Symfony\Component\Messenger\Stamp\DelayStomp')[0]);
    }

    public function testUnserializeRejectsStampsFiledUnderAnotherClass()
    {
        $delayed = serialize(new Envelope(new DummyMessage('dummy'), [new DelayStamp(5)]));
        $incomplete = serialize(new Envelope(new DummyMessage('dummy'), [unserialize('O:12:"MissingStamp":0:{}')]));

        foreach ([
            str_replace(serialize(DelayStamp::class), serialize(ReceivedStamp::class), $delayed),
            str_replace(serialize('__PHP_Incomplete_Class'), serialize(DelayStamp::class), $incomplete),
        ] as $serialized) {
            try {
                unserialize($serialized);
                $this->fail('Unserializing an envelope that files a stamp under another class should fail.');
            } catch (\BadMethodCallException $e) {
                $this->assertSame('Cannot unserialize '.Envelope::class, $e->getMessage());
            }
        }
    }

    public function testUnserializeRejectsObjectsThatAreNotStamps()
    {
        $serialized = serialize(new Envelope(new DummyMessage('dummy'), [new DummyMessage('not a stamp')]));

        $this->expectException(\BadMethodCallException::class);
        $this->expectExceptionMessage('Cannot unserialize '.Envelope::class);

        unserialize($serialized);
    }

    public function testUnserializeRejectsReferences()
    {
        foreach ([
            'stamps' => static function (Envelope $a, Envelope $b) { $b->stamps = &$a->stamps; },
            'stamps of a class' => static function (Envelope $a, Envelope $b) { $b->stamps[DelayStamp::class] = &$a->stamps[DelayStamp::class]; },
            'stamp' => static function (Envelope $a, Envelope $b) { $b->stamps[DelayStamp::class][0] = &$a->stamps[DelayStamp::class][0]; },
            'message' => static function (Envelope $a, Envelope $b) { $b->message = &$a->message; },
        ] as $shared => $bind) {
            $a = new Envelope(new DummyMessage('a'), [new DelayStamp(5)]);
            $b = new Envelope(new DummyMessage('b'), [new DelayStamp(5)]);
            \Closure::bind($bind, null, Envelope::class)($a, $b);

            try {
                unserialize(serialize([$a, $b]));
                $this->fail(\sprintf('Unserializing envelopes that share their %s by reference should fail.', $shared));
            } catch (\BadMethodCallException $e) {
                $this->assertSame('Cannot unserialize '.Envelope::class, $e->getMessage());
            }
        }
    }

    public function testUnserializeKeepsEnvelopesThatShareObjects()
    {
        $stamp = new DelayStamp(5);
        $message = new DummyMessage('dummy');
        $envelope = (new Envelope($message, [$stamp]))->with(new ReceivedStamp('a'));
        $envelopes = [$envelope, Envelope::wrap($envelope), $envelope->with(new ReceivedStamp('b')), new Envelope($message, [$stamp])];

        $unserialized = unserialize(serialize($envelopes));

        $this->assertEquals($envelopes, $unserialized);
        $this->assertSame($unserialized[0]->getMessage(), $unserialized[3]->getMessage());
        $this->assertSame($unserialized[0]->last(DelayStamp::class), $unserialized[3]->last(DelayStamp::class));
    }
}

interface DummyFooBarStampInterface extends StampInterface
{
}
interface DummyNothingImplementsMeStampInterface extends StampInterface
{
}
class DummyImplementsFooBarStamp implements DummyFooBarStampInterface
{
}
class DummyExtendsFooBarStamp extends DummyImplementsFooBarStamp
{
}
