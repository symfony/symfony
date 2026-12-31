<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HttpClient\Tests\DependencyInjection;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\Configuration;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Config\Definition\Processor;
use Symfony\Component\HttpClient\HttpClientBundle;

class ConfigurationTest extends TestCase
{
    public function testDefaultConfig()
    {
        $this->assertSame([
            'enabled' => true,
            'recorder' => [
                'enabled' => null,
                'redactor' => null,
                'redact' => [],
                'redact_except' => [],
            ],
            'scoped_clients' => [],
        ], $this->process([]));
    }

    public function testRecorderShortcuts()
    {
        $this->assertTrue($this->process(['recorder' => true])['recorder']['enabled']);
        $this->assertTrue($this->process(['recorder' => null])['recorder']['enabled']);
        $this->assertFalse($this->process(['recorder' => false])['recorder']['enabled']);
        $this->assertNull($this->process(['recorder' => ['redact' => ['pin']]])['recorder']['enabled']);
        $this->assertFalse($this->process(['recorder' => ['enabled' => false, 'redact' => ['pin']]])['recorder']['enabled']);
        $this->assertNull($this->process(['recorder' => ['redact' => ['pin']]], ['recorder' => ['redact_except' => ['code']]])['recorder']['enabled']);
    }

    public function testMaxResponseSize()
    {
        $config = $this->process([
            'default_options' => ['max_response_size' => 10000],
            'scoped_clients' => ['feed' => ['base_uri' => 'https://example.com', 'max_response_size' => 0]],
        ]);

        $this->assertSame(10000, $config['default_options']['max_response_size']);
        $this->assertSame(0, $config['scoped_clients']['feed']['max_response_size']);

        $this->expectException(InvalidConfigurationException::class);
        $this->process(['default_options' => ['max_response_size' => -1]]);
    }

    public function testScopedClientsInheritRateLimiterAndRetryFailedConfiguration()
    {
        $config = $this->process([
            'default_options' => ['rate_limiter' => 'default_limiter', 'retry_failed' => ['max_retries' => 77]],
            'scoped_clients' => [
                'foo' => ['base_uri' => 'http://example.com'],
                'bar' => ['base_uri' => 'http://example.com', 'rate_limiter' => true, 'retry_failed' => true],
                'baz' => ['base_uri' => 'http://example.com', 'rate_limiter' => false, 'retry_failed' => false],
                'qux' => ['base_uri' => 'http://example.com', 'rate_limiter' => 'foo_limiter', 'retry_failed' => ['max_retries' => 88, 'delay' => 999]],
                'quux' => 'http://example.com',
            ],
        ]);

        $scopedClients = $config['scoped_clients'];

        $this->assertEquals($scopedClients['foo'], $scopedClients['quux']);

        $this->assertSame('default_limiter', $scopedClients['foo']['rate_limiter']);
        $this->assertTrue($scopedClients['foo']['retry_failed']['enabled']);
        $this->assertSame(77, $scopedClients['foo']['retry_failed']['max_retries']);
        $this->assertSame(1000, $scopedClients['foo']['retry_failed']['delay']);

        $this->assertSame('default_limiter', $scopedClients['bar']['rate_limiter']);
        $this->assertTrue($scopedClients['bar']['retry_failed']['enabled']);
        $this->assertSame(77, $scopedClients['bar']['retry_failed']['max_retries']);
        $this->assertSame(1000, $scopedClients['bar']['retry_failed']['delay']);

        $this->assertNull($scopedClients['baz']['rate_limiter']);
        $this->assertFalse($scopedClients['baz']['retry_failed']['enabled']);
        $this->assertSame(3, $scopedClients['baz']['retry_failed']['max_retries']);
        $this->assertSame(1000, $scopedClients['baz']['retry_failed']['delay']);

        $this->assertSame('foo_limiter', $scopedClients['qux']['rate_limiter']);
        $this->assertTrue($scopedClients['qux']['retry_failed']['enabled']);
        $this->assertSame(88, $scopedClients['qux']['retry_failed']['max_retries']);
        $this->assertSame(999, $scopedClients['qux']['retry_failed']['delay']);
    }

