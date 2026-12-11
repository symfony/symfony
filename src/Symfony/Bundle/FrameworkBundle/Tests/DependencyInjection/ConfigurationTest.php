<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Bundle\FrameworkBundle\Tests\DependencyInjection;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\IgnoreDeprecations;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\FrameworkBundle\DependencyInjection\Configuration;
use Symfony\Bundle\FullStack;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Config\Definition\Processor;

class ConfigurationTest extends TestCase
{
    public function testDefaultConfig()
    {
        $processor = new Processor();
        $config = $processor->processConfiguration(new Configuration(), [[
            'secret' => 's3cr3t',
        ]]);

        $this->assertEquals(self::getBundleDefaultConfig(), $config);
    }

    public function getTestValidSessionName()
    {
        return [
            [null],
            ['PHPSESSID'],
            ['a&b'],
            [',_-!@#$%^*(){}:<>/?'],
        ];
    }

    #[DataProvider('provideEquivalentProfilerExclusions')]
    public function testProfilerExcludedHttpCodesAreNormalized(array $excludedHttpCodes)
    {
        $config = (new Processor())->processConfiguration(new Configuration(), [[
            'profiler' => ['excluded_http_codes' => $excludedHttpCodes],
        ]]);

        $this->assertSame([
            404 => [],
            400 => ['^/foo', '^/bar'],
        ], $config['profiler']['excluded_http_codes']);
    }

    public static function provideEquivalentProfilerExclusions(): iterable
    {
        yield 'mapping' => [[404 => null, 400 => ['^/foo', '^/bar']]];
        yield 'mapping with an explicit empty list' => [[404 => [], 400 => ['^/foo', '^/bar']]];
        yield 'mapping with true' => [[404 => true, 400 => ['^/foo', '^/bar']]];
        yield 'mixed forms' => [[404, 400 => ['^/foo', '^/bar']]];
    }

    public function testProfilerExcludedHttpCodesAcceptsABareStatusCode()
    {
        $config = (new Processor())->processConfiguration(new Configuration(), [[
            'profiler' => ['excluded_http_codes' => 404],
        ]]);

        $this->assertSame([404 => []], $config['profiler']['excluded_http_codes']);
    }

    public function testProfilerExcludedHttpCodesAcceptsASinglePathAsAString()
    {
        $config = (new Processor())->processConfiguration(new Configuration(), [[
            'profiler' => ['excluded_http_codes' => [404 => '^/foo']],
        ]]);

        $this->assertSame([404 => ['^/foo']], $config['profiler']['excluded_http_codes']);
    }

    public function testProfilerExcludedHttpCodesDoNotReadTheStatusCodeFromThePaths()
    {
        $config = (new Processor())->processConfiguration(new Configuration(), [[
            'profiler' => ['excluded_http_codes' => [404 => ['code' => '^/foo']]],
        ]]);

        $this->assertSame([404], array_keys($config['profiler']['excluded_http_codes']));
        $this->assertSame(['^/foo'], array_values($config['profiler']['excluded_http_codes'][404]));
    }

    public function testProfilerExcludedHttpCodesSkipsCodesDisabledWithFalse()
    {
        $config = (new Processor())->processConfiguration(new Configuration(), [[
            'profiler' => ['excluded_http_codes' => [404 => false, 400 => null]],
        ]]);

        $this->assertSame([400 => []], $config['profiler']['excluded_http_codes']);
    }

    public function testProfilerExcludedHttpCodesAreOverriddenAcrossFiles()
    {
        $config = (new Processor())->processConfiguration(new Configuration(), [
            ['profiler' => ['excluded_http_codes' => [404]]],
            ['profiler' => ['excluded_http_codes' => [404 => ['^/api']]]],
        ]);

        $this->assertSame([404 => ['^/api']], $config['profiler']['excluded_http_codes']);
    }

