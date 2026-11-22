<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\DependencyInjection\Tests\Compiler;

use Opis\JsonSchema\Validator;
use PHPUnit\Framework\Attributes\RequiresMethod;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\Configurator\DefinitionConfigurator;
use Symfony\Component\DependencyInjection\Compiler\ExtensionConfigTrees;
use Symfony\Component\DependencyInjection\Compiler\JsonSchemaConfigDumpPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Kernel\AbstractBundle;
use Symfony\Component\Yaml\Schema\SchemaValidator;
use Symfony\Component\Yaml\Yaml;

class JsonSchemaConfigDumpPassTest extends TestCase
{
    private string $schemaFile;

    protected function setUp(): void
    {
        $this->schemaFile = tempnam(sys_get_temp_dir(), 'sf_json_schema_');
    }

    protected function tearDown(): void
    {
        @unlink($this->schemaFile);
    }

    #[RequiresMethod(Validator::class, 'validate')]
    #[RequiresMethod(SchemaValidator::class, 'validate')]
    public function testGeneratedSchemaValidatesOptionalExtensionsLikeRegisteredOnes()
    {
        (new JsonSchemaConfigDumpPass($this->schemaFile, new ExtensionConfigTrees([JsonSchemaTestBundle::class => ['all' => true], JsonSchemaDevBundle::class => ['dev' => true]])))->process(new ContainerBuilder());

        $config = Yaml::parse(<<<YAML
            json_schema_test@optional:
                enabled: true
            not_installed@optional:
                anything: goes
            when@dev:
                json_schema_test@optional:
                    enabled: true
                json_schema_dev@optional:
                    toolbar: true
                not_installed@optional:
                    anything: goes
            when@custom:
                json_schema_test@optional:
                    enabled: true
                not_installed@optional:
                    anything: goes
            YAML);

        $this->assertSame([], (new SchemaValidator())->validate($config, $this->schemaFile));

        foreach (['json_schema_test@optional: { unknown_key: true }', 'when@dev: { json_schema_dev@optional: { unknown_key: true } }', 'when@custom: { json_schema_test@optional: { unknown_key: true } }'] as $yaml) {
            $this->assertNotSame([], (new SchemaValidator())->validate(Yaml::parse($yaml), $this->schemaFile), $yaml);
        }
    }
}

class JsonSchemaTestBundle extends AbstractBundle
{
    protected string $extensionAlias = 'json_schema_test';

    public function configure(DefinitionConfigurator $definition): void
    {
        $definition->rootNode()
            ->children()
                ->booleanNode('enabled')->defaultFalse()->end()
            ->end();
    }
}

class JsonSchemaDevBundle extends AbstractBundle
{
    protected string $extensionAlias = 'json_schema_dev';

    public function configure(DefinitionConfigurator $definition): void
    {
        $definition->rootNode()
            ->children()
                ->booleanNode('toolbar')->defaultTrue()->end()
            ->end();
    }
}
