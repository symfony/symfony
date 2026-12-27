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

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Translation\Bridge\Lokalise\LokaliseProvider;
use Symfony\Component\Translation\Dumper\XliffFileDumper;
use Symfony\Component\Translation\Exception\InvalidResourceException;
use Symfony\Component\Translation\Exception\ProviderException;
use Symfony\Component\Translation\Loader\ArrayLoader;
use Symfony\Component\Translation\Loader\LoaderInterface;
use Symfony\Component\Translation\Loader\XliffFileLoader;
use Symfony\Component\Translation\MessageCatalogue;
use Symfony\Component\Translation\Provider\ProviderInterface;
use Symfony\Component\Translation\Test\ProviderTestCase;
use Symfony\Component\Translation\TranslatorBag;
use Symfony\Component\Translation\TranslatorBagInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

class LokaliseProviderTest extends ProviderTestCase
{
    public static function createProvider(HttpClientInterface $client, LoaderInterface $loader, LoggerInterface $logger, string $defaultLocale, string $endpoint, ?TranslatorBagInterface $translatorBag = null): ProviderInterface
    {
        return new LokaliseProvider($client, $loader, $logger, $defaultLocale, $endpoint);
    }

    public static function toStringProvider(): iterable
    {
        yield [
            self::createProvider((new MockHttpClient())->withOptions([
                'base_uri' => 'https://api.lokalise.com/api2/projects/PROJECT_ID/',
                'headers' => ['X-Api-Token' => 'API_KEY'],
            ]), new ArrayLoader(), new NullLogger(), 'en', 'api.lokalise.com'),
            'lokalise://api.lokalise.com',
        ];

        yield [
            self::createProvider((new MockHttpClient())->withOptions([
                'base_uri' => 'https://example.com',
                'headers' => ['X-Api-Token' => 'API_KEY'],
            ]), new ArrayLoader(), new NullLogger(), 'en', 'example.com'),
            'lokalise://example.com',
        ];

        yield [
            self::createProvider((new MockHttpClient())->withOptions([
                'base_uri' => 'https://example.com:99',
                'headers' => ['X-Api-Token' => 'API_KEY'],
            ]), new ArrayLoader(), new NullLogger(), 'en', 'example.com:99'),
            'lokalise://example.com:99',
        ];
    }

    public function testCompleteWriteProcess()
    {
        $getLanguagesResponse = function (string $method, string $url, array $options = []): ResponseInterface {
            $this->assertSame('GET', $method);
            $this->assertSame('https://api.lokalise.com/api2/projects/PROJECT_ID/languages', $url);

            return new JsonMockResponse(['languages' => []]);
        };

        $createLanguagesResponse = function (string $method, string $url, array $options = []): ResponseInterface {
            $expectedBody = json_encode([
                'languages' => [
                    ['lang_iso' => 'en'],
                    ['lang_iso' => 'fr'],
                ],
            ]);

            $this->assertSame('POST', $method);
            $this->assertSame('https://api.lokalise.com/api2/projects/PROJECT_ID/languages', $url);
            $this->assertJsonStringEqualsJsonString($expectedBody, $options['body']);

            return new MockResponse();
        };

        $getKeysIdsForMessagesDomainResponse = function (string $method, string $url, array $options = []): ResponseInterface {
            $expectedQuery = [
                'filter_keys' => '',
                'filter_filenames' => 'messages.xliff',
                'limit' => 5000,
                'page' => 1,
            ];

            $this->assertSame('GET', $method);
            $this->assertSame('https://api.lokalise.com/api2/projects/PROJECT_ID/keys?'.http_build_query($expectedQuery), $url);
            $this->assertSame($expectedQuery, $options['query']);

            return new JsonMockResponse(['keys' => []]);
        };

        $getKeysIdsForValidatorsDomainResponse = function (string $method, string $url, array $options = []): ResponseInterface {
            $expectedQuery = [
                'filter_keys' => '',
                'filter_filenames' => 'validators.xliff',
                'limit' => 5000,
                'page' => 1,
            ];

            $this->assertSame('GET', $method);
            $this->assertSame('https://api.lokalise.com/api2/projects/PROJECT_ID/keys?'.http_build_query($expectedQuery), $url);
            $this->assertSame($expectedQuery, $options['query']);

            return new JsonMockResponse(['keys' => []]);
        };

        $createKeysForMessagesDomainResponse = function (string $method, string $url, array $options = []): ResponseInterface {
            $expectedBody = json_encode([
                'keys' => [
                    [
                        'key_name' => 'young_dog',
                        'platforms' => ['web'],
                        'filenames' => [
                            'web' => 'messages.xliff',
                            'ios' => null,
                            'android' => null,
                            'other' => null,
                        ],
                    ],
                ],
            ]);

            $this->assertSame('POST', $method);
            $this->assertJsonStringEqualsJsonString($expectedBody, $options['body']);

            return new JsonMockResponse(['keys' => [
                [
                    'key_name' => ['web' => 'young_dog'],
                    'key_id' => 29,
                ],
            ]]);
        };

        $createKeysForValidatorsDomainResponse = function (string $method, string $url, array $options = []): ResponseInterface {
            $expectedBody = json_encode([
                'keys' => [
                    [
                        'key_name' => 'post.num_comments',
                        'platforms' => ['web'],
                        'filenames' => [
                            'web' => 'validators.xliff',
                            'ios' => null,
                            'android' => null,
                            'other' => null,
                        ],
                    ],
                ],
            ]);

            $this->assertSame('POST', $method);
            $this->assertJsonStringEqualsJsonString($expectedBody, $options['body']);

            return new JsonMockResponse(['keys' => [
                [
                    'key_name' => ['web' => 'post.num_comments'],
                    'key_id' => 92,
                ],
            ]]);
        };
        $updateProcessed = false;
        $updateTranslationsResponse = function (string $method, string $url, array $options = []) use (&$updateProcessed): ResponseInterface {
            $expectedBody = json_encode([
                'keys' => [
                    [
                        'key_id' => 29,
                        'platforms' => ['web'],
                        'filenames' => [
                            'web' => 'messages.xliff',
                            'ios' => null,
                            'android' => null,
                            'other' => null,
                        ],
                        'translations' => [
                            [
                                'language_iso' => 'en',
                                'translation' => 'puppy',
                            ],
                            [
                                'language_iso' => 'fr',
                                'translation' => 'chiot',
                            ],
                        ],
                    ],
                    [
                        'key_id' => 92,
                        'platforms' => ['web'],
                        'filenames' => [
                            'web' => 'validators.xliff',
                            'ios' => null,
                            'android' => null,
                            'other' => null,
                        ],
                        'translations' => [
                            [
                                'language_iso' => 'en',
                                'translation' => '{count, plural, one {# comment} other {# comments}}',
                            ],
                            [
                                'language_iso' => 'fr',
                                'translation' => '{count, plural, one {# commentaire} other {# commentaires}}',
                            ],
                        ],
                    ],
                ],
            ]);

            $updateProcessed = true;
            $this->assertSame('PUT', $method);
            $this->assertJsonStringEqualsJsonString($expectedBody, $options['body']);

            return new MockResponse();
        };

        $provider = self::createProvider((new MockHttpClient([
            $getLanguagesResponse,
            $createLanguagesResponse,
            $getKeysIdsForMessagesDomainResponse,
            $getKeysIdsForValidatorsDomainResponse,
            $createKeysForMessagesDomainResponse,
            $createKeysForValidatorsDomainResponse,
            $updateTranslationsResponse,
        ]))->withOptions([
            'base_uri' => 'https://api.lokalise.com/api2/projects/PROJECT_ID/',
            'headers' => ['X-Api-Token' => 'API_KEY'],
        ]), $this->getLoader(), $this->getLogger(), $this->getDefaultLocale(), 'api.lokalise.com');

        $translatorBag = new TranslatorBag();
        $translatorBag->addCatalogue(new MessageCatalogue('en', [
            'messages' => ['young_dog' => 'puppy'],
            'validators' => ['post.num_comments' => '{count, plural, one {# comment} other {# comments}}'],
        ]));
        $translatorBag->addCatalogue(new MessageCatalogue('fr', [
            'messages' => ['young_dog' => 'chiot'],
            'validators' => ['post.num_comments' => '{count, plural, one {# commentaire} other {# commentaires}}'],
        ]));

        $provider->write($translatorBag);
        $this->assertTrue($updateProcessed, 'Translations update was not called.');
    }

