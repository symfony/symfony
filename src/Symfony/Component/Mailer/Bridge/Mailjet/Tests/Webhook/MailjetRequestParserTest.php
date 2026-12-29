<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Mailer\Bridge\Mailjet\Tests\Webhook;

use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Mailer\Bridge\Mailjet\RemoteEvent\MailjetPayloadConverter;
use Symfony\Component\Mailer\Bridge\Mailjet\Webhook\MailjetRequestParser;
use Symfony\Component\Webhook\Client\RequestParserInterface;
use Symfony\Component\Webhook\Exception\RejectWebhookException;
use Symfony\Component\Webhook\Test\AbstractRequestParserTestCase;

class MailjetRequestParserTest extends AbstractRequestParserTestCase
{
    protected function createRequestParser(): RequestParserInterface
    {
        return new MailjetRequestParser(new MailjetPayloadConverter());
    }

    protected function getSecret(): string
    {
        return ':top-secret';
    }

    protected function createRequest(string $payload): Request
    {
        return Request::create('/', 'POST', [], [], [], [
            'Content-Type' => 'application/json',
            'HTTP_Authorization' => 'Basic '.base64_encode(':top-secret'),
        ], $payload);
    }

    public function testRejectMissingCredentials()
    {
        $parser = new MailjetRequestParser(new MailjetPayloadConverter());
        $payload = file_get_contents(__DIR__.'/Fixtures/sent.json');
        $request = Request::create('/', 'POST', [], [], [], [
            'Content-Type' => 'application/json',
        ], $payload);

        $this->expectException(RejectWebhookException::class);
        $this->expectExceptionMessage('Invalid credentials.');
        $parser->parse($request, ':top-secret');
    }

    public function testRejectWrongSecret()
    {
        $parser = new MailjetRequestParser(new MailjetPayloadConverter());
        $payload = file_get_contents(__DIR__.'/Fixtures/sent.json');
        $request = Request::create('/', 'POST', [], [], [], [
            'Content-Type' => 'application/json',
            'HTTP_Authorization' => 'Basic '.base64_encode(':wrong-secret'),
        ], $payload);

        $this->expectException(RejectWebhookException::class);
        $this->expectExceptionMessage('Invalid credentials.');
        $parser->parse($request, ':top-secret');
    }

    public function testParseGroupedEvents()
    {
        $payload = \sprintf('[%s,%s]', file_get_contents(__DIR__.'/Fixtures/sent.json'), file_get_contents(__DIR__.'/Fixtures/click.json'));

        $events = $this->createRequestParser()->parse($this->createRequest($payload), $this->getSecret());

        $this->assertEquals([include __DIR__.'/Fixtures/sent.php', include __DIR__.'/Fixtures/click.php'], $events);
    }

    public function testParseGroupWithASingleEvent()
    {
        $payload = \sprintf('[%s]', file_get_contents(__DIR__.'/Fixtures/open.json'));

        $events = $this->createRequestParser()->parse($this->createRequest($payload), $this->getSecret());

        $this->assertEquals([include __DIR__.'/Fixtures/open.php'], $events);
    }

    public function testUnsupportedEventDoesNotDiscardTheOtherEventsOfTheGroup()
    {
        $payload = \sprintf('[{"event":"unknown"},%s]', file_get_contents(__DIR__.'/Fixtures/bounce.json'));

        $events = $this->createRequestParser()->parse($this->createRequest($payload), $this->getSecret());

        $this->assertEquals([include __DIR__.'/Fixtures/bounce.php'], $events);
    }

    public function testGroupWithUnsupportedEventsOnlyIsRejected()
    {
        $this->expectException(RejectWebhookException::class);
        $this->expectExceptionMessage('Unsupported event "unknown".');

        $this->createRequestParser()->parse($this->createRequest('[{"event":"unknown"},{"event":"other"}]'), $this->getSecret());
    }

    #[TestWith(['[]'])]
    #[TestWith(['{}'])]
    #[TestWith(['["sent"]'])]
    #[TestWith(['[{"time":1433333949}]'])]
    public function testRejectMalformedPayload(string $payload)
    {
        $this->expectException(RejectWebhookException::class);
        $this->expectExceptionMessage('Payload is malformed.');

        $this->createRequestParser()->parse($this->createRequest($payload), $this->getSecret());
    }

    public function testSuccessfulResponseIsA200()
    {
        $this->assertSame(200, $this->createRequestParser()->createSuccessfulResponse()->getStatusCode());
    }
}
