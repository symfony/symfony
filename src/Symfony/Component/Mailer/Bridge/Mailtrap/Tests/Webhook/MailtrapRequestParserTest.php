<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Mailer\Bridge\Mailtrap\Tests\Webhook;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Mailer\Bridge\Mailtrap\RemoteEvent\MailtrapPayloadConverter;
use Symfony\Component\Mailer\Bridge\Mailtrap\Webhook\MailtrapRequestParser;
use Symfony\Component\Mailer\Exception\InvalidArgumentException;
use Symfony\Component\Webhook\Client\RequestParserInterface;
use Symfony\Component\Webhook\Exception\RejectWebhookException;
use Symfony\Component\Webhook\Test\AbstractRequestParserTestCase;

class MailtrapRequestParserTest extends AbstractRequestParserTestCase
{
    protected function createRequestParser(): RequestParserInterface
    {
        return new MailtrapRequestParser(new MailtrapPayloadConverter());
    }

    protected function getSecret(): string
    {
        return 'top-secret';
    }

    protected function createRequest(string $payload): Request
    {
        return Request::create('/', 'POST', [], [], [], [
            'Content-Type' => 'application/json',
            'HTTP_Mailtrap-Signature' => hash_hmac('sha256', $payload, 'top-secret'),
        ], $payload);
    }

    public function testRejectMissingSignature()
    {
        $parser = new MailtrapRequestParser(new MailtrapPayloadConverter());
        $payload = file_get_contents(__DIR__.'/Fixtures/delivery.json');
        $request = Request::create('/', 'POST', [], [], [], [
            'Content-Type' => 'application/json',
        ], $payload);

        $this->expectException(RejectWebhookException::class);
        $this->expectExceptionMessage('Signature is required.');
        $parser->parse($request, 'top-secret');
    }

    public function testRejectWrongSecret()
    {
        $parser = new MailtrapRequestParser(new MailtrapPayloadConverter());
        $payload = file_get_contents(__DIR__.'/Fixtures/delivery.json');
        $request = Request::create('/', 'POST', [], [], [], [
            'Content-Type' => 'application/json',
            'HTTP_Mailtrap-Signature' => hash_hmac('sha256', $payload, 'wrong-secret'),
        ], $payload);

        $this->expectException(RejectWebhookException::class);
        $this->expectExceptionMessage('Signature is wrong.');
        $parser->parse($request, 'top-secret');
    }

    public function testRequestSignedWithAnEmptySecretIsRejected()
    {
        $parser = new MailtrapRequestParser(new MailtrapPayloadConverter());
        $payload = file_get_contents(__DIR__.'/Fixtures/delivery.json');
        $request = Request::create('/', 'POST', [], [], [], [
            'Content-Type' => 'application/json',
            'HTTP_Mailtrap-Signature' => 'beb0cf17a6314aa51243ae6cfd66809bff36fa6764311d16bdd3d8c68601567c',
        ], $payload);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('A non-empty secret is required.');

        $parser->parse($request, '');
    }

    public function testUnsupportedEventDoesNotDiscardTheOtherEventsOfTheBatch()
    {
        [$bounce, $click] = json_decode(file_get_contents(__DIR__.'/Fixtures/batch.json'), true)['events'];
        $unsupported = ['event' => 'subscription preferences update'] + $click;
        $request = $this->createRequest(json_encode(['events' => [$unsupported, $bounce, $unsupported, $click]]));

        $events = $this->createRequestParser()->parse($request, $this->getSecret());

        $this->assertSame(['bounce', 'click'], \array_map(static fn ($event) => $event->getName(), $events));
    }

    public function testBatchWithUnsupportedEventsOnlyIsRejected()
    {
        $click = json_decode(file_get_contents(__DIR__.'/Fixtures/click.json'), true)['events'][0];
        $request = $this->createRequest(json_encode(['events' => [['event' => 'first'] + $click, ['event' => 'second'] + $click]]));

        $this->expectException(RejectWebhookException::class);
        $this->expectExceptionMessage('Unsupported event "first".');

        $this->createRequestParser()->parse($request, $this->getSecret());
    }

    public function testSuccessfulResponseIsA200()
    {
        $this->assertSame(200, $this->createRequestParser()->createSuccessfulResponse()->getStatusCode());
    }
}