    public function testWriteSendsNumericKeysAsStrings()
    {
        $getLanguagesResponse = function (string $method, string $url): ResponseInterface {
            $this->assertSame('GET', $method);
            $this->assertSame('https://api.lokalise.com/api2/projects/PROJECT_ID/languages', $url);

            return new JsonMockResponse(['languages' => [
                ['lang_iso' => 'en'],
                ['lang_iso' => 'fr'],
            ]]);
        };

        $getKeysIdsResponse = function (string $method, string $url, array $options = []): ResponseInterface {
            $this->assertSame('GET', $method);
            $this->assertSame(['filter_keys' => '', 'filter_filenames' => 'messages.xliff', 'limit' => 5000, 'page' => 1], $options['query']);

            return new JsonMockResponse(['keys' => []]);
        };

        $createKeysResponse = function (string $method, string $url, array $options = []): ResponseInterface {
            $this->assertSame('POST', $method);
            $this->assertSame(['0', 'young_dog'], array_column(json_decode($options['body'], true)['keys'], 'key_name'));

            return new JsonMockResponse(['keys' => [
                ['key_name' => ['web' => '0'], 'key_id' => 7],
                ['key_name' => ['web' => 'young_dog'], 'key_id' => 29],
            ]]);
        };

        $updateProcessed = false;
        $updateTranslationsResponse = function (string $method, string $url, array $options = []) use (&$updateProcessed): ResponseInterface {
            $updateProcessed = true;
            $keys = json_decode($options['body'], true)['keys'];

            $this->assertSame('PUT', $method);
            $this->assertSame([7, 29], array_column($keys, 'key_id'));
            $this->assertSame([
                [
                    ['language_iso' => 'en', 'translation' => 'zero'],
                    ['language_iso' => 'fr', 'translation' => 'zéro'],
                ],
                [
                    ['language_iso' => 'en', 'translation' => 'puppy'],
                    ['language_iso' => 'fr', 'translation' => 'chiot'],
                ],
            ], array_column($keys, 'translations'));

            return new MockResponse();
        };

        $provider = self::createProvider((new MockHttpClient([
            $getLanguagesResponse,
            $getKeysIdsResponse,
            $createKeysResponse,
            $updateTranslationsResponse,
        ]))->withOptions([
            'base_uri' => 'https://api.lokalise.com/api2/projects/PROJECT_ID/',
            'headers' => ['X-Api-Token' => 'API_KEY'],
        ]), $this->getLoader(), $this->getLogger(), $this->getDefaultLocale(), 'api.lokalise.com');

        $translatorBag = new TranslatorBag();
        $translatorBag->addCatalogue(new MessageCatalogue('en', [
            'messages' => ['0' => 'zero', 'young_dog' => 'puppy'],
        ]));
        $translatorBag->addCatalogue(new MessageCatalogue('fr', [
            'messages' => ['0' => 'zéro', 'young_dog' => 'chiot'],
        ]));

        $provider->write($translatorBag);
        $this->assertTrue($updateProcessed, 'Translations update was not called.');
    }

    public function testWriteDoesNotCreateKeysAlreadyExistingOnLokalise()
    {
        $getLanguagesResponse = function (string $method, string $url): ResponseInterface {
            $this->assertSame('GET', $method);
            $this->assertSame('https://api.lokalise.com/api2/projects/PROJECT_ID/languages', $url);

            return new JsonMockResponse(['languages' => [
                ['lang_iso' => 'en'],
                ['lang_iso' => 'fr'],
            ]]);
        };

        $getKeysIdsResponse = function (string $method, string $url, array $options = []): ResponseInterface {
            $this->assertSame('GET', $method);
            $this->assertSame(['filter_keys' => '', 'filter_filenames' => 'messages.xliff', 'limit' => 5000, 'page' => 1], $options['query']);

            return new JsonMockResponse(['keys' => [
                ['key_name' => ['web' => '11'], 'key_id' => 42],
            ]]);
        };

        $createKeysResponse = function (string $method, string $url, array $options = []): ResponseInterface {
            $this->assertSame('POST', $method);
            $this->assertSame(['10', '12'], array_column(json_decode($options['body'], true)['keys'], 'key_name'));

            return new JsonMockResponse(['keys' => [
                ['key_name' => ['web' => '10'], 'key_id' => 7],
                ['key_name' => ['web' => '12'], 'key_id' => 8],
            ]]);
        };

        $updateProcessed = false;
        $updateTranslationsResponse = function (string $method, string $url, array $options = []) use (&$updateProcessed): ResponseInterface {
            $updateProcessed = true;
            $keys = json_decode($options['body'], true)['keys'];

            $this->assertSame('PUT', $method);
            $this->assertSame([7, 8, 42], array_column($keys, 'key_id'));
            $this->assertSame([
                [
                    ['language_iso' => 'en', 'translation' => 'ten'],
                    ['language_iso' => 'fr', 'translation' => 'dix'],
                ],
                [
                    ['language_iso' => 'en', 'translation' => 'twelve'],
                ],
                [
                    ['language_iso' => 'en', 'translation' => 'eleven'],
                    ['language_iso' => 'fr', 'translation' => 'onze'],
                ],
            ], array_column($keys, 'translations'));

            return new MockResponse();
        };

        $provider = self::createProvider((new MockHttpClient([
            $getLanguagesResponse,
            $getKeysIdsResponse,
            $createKeysResponse,
            $updateTranslationsResponse,
        ]))->withOptions([
            'base_uri' => 'https://api.lokalise.com/api2/projects/PROJECT_ID/',
            'headers' => ['X-Api-Token' => 'API_KEY'],
        ]), $this->getLoader(), $this->getLogger(), $this->getDefaultLocale(), 'api.lokalise.com');

        $translatorBag = new TranslatorBag();
        $translatorBag->addCatalogue(new MessageCatalogue('en', [
            'messages' => ['10' => 'ten', '11' => 'eleven', '12' => 'twelve'],
        ]));
        $translatorBag->addCatalogue(new MessageCatalogue('fr', [
            'messages' => ['10' => 'dix', '11' => 'onze'],
        ]));

        $provider->write($translatorBag);
        $this->assertTrue($updateProcessed, 'Translations update was not called.');
    }

