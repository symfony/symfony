<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Bundle\FrameworkBundle\Tests\Functional;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresMethod;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Attribute\MapQueryString;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\HttpKernel\Attribute\Serialize;
use Symfony\Component\HttpKernel\EventListener\ControllerAttributesListener;
use Symfony\Component\Serializer\Normalizer\DateTimeNormalizer;
use Symfony\Component\Validator\Constraints as Assert;

class ApiAttributesTest extends AbstractWebTestCase
{
    public function testVoidReturnTypeController()
    {
        $client = self::createClient(['test_case' => 'ApiAttributesTest']);
        $client->catchExceptions(false);

        $client->request('GET', '/void-return-type-controller.json');

        $response = $client->getResponse();

        self::assertSame(204, $response->getStatusCode());
        self::assertSame('', $response->getContent());
    }

    #[DataProvider('mapQueryStringProvider')]
    public function testMapQueryString(string $uri, array $query, string $expectedResponse, int $expectedStatusCode)
    {
        $client = self::createClient(['test_case' => 'ApiAttributesTest']);

        $client->request('GET', $uri, $query);

        $response = $client->getResponse();

        if ($expectedResponse) {
            self::assertJsonStringEqualsJsonString($expectedResponse, $response->getContent());
        } else {
            self::assertSame('', $response->getContent());
        }
        self::assertSame($expectedStatusCode, $response->getStatusCode());
    }

    public static function mapQueryStringProvider(): iterable
    {
        yield 'empty query string mapping nullable attribute' => [
            'uri' => '/map-query-string-to-nullable-attribute.json',
            'query' => [],
            'expectedResponse' => '',
            'expectedStatusCode' => 204,
        ];

        yield 'valid query string mapping nullable attribute' => [
            'uri' => '/map-query-string-to-nullable-attribute.json',
            'query' => ['filter' => ['status' => 'approved', 'quantity' => '4']],
            'expectedResponse' => <<<'JSON'
                {
                    "filter": {
                        "status": "approved",
                        "quantity": 4
                    }
                }
                JSON,
            'expectedStatusCode' => 200,
        ];

        yield 'invalid query string mapping nullable attribute' => [
            'uri' => '/map-query-string-to-nullable-attribute.json',
            'query' => ['filter' => ['status' => 'approved', 'quantity' => '200']],
            'expectedResponse' => <<<'JSON'
                {
                    "type": "https:\/\/symfony.com\/errors\/validation",
                    "title": "Validation Failed",
                    "status": 404,
                    "detail": "filter.quantity: This value should be less than 10.",
                    "violations": [
                        {
                            "propertyPath": "filter.quantity",
                            "title": "This value should be less than 10.",
                            "template": "This value should be less than {{ compared_value }}.",
                            "parameters": {
                                "{{ value }}": "200",
                                "{{ compared_value }}": "10",
                                "{{ compared_value_type }}": "int"
                            },
                            "type": "urn:uuid:079d7420-2d13-460c-8756-de810eeb37d2"
                        }
                    ]
                }
                JSON,
            'expectedStatusCode' => 404,
        ];

        yield 'empty query string mapping attribute with default value' => [
            'uri' => '/map-query-string-to-attribute-with-default-value.json',
            'query' => [],
            'expectedResponse' => <<<'JSON'
                {
                    "filter": {
                        "status": "approved",
                        "quantity": 5
                    }
                }
                JSON,
            'expectedStatusCode' => 200,
        ];

        yield 'valid query string mapping attribute with default value' => [
            'uri' => '/map-query-string-to-attribute-with-default-value.json',
            'query' => ['filter' => ['status' => 'approved', 'quantity' => '4']],
            'expectedResponse' => <<<'JSON'
                {
                    "filter": {
                        "status": "approved",
                        "quantity": 4
                    }
                }
                JSON,
            'expectedStatusCode' => 200,
        ];

        yield 'invalid query string mapping attribute with default value' => [
            'uri' => '/map-query-string-to-attribute-with-default-value.json',
            'query' => ['filter' => ['status' => 'approved', 'quantity' => '200']],
            'expectedResponse' => <<<'JSON'
                {
                    "type": "https:\/\/symfony.com\/errors\/validation",
                    "title": "Validation Failed",
                    "status": 404,
                    "detail": "filter.quantity: This value should be less than 10.",
                    "violations": [
                        {
                            "propertyPath": "filter.quantity",
                            "title": "This value should be less than 10.",
                            "template": "This value should be less than {{ compared_value }}.",
                            "parameters": {
                                "{{ value }}": "200",
                                "{{ compared_value }}": "10",
                                "{{ compared_value_type }}": "int"
                            },
                            "type": "urn:uuid:079d7420-2d13-460c-8756-de810eeb37d2"
                        }
                    ]
                }
                JSON,
            'expectedStatusCode' => 404,
        ];

        $expectedResponse = <<<'JSON'
            {
                "type": "https:\/\/symfony.com\/errors\/validation",
                "title": "Validation Failed",
                "status": 404,
                "detail": "filter: This value should be of type Symfony\\Bundle\\FrameworkBundle\\Tests\\Functional\\Filter.",
                "violations": [
                    {
                        "parameters": {
                            "hint": "Failed to create object because the class misses the \"filter\" property.",
                            "{{ type }}": "Symfony\\Bundle\\FrameworkBundle\\Tests\\Functional\\Filter"
                        },
                        "propertyPath": "filter",
                        "template": "This value should be of type {{ type }}.",
                        "title": "This value should be of type Symfony\\Bundle\\FrameworkBundle\\Tests\\Functional\\Filter."
                    }
                ]
            }
            JSON;

        yield 'empty query string mapping non-nullable attribute without default value' => [
            'uri' => '/map-query-string-to-non-nullable-attribute-without-default-value.json',
            'query' => [],
            'expectedResponse' => $expectedResponse,
            'expectedStatusCode' => 404,
        ];

        yield 'valid query string mapping non-nullable attribute without default value' => [
            'uri' => '/map-query-string-to-non-nullable-attribute-without-default-value.json',
            'query' => ['filter' => ['status' => 'approved', 'quantity' => '4']],
            'expectedResponse' => <<<'JSON'
                {
                    "filter": {
                        "status": "approved",
                        "quantity": 4
                    }
                }
                JSON,
            'expectedStatusCode' => 200,
        ];

        yield 'invalid query string mapping non-nullable attribute without default value' => [
            'uri' => '/map-query-string-to-non-nullable-attribute-without-default-value.json',
            'query' => ['filter' => ['status' => 'approved', 'quantity' => '11']],
            'expectedResponse' => <<<'JSON'
                {
                    "type": "https:\/\/symfony.com\/errors\/validation",
                    "title": "Validation Failed",
                    "status": 404,
                    "detail": "filter.quantity: This value should be less than 10.",
                    "violations": [
                        {
                            "propertyPath": "filter.quantity",
                            "title": "This value should be less than 10.",
                            "template": "This value should be less than {{ compared_value }}.",
                            "parameters": {
                                "{{ value }}": "11",
                                "{{ compared_value }}": "10",
                                "{{ compared_value_type }}": "int"
                            },
                            "type": "urn:uuid:079d7420-2d13-460c-8756-de810eeb37d2"
                        }
                    ]
                }
                JSON,
            'expectedStatusCode' => 404,
        ];
    }

