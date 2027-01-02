<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Messenger\Tests\DependencyInjection;

use Opis\JsonSchema\Validator as JsonSchemaValidator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresMethod;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\Configuration;
use Symfony\Component\Config\Definition\Dumper\JsonSchemaDumper;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Config\Definition\Processor;
use Symfony\Component\Messenger\MessengerBundle;
use Symfony\Component\Yaml\Schema\SchemaValidator;

class ConfigurationTest extends TestCase
{
    public function testDefaultConfig()
    {
        $this->assertSame([
            'enabled' => true,
            'routing' => [],
            'serializer' => [
                'default_serializer' => 'messenger.transport.native_php_serializer',
                'signing_secret' => [],
                'symfony_serializer' => [
                    'service' => null,
                    'format' => 'json',
                    'context' => [],
                ],
            ],
            'transports' => [],
            'failure_transport' => null,
            'history' => [
                'enabled' => false,
                'connection' => null,
                'table_name' => 'messenger_history',
                'retention' => 2592000,
                'max_size' => 65536,
            ],
            'stop_worker_on_signals' => [],
            'reject_redelivered_messages' => true,
            'deduplication' => ['lock_factory' => null],
            'identity_stamps' => false,
            'on_behalf_of_stamp' => false,
            'default_bus' => null,
            'buses' => ['messenger.bus.default' => ['default_middleware' => ['enabled' => true, 'allow_no_handlers' => false, 'allow_no_senders' => true], 'middleware' => [], 'messages' => [], 'unwrap_exceptions' => false]],
        ], $this->process([]));
    }

    public function testItShowANiceMessageIfTwoBusesAreConfiguredButNoDefaultBus()
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('You must specify the "default_bus" if you define more than one bus.');

