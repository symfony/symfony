<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HttpClient\Tests;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bridge\PhpUnit\DnsMock;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\NativeHttpClient;
use Symfony\Component\Process\Process;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\Test\TestHttpServer;

#[Group('dns-sensitive')]
class NativeHttpClientTest extends HttpClientTestCase
{
    protected function getHttpClient(string $testCase): HttpClientInterface
    {
        return new NativeHttpClient();
    }

    public function testInformationalResponseStream()
    {
        $this->markTestSkipped('NativeHttpClient doesn\'t support informational status codes.');
    }

    public function testTimeoutOnInitialize()
    {
        $this->markTestSkipped('NativeHttpClient doesn\'t support opening concurrent requests.');
    }

    public function testTimeoutOnDestruct()
    {
        $this->markTestSkipped('NativeHttpClient doesn\'t support opening concurrent requests.');
    }

    public function testHttp2PushVulcain()
    {
        $this->markTestSkipped('NativeHttpClient doesn\'t support HTTP/2.');
    }

    public function testHttp2PushVulcainWithOtherTlsOptions()
    {
        $this->markTestSkipped('NativeHttpClient doesn\'t support HTTP/2.');
    }

    public function testHttp2PushVulcainWithUnusedResponse()
    {
        $this->markTestSkipped('NativeHttpClient doesn\'t support HTTP/2.');
    }

    public function testIPv6Resolve()
    {
        TestHttpServer::start(-self::port(8087));

        DnsMock::withMockedHosts([
            'symfony.com' => [
                [
                    'type' => 'AAAA',
                    'ipv6' => '::1',
                ],
            ],
        ]);

        $client = $this->getHttpClient(__FUNCTION__);
        $response = $client->request('GET', 'http://symfony.com:'.self::port(8087).'/');

        $this->assertSame(200, $response->getStatusCode());

        DnsMock::withMockedHosts([]);
    }

    public function testUnixSocket()
    {
        $this->markTestSkipped('NativeHttpClient doesn\'t support binding to unix sockets.');
    }

    #[TestWith(['GET', "HTTP/1.1 200 OK\r\n"])]
    #[TestWith(['POST', "HTTP/1.1 200 OK\r\nContent-Ty"])]
    #[TestWith(['POST', "HTTP/1.1 201 Created\r\nContent-Length: 0\r\n"])]
    #[TestWith(['GET', "HTTP/1.1 400 Bad Request\r\nContent-Type: application/json\r\n"])]
    #[TestWith(['POST', "HTTP/1.1 100 Continue\r\n\r\nHTTP/1.1 200 OK\r\n"])]
    public function testConnectionClosedBeforeTheEndOfTheHeadersIsATransportError(string $method, string $reply)
    {
        $server = $this->startRespondAndCloseServer($reply);
        $response = $this->getHttpClient(__FUNCTION__)->request($method, 'http://'.$server->getOutput().'/', ['body' => 'POST' === $method ? 'foo=bar' : '']);

        $this->expectException(TransportException::class);
        $this->expectExceptionMessage('Connection closed before the end of the response headers');

        $response->getStatusCode();
    }

    #[TestWith(['POST', "HTTP/1.1 204 No Content\r\n\r\n", 204, ''])]
    #[TestWith(['GET', "HTTP/1.1 200 OK\r\nConnection: close\r\n\r\n", 200, ''])]
    #[TestWith(['GET', "HTTP/1.1 200 OK\r\nConnection: close\r\n\r\nfoo", 200, 'foo'])]
    public function testConnectionClosedAfterTheEndOfTheHeadersIsNotAnError(string $method, string $reply, int $statusCode, string $content)
    {
        $server = $this->startRespondAndCloseServer($reply);
        $response = $this->getHttpClient(__FUNCTION__)->request($method, 'http://'.$server->getOutput().'/', ['body' => 'POST' === $method ? 'foo=bar' : '']);

        $this->assertSame($statusCode, $response->getStatusCode());
        $this->assertSame($content, $response->getContent(false));
    }

    #[TestWith(['GET', "HTTP/1.1 200 OK\r\n"])]
    #[TestWith(['POST', "HTTP/1.1 200 OK\r\nContent-Ty"])]
    #[TestWith(['GET', "HTTP/1.1 302 Found\r\nLocation: /foo\r\n"])]
    #[TestWith(['POST', "HTTP/1.1 100 Continue\r\n\r\nHTTP/1.1 200 OK\r\n"])]
    public function testIdleTimeoutBeforeTheEndOfTheHeadersIsATransportError(string $method, string $reply)
    {
        $server = $this->startRespondAndCloseServer($reply, 5);
        $response = $this->getHttpClient(__FUNCTION__)->request($method, 'http://'.$server->getOutput().'/', ['body' => 'POST' === $method ? 'foo=bar' : '', 'timeout' => 0.5]);

        $this->expectException(TransportException::class);
        $this->expectExceptionMessage('Idle timeout reached for "http://'.$server->getOutput().'/".');

        $response->getStatusCode();
    }

    private function startRespondAndCloseServer(string $reply, int $delay = 0): Process
    {
        $server = new Process([\PHP_BINARY, __DIR__.'/Fixtures/respond-and-close.php', (string) $delay], null, null, $reply);
        $server->start();
        $server->waitUntil(static fn ($type) => Process::OUT === $type);

        return $server;
    }
}