    public function testUpdateProcessWhenLocalTranslationsMatchLokaliseTranslations()
    {
        $getLanguagesResponse = function (string $method, string $url): ResponseInterface {
            $this->assertSame('GET', $method);
            $this->assertSame('https://api.lokalise.com/api2/projects/PROJECT_ID/languages', $url);

            return new MockResponse(json_encode([
                'languages' => [
                    ['lang_iso' => 'en'],
                    ['lang_iso' => 'fr'],
                ],
            ]));
        };

        $failOnPutRequest = function (string $method, string $url, array $options = []): void {
            $this->assertSame('PUT', $method);
            $this->assertSame('https://api.lokalise.com/api2/projects/PROJECT_ID/keys', $url);
            $this->assertSame(json_encode(['keys' => []]), $options['body']);

            $this->fail('PUT request is invalid: an empty `keys` array was provided, resulting in a Lokalise API error');
        };

        $mockHttpClient = (new MockHttpClient([
            $getLanguagesResponse,
            $failOnPutRequest,
        ]))->withOptions([
            'base_uri' => 'https://api.lokalise.com/api2/projects/PROJECT_ID/',
            'headers' => ['X-Api-Token' => 'API_KEY'],
        ]);

        $provider = self::createProvider(
            $mockHttpClient,
            $this->getLoader(),
            $this->getLogger(),
            $this->getDefaultLocale(),
            'api.lokalise.com'
        );

        // TranslatorBag with catalogues that do not store any message to mimic the behaviour of
        // Symfony\Component\Translation\Command\TranslationPushCommand when local translations and Lokalise
        // translations match without any changes in both translation sets
        $translatorBag = new TranslatorBag();
        $translatorBag->addCatalogue(new MessageCatalogue('en', []));
        $translatorBag->addCatalogue(new MessageCatalogue('fr', []));

        $provider->write($translatorBag);

        $this->assertSame(1, $mockHttpClient->getRequestsCount());
    }

    public function testWriteGetLanguageServerError()
    {
        $getLanguagesResponse = function (string $method, string $url, array $options = []): ResponseInterface {
            $this->assertSame('GET', $method);
            $this->assertSame('https://api.lokalise.com/api2/projects/PROJECT_ID/languages', $url);

            return new MockResponse('', ['http_code' => 500]);
        };

        $provider = self::createProvider((new MockHttpClient([
            $getLanguagesResponse,
        ]))->withOptions([
            'base_uri' => 'https://api.lokalise.com/api2/projects/PROJECT_ID/',
            'headers' => ['X-Api-Token' => 'API_KEY'],
        ]), $this->getLoader(), $this->getLogger(), $this->getDefaultLocale(), 'api.lokalise.com');

        $translatorBag = new TranslatorBag();
        $translatorBag->addCatalogue(new MessageCatalogue('en', [
            'messages' => ['young_dog' => 'puppy'],
        ]));

        $this->expectException(ProviderException::class);
        $this->expectExceptionMessage('Unable to get languages from Lokalise.');

        $provider->write($translatorBag);
    }

    public function testWriteCreateLanguageServerError()
    {
        $getLanguagesResponse = function (string $method, string $url, array $options = []): ResponseInterface {
            $this->assertSame('GET', $method);
            $this->assertSame('https://api.lokalise.com/api2/projects/PROJECT_ID/languages', $url);

            return new JsonMockResponse(['languages' => []]);
        };

        $createLanguagesResponse = function (string $method, string $url, array $options = []): ResponseInterface {
            $expectedBody = json_encode([
                'languages' => [
                    ['lang_iso' => 'en'],
                ],
            ]);

            $this->assertSame('POST', $method);
            $this->assertSame('https://api.lokalise.com/api2/projects/PROJECT_ID/languages', $url);
            $this->assertJsonStringEqualsJsonString($expectedBody, $options['body']);

            return new MockResponse('', ['http_code' => 500]);
        };

        $provider = self::createProvider((new MockHttpClient([
            $getLanguagesResponse,
            $createLanguagesResponse,
        ]))->withOptions([
            'base_uri' => 'https://api.lokalise.com/api2/projects/PROJECT_ID/',
            'headers' => ['X-Api-Token' => 'API_KEY'],
        ]), $this->getLoader(), $this->getLogger(), $this->getDefaultLocale(), 'api.lokalise.com');

        $translatorBag = new TranslatorBag();
        $translatorBag->addCatalogue(new MessageCatalogue('en', [
            'messages' => ['young_dog' => 'puppy'],
        ]));

        $this->expectException(ProviderException::class);
        $this->expectExceptionMessage('Unable to create languages on Lokalise.');

        $provider->write($translatorBag);
    }

    public function testWriteGetKeysIdsServerError()
    {
        $getLanguagesResponse = function (string $method, string $url, array $options = []): ResponseInterface {
            $this->assertSame('GET', $method);
            $this->assertSame('https://api.lokalise.com/api2/projects/PROJECT_ID/languages', $url);

            return new JsonMockResponse(['languages' => []]);
        };

        $createLanguagesResponse = function (string $method, string $url, array $options = []): ResponseInterface {
            $expectedBody = json_encode([
                'languages' => [
                    ['lang_iso' => 'en'],
                ],
            ]);

            $this->assertSame('POST', $method);
            $this->assertSame('https://api.lokalise.com/api2/projects/PROJECT_ID/languages', $url);
            $this->assertJsonStringEqualsJsonString($expectedBody, $options['body']);

            return new JsonMockResponse(['keys' => []]);
        };

        $getKeysIdsForMessagesDomainResponse = function (string $method, string $url, array $options = []): ResponseInterface {
            $expectedQuery = [
                'filter_keys' => '',
                'filter_filenames' => 'messages.xliff',
                'limit' => 5000,
                'page' => 1,
            ];

            $this->assertSame('GET', $method);
            $this->assertSame('https://api.lokalise.com/api2/projects/PROJECT_ID/keys?'.http_build_query($expectedQuery), $url);
            $this->assertSame($expectedQuery, $options['query']);

            return new MockResponse('', ['http_code' => 500]);
        };

        $provider = self::createProvider((new MockHttpClient([
            $getLanguagesResponse,
            $createLanguagesResponse,
            $getKeysIdsForMessagesDomainResponse,
        ]))->withOptions([
            'base_uri' => 'https://api.lokalise.com/api2/projects/PROJECT_ID/',
            'headers' => ['X-Api-Token' => 'API_KEY'],
        ]), $this->getLoader(), $this->getLogger(), $this->getDefaultLocale(), 'api.lokalise.com');

        $translatorBag = new TranslatorBag();
        $translatorBag->addCatalogue(new MessageCatalogue('en', [
            'messages' => ['young_dog' => 'puppy'],
        ]));

        $this->expectException(ProviderException::class);
        $this->expectExceptionMessage('Unable to get keys ids from Lokalise.');

        $provider->write($translatorBag);
    }