    public function testAScopedClientNeedsAScopeOrABaseUri()
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('Either "scope" or "base_uri" should be defined.');

        $this->process(['scoped_clients' => ['foo' => ['timeout' => 3]]]);
    }

    public function testRetryBaseUrisRequireRetriesToBeEnabled()
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('The "base_uris" option requires retries to be enabled.');

        $this->process(['default_options' => ['retry_failed' => ['enabled' => false, 'base_uris' => ['http://example.com']]]]);
    }

    public function testRetryFailedHttpCodesKeyedByCode()
    {
        $httpCodes = [
            429 => ['methods' => ['get']],
            500 => ['methods' => 'HEAD'],
            502 => ['GET'],
            503 => true,
            504 => ['code' => 504, 'methods' => ['GET']],
            507 => 'get',
        ];

        $config = $this->process([
            'default_options' => ['retry_failed' => ['http_codes' => $httpCodes]],
            'scoped_clients' => [
                'foo' => ['base_uri' => 'http://example.com', 'retry_failed' => ['http_codes' => $httpCodes]],
            ],
        ]);

        $expected = [
            429 => ['methods' => ['GET']],
            500 => ['methods' => ['HEAD']],
            502 => ['methods' => ['GET']],
            503 => ['methods' => []],
            504 => ['methods' => ['GET']],
            507 => ['methods' => ['GET']],
        ];
        $this->assertSame($expected, $config['default_options']['retry_failed']['http_codes']);
        $this->assertSame($expected, $config['scoped_clients']['foo']['retry_failed']['http_codes']);
    }

    public function testRetryFailedHttpCodesListItemsRequireTheCode()
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('The attribute "code" must be set for path "http_client.default_options.retry_failed.http_codes".');

        $this->process(['default_options' => ['retry_failed' => ['http_codes' => [['code' => 429], ['methods' => ['GET']]]]]]);
    }

    public function testRetryFailedHttpCodesAcceptsTheDocumentedForms()
    {
        $expected = [
            0 => ['methods' => ['GET', 'HEAD']],
            429 => ['methods' => []],
            500 => ['methods' => ['GET', 'HEAD']],
        ];

        $this->assertSame($expected, $this->process([
            'default_options' => [
                'retry_failed' => [
                    'http_codes' => [
                        0 => ['GET', 'HEAD'],
                        429 => true,
                        500 => ['GET', 'HEAD'],
                    ],
                ],
            ],
        ])['default_options']['retry_failed']['http_codes']);

        $this->assertSame([
            429 => ['methods' => []],
            500 => ['methods' => []],
        ], $this->process([
            'default_options' => [
                'retry_failed' => [
                    'http_codes' => [429, 500],
                ],
            ],
        ])['default_options']['retry_failed']['http_codes']);

        $this->assertSame([
            429 => ['methods' => ['GET']],
        ], $this->process([
            'default_options' => [
                'retry_failed' => [
                    'http_codes' => [
                        ['code' => 429, 'methods' => ['GET']],
                    ],
                ],
            ],
        ])['default_options']['retry_failed']['http_codes']);
    }

    public function testRetryFailedHttpCodesRejectsATypoOnAnExplicitItem()
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('Unrecognized option "typo" under "http_client.default_options.retry_failed.http_codes.429"');

        $this->process([
            'default_options' => [
                'retry_failed' => [
                    'http_codes' => [
                        ['code' => 429, 'typo' => 'GET'],
                    ],
                ],
            ],
        ]);
    }

    public function testRetryFailedHttpCodesRejectsAValueKeyOnAnExplicitItem()
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('Invalid type for path "http_client.default_options.retry_failed.http_codes.429". Expected "array", but got "int"');

        $this->process([
            'default_options' => [
                'retry_failed' => [
                    'http_codes' => [
                        ['code' => 429, 'value' => 500],
                    ],
                ],
            ],
        ]);
    }

    private function process(mixed ...$configs): array
    {
        return new Processor()->processConfiguration(new Configuration(new HttpClientBundle(), null, 'http_client'), $configs);
    }
}
