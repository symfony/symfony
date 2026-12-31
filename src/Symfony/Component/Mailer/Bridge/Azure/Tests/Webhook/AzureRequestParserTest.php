<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Mailer\Bridge\Azure\Tests\Webhook;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Mailer\Bridge\Azure\RemoteEvent\AzurePayloadConverter;
use Symfony\Component\Mailer\Bridge\Azure\Webhook\AzureRequestParser;
use Symfony\Component\Webhook\Client\RequestParserInterface;
use Symfony\Component\Webhook\Test\AbstractRequestParserTestCase;

class AzureRequestParserTest extends AbstractRequestParserTestCase
{
    public function testUnsupportedAndMalformedEventsOfABatchAreSkipped()
    {
        [$delivery, $engagement] = json_decode(file_get_contents(__DIR__.'/Fixtures/batch.json'), true);
        $payload = [
            ['eventType' => 'Microsoft.Communication.SMSDeliveryReportReceived', 'data' => ['messageId' => 'sms']],
            $delivery,
            ['eventType' => 'Microsoft.Communication.CallEnded', 'data' => []],
            $engagement,
        ];

        $events = $this->createRequestParser()->parse($this->createRequest(json_encode($payload)), self::SECRET);

        $this->assertSame(['00000000-0000-0000-0000-000000000001', '00000000-0000-0000-0000-000000000005'], \array_map(static fn ($event) => $event->getId(), $events));
    }

    protected function createRequestParser(): RequestParserInterface
    {
        return new AzureRequestParser(new AzurePayloadConverter());
    }

    protected function createRequest(string $payload): Request
    {
        return Request::create('/?secret='.self::SECRET, 'POST', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
        ], $payload);
    }

    protected function getSecret(): string
    {
        return self::SECRET;
    }

    private const SECRET = 'the-webhook-secret';
}
