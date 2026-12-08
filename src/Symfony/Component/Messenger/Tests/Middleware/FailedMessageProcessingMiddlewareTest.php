<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Messenger\Tests\Middleware;

use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Middleware\FailedMessageProcessingMiddleware;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Symfony\Component\Messenger\Stamp\SentToFailureTransportStamp;
use Symfony\Component\Messenger\Test\Middleware\MiddlewareTestCase;
use Symfony\Component\Messenger\Tests\Fixtures\DummyMessage;

class FailedMessageProcessingMiddlewareTest extends MiddlewareTestCase
{
    #[TestWith([null])]
    #[TestWith([['failed']])]
    public function testAMessageRetriedFromAFailureTransportIsReceivedFromTheTransportItFailedOn(?array $failureTransportNames)
    {
        $envelope = new Envelope(new DummyMessage('Hey'), [new SentToFailureTransportStamp('orders'), new ReceivedStamp('failed')]);

        $envelope = (new FailedMessageProcessingMiddleware($failureTransportNames))->handle($envelope, $this->getStackMock());

        $this->assertSame('orders', $envelope->last(ReceivedStamp::class)?->getTransportName());
    }

    public function testTheTransportItFailedOnIsTrustedOnlyFromAFailureTransport()
    {
        $envelope = new Envelope(new DummyMessage('Hey'), [new SentToFailureTransportStamp('orders'), new ReceivedStamp('invoices')]);

        $envelope = (new FailedMessageProcessingMiddleware(['failed']))->handle($envelope, $this->getStackMock());

        $this->assertSame('invoices', $envelope->last(ReceivedStamp::class)?->getTransportName());
    }

    public function testTheTransportItFailedOnIsTrustedFromAnyTransportWithoutTheNamesOfTheFailureTransports()
    {
        $envelope = new Envelope(new DummyMessage('Hey'), [new SentToFailureTransportStamp('orders'), new ReceivedStamp('invoices')]);

        $envelope = (new FailedMessageProcessingMiddleware())->handle($envelope, $this->getStackMock());

        $this->assertSame('orders', $envelope->last(ReceivedStamp::class)?->getTransportName());
    }

    public function testADispatchedMessageIsNotMarkedAsReceived()
    {
        $envelope = new Envelope(new DummyMessage('Hey'), [new SentToFailureTransportStamp('orders')]);

        $envelope = (new FailedMessageProcessingMiddleware(['failed']))->handle($envelope, $this->getStackMock());

        $this->assertNull($envelope->last(ReceivedStamp::class));
    }
}
