<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Messenger\Bridge\Amqp\Tests\Transport;

use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Messenger\Bridge\Amqp\Transport\AmqpStamp;

#[RequiresPhpExtension('amqp')]
class AmqpStampTest extends TestCase
{
    public function testRoutingKeyOnly()
    {
        $stamp = new AmqpStamp('routing_key');
        $this->assertSame('routing_key', $stamp->getRoutingKey());
        $this->assertSame(\AMQP_NOPARAM, $stamp->getFlags());
        $this->assertSame([], $stamp->getAttributes());
    }

    public function testFlagsAndAttributes()
    {
        $stamp = new AmqpStamp(null, \AMQP_DURABLE, ['delivery_mode' => 'unknown']);
        $this->assertNull($stamp->getRoutingKey());
        $this->assertSame(\AMQP_DURABLE, $stamp->getFlags());
        $this->assertSame(['delivery_mode' => 'unknown'], $stamp->getAttributes());
    }

    public function testCreateFromAmqpEnvelope()
    {
        $amqpEnvelope = $this->createStub(\AMQPEnvelope::class);
        $amqpEnvelope->method('getRoutingKey')->willReturn('routingkey');
        $amqpEnvelope->method('getDeliveryMode')->willReturn(2);
        $amqpEnvelope->method('getPriority')->willReturn(5);
        $amqpEnvelope->method('getAppId')->willReturn('appid');
        $amqpEnvelope->method('getCorrelationId')->willReturn('foo');

        $stamp = AmqpStamp::createFromAmqpEnvelope($amqpEnvelope);

        $this->assertSame($amqpEnvelope->getRoutingKey(), $stamp->getRoutingKey());
        $this->assertSame($amqpEnvelope->getDeliveryMode(), $stamp->getAttributes()['delivery_mode']);
        $this->assertSame($amqpEnvelope->getPriority(), $stamp->getAttributes()['priority']);
        $this->assertSame($amqpEnvelope->getAppId(), $stamp->getAttributes()['app_id']);
        $this->assertSame($amqpEnvelope->getCorrelationId(), $stamp->getAttributes()['correlation_id']);
        $this->assertSame(\AMQP_NOPARAM, $stamp->getFlags());
    }

    public function testCreateFromAmqpEnvelopeDoesNotCopyZeroPriority()
    {
        $amqpEnvelope = $this->createStub(\AMQPEnvelope::class);
        $amqpEnvelope->method('getPriority')->willReturn(0);

        $stamp = AmqpStamp::createFromAmqpEnvelope($amqpEnvelope);

        $this->assertArrayNotHasKey('priority', $stamp->getAttributes());
    }

    public function testCreateFromAmqpEnvelopeKeepsPreviousZeroPriority()
    {
        $amqpEnvelope = $this->createStub(\AMQPEnvelope::class);
        $amqpEnvelope->method('getPriority')->willReturn(0);

        $previousStamp = new AmqpStamp(null, \AMQP_NOPARAM, ['priority' => 0]);

        $stamp = AmqpStamp::createFromAmqpEnvelope($amqpEnvelope, $previousStamp);

        $this->assertArrayHasKey('priority', $stamp->getAttributes());
        $this->assertSame(0, $stamp->getAttributes()['priority']);
    }

    public function testCreateFromAmqpEnvelopeOnlyKeepsAnExplicitUserId()
    {
        $amqpEnvelope = $this->createStub(\AMQPEnvelope::class);
        $amqpEnvelope->method('getUserId')->willReturn('producer');

        $this->assertArrayNotHasKey('user_id', AmqpStamp::createFromAmqpEnvelope($amqpEnvelope)->getAttributes());
        $this->assertArrayNotHasKey('user_id', AmqpStamp::createFromAmqpEnvelope($amqpEnvelope, null, 'original_queue')->getAttributes());

        $stamp = AmqpStamp::createFromAmqpEnvelope($amqpEnvelope, new AmqpStamp(null, \AMQP_NOPARAM, ['user_id' => 'consumer']));
        $this->assertSame('consumer', $stamp->getAttributes()['user_id']);
    }

    public function testCreateFromAmqpEnvelopeDoesNotCopyTheCcHeader()
    {
        $amqpEnvelope = $this->createStub(\AMQPEnvelope::class);
        $amqpEnvelope->method('getHeaders')->willReturn(['CC' => ['other_queue'], 'x-some-header' => 'foo']);

        $this->assertSame(['x-some-header' => 'foo'], AmqpStamp::createFromAmqpEnvelope($amqpEnvelope)->getAttributes()['headers']);
        $this->assertSame(['x-some-header' => 'foo'], AmqpStamp::createFromAmqpEnvelope($amqpEnvelope, null, 'original_queue')->getAttributes()['headers']);

        $stamp = AmqpStamp::createFromAmqpEnvelope($amqpEnvelope, new AmqpStamp(null, \AMQP_NOPARAM, ['headers' => ['CC' => ['explicit_queue']]]));
        $this->assertSame(['CC' => ['explicit_queue']], $stamp->getAttributes()['headers']);
    }

    public function testCreateFromAmqpEnvelopeDoesNotCopyTheClaimCheckHeaders()
    {
        $amqpEnvelope = $this->createStub(\AMQPEnvelope::class);
        $amqpEnvelope->method('getHeaders')->willReturn([
            'X-Symfony-Messenger-Claim-Check' => '1',
            'X-Symfony-Messenger-Claim-Check-Type' => 'App\Message\Foo',
            'X-Symfony-Messenger-Claim-Check-Bus' => 'event.bus',
            'x-some-header' => 'foo',
        ]);

        $this->assertSame(['x-some-header' => 'foo'], AmqpStamp::createFromAmqpEnvelope($amqpEnvelope)->getAttributes()['headers']);
        $this->assertSame(['x-some-header' => 'foo'], AmqpStamp::createFromAmqpEnvelope($amqpEnvelope, null, 'original_queue')->getAttributes()['headers']);
    }

    public function testCreateFromAmqpEnvelopeWithPreviousStamp()
    {
        $amqpEnvelope = $this->createStub(\AMQPEnvelope::class);
        $amqpEnvelope->method('getRoutingKey')->willReturn('routingkey');
        $amqpEnvelope->method('getDeliveryMode')->willReturn(2);
        $amqpEnvelope->method('getPriority')->willReturn(5);
        $amqpEnvelope->method('getAppId')->willReturn('appid');
        $amqpEnvelope->method('getCorrelationId')->willReturn('foo');

        $previousStamp = new AmqpStamp('otherroutingkey', \AMQP_MANDATORY, [
            'priority' => 8,
            'correlation_id' => 'bar',
        ]);

        $stamp = AmqpStamp::createFromAmqpEnvelope($amqpEnvelope, $previousStamp);

        $this->assertSame('otherroutingkey', $stamp->getRoutingKey());
        $this->assertSame($amqpEnvelope->getDeliveryMode(), $stamp->getAttributes()['delivery_mode']);
        $this->assertSame(8, $stamp->getAttributes()['priority']);
        $this->assertSame($amqpEnvelope->getAppId(), $stamp->getAttributes()['app_id']);
        $this->assertSame('bar', $stamp->getAttributes()['correlation_id']);
        $this->assertSame(\AMQP_MANDATORY, $stamp->getFlags());
    }
}