    public function testWriteCreateKeysServerError()
    {
        $getLanguagesResponse = function (string $method, string $url, array $options = []): ResponseInterface {
            $this->assertSame('GET', $method);
            $this->assertSame('https://api.lokalise.com/api2/projects/PROJECT_ID/languages', $url);

            return new JsonMockResponse(['languages' => []]);
        };

        $createLanguagesResponse = function (string $method, string $url, array $options = []): ResponseInterface {
            $expectedBody = json_encode([
                'languages' => [
                    ['lang_iso' => 'en'],
                ],
            ]);

            $this->assertSame('POST', $method);
            $this->assertSame('https://api.lokalise.com/api2/projects/PROJECT_ID/languages', $url);
            $this->assertJsonStringEqualsJsonString($expectedBody, $options['body']);

            return new JsonMockResponse(['keys' => []]);
        };

        $getKeysIdsForMessagesDomainResponse = function (string $method, string $url, array $options = []): ResponseInterface {
            $expectedQuery = [
                'filter_keys' => '',
                'filter_filenames' => 'messages.xliff',
                'limit' => 5000,
                'page' => 1,
            ];

            $this->assertSame('GET', $method);
            $this->assertSame('https://api.lokalise.com/api2/projects/PROJECT_ID/keys?'.http_build_query($expectedQuery), $url);
            $this->assertSame($expectedQuery, $options['query']);

            return new JsonMockResponse(['keys' => []]);
        };

        $createKeysForMessagesDomainResponse = function (string $method, string $url, array $options = []): ResponseInterface {
            $expectedBody = json_encode([
                'keys' => [
                    [
                        'key_name' => 'young_dog',
                        'platforms' => ['web'],
                        'filenames' => [
                            'web' => 'messages.xliff',
                            'ios' => null,
                            'android' => null,
                            'other' => null,
                        ],
                    ],
                ],
            ]);

            $this->assertSame('POST', $method);
            $this->assertJsonStringEqualsJsonString($expectedBody, $options['body']);

            return new MockResponse('', ['http_code' => 500]);
        };

        $provider = self::createProvider((new MockHttpClient([
            $getLanguagesResponse,
            $createLanguagesResponse,
            $getKeysIdsForMessagesDomainResponse,
            $createKeysForMessagesDomainResponse,
        ]))->withOptions([
            'base_uri' => 'https://api.lokalise.com/api2/projects/PROJECT_ID/',
            'headers' => ['X-Api-Token' => 'API_KEY'],
        ]), $this->getLoader(), $this->getLogger(), $this->getDefaultLocale(), 'api.lokalise.com');

        $translatorBag = new TranslatorBag();
        $translatorBag->addCatalogue(new MessageCatalogue('en', [
            'messages' => ['young_dog' => 'puppy'],
        ]));

        $this->expectException(ProviderException::class);
        $this->expectExceptionMessage('Unable to create keys to Lokalise.');

        $provider->write($translatorBag);
    }

    public function testWriteUploadTranslationsServerError()
    {
        $getLanguagesResponse = function (string $method, string $url, array $options = []): ResponseInterface {
            $this->assertSame('GET', $method);
            $this->assertSame('https://api.lokalise.com/api2/projects/PROJECT_ID/languages', $url);

            return new JsonMockResponse(['languages' => []]);
        };

        $createLanguagesResponse = function (string $method, string $url, array $options = []): ResponseInterface {
            $expectedBody = json_encode([
                'languages' => [
                    ['lang_iso' => 'en'],
                ],
            ]);

            $this->assertSame('POST', $method);
            $this->assertSame('https://api.lokalise.com/api2/projects/PROJECT_ID/languages', $url);
            $this->assertJsonStringEqualsJsonString($expectedBody, $options['body']);

            return new JsonMockResponse(['keys' => []]);
        };

        $getKeysIdsForMessagesDomainResponse = function (string $method, string $url, array $options = []): ResponseInterface {
            $expectedQuery = [
                'filter_keys' => '',
                'filter_filenames' => 'messages.xliff',
                'limit' => 5000,
                'page' => 1,
            ];

            $this->assertSame('GET', $method);
            $this->assertSame('https://api.lokalise.com/api2/projects/PROJECT_ID/keys?'.http_build_query($expectedQuery), $url);
            $this->assertSame($expectedQuery, $options['query']);

            return new JsonMockResponse(['keys' => []]);
        };

        $createKeysForMessagesDomainResponse = function (string $method, string $url, array $options = []): ResponseInterface {
            $expectedBody = json_encode([
                'keys' => [
                    [
                        'key_name' => 'young_dog',
                        'platforms' => ['web'],
                        'filenames' => [
                            'web' => 'messages.xliff',
                            'ios' => null,
                            'android' => null,
                            'other' => null,
                        ],
                    ],
                ],
            ]);

            $this->assertSame('POST', $method);
            $this->assertJsonStringEqualsJsonString($expectedBody, $options['body']);

            return new JsonMockResponse(['keys' => [
                [
                    'key_name' => ['web' => 'young_dog'],
                    'key_id' => 29,
                ],
            ]]);
        };

        $updateTranslationsResponse = function (string $method, string $url, array $options = []) use (&$updateProcessed): ResponseInterface {
            $this->assertSame('PUT', $method);

            return new MockResponse('', ['http_code' => 500]);
        };

        $provider = self::createProvider((new MockHttpClient([
            $getLanguagesResponse,
            $createLanguagesResponse,
            $getKeysIdsForMessagesDomainResponse,
            $createKeysForMessagesDomainResponse,
            $updateTranslationsResponse,
        ]))->withOptions([
            'base_uri' => 'https://api.lokalise.com/api2/projects/PROJECT_ID/',
            'headers' => ['X-Api-Token' => 'API_KEY'],
        ]), $this->getLoader(), $this->getLogger(), $this->getDefaultLocale(), 'api.lokalise.com');

        $translatorBag = new TranslatorBag();
        $translatorBag->addCatalogue(new MessageCatalogue('en', [
            'messages' => ['young_dog' => 'puppy'],
        ]));

        $this->expectException(ProviderException::class);
        $this->expectExceptionMessage('Unable to create/update translations to Lokalise.');

        $provider->write($translatorBag);
    }

    #[DataProvider('getResponsesForOneLocaleAndOneDomain')]
    public function testReadForOneLocaleAndOneDomain(string $locale, string $domain, string $responseContent, TranslatorBag $expectedTranslatorBag)
    {
        $response = function (string $method, string $url, array $options = []) use ($locale, $domain, $responseContent): ResponseInterface {
            $expectedBody = json_encode([
                'format' => 'symfony_xliff',
                'original_filenames' => true,
                'filter_langs' => [$locale],
                'filter_filenames' => [$domain.'.xliff'],
                'export_empty_as' => 'skip',
                'replace_breaks' => false,
            ]);

            $this->assertSame('POST', $method);
            $this->assertSame('https://api.lokalise.com/api2/projects/PROJECT_ID/files/export', $url);
            $this->assertJsonStringEqualsJsonString($expectedBody, $options['body']);

            return new JsonMockResponse([
                'files' => [
                    $locale => [
                        $domain.'.xliff' => [
                            'content' => $responseContent,
                        ],
                    ],
                ],
            ]);
        };

        $provider = self::createProvider((new MockHttpClient($response))->withOptions([
            'base_uri' => 'https://api.lokalise.com/api2/projects/PROJECT_ID/',
            'headers' => ['X-Api-Token' => 'API_KEY'],
        ]), new XliffFileLoader(), $this->getLogger(), $this->getDefaultLocale(), 'api.lokalise.com');
        $translatorBag = $provider->read([$domain], [$locale]);

        // We don't want to assert equality of metadata here, due to the ArrayLoader usage.
        foreach ($translatorBag->getCatalogues() as $catalogue) {
            $catalogue->deleteMetadata('', '');
        }

        $this->assertEquals($expectedTranslatorBag->getCatalogues(), $translatorBag->getCatalogues());
    }

