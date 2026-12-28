<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Mailer\Bridge\Postmark\Tests\Webhook;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Mailer\Bridge\Postmark\RemoteEvent\PostmarkPayloadConverter;
use Symfony\Component\Mailer\Bridge\Postmark\Webhook\PostmarkRequestParser;
use Symfony\Component\Webhook\Client\RequestParserInterface;
use Symfony\Component\Webhook\Exception\RejectWebhookException;
use Symfony\Component\Webhook\Test\AbstractRequestParserTestCase;

class PostmarkRequestParserTest extends AbstractRequestParserTestCase
{
    protected function createRequestParser(): RequestParserInterface
    {
        return new PostmarkRequestParser(new PostmarkPayloadConverter());
    }

    protected function getSecret(): string
    {
        return 'symfony:top-secret';
    }

    protected function createRequest(string $payload): Request
    {
        return Request::create('/', 'POST', [], [], [], [
            'Content-Type' => 'application/json',
            'REMOTE_ADDR' => '3.134.147.250',
            'HTTP_Authorization' => 'Basic '.base64_encode('symfony:top-secret'),
        ], $payload);
    }

    public function testProviderIpsExcludesLocalhost()
    {
        $this->assertNotContains('127.0.0.1', PostmarkRequestParser::PROVIDER_IPS);
    }

    public function testDefaultRejectsLocalhost()
    {
        $parser = new PostmarkRequestParser(new PostmarkPayloadConverter());
        $payload = file_get_contents(__DIR__.'/Fixtures/delivery.json');
        $request = Request::create('/', 'POST', [], [], [], [
            'Content-Type' => 'application/json',
            'REMOTE_ADDR' => '127.0.0.1',
        ], $payload);

        $this->expectException(RejectWebhookException::class);
        $parser->parse($request, '');
    }

    public function testAcceptsExplicitlyAllowedIp()
    {
        $parser = new PostmarkRequestParser(new PostmarkPayloadConverter(), ['127.0.0.1']);
        $payload = file_get_contents(__DIR__.'/Fixtures/delivery.json');
        $request = Request::create('/', 'POST', [], [], [], [
            'Content-Type' => 'application/json',
            'REMOTE_ADDR' => '127.0.0.1',
        ], $payload);

        $this->assertNotNull($parser->parse($request, ''));
    }

    public function testRejectMissingCredentials()
    {
        $parser = new PostmarkRequestParser(new PostmarkPayloadConverter());
        $payload = file_get_contents(__DIR__.'/Fixtures/delivery.json');
        $request = Request::create('/', 'POST', [], [], [], [
            'Content-Type' => 'application/json',
            'REMOTE_ADDR' => '3.134.147.250',
        ], $payload);

        $this->expectException(RejectWebhookException::class);
        $this->expectExceptionMessage('Invalid credentials.');
        $parser->parse($request, 'symfony:top-secret');
    }

    public function testRejectWrongSecret()
    {
        $parser = new PostmarkRequestParser(new PostmarkPayloadConverter());
        $payload = file_get_contents(__DIR__.'/Fixtures/delivery.json');
        $request = Request::create('/', 'POST', [], [], [], [
            'Content-Type' => 'application/json',
            'REMOTE_ADDR' => '3.134.147.250',
            'HTTP_Authorization' => 'Basic '.base64_encode('symfony:wrong-secret'),
        ], $payload);

        $this->expectException(RejectWebhookException::class);
        $this->expectExceptionMessage('Invalid credentials.');
        $parser->parse($request, 'symfony:top-secret');
    }

    public function testRejectsReactivation()
    {
        $payload = json_decode(file_get_contents(__DIR__.'/Fixtures/subscription_change_manual_suppression.json'), true);
        $payload['SuppressSending'] = false;
        $payload['SuppressionReason'] = null;
        $payload['Metadata'] = new \stdClass();

        $this->expectException(RejectWebhookException::class);
        $this->expectExceptionMessage('Unsupported subscription reactivation.');
        $this->createRequestParser()->parse($this->createRequest(json_encode($payload)), $this->getSecret());
    }

    public function testRejectsDeliveryWithoutMessageId()
    {
        $payload = json_decode(file_get_contents(__DIR__.'/Fixtures/delivery.json'), true);
        $payload['MessageID'] = null;

        $this->expectException(RejectWebhookException::class);
        $this->expectExceptionMessage('Payload is malformed.');
        $this->createRequestParser()->parse($this->createRequest(json_encode($payload)), $this->getSecret());
    }
}