    #[DataProvider('mapRequestPayloadProvider')]
    public function testMapRequestPayload(string $uri, string $format, array $parameters, ?string $content, callable $responseAssertion, int $expectedStatusCode)
    {
        $client = self::createClient(['test_case' => 'ApiAttributesTest']);

        $acceptHeader = [
            'json' => 'application/json',
            'xml' => 'text/xml',
            'dummy' => 'application/dummy',
        ][$format];

        $client->request(
            'POST',
            $uri,
            $parameters,
            [],
            ['HTTP_ACCEPT' => $acceptHeader, 'CONTENT_TYPE' => $acceptHeader],
            $content
        );

        $response = $client->getResponse();
        $responseContent = $response->getContent();
        $responseAssertion($responseContent);

        self::assertSame($expectedStatusCode, $response->getStatusCode());
    }

    public function testMapRequestPayloadWithUploadedFiles()
    {
        $client = self::createClient(['test_case' => 'ApiAttributesTest', 'debug' => false]);

        $path = tempnam(sys_get_temp_dir(), 'php');
        file_put_contents($path, 'Lyon');

        try {
            $client->request('POST', '/map-request-with-uploaded-files', ['title' => 'Lyon'], ['image' => new UploadedFile($path, 'lyon.txt', null, null, true), 'gallery' => [new UploadedFile($path, 'paris.txt', null, null, true)]], ['HTTP_ACCEPT' => 'application/json']);
            self::assertSame(200, $client->getResponse()->getStatusCode());
            self::assertSame('{"title":"Lyon","image":"lyon.txt","gallery":["paris.txt"]}', $client->getResponse()->getContent());

            $client->request('POST', '/map-request-with-uploaded-files', ['title' => 'Lyon'], ['nickname' => new UploadedFile($path, 'lyon.txt', null, null, true)], ['HTTP_ACCEPT' => 'application/json']);
            self::assertSame(422, $client->getResponse()->getStatusCode());
            self::assertStringContainsString('"propertyPath":"nickname"', $client->getResponse()->getContent());
            self::assertStringNotContainsString(basename($path), $client->getResponse()->getContent());
        } finally {
            @unlink($path);
        }
    }

    public function testMapRequestPayloadWithUploadedFilesAndAnObjectNormalizerOfTheApp()
    {
        $client = self::createClient(['test_case' => 'ApiAttributesWithAppNormalizerTest', 'debug' => false]);

        $path = tempnam(sys_get_temp_dir(), 'php');
        file_put_contents($path, 'Lyon');

        try {
            $client->request('POST', '/map-request-with-uploaded-files', ['title' => 'Lyon'], ['gallery' => [new UploadedFile($path, 'paris.txt', null, null, true)]], ['HTTP_ACCEPT' => 'application/json']);
            self::assertSame(200, $client->getResponse()->getStatusCode());
            self::assertSame('{"title":"Lyon","image":null,"gallery":["paris.txt"]}', $client->getResponse()->getContent());
        } finally {
            @unlink($path);
        }
    }