    #[DataProvider('getResponsesForManyLocalesAndManyDomains')]
    public function testReadForManyLocalesAndManyDomains(array $locales, array $domains, array $responseContents, TranslatorBag $expectedTranslatorBag)
    {
        $consecutiveLoadArguments = [];
        $consecutiveLoadReturns = [];
        $response = new JsonMockResponse([
            'files' => array_reduce($locales, static function ($carry, $locale) use ($domains, $responseContents, &$consecutiveLoadArguments, &$consecutiveLoadReturns) {
                $carry[$locale] = array_reduce($domains, static function ($carry, $domain) use ($locale, $responseContents, &$consecutiveLoadArguments, &$consecutiveLoadReturns) {
                    $carry[$domain.'.xliff'] = [
                        'content' => $responseContents[$locale][$domain],
                    ];

                    $consecutiveLoadArguments[] = [$responseContents[$locale][$domain], $locale, $domain];
                    $consecutiveLoadReturns[] = (new XliffFileLoader())->load($responseContents[$locale][$domain], $locale, $domain);

                    return $carry;
                }, []);

                return $carry;
            }, []),
        ]);

        $loader = $this->createMock(LoaderInterface::class);
        $loader->expects($this->exactly(\count($consecutiveLoadArguments)))
            ->method('load')
            ->willReturnCallback(function (...$args) use (&$consecutiveLoadArguments, &$consecutiveLoadReturns) {
                $this->assertSame(array_shift($consecutiveLoadArguments), $args);

                return array_shift($consecutiveLoadReturns);
            });

        $provider = self::createProvider((new MockHttpClient($response))->withOptions([
            'base_uri' => 'https://api.lokalise.com/api2/projects/PROJECT_ID/',
            'headers' => ['X-Api-Token' => 'API_KEY'],
        ]), $loader, $this->getLogger(), $this->getDefaultLocale(), 'api.lokalise.com');

        $translatorBag = $provider->read($domains, $locales);
        // We don't want to assert equality of metadata here, due to the ArrayLoader usage.
        foreach ($translatorBag->getCatalogues() as $catalogue) {
            $catalogue->deleteMetadata('', '');
        }

        foreach ($locales as $locale) {
            foreach ($domains as $domain) {
                $this->assertEquals($expectedTranslatorBag->getCatalogue($locale)->all($domain), $translatorBag->getCatalogue($locale)->all($domain));
            }
        }
    }

    public function testReadReturnsEmptyBagWhenLokaliseHasNoKeys()
    {
        $response = static fn (): ResponseInterface => new JsonMockResponse(
            ['error' => ['code' => 406, 'message' => 'No keys for export with current export settings']],
            ['http_code' => 406],
        );

        $provider = self::createProvider((new MockHttpClient($response))->withOptions([
            'base_uri' => 'https://api.lokalise.com/api2/projects/PROJECT_ID/',
            'headers' => ['X-Api-Token' => 'API_KEY'],
        ]), new XliffFileLoader(), $this->getLogger(), $this->getDefaultLocale(), 'api.lokalise.com');

        $translatorBag = $provider->read(['messages'], ['en']);

        $this->assertSame([], $translatorBag->getCatalogues());
    }

    public function testReadSendsFilterFilenamesAsJsonArray()
    {
        $response = function (string $method, string $url, array $options = []): ResponseInterface {
            $this->assertSame('https://api.lokalise.com/api2/projects/PROJECT_ID/files/export', $url);

            $body = json_decode($options['body'], true);

            $this->assertSame(['validators.xliff'], $body['filter_filenames']);
            $this->assertSame(['en'], $body['filter_langs']);

            return new JsonMockResponse(['files' => []]);
        };

        $provider = self::createProvider((new MockHttpClient($response))->withOptions([
            'base_uri' => 'https://api.lokalise.com/api2/projects/PROJECT_ID/',
            'headers' => ['X-Api-Token' => 'API_KEY'],
        ]), new XliffFileLoader(), $this->getLogger(), $this->getDefaultLocale(), 'api.lokalise.com');

        // FilteringProvider narrows domains and locales with array_intersect(), which preserves the original keys.
        $provider->read([1 => 'validators'], [1 => 'en']);
    }

    #[TestWith([[], ['en']])]
    #[TestWith([['messages'], []])]
    #[TestWith([[], []])]
    public function testReadWithoutDomainsOrLocalesReadsEverything(array $domains, array $locales)
    {
        $expectedDomains = $domains ?: ['messages', 'validators'];
        // Lokalise returns language codes with a "-" separator
        $expectedLanguages = $locales ?: ['en', 'pt-BR'];
        $expectedLocales = array_map(static fn (string $language) => str_replace('-', '_', $language), $expectedLanguages);

        $response = function (string $method, string $url, array $options = []) use ($domains, $locales, $expectedDomains, $expectedLanguages): ResponseInterface {
            $this->assertSame('https://api.lokalise.com/api2/projects/PROJECT_ID/files/export', $url);

            // an empty filter is no filter at all for Lokalise
            $body = json_decode($options['body'], true);
            $this->assertSame($locales, $body['filter_langs']);
            $this->assertSame(array_map(static fn (string $domain) => $domain.'.xliff', $domains), $body['filter_filenames']);

            $files = [];
            foreach ($expectedLanguages as $language) {
                $locale = str_replace('-', '_', $language);

                foreach ($expectedDomains as $domain) {
                    $files[$language][$domain.'.xliff'] = ['content' => <<<XLIFF
                        <?xml version="1.0" encoding="UTF-8"?>
                        <xliff version="1.2" xmlns="urn:oasis:names:tc:xliff:document:1.2">
                          <file source-language="en" target-language="$language" datatype="plaintext" original="file.ext">
                            <body>
                              <trans-unit id="a" resname="a">
                                <source>a</source>
                                <target>{$domain}_{$locale}_a</target>
                              </trans-unit>
                            </body>
                          </file>
                        </xliff>
                        XLIFF];
                }
            }

            return new JsonMockResponse(['files' => $files]);
        };

        $provider = self::createProvider((new MockHttpClient($response))->withOptions([
            'base_uri' => 'https://api.lokalise.com/api2/projects/PROJECT_ID/',
            'headers' => ['X-Api-Token' => 'API_KEY'],
        ]), new XliffFileLoader(), $this->getLogger(), $this->getDefaultLocale(), 'api.lokalise.com');

        $translatorBag = $provider->read($domains, $locales);

        $this->assertSame($expectedLocales, array_map(static fn (MessageCatalogue $catalogue) => $catalogue->getLocale(), $translatorBag->getCatalogues()));
        foreach ($expectedLocales as $locale) {
            $this->assertEqualsCanonicalizing($expectedDomains, $translatorBag->getCatalogue($locale)->getDomains());
            $this->assertSame(['a' => $expectedDomains[0].'_'.$locale.'_a'], $translatorBag->getCatalogue($locale)->all($expectedDomains[0]));
        }
    }

