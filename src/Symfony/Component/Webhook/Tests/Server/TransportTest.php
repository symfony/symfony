<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Webhook\Tests\Server;

use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\RemoteEvent\RemoteEvent;
use Symfony\Component\Webhook\Server\RequestConfiguratorInterface;
use Symfony\Component\Webhook\Server\Transport;
use Symfony\Component\Webhook\Subscriber;

class TransportTest extends TestCase
{
    public function testSubscriberUrlIsNotAUriTemplate()
    {
        $requestedUrl = null;
        $client = new MockHttpClient(static function (string $method, string $url) use (&$requestedUrl): MockResponse {
            $requestedUrl = $url;

            return new MockResponse();
        });
        $configurator = $this->createStub(RequestConfiguratorInterface::class);

        $transport = new Transport($client, $configurator, $configurator, $configurator);
        $transport->send(new Subscriber('https://example.com/hook?token={secret}', 'signing-secret'), new RemoteEvent('order.paid', '42', []));

        $this->assertSame('https://example.com/hook?token=%7Bsecret%7D', $requestedUrl);
    }
}