    public static function mapRequestPayloadProvider(): iterable
    {
        yield 'empty request mapping nullable attribute' => [
            'uri' => '/map-request-to-nullable-attribute.json',
            'format' => 'json',
            'parameters' => [],
            'content' => '',
            'responseAssertion' => static function (string $response): void {
                self::assertSame('', $response);
            },
            'expectedStatusCode' => 204,
        ];

        yield 'valid request with json content mapping nullable attribute' => [
            'uri' => '/map-request-to-nullable-attribute.json',
            'format' => 'json',
            'parameters' => [],
            'content' => <<<'JSON'
                {
                    "comment": "Hello everyone!",
                    "approved": false
                }
                JSON,
            'responseAssertion' => static function (string $response): void {
                self::assertJsonStringEqualsJsonString(<<<'JSON'
                    {
                        "comment": "Hello everyone!",
                        "approved": false
                    }
                    JSON,
                    $response
                );
            },
            'expectedStatusCode' => 200,
        ];

        yield 'valid request with xml content mapping nullable attribute' => [
            'uri' => '/map-request-to-nullable-attribute.xml',
            'format' => 'xml',
            'parameters' => [],
            'content' => <<<'XML'
                <request>
                    <comment>Hello everyone!</comment>
                    <approved>true</approved>
                </request>
                XML,
            'responseAssertion' => static function (string $response): void {
                self::assertXmlStringEqualsXmlString(<<<'XML'
                    <response>
                        <comment>Hello everyone!</comment>
                        <approved>1</approved>
                    </response>
                    XML,
                    $response
                );
            },
            'expectedStatusCode' => 200,
        ];

        yield 'valid request mapping nullable attribute' => [
            'uri' => '/map-request-to-nullable-attribute.json',
            'format' => 'json',
            'parameters' => ['comment' => 'Hello everyone!', 'approved' => '0'],
            'content' => null,
            'responseAssertion' => static function (string $response): void {
                self::assertJsonStringEqualsJsonString(<<<'JSON'
                    {
                        "comment": "Hello everyone!",
                        "approved": false
                    }
                    JSON,
                    $response
                );
            },
            'expectedStatusCode' => 200,
        ];

        yield 'malformed json request mapping nullable attribute' => [
            'uri' => '/map-request-to-nullable-attribute.json',
            'format' => 'json',
            'parameters' => [],
            'content' => <<<'JSON'
                {
                    "comment": "Hello everyone!",
                    "approved": false,
                }
                JSON,
            'responseAssertion' => static function (string $response): void {
                self::assertJsonStringEqualsJsonString(<<<'JSON'
                    {
                        "type": "https:\/\/tools.ietf.org\/html\/rfc2616#section-10",
                        "title": "An error occurred",
                        "status": 400,
                        "detail": "Bad Request"
                    }
                    JSON,
                    $response
                );
            },
            'expectedStatusCode' => 400,
        ];

        yield 'request with unsupported format mapping nullable attribute' => [
            'uri' => '/map-request-to-nullable-attribute.dummy',
            'format' => 'dummy',
            'parameters' => [],
            'content' => 'Hello',
            'responseAssertion' => static function (string $response): void {
                self::assertStringContainsString('415 Unsupported Media Type', $response);
            },
            'expectedStatusCode' => 415,
        ];

        yield 'request with invalid type mapping nullable attribute' => [
            'uri' => '/map-request-to-nullable-attribute.json',
            'format' => 'json',
            'parameters' => [],
            'content' => <<<'JSON'
                {
                    "comment": "Hello everyone!",
                    "approved": "string instead of bool"
                }
                JSON,
            'responseAssertion' => static function (string $response): void {
                self::assertJsonStringEqualsJsonString(<<<'JSON'
                    {
                        "type": "https:\/\/symfony.com\/errors\/validation",
                        "title": "Validation Failed",
                        "status": 422,
                        "detail": "approved: This value should be of type bool.",
                        "violations": [
                            {
                                "propertyPath": "approved",
                                "title": "This value should be of type bool.",
                                "template": "This value should be of type {{ type }}.",
                                "parameters": {
                                    "{{ type }}": "bool"
                                }
                            }
                        ]
                    }
                    JSON,
                    $response
                );
            },
            'expectedStatusCode' => 422,
        ];

        yield 'invalid request with json content mapping nullable attribute' => [
            'uri' => '/map-request-to-nullable-attribute.json',
            'format' => 'json',
            'parameters' => [],
            'content' => <<<'JSON'
                {
                    "comment": "",
                    "approved": true
                }
                JSON,
            'responseAssertion' => static function (string $response): void {
                self::assertJson($response);

                $json = json_decode($response, true);

                self::assertSame('https://symfony.com/errors/validation', $json['type'] ?? null);
                self::assertSame('Validation Failed', $json['title'] ?? null);
                self::assertSame(422, $json['status'] ?? null);
                self::assertSame("comment: This value should not be blank.\ncomment: This value is too short. It should have 10 characters or more.", $json['detail'] ?? null);
                self::assertIsArray($json['violations'] ?? null);
                self::assertCount(2, $json['violations']);
                self::assertSame('urn:uuid:c1051bb4-d103-4f74-8988-acbcafc7fdc3', $json['violations'][0]['type'] ?? null);
                self::assertSame('urn:uuid:9ff3fdc4-b214-49db-8718-39c315e33d45', $json['violations'][1]['type'] ?? null);
            },
            'expectedStatusCode' => 422,
        ];

        yield 'invalid request with xml content mapping nullable attribute' => [
            'uri' => '/map-request-to-nullable-attribute.xml',
            'format' => 'xml',
            'parameters' => [],
            'content' => <<<'XML'
                <request>
                    <comment>H</comment>
                    <approved>false</approved>
                </request>
                XML,
            'responseAssertion' => static function (string $response): void {
                $crawler = new Crawler($response);

                self::assertSame('https://symfony.com/errors/validation', $crawler->filterXPath('response/type')->text());
                self::assertSame('Validation Failed', $crawler->filterXPath('response/title')->text());
                self::assertSame('422', $crawler->filterXPath('response/status')->text());
                self::assertSame('comment: This value is too short. It should have 10 characters or more.', $crawler->filterXPath('response/detail')->text());
                self::assertCount(1, $crawler->filterXPath('response/violations'));
                self::assertSame('urn:uuid:9ff3fdc4-b214-49db-8718-39c315e33d45', $crawler->filterXPath('response/violations/type')->text());
            },
            'expectedStatusCode' => 422,
        ];

        yield 'invalid request mapping nullable attribute' => [
            'uri' => '/map-request-to-nullable-attribute.json',
            'format' => 'json',
            'parameters' => ['comment' => '', 'approved' => '1'],
            'content' => null,
            'responseAssertion' => static function (string $response): void {
                self::assertJson($response);

                $json = json_decode($response, true);

                self::assertSame('https://symfony.com/errors/validation', $json['type'] ?? null);
                self::assertSame('Validation Failed', $json['title'] ?? null);
                self::assertSame(422, $json['status'] ?? null);
                self::assertSame("comment: This value should not be blank.\ncomment: This value is too short. It should have 10 characters or more.", $json['detail'] ?? null);
                self::assertIsArray($json['violations'] ?? null);
                self::assertCount(2, $json['violations']);
                self::assertSame('urn:uuid:c1051bb4-d103-4f74-8988-acbcafc7fdc3', $json['violations'][0]['type'] ?? null);
                self::assertSame('urn:uuid:9ff3fdc4-b214-49db-8718-39c315e33d45', $json['violations'][1]['type'] ?? null);
            },
            'expectedStatusCode' => 422,
        ];

        yield 'empty request mapping attribute with default value' => [
            'uri' => '/map-request-to-attribute-with-default-value.json',
            'format' => 'json',
            'parameters' => [],
            'content' => '',
            'responseAssertion' => static function (string $response): void {
                self::assertJsonStringEqualsJsonString(<<<'JSON'
                    {
                        "comment": "Hello everyone!",
                        "approved": false
                    }
                    JSON,
                    $response
                );
            },
            'expectedStatusCode' => 200,
        ];

        yield 'valid request with json content mapping attribute with default value' => [
            'uri' => '/map-request-to-attribute-with-default-value.json',
            'format' => 'json',
            'parameters' => [],
            'content' => <<<'JSON'
                {
                    "comment": "Hello everyone!",
                    "approved": false
                }
                JSON,
            'responseAssertion' => static function (string $response): void {
                self::assertJsonStringEqualsJsonString(<<<'JSON'
                    {
                        "comment": "Hello everyone!",
                        "approved": false
                    }
                    JSON,
                    $response
                );
            },
            'expectedStatusCode' => 200,
        ];

        yield 'valid request with xml content mapping attribute with default value' => [
            'uri' => '/map-request-to-attribute-with-default-value.xml',
            'format' => 'xml',
            'parameters' => [],
            'content' => <<<'XML'
                <request>
                    <comment>Hello everyone!</comment>
                    <approved>true</approved>
                </request>
                XML,
            'responseAssertion' => static function (string $response): void {
                self::assertXmlStringEqualsXmlString(<<<'XML'
                    <response>
                        <comment>Hello everyone!</comment>
                        <approved>1</approved>
                    </response>
                    XML,
                    $response
                );
            },
            'expectedStatusCode' => 200,
        ];

        yield 'valid request mapping attribute with default value' => [
            'uri' => '/map-request-to-attribute-with-default-value.json',
            'format' => 'json',
            'parameters' => ['comment' => 'Hello everyone!', 'approved' => '0'],
            'content' => null,
            'responseAssertion' => static function (string $response): void {
                self::assertJsonStringEqualsJsonString(<<<'JSON'
                    {
                        "comment": "Hello everyone!",
                        "approved": false
                    }
                    JSON,
                    $response
                );
            },
            'expectedStatusCode' => 200,
        ];

        yield 'malformed json request mapping attribute with default value' => [
            'uri' => '/map-request-to-attribute-with-default-value.json',
            'format' => 'json',
            'parameters' => [],
            'content' => <<<'JSON'
                {
                    "comment": "Hello everyone!",
                    "approved": false,
                }
                JSON,
            'responseAssertion' => static function (string $response): void {
                self::assertJsonStringEqualsJsonString(<<<'JSON'
                    {
                        "type": "https:\/\/tools.ietf.org\/html\/rfc2616#section-10",
                        "title": "An error occurred",
                        "status": 400,
                        "detail": "Bad Request"
                    }
                    JSON,
                    $response
                );
            },
            'expectedStatusCode' => 400,
        ];

        yield 'request with unsupported format mapping attribute with default value' => [
            'uri' => '/map-request-to-attribute-with-default-value.dummy',
            'format' => 'dummy',
            'parameters' => [],
            'content' => 'Hello',
            'responseAssertion' => static function (string $response): void {
                self::assertStringContainsString('415 Unsupported Media Type', $response);
            },
            'expectedStatusCode' => 415,
        ];

        yield 'request with invalid type mapping attribute with default value' => [
            'uri' => '/map-request-to-attribute-with-default-value.json',
            'format' => 'json',
            'parameters' => [],
            'content' => <<<'JSON'
                {
                    "comment": "Hello everyone!",
                    "approved": "string instead of bool"
                }
                JSON,
            'responseAssertion' => static function (string $response): void {
                self::assertJson($response);

                $json = json_decode($response, true);

                self::assertSame('https://symfony.com/errors/validation', $json['type'] ?? null);
                self::assertSame('Validation Failed', $json['title'] ?? null);
                self::assertSame(422, $json['status'] ?? null);
                self::assertSame('approved: This value should be of type bool.', $json['detail'] ?? null);
                self::assertIsArray($json['violations'] ?? null);
                self::assertCount(1, $json['violations']);
                self::assertSame('approved', $json['violations'][0]['propertyPath'] ?? null);
            },
            'expectedStatusCode' => 422,
        ];

        yield 'invalid request with json content mapping attribute with default value' => [
            'uri' => '/map-request-to-attribute-with-default-value.json',
            'format' => 'json',
            'parameters' => [],
            'content' => <<<'JSON'
                {
                    "comment": "",
                    "approved": true
                }
                JSON,
            'responseAssertion' => static function (string $response): void {
                self::assertJson($response);

                $json = json_decode($response, true);

                self::assertSame('https://symfony.com/errors/validation', $json['type'] ?? null);
                self::assertSame('Validation Failed', $json['title'] ?? null);
                self::assertSame(422, $json['status'] ?? null);
                self::assertSame("comment: This value should not be blank.\ncomment: This value is too short. It should have 10 characters or more.", $json['detail'] ?? null);
                self::assertIsArray($json['violations'] ?? null);
                self::assertCount(2, $json['violations']);
                self::assertSame('urn:uuid:c1051bb4-d103-4f74-8988-acbcafc7fdc3', $json['violations'][0]['type'] ?? null);
                self::assertSame('urn:uuid:9ff3fdc4-b214-49db-8718-39c315e33d45', $json['violations'][1]['type'] ?? null);
            },
            'expectedStatusCode' => 422,
        ];

        yield 'invalid request with xml content mapping attribute with default value' => [
            'uri' => '/map-request-to-attribute-with-default-value.xml',
            'format' => 'xml',
            'parameters' => [],
            'content' => <<<'XML'
                <request>
                    <comment>H</comment>
                    <approved>false</approved>
                </request>
                XML,
            'responseAssertion' => static function (string $response): void {
                $crawler = new Crawler($response);

                self::assertSame('https://symfony.com/errors/validation', $crawler->filterXPath('response/type')->text());
                self::assertSame('Validation Failed', $crawler->filterXPath('response/title')->text());
                self::assertSame('422', $crawler->filterXPath('response/status')->text());
                self::assertSame('comment: This value is too short. It should have 10 characters or more.', $crawler->filterXPath('response/detail')->text());
                self::assertCount(1, $crawler->filterXPath('response/violations'));
                self::assertSame('urn:uuid:9ff3fdc4-b214-49db-8718-39c315e33d45', $crawler->filterXPath('response/violations/type')->text());
            },
            'expectedStatusCode' => 422,
        ];

        yield 'invalid request mapping attribute with default value' => [
            'uri' => '/map-request-to-attribute-with-default-value.json',
            'format' => 'json',
            'parameters' => ['comment' => '', 'approved' => '1'],
            'content' => null,
            'responseAssertion' => static function (string $response): void {
                self::assertJson($response);

                $json = json_decode($response, true);

                self::assertSame('https://symfony.com/errors/validation', $json['type'] ?? null);
                self::assertSame('Validation Failed', $json['title'] ?? null);
                self::assertSame(422, $json['status'] ?? null);
                self::assertSame("comment: This value should not be blank.\ncomment: This value is too short. It should have 10 characters or more.", $json['detail'] ?? null);
                self::assertIsArray($json['violations'] ?? null);
                self::assertCount(2, $json['violations']);
                self::assertSame('urn:uuid:c1051bb4-d103-4f74-8988-acbcafc7fdc3', $json['violations'][0]['type'] ?? null);
                self::assertSame('urn:uuid:9ff3fdc4-b214-49db-8718-39c315e33d45', $json['violations'][1]['type'] ?? null);
            },
            'expectedStatusCode' => 422,
        ];

        yield 'empty request mapping non-nullable attribute without default value' => [
            'uri' => '/map-request-to-non-nullable-attribute-without-default-value.json',
            'format' => 'json',
            'parameters' => [],
            'content' => '',
            'responseAssertion' => static function (string $response): void {
                self::assertJsonStringEqualsJsonString(<<<'JSON'
                    {
                      "type":"https:\/\/tools.ietf.org\/html\/rfc2616#section-10",
                      "title":"An error occurred",
                      "status":400,
                      "detail":"Bad Request"
                    }
                    JSON,
                    $response
                );
            },
            'expectedStatusCode' => 400,
        ];

        yield 'valid request with json content mapping non-nullable attribute without default value' => [
            'uri' => '/map-request-to-non-nullable-attribute-without-default-value.json',
            'format' => 'json',
            'parameters' => [],
            'content' => <<<'JSON'
                {
                    "comment": "Hello everyone!",
                    "approved": false
                }
                JSON,
            'responseAssertion' => static function (string $response): void {
                self::assertJsonStringEqualsJsonString(<<<'JSON'
                    {
                        "comment": "Hello everyone!",
                        "approved": false
                    }
                    JSON,
                    $response
                );
            },
            'expectedStatusCode' => 200,
        ];

        yield 'valid request with xml content mapping non-nullable attribute without default value' => [
            'uri' => '/map-request-to-non-nullable-attribute-without-default-value.xml',
            'format' => 'xml',
            'parameters' => [],
            'content' => <<<'XML'
                <request>
                    <comment>Hello everyone!</comment>
                    <approved>true</approved>
                </request>
                XML,
            'responseAssertion' => static function (string $response): void {
                self::assertXmlStringEqualsXmlString(<<<'XML'
                    <response>
                        <comment>Hello everyone!</comment>
                        <approved>1</approved>
                    </response>
                    XML,
                    $response
                );
            },
            'expectedStatusCode' => 200,
        ];

        yield 'valid request mapping non-nullable attribute without default value' => [
            'uri' => '/map-request-to-non-nullable-attribute-without-default-value.json',
            'format' => 'json',
            'parameters' => ['comment' => 'Hello everyone!', 'approved' => '0'],
            'content' => null,
            'responseAssertion' => static function (string $response): void {
                self::assertJsonStringEqualsJsonString(<<<'JSON'
                    {
                        "comment": "Hello everyone!",
                        "approved": false
                    }
                    JSON,
                    $response
                );
            },
            'expectedStatusCode' => 200,
        ];

        yield 'malformed json request mapping non-nullable attribute without default value' => [
            'uri' => '/map-request-to-non-nullable-attribute-without-default-value.json',
            'format' => 'json',
            'parameters' => [],
            'content' => <<<'JSON'
                {
                    "comment": "Hello everyone!",
                    "approved": false,
                }
                JSON,
            'responseAssertion' => static function (string $response): void {
                self::assertJsonStringEqualsJsonString(<<<'JSON'
                    {
                        "type": "https:\/\/tools.ietf.org\/html\/rfc2616#section-10",
                        "title": "An error occurred",
                        "status": 400,
                        "detail": "Bad Request"
                    }
                    JSON,
                    $response
                );
            },
            'expectedStatusCode' => 400,
        ];

        yield 'request with unsupported format mapping non-nullable attribute without default value' => [
            'uri' => '/map-request-to-non-nullable-attribute-without-default-value.dummy',
            'format' => 'dummy',
            'parameters' => [],
            'content' => 'Hello',
            'responseAssertion' => static function (string $response): void {
                self::assertStringContainsString('415 Unsupported Media Type', $response);
            },
            'expectedStatusCode' => 415,
        ];

        yield 'request with invalid type mapping non-nullable attribute without default value' => [
            'uri' => '/map-request-to-non-nullable-attribute-without-default-value.json',
            'format' => 'json',
            'parameters' => [],
            'content' => <<<'JSON'
                {
                    "comment": "Hello everyone!",
                    "approved": "string instead of bool"
                }
                JSON,
            'responseAssertion' => static function (string $response): void {
                self::assertJson($response);

                $json = json_decode($response, true);

                self::assertSame('https://symfony.com/errors/validation', $json['type'] ?? null);
                self::assertSame('Validation Failed', $json['title'] ?? null);
                self::assertSame(422, $json['status'] ?? null);
                self::assertSame('approved: This value should be of type bool.', $json['detail'] ?? null);
                self::assertIsArray($json['violations'] ?? null);
                self::assertCount(1, $json['violations']);
                self::assertSame('approved', $json['violations'][0]['propertyPath'] ?? null);
            },
            'expectedStatusCode' => 422,
        ];

        yield 'invalid request with json content mapping non-nullable attribute without default value' => [
            'uri' => '/map-request-to-non-nullable-attribute-without-default-value.json',
            'format' => 'json',
            'parameters' => [],
            'content' => <<<'JSON'
                {
                    "comment": "",
                    "approved": true
                }
                JSON,
            'responseAssertion' => static function (string $response): void {
                self::assertJson($response);

                $json = json_decode($response, true);

                self::assertSame('https://symfony.com/errors/validation', $json['type'] ?? null);
                self::assertSame('Validation Failed', $json['title'] ?? null);
                self::assertSame(422, $json['status'] ?? null);
                self::assertSame("comment: This value should not be blank.\ncomment: This value is too short. It should have 10 characters or more.", $json['detail'] ?? null);
                self::assertIsArray($json['violations'] ?? null);
                self::assertCount(2, $json['violations']);
                self::assertSame('urn:uuid:c1051bb4-d103-4f74-8988-acbcafc7fdc3', $json['violations'][0]['type'] ?? null);
                self::assertSame('urn:uuid:9ff3fdc4-b214-49db-8718-39c315e33d45', $json['violations'][1]['type'] ?? null);
            },
            'expectedStatusCode' => 422,
        ];

        yield 'invalid request with xml content mapping non-nullable attribute without default value' => [
            'uri' => '/map-request-to-non-nullable-attribute-without-default-value.xml',
            'format' => 'xml',
            'parameters' => [],
            'content' => <<<'XML'
                <request>
                    <comment>H</comment>
                    <approved>false</approved>
                </request>
                XML,
            'responseAssertion' => static function (string $response): void {
                $crawler = new Crawler($response);

                self::assertSame('https://symfony.com/errors/validation', $crawler->filterXPath('response/type')->text());
                self::assertSame('Validation Failed', $crawler->filterXPath('response/title')->text());
                self::assertSame('422', $crawler->filterXPath('response/status')->text());
                self::assertSame('comment: This value is too short. It should have 10 characters or more.', $crawler->filterXPath('response/detail')->text());
                self::assertCount(1, $crawler->filterXPath('response/violations'));
                self::assertSame('urn:uuid:9ff3fdc4-b214-49db-8718-39c315e33d45', $crawler->filterXPath('response/violations/type')->text());
            },
            'expectedStatusCode' => 422,
        ];

        yield 'invalid request mapping non-nullable attribute without default value' => [
            'uri' => '/map-request-to-non-nullable-attribute-without-default-value.json',
            'format' => 'json',
            'parameters' => ['comment' => '', 'approved' => '1'],
            'content' => null,
            'responseAssertion' => static function (string $response): void {
                self::assertJson($response);

                $json = json_decode($response, true);

                self::assertSame('https://symfony.com/errors/validation', $json['type'] ?? null);
                self::assertSame('Validation Failed', $json['title'] ?? null);
                self::assertSame(422, $json['status'] ?? null);
                self::assertSame("comment: This value should not be blank.\ncomment: This value is too short. It should have 10 characters or more.", $json['detail'] ?? null);
                self::assertIsArray($json['violations'] ?? null);
                self::assertCount(2, $json['violations']);
                self::assertSame('urn:uuid:c1051bb4-d103-4f74-8988-acbcafc7fdc3', $json['violations'][0]['type'] ?? null);
                self::assertSame('urn:uuid:9ff3fdc4-b214-49db-8718-39c315e33d45', $json['violations'][1]['type'] ?? null);
            },
            'expectedStatusCode' => 422,
        ];
    }