    #[RequiresPhpExtension('zip')]
    public function testReadWithExportAsync()
    {
        $zipLocation = __DIR__.\DIRECTORY_SEPARATOR.'Fixtures'.\DIRECTORY_SEPARATOR.'Symfony-locale.zip';
        $firstResponse = static fn (): ResponseInterface => new JsonMockResponse(
            ['error' => ['code' => 413, 'message' => 'test']],
            ['http_code' => 413],
        );
        $secondResponse = function (string $method, string $url, array $options = []): ResponseInterface {
            $this->assertSame('https://api.lokalise.com/api2/projects/PROJECT_ID/files/async-download', $url);

            $body = json_decode($options['body'], true);

            $this->assertSame(['foo.xliff'], $body['filter_filenames']);
            $this->assertSame(['baz'], $body['filter_langs']);

            return new JsonMockResponse(['process_id' => 123]);
        };
        $thirdResponse = static fn (): ResponseInterface => new JsonMockResponse(
            ['process' => ['status' => 'finished', 'details' => ['download_url' => 'https://api.lokalise.com/Symfony-locale.zip']]],
        );
        $fourResponse = function (string $method, string $url, array $options = []) use ($zipLocation): ResponseInterface {
            $this->assertSame('GET', $method);
            $this->assertSame('https://api.lokalise.com/Symfony-locale.zip', $url);
            $this->assertFalse($options['buffer']);

            return new MockResponse(file_get_contents($zipLocation));
        };

        $provider = self::createProvider((new MockHttpClient([$firstResponse, $secondResponse, $thirdResponse, $fourResponse]))->withOptions([
            'base_uri' => 'https://api.lokalise.com/api2/projects/PROJECT_ID/',
            'headers' => ['X-Api-Token' => 'API_KEY'],
        ]), new XliffFileLoader(), $this->getLogger(), $this->getDefaultLocale(), 'api.lokalise.com');
        // FilteringProvider narrows domains and locales with array_intersect(), which preserves the original keys.
        $translatorBag = $provider->read([1 => 'foo'], [1 => 'baz']);

        // We don't want to assert equality of metadata here, due to the ArrayLoader usage.
        /** @var MessageCatalogue $catalogue */
        foreach ($translatorBag->getCatalogues() as $catalogue) {
            $catalogue->deleteMetadata('', '');
        }

        $arrayLoader = new ArrayLoader();
        $expectedTranslatorBag = new TranslatorBag();
        $expectedTranslatorBag->addCatalogue($arrayLoader->load(
            [
                'how are you' => 'How are you?',
                'welcome_header' => 'Hello world!',
            ],
            'en',
            'no_filename'
        ));
        $expectedTranslatorBag->addCatalogue($arrayLoader->load(
            [
                'how are you' => 'Como estas?',
                'welcome_header' => 'Hola mundo!',
            ],
            'es',
            'no_filename'
        ));
        $this->assertEquals($expectedTranslatorBag->getCatalogues(), $translatorBag->getCatalogues());
    }

    #[RequiresPhpExtension('zip')]
    public function testReadWithExportAsyncFailedProcess()
    {
        $firstResponse = static fn (): ResponseInterface => new JsonMockResponse(
            ['error' => ['code' => 413, 'message' => 'test']],
            ['http_code' => 413],
        );
        $secondResponse = static fn (): ResponseInterface => new JsonMockResponse(
            ['process_id' => 123],
        );
        $thirdResponse = static fn (): ResponseInterface => new JsonMockResponse(
            ['process' => ['status' => 'failed']],
        );

        $provider = self::createProvider((new MockHttpClient([$firstResponse, $secondResponse, $thirdResponse]))->withOptions([
            'base_uri' => 'https://api.lokalise.com/api2/projects/PROJECT_ID/',
            'headers' => ['X-Api-Token' => 'API_KEY'],
        ]), new XliffFileLoader(), $this->getLogger(), $this->getDefaultLocale(), 'api.lokalise.com');

        $this->expectException(ProviderException::class);
        $provider->read(['foo'], ['baz']);
    }

    public function testReadDoesNotLoadLocalFiles()
    {
        $file = tempnam(sys_get_temp_dir(), 'sf_lokalise_');
        file_put_contents($file, (new XliffFileDumper())->formatCatalogue(new MessageCatalogue('en', ['messages' => ['a' => 'local']]), 'messages'));

        $response = new MockResponse(json_encode(['files' => ['en' => ['messages.xliff' => ['content' => $file]]]]));
        $provider = self::createProvider(new MockHttpClient($response, 'https://api.lokalise.com/api2/projects/PROJECT_ID/'), new XliffFileLoader(), $this->getLogger(), $this->getDefaultLocale(), 'api.lokalise.com');

        $this->expectException(InvalidResourceException::class);
        $this->expectExceptionMessage('Lokalise did not return XLIFF content for locale "en" and file "messages.xliff".');

        try {
            $provider->read(['messages'], ['en']);
        } finally {
            unlink($file);
        }
    }

    public function testDeleteTreatsACommaAsPartOfTheKey()
    {
        $provider = self::createProvider(new MockHttpClient([
            static function (string $method, string $url, array $options): ResponseInterface {
                $keys = [
                    ['key_name' => ['web' => 'city'], 'key_id' => 1],
                    ['key_name' => ['web' => 'state'], 'key_id' => 2],
                ];
                if ('' === $options['query']['filter_keys']) {
                    $keys[] = ['key_name' => ['web' => 'city,state'], 'key_id' => 3];
                }

                return new JsonMockResponse(['keys' => $keys]);
            },
            static function (string $method, string $url, array $options) use (&$deletedKeys): ResponseInterface {
                $deletedKeys = json_decode($options['body'], true);

                return new MockResponse();
            },
        ], 'https://api.lokalise.com/api2/projects/PROJECT_ID/'), $this->getLoader(), $this->getLogger(), $this->getDefaultLocale(), 'api.lokalise.com');

        $bag = new TranslatorBag();
        $bag->addCatalogue(new MessageCatalogue('en', ['messages' => ['city,state' => 'Location']]));
        $provider->delete($bag);

        $this->assertSame(['keys' => [3]], $deletedKeys);
    }

    public function testDeleteProcess()
    {
        $getKeysIdsForMessagesDomainResponse = function (string $method, string $url, array $options = []): ResponseInterface {
            $expectedQuery = [
                'filter_keys' => 'a',
                'filter_filenames' => 'messages.xliff',
                'limit' => 5000,
                'page' => 1,
            ];

            $this->assertSame('GET', $method);
            $this->assertSame('https://api.lokalise.com/api2/projects/PROJECT_ID/keys?'.http_build_query($expectedQuery), $url);
            $this->assertSame($expectedQuery, $options['query']);

            return new JsonMockResponse(['keys' => [
                [
                    'key_name' => ['web' => 'a'],
                    'key_id' => 29,
                ],
            ]]);
        };

        $getKeysIdsForValidatorsDomainResponse = function (string $method, string $url, array $options = []): ResponseInterface {
            $expectedQuery = [
                'filter_keys' => 'post.num_comments',
                'filter_filenames' => 'validators.xliff',
                'limit' => 5000,
                'page' => 1,
            ];

            $this->assertSame('GET', $method);
            $this->assertSame('https://api.lokalise.com/api2/projects/PROJECT_ID/keys?'.http_build_query($expectedQuery), $url);
            $this->assertSame($expectedQuery, $options['query']);

            return new JsonMockResponse(['keys' => [
                [
                    'key_name' => ['web' => 'post.num_comments'],
                    'key_id' => 92,
                ],
            ]]);
        };

        $deleteResponse = function (string $method, string $url, array $options = []): MockResponse {
            $this->assertSame('DELETE', $method);
            $this->assertSame(json_encode(['keys' => [29, 92]]), $options['body']);

            return new MockResponse();
        };

        $translatorBag = new TranslatorBag();
        $translatorBag->addCatalogue(new MessageCatalogue('en', [
            'messages' => ['a' => 'trans_en_a'],
            'validators' => ['post.num_comments' => '{count, plural, one {# comment} other {# comments}}'],
            'domain_without_missing_messages' => [],
        ]));
        $translatorBag->addCatalogue(new MessageCatalogue('fr', [
            'messages' => ['a' => 'trans_fr_a'],
            'validators' => ['post.num_comments' => '{count, plural, one {# commentaire} other {# commentaires}}'],
            'domain_without_missing_messages' => [],
        ]));

        $provider = self::createProvider(
            new MockHttpClient([
                $getKeysIdsForMessagesDomainResponse,
                $getKeysIdsForValidatorsDomainResponse,
                $deleteResponse,
            ], 'https://api.lokalise.com/api2/projects/PROJECT_ID/'),
            $this->getLoader(),
            $this->getLogger(),
            $this->getDefaultLocale(),
            'api.lokalise.com'
        );

        $provider->delete($translatorBag);
    }

