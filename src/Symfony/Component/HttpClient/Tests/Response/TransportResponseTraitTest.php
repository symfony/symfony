<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HttpClient\Tests\Response;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\AmpHttpClient;
use Symfony\Component\HttpClient\CurlHttpClient;
use Symfony\Component\HttpClient\Exception\ServerException;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\NativeHttpClient;
use Symfony\Component\HttpClient\Tests\TestServerPortTrait;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\Test\TestHttpServer;

#[RequiresPhpExtension('zlib')]
class TransportResponseTraitTest extends TestCase
{
    use TestServerPortTrait;

    public static function setUpBeforeClass(): void
    {
        TestHttpServer::start(self::port(8097), __DIR__.'/../Fixtures/inflate');
    }

    public static function tearDownAfterClass(): void
    {
        TestHttpServer::stop(self::port(8097));
    }

    public static function provideClients(): iterable
    {
        yield 'native' => [NativeHttpClient::class];
        yield 'curl' => [CurlHttpClient::class];
        yield 'amp' => [AmpHttpClient::class];
    }

    #[DataProvider('provideClients')]
    public function testHighlyCompressedBodyIsAccepted(string $clientClass)
    {
        $response = $this->createClient($clientClass)->request('GET', $this->url('/matrix'));

        $this->assertSame(json_encode(array_fill(0, 1500, array_fill(0, 1500, 0))), $response->getContent());
    }

    #[DataProvider('provideClients')]
    public function testMaxResponseSizeCountsDecodedBytes(string $clientClass)
    {
        $client = $this->createClient($clientClass)->withOptions(['max_response_size' => 65536]);
        $response = $client->request('GET', $this->url('/matrix'));

        $this->expectException(TransportException::class);
        $this->expectExceptionMessage('Response body exceeds the limit of 65536 bytes.');
        $response->getContent(false);
    }

    #[DataProvider('provideClients')]
    public function testMaxResponseSizeAllowsStreamingAnExactMatch(string $clientClass)
    {
        $client = $this->createClient($clientClass);
        $response = $client->request('GET', $this->url('/matrix'), ['max_response_size' => 4503001, 'buffer' => false]);
        $size = 0;

        foreach ($client->stream($response) as $chunk) {
            $size += \strlen($chunk->getContent());
        }

        $this->assertSame(4503001, $size);
    }

    #[DataProvider('provideClients')]
    public function testAllTheMembersOfAGzipBodyAreDecoded(string $clientClass)
    {
        $client = $this->createClient($clientClass);

        $this->assertSame('first second ', $client->request('GET', $this->url('/members'))->getContent());
        $this->assertSame('first second ', $client->request('GET', $this->url('/split-members'))->getContent());
    }

    #[DataProvider('provideClients')]
    public function testHighlyCompressedErrorBodyStaysReadableWhenTheResponseIsDiscarded(string $clientClass)
    {
        $client = $this->createClient($clientClass);
        $url = $this->url('/matrix-error');

        try {
            $client->request('GET', $url);
            $this->fail(ServerException::class.' expected');
        } catch (ServerException $e) {
            $this->assertSame(\sprintf('HTTP/1.1 500 Internal Server Error returned for "%s".', $url), $e->getMessage());
        }

        $this->assertSame(json_encode(array_fill(0, 1500, array_fill(0, 1500, 0))), $e->getResponse()->getContent(false));
    }

    #[DataProvider('provideClients')]
    public function testNamesOfTheGzipContentCoding(string $clientClass)
    {
        $client = $this->createClient($clientClass);

        $this->assertSame('foo', $client->request('GET', $this->url('/content-encoding?GZIP'))->getContent());
        $this->assertSame('foo', $client->request('GET', $this->url('/content-encoding?x-gzip'))->getContent());
    }

    public function testManyTinyChunksAreReadInLinearTime()
    {
        $client = $this->createClient(CurlHttpClient::class);
        $response = $client->request('GET', $this->url('/tiny-chunks'));
        $response->getHeaders();

        // The server handles one request at a time, so the body of the first response is queued meanwhile
        $client->request('GET', $this->url('/'))->getContent();

        $start = microtime(true);
        $this->assertSame(str_repeat('x', 100000), $response->getContent());
        $this->assertLessThan(4, microtime(true) - $start);
    }

    private function createClient(string $clientClass): HttpClientInterface
    {
        if (CurlHttpClient::class === $clientClass && !\extension_loaded('curl')) {
            $this->markTestSkipped('The "curl" extension is not available.');
        }

        return new $clientClass();
    }

    private function url(string $path): string
    {
        return 'http://localhost:'.self::port(8097).$path;
    }
}