    #[RequiresMethod(ControllerAttributesListener::class, 'beforeController')]
    #[DataProvider('serializeProvider')]
    public function testSerialize(string $uri, string $format, string $expectedResponse, int $expectedStatusCode, array $expectedHeaders = [])
    {
        $client = self::createClient(['test_case' => 'ApiAttributesTest']);

        $client->request('GET', $uri);

        $response = $client->getResponse();
        self::assertSame($expectedStatusCode, $response->getStatusCode());

        match ($format) {
            'json' => self::assertJsonStringEqualsJsonString($expectedResponse, $response->getContent()),
            'xml' => self::assertXmlStringEqualsXmlString($expectedResponse, $response->getContent()),
            'pdf' => null,
            default => throw new \InvalidArgumentException(\sprintf('Unsupported format "%s".', $format)),
        };

        foreach ($expectedHeaders as $header => $expectedHeaderValue) {
            self::assertSame($expectedHeaderValue, $response->headers->get($header));
        }
    }

    public static function serializeProvider(): iterable
    {
        yield 'serialize controller result into json' => [
            'uri' => '/serialize-controller-result',
            'format' => 'json',
            'expectedResponse' => <<<'JSON'
                {
                    "id": 101,
                    "name": "Laptop",
                    "createdAt": "31.12.2021 12:34:56"
                }
                JSON,
            'expectedStatusCode' => 201,
            'expectedHeaders' => [
                'Content-Type' => 'application/json',
                'X-Custom-Header' => 'abc',
            ],
        ];

        yield 'serialize controller result into json with format passed' => [
            'uri' => '/serialize-controller-result.json',
            'format' => 'json',
            'expectedResponse' => <<<'JSON'
                {
                    "id": 101,
                    "name": "Laptop",
                    "createdAt": "31.12.2021 12:34:56"
                }
                JSON,
            'expectedStatusCode' => 201,
            'expectedHeaders' => [
                'Content-Type' => 'application/json',
                'X-Custom-Header' => 'abc',
            ],
        ];

        yield 'serialize controller result into xml with format passed' => [
            'uri' => '/serialize-controller-result.xml',
            'format' => 'xml',
            'expectedResponse' => <<<'XML'
                    <response>
                        <id>101</id>
                        <name>Laptop</name>
                        <createdAt>31.12.2021 12:34:56</createdAt>
                    </response>
                XML,
            'expectedStatusCode' => 201,
            'expectedHeaders' => [
                'Content-Type' => 'text/xml; charset=UTF-8',
                'X-Custom-Header' => 'abc',
            ],
        ];

        yield 'unsupported format should throw exception' => [
            'uri' => '/serialize-controller-result.pdf',
            'format' => 'pdf',
            'expectedResponse' => '',
            'expectedStatusCode' => 415,
        ];

        yield 'map controller result before serializing it' => [
            'uri' => '/serialize-mapped-controller-result',
            'format' => 'json',
            'expectedResponse' => <<<'JSON'
                {
                    "id": 101,
                    "name": "Laptop"
                }
                JSON,
            'expectedStatusCode' => 200,
        ];

        yield 'map each item of controller result before serializing it' => [
            'uri' => '/serialize-mapped-controller-results',
            'format' => 'json',
            'expectedResponse' => <<<'JSON'
                [
                    {
                        "id": 101,
                        "name": "Laptop"
                    },
                    {
                        "id": 102,
                        "name": "Phone"
                    }
                ]
                JSON,
            'expectedStatusCode' => 200,
        ];
    }