    public function testDeleteKeysWithTheSameNameInSeveralDomains()
    {
        $deletedKeys = null;
        $provider = self::createProvider(new MockHttpClient([
            new JsonMockResponse(['keys' => [['key_name' => ['web' => 'title'], 'key_id' => 29]]]),
            new JsonMockResponse(['keys' => [['key_name' => ['web' => 'title'], 'key_id' => 92]]]),
            static function (string $method, string $url, array $options) use (&$deletedKeys): ResponseInterface {
                $deletedKeys = json_decode($options['body'], true);

                return new MockResponse();
            },
        ], 'https://api.lokalise.com/api2/projects/PROJECT_ID/'), $this->getLoader(), $this->getLogger(), $this->getDefaultLocale(), 'api.lokalise.com');

        $translatorBag = new TranslatorBag();
        $translatorBag->addCatalogue(new MessageCatalogue('en', ['messages' => ['title' => 'Home'], 'admin' => ['title' => 'Admin']]));
        $provider->delete($translatorBag);

        $this->assertSame(['keys' => [29, 92]], $deletedKeys);
    }

    public function testRateLimitedBulkUpdateFails()
    {
        $provider = self::createProvider(new MockHttpClient([
            new JsonMockResponse(['languages' => [['lang_iso' => 'en']]]),
            new JsonMockResponse(['keys' => [['key_name' => ['web' => 'title'], 'key_id' => 29]]]),
            new JsonMockResponse(['error' => ['code' => 429]], ['http_code' => 429]),
        ], 'https://api.lokalise.com/api2/projects/PROJECT_ID/'), $this->getLoader(), $this->getLogger(), $this->getDefaultLocale(), 'api.lokalise.com');

        $translatorBag = new TranslatorBag();
        $translatorBag->addCatalogue(new MessageCatalogue('en', ['messages' => ['title' => 'Title']]));

        $this->expectException(ProviderException::class);
        $this->expectExceptionMessage('Unable to create/update translations to Lokalise.');

        $provider->write($translatorBag);
    }

    public function testNumericKeysAreKeptWhenLokaliseReturnsSeveralPages()
    {
        $updatedKeys = null;
        $headers = ['response_headers' => ['x-pagination-total-count' => '5001']];
        $provider = self::createProvider(new MockHttpClient([
            new JsonMockResponse(['languages' => [['lang_iso' => 'en']]]),
            new JsonMockResponse(['keys' => [['key_name' => ['web' => '404'], 'key_id' => 29]]], $headers),
            new JsonMockResponse(['keys' => [['key_name' => ['web' => '500'], 'key_id' => 92]]], $headers),
            static function (string $method, string $url, array $options) use (&$updatedKeys): ResponseInterface {
                $updatedKeys = [$method => array_column(json_decode($options['body'], true)['keys'], 'key_id')];

                return new MockResponse();
            },
        ], 'https://api.lokalise.com/api2/projects/PROJECT_ID/'), $this->getLoader(), $this->getLogger(), $this->getDefaultLocale(), 'api.lokalise.com');

        $translatorBag = new TranslatorBag();
        $translatorBag->addCatalogue(new MessageCatalogue('en', ['messages' => ['404' => 'Not found', '500' => 'Server error']]));
        $provider->write($translatorBag);

        $this->assertSame(['PUT' => [29, 92]], $updatedKeys);
    }

    public function testDeleteProcessWhenLocalTranslationsMatchLokaliseTranslations()
    {
        $failOnDeleteRequest = function (string $method, string $url, array $options = []): void {
            $this->assertSame('DELETE', $method);
            $this->assertSame('https://api.lokalise.com/api2/projects/PROJECT_ID/keys', $url);
            $this->assertSame(json_encode(['keys' => []]), $options['body']);

            $this->fail('DELETE request is invalid: an empty `keys` array was provided, resulting in a Lokalise API error');
        };

        // TranslatorBag with catalogues that do not store any message to mimic the behaviour of
        // Symfony\Component\Translation\Command\TranslationPushCommand when local translations and Lokalise
        // translations match without any changes in both translation sets
        $translatorBag = new TranslatorBag();
        $translatorBag->addCatalogue(new MessageCatalogue('en', []));
        $translatorBag->addCatalogue(new MessageCatalogue('fr', []));

        $mockHttpClient = new MockHttpClient([$failOnDeleteRequest], 'https://api.lokalise.com/api2/projects/PROJECT_ID/');

        $provider = self::createProvider(
            $mockHttpClient,
            $this->getLoader(),
            $this->getLogger(),
            $this->getDefaultLocale(),
            'api.lokalise.com'
        );

        $provider->delete($translatorBag);

        $this->assertSame(0, $mockHttpClient->getRequestsCount());
    }

    public static function getResponsesForOneLocaleAndOneDomain(): \Generator
    {
        $arrayLoader = new ArrayLoader();

        $expectedTranslatorBagEn = new TranslatorBag();
        $expectedTranslatorBagEn->addCatalogue($arrayLoader->load([
            'index.hello' => 'Hello',
            'index.greetings' => 'Welcome, {firstname}!',
        ], 'en'));

        yield ['en', 'messages', <<<'XLIFF'
            <?xml version="1.0" encoding="UTF-8"?>
            <xliff xmlns="urn:oasis:names:tc:xliff:document:1.2" xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance" version="1.2" xsi:schemaLocation="urn:oasis:names:tc:xliff:document:1.2 http://docs.oasis-open.org/xliff/v1.2/os/xliff-core-1.2-strict.xsd">
              <file original="" datatype="plaintext" xml:space="preserve" source-language="en" target-language="en">
                <header>
                  <tool tool-id="lokalise.com" tool-name="Lokalise"/>
                </header>
                <body>
                  <trans-unit id="index.greetings" resname="index.greetings">
                    <source>index.greetings</source>
                    <target>Welcome, {firstname}!</target>
                  </trans-unit>
                  <trans-unit id="index.hello" resname="index.hello">
                    <source>index.hello</source>
                    <target>Hello</target>
                  </trans-unit>
                </body>
              </file>
            </xliff>
            XLIFF,
            $expectedTranslatorBagEn,
        ];

        $expectedTranslatorBagEnUS = new TranslatorBag();
        $expectedTranslatorBagEnUS->addCatalogue($arrayLoader->load([
            'index.hello' => 'Hello',
            'index.greetings' => 'Welcome, {firstname}!',
        ], 'en_US'));

        yield ['en_US', 'messages', <<<'XLIFF'
            <?xml version="1.0" encoding="UTF-8"?>
            <xliff xmlns="urn:oasis:names:tc:xliff:document:1.2" xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance" version="1.2" xsi:schemaLocation="urn:oasis:names:tc:xliff:document:1.2 http://docs.oasis-open.org/xliff/v1.2/os/xliff-core-1.2-strict.xsd">
              <file original="" datatype="plaintext" xml:space="preserve" source-language="en" target-language="en-US">
                <header>
                  <tool tool-id="lokalise.com" tool-name="Lokalise"/>
                </header>
                <body>
                  <trans-unit id="index.greetings" resname="index.greetings">
                    <source>index.greetings</source>
                    <target>Welcome, {firstname}!</target>
                  </trans-unit>
                  <trans-unit id="index.hello" resname="index.hello">
                    <source>index.hello</source>
                    <target>Hello</target>
                  </trans-unit>
                </body>
              </file>
            </xliff>
            XLIFF,
            $expectedTranslatorBagEnUS,
        ];

        $expectedTranslatorBagFr = new TranslatorBag();
        $expectedTranslatorBagFr->addCatalogue($arrayLoader->load([
            'index.hello' => 'Bonjour',
            'index.greetings' => 'Bienvenue, {firstname} !',
        ], 'fr'));

        yield ['fr', 'messages', <<<'XLIFF'
            <?xml version="1.0" encoding="UTF-8"?>
            <xliff xmlns="urn:oasis:names:tc:xliff:document:1.2" xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance" version="1.2" xsi:schemaLocation="urn:oasis:names:tc:xliff:document:1.2 http://docs.oasis-open.org/xliff/v1.2/os/xliff-core-1.2-strict.xsd">
              <file original="" datatype="plaintext" xml:space="preserve" source-language="en" target-language="fr">
                <header>
                  <tool tool-id="lokalise.com" tool-name="Lokalise"/>
                </header>
                <body>
                  <trans-unit id="index.greetings" resname="index.greetings">
                    <source>index.greetings</source>
                    <target>Bienvenue, {firstname} !</target>
                  </trans-unit>
                  <trans-unit id="index.hello" resname="index.hello">
                    <source>index.hello</source>
                    <target>Bonjour</target>
                  </trans-unit>
                </body>
              </file>
            </xliff>
            XLIFF,
            $expectedTranslatorBagFr,
        ];
    }

