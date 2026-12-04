<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Webhook\Tests\Client;

use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestMatcher\IsJsonRequestMatcher;
use Symfony\Component\HttpFoundation\RequestMatcherInterface;
use Symfony\Component\RemoteEvent\RemoteEvent;
use Symfony\Component\Webhook\Client\AbstractRequestParser;
use Symfony\Component\Webhook\Client\RequestParser;
use Symfony\Component\Webhook\Exception\RejectWebhookException;

class RequestParserTest extends TestCase
{
    public function testParseDoesNotMatch()
    {
        $this->expectException(RejectWebhookException::class);
        (new RequestParser())->parse(new Request(), '$ecret');
    }

    public function testParseRejectsAJsonBodyThatIsNotAnArray()
    {
        $this->expectException(RejectWebhookException::class);
        $this->expectExceptionMessage('Request body is malformed.');

        $request = Request::create('/', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], '1');
        $parser = new class extends AbstractRequestParser {
            protected function getRequestMatcher(): RequestMatcherInterface
            {
                return new IsJsonRequestMatcher();
            }

            protected function doParse(Request $request, #[\SensitiveParameter] string $secret): ?RemoteEvent
            {
                $request->toArray();

                return null;
            }
        };
        $parser->parse($request, '$ecret');
    }

    public function testParseReturnsTheRemoteEventOfASignedRequest()
    {
        $request = $this->createSignedRequest('{"user":42}', '$ecret');

        $event = (new RequestParser())->parse($request, '$ecret');

        $this->assertSame('user.created', $event->getName());
        $this->assertSame('7a6ba3d2', $event->getId());
        $this->assertSame(['user' => 42], $event->getPayload());
    }

    public function testParseRejectsAForgedSignatureBeforeDecodingTheBody()
    {
        $request = $this->createSignedRequest('1', 'not the secret');

        $this->expectException(RejectWebhookException::class);
        $this->expectExceptionMessage('Signature is wrong.');

        (new RequestParser())->parse($request, '$ecret');
    }

    public function testParseRejectsASignedJsonBodyThatIsNotAnArray()
    {
        $request = $this->createSignedRequest('1', '$ecret');

        try {
            (new RequestParser())->parse($request, '$ecret');
            $this->fail('A RejectWebhookException should have been thrown.');
        } catch (RejectWebhookException $e) {
            $this->assertSame(406, $e->getStatusCode());
            $this->assertSame('Request body is malformed.', $e->getMessage());
        }
    }

    private function createSignedRequest(string $body, string $signingSecret): Request
    {
        return Request::create('/', 'POST', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_WEBHOOK_EVENT' => 'user.created',
            'HTTP_WEBHOOK_ID' => '7a6ba3d2',
            'HTTP_WEBHOOK_SIGNATURE' => 'sha256='.hash_hmac('sha256', 'user.created7a6ba3d2'.$body, $signingSecret),
        ], $body);
    }
}