    #[RequiresMethod(ControllerAttributesListener::class, 'beforeController')]
    #[DataProvider('serializeStreamProvider')]
    public function testSerializeStream(string $uri, string $expectedResponse, int $expectedStatusCode)
    {
        $client = self::createClient(['test_case' => 'ApiAttributesTest']);

        $client->request('GET', $uri);

        $response = $client->getResponse();
        self::assertInstanceOf(StreamedResponse::class, $response);
        self::assertSame($expectedStatusCode, $response->getStatusCode());
        self::assertSame('application/json', $response->headers->get('Content-Type'));
        self::assertSame($expectedResponse, $client->getInternalResponse()->getContent());
    }

    public static function serializeStreamProvider(): iterable
    {
        yield 'stream controller result' => [
            'uri' => '/serialize-streamed-controller-result',
            'expectedResponse' => '{"id":101,"name":"Laptop","createdAt":"2021-12-31T12:34:56+00:00"}',
            'expectedStatusCode' => 201,
        ];

        yield 'stream controller result of the type returned by the controller' => [
            'uri' => '/serialize-streamed-controller-results',
            'expectedResponse' => '[{"id":101,"name":"Laptop","createdAt":"2021-12-31T12:34:56+00:00"},{"id":102,"name":"Phone","createdAt":"2022-01-31T12:34:56+00:00"}]',
            'expectedStatusCode' => 200,
        ];

        yield 'stream controller result mapped to a class' => [
            'uri' => '/serialize-streamed-mapped-controller-results',
            'expectedResponse' => '[{"id":101,"name":"Laptop"},{"id":102,"name":"Phone"}]',
            'expectedStatusCode' => 200,
        ];
    }

