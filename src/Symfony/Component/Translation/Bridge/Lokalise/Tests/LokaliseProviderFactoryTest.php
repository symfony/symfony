<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Translation\Bridge\Lokalise\Tests;

use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use Psr\Log\NullLogger;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Translation\Bridge\Lokalise\LokaliseProviderFactory;
use Symfony\Component\Translation\Loader\ArrayLoader;
use Symfony\Component\Translation\Loader\XliffFileLoader;
use Symfony\Component\Translation\Provider\Dsn;
use Symfony\Component\Translation\Provider\ProviderFactoryInterface;
use Symfony\Component\Translation\Test\AbstractProviderFactoryTestCase;
use Symfony\Component\Translation\Test\IncompleteDsnTestTrait;

class LokaliseProviderFactoryTest extends AbstractProviderFactoryTestCase
{
    use IncompleteDsnTestTrait;

    public static function supportsProvider(): iterable
    {
        yield [true, 'lokalise://PROJECT_ID:API_KEY@default'];
        yield [false, 'somethingElse://PROJECT_ID:API_KEY@default'];
    }

    public static function unsupportedSchemeProvider(): iterable
    {
        yield ['somethingElse://PROJECT_ID:API_KEY@default'];
    }

    public static function createProvider(): iterable
    {
        yield [
            'lokalise://api.lokalise.com',
            'lokalise://PROJECT_ID:API_KEY@default',
        ];
    }

    public static function incompleteDsnProvider(): iterable
    {
        yield ['lokalise://default'];
    }

    public function testBaseUri()
    {
        $response = new JsonMockResponse(['files' => []]);
        $httpClient = new MockHttpClient([$response]);
        $factory = new LokaliseProviderFactory($httpClient, new NullLogger(), 'en', new ArrayLoader());
        $provider = $factory->create(new Dsn('lokalise://PROJECT_ID:API_KEY@default'));

        // Make a real HTTP request.
        $provider->read(['messages'], ['en']);

        $this->assertMatchesRegularExpression('/https:\/\/api.lokalise.com\/api2\/projects\/PROJECT_ID\/*/', $response->getRequestUrl());
    }

    #[RequiresPhpExtension('zip')]
    public function testApiTokenIsNotSentToTheDownloadUrl()
    {
        $apiTokens = [];
        $httpClient = new MockHttpClient(static function (string $method, string $url, array $options) use (&$apiTokens): JsonMockResponse|MockResponse {
            $apiTokens[$url] = $options['normalized_headers']['x-api-token'][0] ?? null;

            return match ($url) {
                'https://api.lokalise.com/api2/projects/PROJECT_ID/files/export' => new JsonMockResponse(['error' => ['code' => 413, 'message' => 'test']], ['http_code' => 413]),
                'https://api.lokalise.com/api2/projects/PROJECT_ID/files/async-download' => new JsonMockResponse(['process_id' => 123]),
                'https://api.lokalise.com/api2/projects/PROJECT_ID/processes/123' => new JsonMockResponse(['process' => ['status' => 'finished', 'details' => ['download_url' => 'https://files.example.com/Symfony-locale.zip']]]),
                'https://files.example.com/Symfony-locale.zip' => new MockResponse(file_get_contents(__DIR__.'/Fixtures/Symfony-locale.zip')),
            };
        });
        $factory = new LokaliseProviderFactory($httpClient, new NullLogger(), 'en', new XliffFileLoader());

        $factory->create(new Dsn('lokalise://PROJECT_ID:API_KEY@default'))->read(['messages'], ['en']);

        $this->assertSame([
            'https://api.lokalise.com/api2/projects/PROJECT_ID/files/export' => 'X-Api-Token: API_KEY',
            'https://api.lokalise.com/api2/projects/PROJECT_ID/files/async-download' => 'X-Api-Token: API_KEY',
            'https://api.lokalise.com/api2/projects/PROJECT_ID/processes/123' => 'X-Api-Token: API_KEY',
            'https://files.example.com/Symfony-locale.zip' => null,
        ], $apiTokens);
    }

    public function createFactory(): ProviderFactoryInterface
    {
        return new LokaliseProviderFactory(new MockHttpClient(), new NullLogger(), 'en', new ArrayLoader());
    }
}