        $this->process([
            'default_bus' => null,
            'buses' => [
                'first_bus' => [],
                'second_bus' => [],
            ],
        ]);
    }

    public function testItErrorsWhenDefaultBusDoesNotExist()
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('The specified default bus "foo" is not configured. Available buses are "bar", "baz".');

        $this->process([
            'default_bus' => 'foo',
            'buses' => [
                'bar' => null,
                'baz' => null,
            ],
        ]);
    }

    public function testClaimCheckConfiguration()
    {
        $config = $this->process([
            'transports' => [
                'async' => [
                    'dsn' => 'in-memory:///',
                    'claim_check' => [
                        'cache_pool' => 'app.claim_check_pool',
                        'max_size' => 200000,
                    ],
                ],
            ],
        ]);

        $this->assertSame([
            'cache_pool' => 'app.claim_check_pool',
            'max_size' => 200000,
        ], $config['transports']['async']['claim_check']);
    }

    public function testSignConfiguration()
    {
        $config = $this->process([
            'transports' => [
                'async' => [
                    'dsn' => 'in-memory:///',
                    'sign' => true,
                ],
                'sync' => 'sync://',
            ],
        ]);

        $this->assertTrue($config['transports']['async']['sign']);
        $this->assertFalse($config['transports']['sync']['sign']);
    }

    public function testOutboxConfiguration()
    {
        $config = $this->process([
            'transports' => [
                'orders' => [
                    'dsn' => 'amqp://localhost/%2f/orders',
                    'outbox' => 'outbox',
                ],
                'outbox' => 'doctrine://default?queue_name=outbox',
            ],
        ]);

        $this->assertSame('outbox', $config['transports']['orders']['outbox']);
        $this->assertNull($config['transports']['outbox']['outbox']);
    }

    public function testBusMiddlewareDontMerge()
    {
        $config = new Processor()->processConfiguration($this->configuration(), [
            [
                'default_bus' => 'existing_bus',
                'buses' => [
                    'existing_bus' => [
                        'middleware' => 'existing_bus.middleware',
                    ],
                    'common_bus' => [
                        'default_middleware' => false,
                        'middleware' => 'common_bus.old_middleware',
                    ],
                ],
            ],
            [
                'buses' => [
                    'common_bus' => [
                        'middleware' => 'common_bus.new_middleware',
                    ],
                    'new_bus' => [
                        'middleware' => 'new_bus.middleware',
                    ],
                ],
            ],
        ]);

        $this->assertEquals(
            [
                'existing_bus' => [
                    'default_middleware' => ['enabled' => true, 'allow_no_handlers' => false, 'allow_no_senders' => true],
                    'middleware' => [
                        ['id' => 'existing_bus.middleware', 'arguments' => []],
                    ],
                    'messages' => [],
                    'unwrap_exceptions' => false,
                ],
                'common_bus' => [
                    'default_middleware' => ['enabled' => false, 'allow_no_handlers' => false, 'allow_no_senders' => true],
                    'middleware' => [
                        ['id' => 'common_bus.new_middleware', 'arguments' => []],
                    ],
                    'messages' => [],
                    'unwrap_exceptions' => false,
                ],
                'new_bus' => [
                    'default_middleware' => ['enabled' => true, 'allow_no_handlers' => false, 'allow_no_senders' => true],
                    'middleware' => [
                        ['id' => 'new_bus.middleware', 'arguments' => []],
                    ],
                    'messages' => [],
                    'unwrap_exceptions' => false,
                ],
            ],
            $config['buses']
        );
    }

    public function testSigningSecretAcceptsASingleSecret()
    {
        $config = $this->process(['serializer' => ['signing_secret' => 's3cr3t']]);

        $this->assertSame(['s3cr3t'], $config['serializer']['signing_secret']);
    }

    public function testSigningSecretIsOverriddenAcrossFiles()
    {
        $config = new Processor()->processConfiguration($this->configuration(), [
            ['serializer' => ['signing_secret' => 'old']],
            ['serializer' => ['signing_secret' => ['new', 'old']]],
        ]);

        $this->assertSame(['new', 'old'], $config['serializer']['signing_secret']);
    }

    public function testMiddlewareIdsWithDashesAreNotNormalized()
    {
        $config = $this->process([
            'default_bus' => 'command_bus',
            'buses' => [
                'command_bus' => ['middleware' => ['app.my-middleware' => ['foo']]],
                'query_bus' => ['middleware' => [['app.my-middleware' => ['bar']]]],
            ],
        ]);

        $this->assertSame([['id' => 'app.my-middleware', 'arguments' => ['foo']]], $config['buses']['command_bus']['middleware']);
        $this->assertSame([['id' => 'app.my-middleware', 'arguments' => ['bar']]], $config['buses']['query_bus']['middleware']);
    }

    #[RequiresMethod(JsonSchemaValidator::class, 'validate')]
    #[RequiresMethod(SchemaValidator::class, 'validate')]
    #[DataProvider('provideConfigsForTheJsonSchema')]
    public function testTheJsonSchemaAcceptsTheDocumentedShapes(array $config, bool $valid)
    {
        $tree = $this->configuration()->getConfigTreeBuilder()->buildTree();
        $schemaFile = tempnam(sys_get_temp_dir(), 'sf_schema_');

        try {
            file_put_contents($schemaFile, json_encode(new JsonSchemaDumper()->dump($tree)));
            $errors = new SchemaValidator()->validate($config, $schemaFile);
        } finally {
            unlink($schemaFile);
        }

        $this->assertSame($valid, [] === $errors, json_encode($errors));
    }

    public static function provideConfigsForTheJsonSchema(): iterable
    {
        $middleware = static fn (array $middleware) => ['buses' => ['command_bus' => ['middleware' => $middleware]]];

        yield 'id' => [$middleware(['doctrine_transaction']), true];
        yield 'id and arguments' => [$middleware([['id' => 'doctrine_transaction', 'arguments' => ['custom']]]), true];
        yield 'map of id and arguments' => [$middleware([['doctrine_transaction' => ['custom']]]), true];
        yield 'unknown option of the bus' => [['buses' => ['command_bus' => ['middlewares' => []]]], false];
    }

    private function process(mixed $config): array
    {
        return new Processor()->processConfiguration($this->configuration(), [$config]);
    }

    private function configuration(): Configuration
    {
        return new Configuration(new MessengerBundle(), null, 'messenger');
    }
}