    #[RequiresMethod(ControllerAttributesListener::class, 'beforeController')]
    #[DataProvider('configuredSerializersProvider')]
    public function testMapRequestPayloadAndSerializeUseTheConfiguredSerializers(string $rootConfig, string $payload)
    {
        $client = self::createClient(['test_case' => 'ApiAttributesTest', 'root_config' => $rootConfig]);

        $client->request('POST', '/map-request-payload-and-serialize-controller-result', [], [], ['CONTENT_TYPE' => 'application/json'], $payload);

        $response = $client->getResponse();
        self::assertSame(200, $response->getStatusCode());
        self::assertJsonStringEqualsJsonString($payload, $response->getContent());
    }

    public static function configuredSerializersProvider(): iterable
    {
        yield 'default serializer' => ['config.yml', '{"id": 101, "name": "Laptop", "createdAt": "2021-12-31T12:34:56+00:00"}'];
        yield 'named serializer' => ['named_serializer.yml', '{"id": 101, "name": "Laptop", "created_at": "2021-12-31T12:34:56+00:00"}'];
    }

    #[RequiresMethod(ControllerAttributesListener::class, 'beforeController')]
    #[DataProvider('attributeSelectedSerializersProvider')]
    public function testMapRequestPayloadMapQueryStringAndSerializeUseTheAttributeSerializer(string $rootConfig, string $method, string $uri, array $parameters, ?string $content, string $expectedResponse)
    {
        if (!property_exists(Serialize::class, 'serializer')) {
            self::markTestSkipped('The "serializer" option of the attributes is not available.');
        }

        $client = self::createClient(['test_case' => 'ApiAttributesTest', 'root_config' => $rootConfig]);

        $client->request($method, $uri, $parameters, [], null !== $content ? ['CONTENT_TYPE' => 'application/json'] : [], $content);

        $response = $client->getResponse();
        self::assertSame(200, $response->getStatusCode());
        self::assertJsonStringEqualsJsonString($expectedResponse, $response->getContent());
    }