    public static function getResponsesForManyLocalesAndManyDomains(): \Generator
    {
        $arrayLoader = new ArrayLoader();

        $expectedTranslatorBag = new TranslatorBag();
        $expectedTranslatorBag->addCatalogue($arrayLoader->load([
            'index.hello' => 'Hello',
            'index.greetings' => 'Welcome, {firstname}!',
        ], 'en'));
        $expectedTranslatorBag->addCatalogue($arrayLoader->load([
            'index.hello' => 'Bonjour',
            'index.greetings' => 'Bienvenue, {firstname} !',
        ], 'fr'));
        $expectedTranslatorBag->addCatalogue($arrayLoader->load([
            'firstname.error' => 'Firstname must contains only letters.',
            'lastname.error' => 'Lastname must contains only letters.',
        ], 'en', 'validators'));
        $expectedTranslatorBag->addCatalogue($arrayLoader->load([
            'firstname.error' => 'Le prénom ne peut contenir que des lettres.',
            'lastname.error' => 'Le nom de famille ne peut contenir que des lettres.',
        ], 'fr', 'validators'));

        yield [
            ['en', 'fr'],
            ['messages', 'validators'],
            [
                'en' => [
                    'messages' => <<<'XLIFF'
                        <?xml version="1.0" encoding="UTF-8"?>
                        <xliff xmlns="urn:oasis:names:tc:xliff:document:1.2" xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance" version="1.2" xsi:schemaLocation="urn:oasis:names:tc:xliff:document:1.2 http://docs.oasis-open.org/xliff/v1.2/os/xliff-core-1.2-strict.xsd">
                          <file original="" datatype="plaintext" xml:space="preserve" source-language="en" target-language="en">
                            <header>
                              <tool tool-id="lokalise.com" tool-name="Lokalise"/>
                            </header>
                            <body>
                              <trans-unit id="index.greetings" resname="index.greetings">
                                <source>index.greetings</source>
                                <target>Welcome, {firstname}!</target>
                              </trans-unit>
                              <trans-unit id="index.hello" resname="index.hello">
                                <source>index.hello</source>
                                <target>Hello</target>
                              </trans-unit>
                            </body>
                          </file>
                        </xliff>
                        XLIFF,
                    'validators' => <<<'XLIFF'
                        <?xml version="1.0" encoding="UTF-8"?>
                        <xliff xmlns="urn:oasis:names:tc:xliff:document:1.2" xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance" version="1.2" xsi:schemaLocation="urn:oasis:names:tc:xliff:document:1.2 http://docs.oasis-open.org/xliff/v1.2/os/xliff-core-1.2-strict.xsd">
                          <file original="" datatype="plaintext" xml:space="preserve" source-language="en" target-language="en">
                            <header>
                              <tool tool-id="lokalise.com" tool-name="Lokalise"/>
                            </header>
                            <body>
                              <trans-unit id="lastname.error" resname="lastname.error">
                                <source>lastname.error</source>
                                <target>Lastname must contains only letters.</target>
                              </trans-unit>
                              <trans-unit id="firstname.error" resname="firstname.error">
                                <source>firstname.error</source>
                                <target>Firstname must contains only letters.</target>
                              </trans-unit>
                            </body>
                          </file>
                        </xliff>
                        XLIFF,
                ],
                'fr' => [
                    'messages' => <<<'XLIFF'
                        <?xml version="1.0" encoding="UTF-8"?>
                        <xliff xmlns="urn:oasis:names:tc:xliff:document:1.2" xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance" version="1.2" xsi:schemaLocation="urn:oasis:names:tc:xliff:document:1.2 http://docs.oasis-open.org/xliff/v1.2/os/xliff-core-1.2-strict.xsd">
                          <file original="" datatype="plaintext" xml:space="preserve" source-language="en" target-language="fr">
                            <header>
                              <tool tool-id="lokalise.com" tool-name="Lokalise"/>
                            </header>
                            <body>
                              <trans-unit id="index.greetings" resname="index.greetings">
                                <source>index.greetings</source>
                                <target>Bienvenue, {firstname} !</target>
                              </trans-unit>
                              <trans-unit id="index.hello" resname="index.hello">
                                <source>index.hello</source>
                                <target>Bonjour</target>
                              </trans-unit>
                            </body>
                          </file>
                        </xliff>
                        XLIFF,
                    'validators' => <<<'XLIFF'
                        <?xml version="1.0" encoding="UTF-8"?>
                        <xliff xmlns="urn:oasis:names:tc:xliff:document:1.2" xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance" version="1.2" xsi:schemaLocation="urn:oasis:names:tc:xliff:document:1.2 http://docs.oasis-open.org/xliff/v1.2/os/xliff-core-1.2-strict.xsd">
                          <file original="" datatype="plaintext" xml:space="preserve" source-language="en" target-language="fr">
                            <header>
                              <tool tool-id="lokalise.com" tool-name="Lokalise"/>
                            </header>
                            <body>
                              <trans-unit id="lastname.error" resname="lastname.error">
                                <source>lastname.error</source>
                                <target>Le nom de famille ne peut contenir que des lettres.</target>
                              </trans-unit>
                              <trans-unit id="firstname.error" resname="firstname.error">
                                <source>firstname.error</source>
                                <target>Le prénom ne peut contenir que des lettres.</target>
                              </trans-unit>
                            </body>
                          </file>
                        </xliff>
                        XLIFF,
                ],
            ],
            $expectedTranslatorBag,
        ];
    }
}