    public function testProfilerExcludedPathsAcceptsABareRegularExpression()
    {
        $config = (new Processor())->processConfiguration(new Configuration(), [[
            'profiler' => ['excluded_paths' => '^/\.well-known/'],
        ]]);

        $this->assertSame(['^/\.well-known/'], $config['profiler']['excluded_paths']);
    }

    #[DataProvider('provideOutOfRangeHttpCodes')]
    public function testProfilerExcludedHttpCodesRejectsCodesOutOfRange(int $code, string $message)
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage($message);

        (new Processor())->processConfiguration(new Configuration(), [[
            'profiler' => ['excluded_http_codes' => [$code]],
        ]]);
    }

    public static function provideOutOfRangeHttpCodes(): iterable
    {
        yield 'zero' => [0, 'only accepts HTTP status codes between 100 and 599, "0" given'];
        yield 'below the lower bound' => [99, 'only accepts HTTP status codes between 100 and 599, "99" given'];
        yield 'above the upper bound' => [600, 'only accepts HTTP status codes between 100 and 599, "600" given'];
        yield 'negative' => [-1, 'only accepts HTTP status codes between 100 and 599, "-1" given'];
    }

    public function testProfilerExcludedPathsRejectsEmptyPatterns()
    {
        $this->expectException(InvalidConfigurationException::class);

        (new Processor())->processConfiguration(new Configuration(), [[
            'profiler' => ['excluded_paths' => ['']],
        ]]);
    }

    public function testProfilerExcludedHttpCodesRejectsEmptyPathPatterns()
    {
        $this->expectException(InvalidConfigurationException::class);

        (new Processor())->processConfiguration(new Configuration(), [[
            'profiler' => ['excluded_http_codes' => [404 => ['']]],
        ]]);
    }

    public function testProfilerExcludedPathsRejectsInvalidRegularExpressions()
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('Invalid regular expression in the "excluded_paths" option');

        (new Processor())->processConfiguration(new Configuration(), [[
            'profiler' => ['excluded_paths' => ['^/foo(']],
        ]]);
    }

    public function testProfilerExcludedHttpCodesRejectsInvalidRegularExpressions()
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('Invalid regular expression in the "excluded_http_codes" option');

        (new Processor())->processConfiguration(new Configuration(), [[
            'profiler' => ['excluded_http_codes' => [404 => ['^/foo(']]],
        ]]);
    }

    public function testUriSignerSecretAcceptsASingleSecret()
    {
        $config = (new Processor())->processConfiguration(new Configuration(), [[
            'uri_signer' => ['secret' => 's3cr3t'],
        ]]);

        $this->assertSame(['s3cr3t'], $config['uri_signer']['secret']);
    }

    public function testUriSignerSecretIsOverriddenAcrossFiles()
    {
        $config = (new Processor())->processConfiguration(new Configuration(), [
            ['uri_signer' => ['secret' => 'old']],
            ['uri_signer' => ['secret' => ['new', 'old']]],
        ]);

        $this->assertSame(['new', 'old'], $config['uri_signer']['secret']);
    }

    public function testSessionSigningSecretAcceptsASingleSecret()
    {
        $config = (new Processor())->processConfiguration(new Configuration(), [[
            'session' => ['signing_secret' => 's3cr3t'],
        ]]);

        $this->assertSame(['s3cr3t'], $config['session']['signing_secret']);
    }

    public function testSessionSigningSecretIsOverriddenAcrossFiles()
    {
        $config = (new Processor())->processConfiguration(new Configuration(), [
            ['session' => ['signing_secret' => 'old']],
            ['session' => ['signing_secret' => ['new', 'old']]],
        ]);

        $this->assertSame(['new', 'old'], $config['session']['signing_secret']);
    }

    public function testSessionSigningSecretAcceptsNull()
    {
        $config = (new Processor())->processConfiguration(new Configuration(), [[
            'session' => ['signing_secret' => ['s3cr3t', null]],
        ]]);

        $this->assertSame(['s3cr3t', null], $config['session']['signing_secret']);
    }

    public function testSessionSigningSecretCannotBeEmpty()
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('Signing secrets cannot be empty strings, use null to accept unsigned data');

        (new Processor())->processConfiguration(new Configuration(), [[
            'session' => ['signing_secret' => ''],
        ]]);
    }

    #[DataProvider('getTestInvalidSessionName')]
    public function testInvalidSessionName($sessionName)
    {
        $processor = new Processor();

        $this->expectException(InvalidConfigurationException::class);

        $processor->processConfiguration(
            new Configuration(),
            [[
                'session' => ['name' => $sessionName, 'cookie_secure' => 'auto', 'cookie_samesite' => 'lax'],
            ]]
        );
    }

    public static function getTestInvalidSessionName()
    {
        return [
            ['a.b'],
            ['a['],
            ['a[]'],
            ['a[b]'],
            ['a=b'],
            ['a+b'],
        ];
    }

    public function testFormCsrfProtectionFieldAttrDoNotNormalizeKeys()
    {
        $processor = new Processor();
        $config = $processor->processConfiguration(new Configuration(), [
            [
                'form' => [
                    'csrf_protection' => [
                        'field_attr' => ['data-example-attr' => 'value'],
                    ],
                ],
            ],
        ]);

        $this->assertSame(['data-example-attr' => 'value'], $config['form']['csrf_protection']['field_attr'] ?? []);
    }

    public function testRequestFormatNamesWithDashesAreNotNormalized()
    {
        $processor = new Processor();
        $config = $processor->processConfiguration(new Configuration(), [['request' => ['formats' => ['my-format' => 'application/x-my-format']]]]);

        $this->assertSame(['my-format'], array_keys($config['request']['formats']));
    }

    #[TestWith(['CONNECT'])]
    #[TestWith(['GET'])]
    #[TestWith(['HEAD'])]
    #[TestWith(['TRACE'])]
    public function testInvalidHttpMethodOverride(string $method)
    {
        $processor = new Processor();

        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('The HTTP methods "GET", "HEAD", "CONNECT", and "TRACE" cannot be overridden.');

        $processor->processConfiguration(
            new Configuration(),
            [[
                'allowed_http_method_override' => [$method],
            ]]
        );
    }

    public function testRemoteEventCanBeConfigured()
    {
        $processor = new Processor();

        foreach (['remote_event', 'remote-event'] as $key) {
            foreach ([true, false] as $enabled) {
                $config = $processor->processConfiguration(new Configuration(), [
                    [
                        'http_method_override' => false,
                        'handle_all_throwables' => true,
                        'php_errors' => ['log' => true],
                        $key => ['enabled' => $enabled],
                    ],
                ]);

                $this->assertSame(['enabled' => $enabled], $config['remote_event'], $key);
            }
        }
    }

    protected static function getBundleDefaultConfig()
    {
        return [
            'http_method_override' => false,
            'allowed_http_method_override' => null,
            'handle_all_throwables' => true,
            'trust_x_sendfile_type_header' => '%env(bool:default::SYMFONY_TRUST_X_SENDFILE_TYPE_HEADER)%',
            'ide' => null,
            'default_locale' => 'en',
            'enabled_locales' => [],
            'set_locale_from_accept_language' => false,
            'set_content_language_from_locale' => false,
            'secret' => 's3cr3t',
            'trusted_hosts' => ['%env(default::SYMFONY_TRUSTED_HOSTS)%'],
            'trusted_proxies' => ['%env(default::SYMFONY_TRUSTED_PROXIES)%'],
            'trusted_headers' => ['%env(default::SYMFONY_TRUSTED_HEADERS)%'],
            'csrf_protection' => [
                'enabled' => null,
                'cookie_name' => 'csrf-token',
                'check_header' => false,
                'stateless_token_ids' => [],
            ],
            'form' => [
                'enabled' => !class_exists(FullStack::class),
                'csrf_protection' => [
                    'enabled' => null, // defaults to csrf_protection.enabled
                    'field_name' => '_token',
                    'field_attr' => ['data-controller' => 'csrf-protection'],
                    'token_id' => null,
                ],
            ],
            'esi' => ['enabled' => false],
            'ssi' => ['enabled' => false],
            'fragments' => [
                'enabled' => false,
                'path' => '/_fragment',
                'hinclude_default_template' => null,
            ],
            'uri_signer' => [
                'secret' => [],
                'expiration' => null,
            ],
            'profiler' => [
                'enabled' => false,
                'only_exceptions' => false,
                'only_main_requests' => false,
                'excluded_paths' => [],
                'excluded_http_codes' => [],
                'dsn' => 'file:%kernel.cache_dir%/profiler',
                'collect' => true,
                'collect_parameter' => null,
                'collect_serializer_data' => true,
            ],
            'session' => [
                'enabled' => false,
                'storage_factory_id' => null,
                'cookie_httponly' => true,
                'cookie_samesite' => 'lax',
                'cookie_secure' => 'auto',
                'metadata_update_threshold' => 0,
                'isolate_attributes' => false,
                'signing_secret' => [],
            ],
            'request' => [
                'enabled' => false,
                'formats' => [],
                'serializer' => null,
            ],
            'response' => [
                'serializer' => null,
            ],
            'php_errors' => [
                'log' => true,
                'throw' => null,
            ],
            'disallow_search_engine_index' => null,
            'error_controller' => 'error_controller',
            'secrets' => [
                'enabled' => true,
                'vault_directory' => '%kernel.project_dir%/config/secrets/%kernel.runtime_environment%',
                'local_dotenv_file' => '%kernel.project_dir%/.env.%kernel.environment%.local',
                'decryption_env_var' => 'base64:default::SYMFONY_DECRYPTION_SECRET',
                'algorithm' => 'x25519',
            ],
            'http_cache' => [
                'enabled' => false,
                'debug' => '%kernel.debug%',
                'private_headers' => [],
                'skip_response_headers' => [],
            ],
            'exceptions' => [],
        ];
    }

    #[Group('legacy')]
    #[IgnoreDeprecations]
    public function testTerminateOnCacheHitDeprecation()
    {
        $this->expectUserDeprecationMessage('Since symfony/framework-bundle 8.1: Setting the "framework.http_cache.terminate_on_cache_hit" configuration option is deprecated. It will be removed in version 9.0.');

        $processor = new Processor();
        $processor->processConfiguration(new Configuration(), [[
            'http_cache' => ['terminate_on_cache_hit' => true],
        ]]);
    }

    #[Group('legacy')]
    #[IgnoreDeprecations]
    public function testDebugArgumentDeprecation()
    {
        $this->expectUserDeprecationMessage('Since symfony/framework-bundle 8.2: Passing "$debug" to "'.Configuration::class.'::__construct()" is deprecated, the argument will be removed in 9.0.');

        new Configuration(true);
    }

    #[Group('legacy')]
    #[IgnoreDeprecations]
    public function testIdeDeprecation()
    {
        $this->expectUserDeprecationMessage('Since symfony/framework-bundle 8.2: Setting the "framework.ide" configuration option is deprecated, use the "SYMFONY_IDE" env var instead.');

        $processor = new Processor();
        $processor->processConfiguration(new Configuration(), [[
            'ide' => 'phpstorm',
        ]]);
    }

    #[Group('legacy')]
    #[IgnoreDeprecations]
    public function testHincludeDefaultTemplateDeprecation()
    {
        $this->expectUserDeprecationMessage('Since symfony/framework-bundle 8.2: Setting the "framework.fragments.hinclude_default_template" configuration option is deprecated. It will be removed in version 9.0.');

        $processor = new Processor();
        $processor->processConfiguration(new Configuration(), [[
            'fragments' => ['hinclude_default_template' => 'default.html.twig'],
        ]]);
    }
}