    public static function attributeSelectedSerializersProvider(): iterable
    {
        $camelCaseJson = '{"id": 101, "name": "Laptop", "createdAt": "2021-12-31T12:34:56+00:00"}';
        $snakeCaseJson = '{"id": 101, "name": "Laptop", "created_at": "2021-12-31T12:34:56+00:00"}';

        yield 'MapRequestPayload and Serialize select named serializer' => [
            'config.yml',
            'POST',
            '/attribute-selected-api-serializer',
            [],
            $snakeCaseJson,
            $snakeCaseJson,
        ];

        yield 'MapQueryString and Serialize select named serializer' => [
            'config.yml',
            'GET',
            '/attribute-selected-api-serializer',
            ['id' => '101', 'name' => 'Laptop', 'created_at' => '2021-12-31T12:34:56+00:00'],
            null,
            $snakeCaseJson,
        ];

        yield 'MapRequestPayload and Serialize select default serializer over configured request/response serializer' => [
            'named_serializer.yml',
            'POST',
            '/attribute-selected-default-serializer',
            [],
            $camelCaseJson,
            $camelCaseJson,
        ];

        yield 'MapQueryString and Serialize select default serializer over configured request/response serializer' => [
            'named_serializer.yml',
            'GET',
            '/attribute-selected-default-serializer',
            ['id' => '101', 'name' => 'Laptop', 'createdAt' => '2021-12-31T12:34:56+00:00'],
            null,
            $camelCaseJson,
        ];
    }
}

