<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Cache\Tests\DependencyInjection;

use Opis\JsonSchema\Validator as JsonSchemaValidator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresMethod;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\CacheBundle;
use Symfony\Component\Config\Definition\Configuration;
use Symfony\Component\Config\Definition\Dumper\JsonSchemaDumper;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Config\Definition\Processor;
use Symfony\Component\Yaml\Schema\SchemaValidator;

class ConfigurationTest extends TestCase
{
    public function testDefaultConfig()
    {
        $this->assertSame([
            'prefix_seed' => '_%kernel.project_dir%.%kernel.container_class%',
            'app' => 'cache.adapter.filesystem',
            'system' => 'cache.adapter.system',
            'directory' => '%kernel.share_dir%/pools/app',
            'default_redis_provider' => 'redis://localhost',
            'default_valkey_provider' => 'valkey://localhost',
            'default_memcached_provider' => 'memcached://localhost',
            'default_doctrine_dbal_provider' => 'database_connection',
            'default_pdo_provider' => null,
            'default_mongodb_provider' => 'mongodb://localhost/app',
            'signing_secret' => [],
            'pools' => [],
        ], $this->process([]));
    }

    public function testSigningSecretAcceptsAStringOrAList()
    {
        $this->assertSame(['secret'], $this->process(['signing_secret' => 'secret'])['signing_secret']);
        $this->assertSame(['new', 'old'], $this->process(['signing_secret' => ['new', 'old']])['signing_secret']);
        $this->assertSame(['new', null], $this->process(['signing_secret' => ['new', null]])['signing_secret']);
    }

    public function testSigningSecretCannotBeEmpty()
    {
        $this->expectException(InvalidConfigurationException::class);

        $this->process(['signing_secret' => ['']]);
    }

    public function testAppAndDefaultProviderCannotBeCombined()
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('The "cache.app" and "cache.default_provider" options cannot be used together, the adapter is deduced from the DSN.');

        $this->process(['app' => 'cache.adapter.redis', 'default_provider' => 'redis://localhost']);
    }

    public function testAppAndDefaultProviderCannotBeCombinedAcrossFiles()
    {
        $this->expectException(InvalidConfigurationException::class);

        (new Processor())->processConfiguration($this->configuration(), [
            ['app' => 'cache.adapter.redis'],
            ['default_provider' => 'redis://localhost'],
        ]);
    }

    public function testAppSetToItsDefaultValueStillConflictsWithDefaultProvider()
    {
        $this->expectException(InvalidConfigurationException::class);

        $this->process(['app' => 'cache.adapter.filesystem', 'default_provider' => 'redis://localhost']);
    }

    public function testDefaultProviderAloneIsAllowed()
    {
        $this->assertSame('redis://localhost', $this->process(['default_provider' => 'redis://localhost'])['default_provider']);
    }

    public function testAppAloneIsAllowed()
    {
        $this->assertSame('cache.adapter.redis', $this->process(['app' => 'cache.adapter.redis'])['app']);
    }

    public function testAppAndSystemAreReservedPoolNames()
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('"cache.app" and "cache.system" are reserved names');

        $this->process(['pools' => ['cache.app' => ['adapters' => ['cache.adapter.array']]]]);
    }

    public function testPoolNamesWithDashesAreNotNormalized()
    {
        $config = $this->process(['pools' => ['cache.my-pool' => ['adapters' => ['cache.adapter.array']], 'my-other-pool' => null]]);

        $this->assertSame(['cache.my-pool', 'my-other-pool'], array_keys($config['pools']));
    }

    public function testAdapterProvidersWithDashesAreNotNormalized()
    {
        $config = $this->process(['pools' => ['cache.pool' => ['adapters' => ['app.my-provider' => 'cache.adapter.redis']]]]);

        $this->assertSame(['app.my-provider' => 'cache.adapter.redis'], $config['pools']['cache.pool']['adapters']);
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
        $adapters = static fn (array $adapters) => ['pools' => ['foo' => ['adapters' => $adapters]]];

        yield 'names' => [$adapters(['cache.adapter.array', 'cache.adapter.apcu']), true];
        yield 'name and provider' => [$adapters(['cache.adapter.array', ['name' => 'cache.adapter.redis', 'provider' => 'redis://localhost']]), true];
        yield 'unknown option of the pool' => [['pools' => ['foo' => ['adaptors' => []]]], false];
    }

    private function process(mixed $config): array
    {
        return (new Processor())->processConfiguration($this->configuration(), [$config]);
    }

    private function configuration(): Configuration
    {
        return new Configuration(new CacheBundle(), null, 'cache');
    }
}
