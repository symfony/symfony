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

use Symfony\Component\HttpClient\NativeHttpClient;
use Symfony\Component\Process\PhpExecutableFinder;
use Symfony\Component\Process\Process;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * @group dns-sensitive
 */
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

    /**
     * @requires extension openssl
     *
     * @dataProvider provideProxyAuthorizationIsNotSentThroughTheTunnel
     */
    public function testProxyAuthorizationIsNotSentThroughTheTunnel(string $proxyAuth, array $headers)
    {
        $finder = new PhpExecutableFinder();
        $process = new Process(array_merge([$finder->find(false)], $finder->findArguments(), [__DIR__.'/Fixtures/tls/proxy-server.php', '8069']));
        $process->start();

        try {
            do {
                usleep(50000);
            } while ($process->isRunning() && !@fsockopen('127.0.0.1', 8069));

            $response = $this->getHttpClient(__FUNCTION__)->request('GET', 'https://localhost/', [
                'proxy' => 'http://'.$proxyAuth.'@127.0.0.1:8069',
                'headers' => $headers,
                'cafile' => __DIR__.'/Fixtures/tls/server.crt',
            ]);

            $this->assertSame(200, $response->getStatusCode());
            $this->assertArrayNotHasKey('proxy-authorization', $response->toArray());
        } finally {
            $process->stop();
        }
    }

    public static function provideProxyAuthorizationIsNotSentThroughTheTunnel(): iterable
    {
        yield ['user:pass', []];
        yield ['user:pass', ['Cookie' => 'foo=proxy-authorization:']];
        yield ['user:pass', ['X-Proxy-Authorization' => 'foo']];
        yield ['foo:bar', ['Proxy-Authorization' => 'Basic '.base64_encode('user:pass')]];
    }
}