class WithMapQueryStringToNullableAttributeController
{
    public function __invoke(#[MapQueryString] ?QueryString $query): Response
    {
        if (!$query) {
            return new Response('', Response::HTTP_NO_CONTENT);
        }

        return new JsonResponse(
            ['filter' => ['status' => $query->filter->status, 'quantity' => $query->filter->quantity]],
        );
    }
}

class WithVoidReturnTypeController
{
    public function __invoke(): void
    {
    }
}

class WithMapQueryStringToAttributeWithDefaultValueController
{
    public function __invoke(#[MapQueryString] QueryString $query = new QueryString(new Filter('approved', 5))): Response
    {
        return new JsonResponse(
            ['filter' => ['status' => $query->filter->status, 'quantity' => $query->filter->quantity]],
        );
    }
}

class WithMapQueryStringToNonNullableAttributeWithoutDefaultValueController
{
    public function __invoke(#[MapQueryString] QueryString $query): Response
    {
        return new JsonResponse(
            ['filter' => ['status' => $query->filter->status, 'quantity' => $query->filter->quantity]],
        );
    }
}

class WithMapRequestToNullableAttributeController
{
    public function __invoke(#[MapRequestPayload] ?RequestBody $body, Request $request): Response
    {
        if ('json' === $request->getPreferredFormat('json')) {
            if (!$body) {
                return new Response('', Response::HTTP_NO_CONTENT);
            }

            return new JsonResponse(['comment' => $body->comment, 'approved' => $body->approved]);
        }

        return new Response(
            <<<XML
                <response>
                    <comment>{$body->comment}</comment>
                    <approved>{$body->approved}</approved>
                </response>
                XML
        );
    }
}

class WithMapRequestToAttributeWithDefaultValueController
{
    public function __invoke(Request $request, #[MapRequestPayload] RequestBody $body = new RequestBody('Hello everyone!', false)): Response
    {
        if ('json' === $request->getPreferredFormat('json')) {
            return new JsonResponse(['comment' => $body->comment, 'approved' => $body->approved]);
        }

        return new Response(
            <<<XML
                <response>
                    <comment>{$body->comment}</comment>
                    <approved>{$body->approved}</approved>
                </response>
                XML
        );
    }
}

class WithMapRequestToNonNullableAttributeWithoutDefaultValueController
{
    public function __invoke(Request $request, #[MapRequestPayload] RequestBody $body): Response
    {
        if ('json' === $request->getPreferredFormat('json')) {
            return new JsonResponse(['comment' => $body->comment, 'approved' => $body->approved]);
        }

        return new Response(
            <<<XML
                <response>
                    <comment>{$body->comment}</comment>
                    <approved>{$body->approved}</approved>
                </response>
                XML
        );
    }
}

class WithMapRequestWithUploadedFilesController
{
    public function __invoke(#[MapRequestPayload] RequestBodyWithUploadedFile $body): Response
    {
        return new JsonResponse([
            'title' => $body->title,
            'image' => $body->image?->getClientOriginalName(),
            'gallery' => array_map(static fn (UploadedFile $file) => $file->getClientOriginalName(), $body->gallery),
        ]);
    }
}

class WithSerializeAttributeController
{
    #[Serialize(201, ['X-Custom-Header' => 'abc'], [DateTimeNormalizer::FORMAT_KEY => 'd.m.Y H:i:s'])]
    public function __invoke(): Product
    {
        return new Product(101, 'Laptop', new \DateTimeImmutable('2021-12-31T12:34:56+00:00'));
    }
}

class WithSerializeAndMapAttributeController
{
    #[Serialize(map: ProductSummary::class)]
    public function __invoke(): Product
    {
        return new Product(101, 'Laptop', new \DateTimeImmutable('2021-12-31T12:34:56+00:00'));
    }
}

class WithSerializeAndMapAttributeOnGeneratorController
{
    #[Serialize(map: ProductSummary::class)]
    public function __invoke(): iterable
    {
        yield new Product(101, 'Laptop', new \DateTimeImmutable('2021-12-31T12:34:56+00:00'));
        yield new Product(102, 'Phone', new \DateTimeImmutable('2022-01-31T12:34:56+00:00'));
    }
}

class WithSerializeAndStreamAttributesController
{
    #[Serialize(201, stream: true)]
    public function show(): Product
    {
        return new Product(101, 'Laptop', new \DateTimeImmutable('2021-12-31T12:34:56+00:00'));
    }

    /**
     * @return list<Product>
     */
    #[Serialize(stream: true)]
    public function list(): iterable
    {
        yield new Product(101, 'Laptop', new \DateTimeImmutable('2021-12-31T12:34:56+00:00'));
        yield new Product(102, 'Phone', new \DateTimeImmutable('2022-01-31T12:34:56+00:00'));
    }

    #[Serialize(map: ProductSummary::class, stream: true)]
    public function mapped(): iterable
    {
        yield new Product(101, 'Laptop', new \DateTimeImmutable('2021-12-31T12:34:56+00:00'));
        yield new Product(102, 'Phone', new \DateTimeImmutable('2022-01-31T12:34:56+00:00'));
    }
}

class WithMapRequestPayloadAndSerializeAttributesController
{
    #[Serialize]
    public function __invoke(#[MapRequestPayload] Product $product): Product
    {
        return $product;
    }
}

class WithAttributeSelectedSerializerController
{
    #[Serialize(serializer: 'api')]
    public function api(#[MapRequestPayload(serializer: 'api')] ?Product $product, #[MapQueryString(serializer: 'api')] ?Product $query): Product
    {
        return $product ?? $query;
    }

    #[Serialize(serializer: 'default')]
    public function default(#[MapRequestPayload(serializer: 'default')] ?Product $product, #[MapQueryString(serializer: 'default')] ?Product $query): Product
    {
        return $product ?? $query;
    }
}

class QueryString
{
    public function __construct(
        #[Assert\Valid]
        public readonly Filter $filter,
    ) {
    }
}

class Filter
{
    public function __construct(
        public readonly string $status,
        #[Assert\LessThan(10)]
        public readonly int $quantity,
    ) {
    }
}

class RequestBody
{
    public function __construct(
        #[Assert\NotBlank]
        #[Assert\Length(min: 10)]
        public readonly string $comment,
        public readonly bool $approved,
    ) {
    }
}

class RequestBodyWithUploadedFile
{
    public string $title = '';
    public ?UploadedFile $image = null;
    /** @var list<UploadedFile> */
    public array $gallery = [];
    #[Assert\Length(max: 3)]
    public mixed $nickname = null;
}

class Product
{
    public function __construct(
        public readonly int $id,
        public readonly string $name,
        public readonly \DateTimeImmutable $createdAt,
    ) {
    }
}

class ProductSummary
{
    public function __construct(
        public readonly int $id,
        public readonly string $name,
    ) {
    }
}
