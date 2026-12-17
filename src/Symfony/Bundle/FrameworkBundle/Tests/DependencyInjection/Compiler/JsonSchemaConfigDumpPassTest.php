<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Bundle\FrameworkBundle\Tests\DependencyInjection\Compiler;

use Opis\JsonSchema\Validator;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RequiresMethod;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\SecurityBundle\SecurityBundle;
use Symfony\Component\AssetMapper\AssetMapperBundle;
use Symfony\Component\Cache\CacheBundle;
use Symfony\Component\Config\Definition\Builder\TreeBuilder;
use Symfony\Component\Config\Definition\ConfigurationInterface;
use Symfony\Component\Config\Definition\Dumper\JsonSchemaDumper;
use Symfony\Component\Config\Resource\FileResource;
use Symfony\Component\DependencyInjection\Compiler\ExtensionConfigTrees;
use Symfony\Component\DependencyInjection\Compiler\JsonSchemaConfigDumpPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Extension\Extension;
use Symfony\Component\DependencyInjection\Extension\ExtensionInterface;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpClient\HttpClientBundle;
use Symfony\Component\HttpKernel\Bundle\Bundle;
use Symfony\Component\Lock\LockBundle;
use Symfony\Component\Messenger\MessengerBundle;
use Symfony\Component\RateLimiter\RateLimiterBundle;
use Symfony\Component\Semaphore\SemaphoreBundle;
use Symfony\Component\Serializer\SerializerBundle;
use Symfony\Component\Workflow\WorkflowBundle;
use Symfony\Component\Yaml\Schema\SchemaValidator;
use Symfony\Component\Yaml\Yaml;

#[RequiresMethod(JsonSchemaDumper::class, 'dump')]
#[RequiresMethod(Yaml::class, 'parse')]
class JsonSchemaConfigDumpPassTest extends TestCase
{
    private string $readOnlyDir;
    private string $tempDir;

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir().'/sf_test_json_schema';
        mkdir($this->tempDir, 0o777, true);

        $this->readOnlyDir = $this->tempDir.'/readonly';
        mkdir($this->readOnlyDir, 0o444, true);

        if ('\\' === \DIRECTORY_SEPARATOR) {
            exec('attrib +r '.escapeshellarg($this->readOnlyDir));
        }
    }

    protected function tearDown(): void
    {
        // tearDown() still runs when setUp() did not complete, leaving the properties unset
        if (isset($this->tempDir) && is_dir($this->tempDir)) {
            if ('\\' === \DIRECTORY_SEPARATOR) {
                exec('attrib -r '.escapeshellarg($this->readOnlyDir));
            }

            $fs = new Filesystem();
            $fs->remove($this->tempDir);
        }
    }

    public function testProcessGeneratesSchemaFile()
    {
        $container = $this->createContainer();

        $pass = new JsonSchemaConfigDumpPass($this->tempDir.'/schema.json', new ExtensionConfigTrees([
            JsonSchemaTestBundle::class => ['all' => true],
        ]));
        $pass->process($container);

        $schemaFile = $this->tempDir.'/schema.json';
        $this->assertFileExists($schemaFile);

        $schema = json_decode(file_get_contents($schemaFile), true);
        $this->assertSame('https://json-schema.org/draft/2020-12/schema', $schema['$schema']);
        $this->assertSame('object', $schema['type']);
        $this->assertArrayHasKey('json_schema_test', $schema['$defs']['nodes']);
        $this->assertSame(['$ref' => '#/$defs/nodes/json_schema_test'], $schema['properties']['json_schema_test']);
        $this->assertSame(['$ref' => '#/$defs/types/variable'], $schema['$defs']['nodes']['json_schema_test']['properties']['dev']);
        $this->assertArrayNotHasKey('when@all', $schema['properties']);
        // patternProperties allows any when@<custom-env> with 'all' bundles
        $this->assertSame(['$ref' => '#/$defs/nodes/json_schema_test'], $schema['patternProperties']['^when@[a-zA-Z0-9]+$']['properties']['json_schema_test']);
        $this->assertEquals([new FileResource(realpath($this->tempDir).'/config.yaml'), new FileResource(realpath($this->tempDir).'/schema.json')], $container->getResources());
    }

    public function testProcessCreatesWhenEnvProperties()
    {
        $container = $this->createContainer();

        $pass = new JsonSchemaConfigDumpPass($this->tempDir.'/schema_env.json', new ExtensionConfigTrees([
            JsonSchemaTestBundle::class => ['dev' => true, 'test' => true],
        ]));
        $pass->process($container);

        $schema = json_decode(file_get_contents($this->tempDir.'/schema_env.json'), true);
        $this->assertArrayNotHasKey('json_schema_test', $schema['properties']);
        $this->assertArrayHasKey('when@dev', $schema['properties']);
        $this->assertArrayHasKey('json_schema_test', $schema['properties']['when@dev']['properties']);
        $this->assertSame(['$ref' => '#/$defs/nodes/json_schema_test'], $schema['properties']['when@dev']['properties']['json_schema_test']);
        $this->assertArrayHasKey('when@test', $schema['properties']);
    }

    public function testProcessMixedEnvs()
    {
        $container = $this->createContainer();

        $pass = new JsonSchemaConfigDumpPass($this->tempDir.'/schema_mixed.json', new ExtensionConfigTrees([
            JsonSchemaTestBundle::class => ['all' => true],
            JsonSchemaDevBundle::class => ['dev' => true],
        ]));
        $pass->process($container);

        $schema = json_decode(file_get_contents($this->tempDir.'/schema_mixed.json'), true);
        // 'all' bundle in root properties
        $this->assertSame(['$ref' => '#/$defs/nodes/json_schema_test'], $schema['properties']['json_schema_test']);
        // the alias node references the schema of the aliased extension
        $this->assertSame(['$ref' => '#/$defs/nodes/json_schema_dev'], $schema['$defs']['nodes']['json_schema_test']['properties']['dev']);
        // dev-only bundle not in root properties
        $this->assertArrayNotHasKey('json_schema_dev', $schema['properties']);
        // when@dev contains both the 'all' bundle and the dev-only bundle, with additionalProperties: false
        $this->assertArrayHasKey('when@dev', $schema['properties']);
        $this->assertArrayHasKey('json_schema_test', $schema['properties']['when@dev']['properties']);
        $this->assertArrayHasKey('json_schema_dev', $schema['properties']['when@dev']['properties']);
        $this->assertFalse($schema['properties']['when@dev']['additionalProperties']);
        // when@dev must not be nested inside another when@
        $this->assertArrayNotHasKey('when@dev', $schema['properties']['when@dev']['properties']);
    }

    public function testProcessWhenEnvNotNested()
    {
        $container = $this->createContainer();

        $pass = new JsonSchemaConfigDumpPass($this->tempDir.'/schema_nested.json', new ExtensionConfigTrees([
            JsonSchemaTestBundle::class => ['all' => true],
            JsonSchemaDevBundle::class => ['dev' => true, 'test' => true],
        ]));
        $pass->process($container);

        $schema = json_decode(file_get_contents($this->tempDir.'/schema_nested.json'), true);
        // when@test must not contain when@dev
        $this->assertArrayNotHasKey('when@dev', $schema['properties']['when@test']['properties']);
        $this->assertArrayNotHasKey('when@test', $schema['properties']['when@dev']['properties']);
    }

    #[RequiresMethod(Validator::class, 'validate')]
    #[RequiresMethod(SchemaValidator::class, 'validate')]
    public function testGeneratedSchemaKeepsTheListFormOfNormalizedKeyedMaps()
    {
        $schemaFile = $this->tempDir.'/framework_schema.json';
        $container = $this->createContainer();
        $container->setParameter('kernel.debug', true);

        (new JsonSchemaConfigDumpPass($schemaFile, new ExtensionConfigTrees([FrameworkBundle::class => ['all' => true], AssetMapperBundle::class => ['all' => true]])))->process($container);

        // The asset-mapper recipe configures "paths" as a list, which a
        // normalization closure turns into a map keyed by path.
        $config = Yaml::parse(<<<YAML
            framework:
                asset_mapper:
                    paths:
                        - assets/
            YAML);

        $this->assertSame([], (new SchemaValidator())->validate($config, $schemaFile));
    }

    #[RequiresMethod(Validator::class, 'validate')]
    #[RequiresMethod(SchemaValidator::class, 'validate')]
    public function testGeneratedSchemaRejectsTheListFormOfPlainKeyedMaps()
    {
        $schemaFile = $this->tempDir.'/framework_schema.json';
        $container = $this->createContainer();
        $container->setParameter('kernel.debug', true);

        (new JsonSchemaConfigDumpPass($schemaFile, new ExtensionConfigTrees([SerializerBundle::class => ['all' => true]])))->process($container);

        // A list here would configure a context entry named "0" instead of "enable_max_depth".
        $config = Yaml::parse(<<<YAML
            serializer:
                default_context:
                    - enable_max_depth
            YAML);

        $this->assertNotSame([], (new SchemaValidator())->validate($config, $schemaFile));
    }

    #[RequiresMethod(Validator::class, 'validate')]
    #[RequiresMethod(SchemaValidator::class, 'validate')]
    public function testGeneratedSchemaAcceptsTheConfigOfTheRecipes()
    {
        $schemaFile = $this->tempDir.'/recipes_schema.json';
        $container = $this->createContainer();
        $container->setParameter('kernel.debug', true);

        (new JsonSchemaConfigDumpPass($schemaFile, new ExtensionConfigTrees([FrameworkBundle::class => ['all' => true], CacheBundle::class => ['all' => true], MessengerBundle::class => ['all' => true]])))->process($container);

        $config = Yaml::parse(<<<YAML
            messenger:
                buses:
                    messenger.bus.default: []
            when@prod:
                cache:
                    pools:
                        doctrine.result_cache_pool:
                            adapter: cache.app
            YAML);

        $this->assertSame([], (new SchemaValidator())->validate($config, $schemaFile));
    }

    #[RequiresMethod(Validator::class, 'validate')]
    #[RequiresMethod(SchemaValidator::class, 'validate')]
    public function testGeneratedSchemaAcceptsWhatNormalizationOrAnotherFileCompletes()
    {
        $schemaFile = $this->tempDir.'/completed_schema.json';
        $container = $this->createContainer();

        (new JsonSchemaConfigDumpPass($schemaFile, new ExtensionConfigTrees([JsonSchemaShortcutBundle::class => ['all' => true]])))->process($container);

        $config = Yaml::parse(<<<YAML
            json_schema_shortcut:
                name: app
                dbal:
                    url: 'sqlite:///:memory:'
            when@test:
                json_schema_shortcut:
                    dbal:
                        url: 'sqlite:///:memory:'
            YAML);

        $this->assertSame([], (new SchemaValidator())->validate($config, $schemaFile));
    }

    #[RequiresMethod(Validator::class, 'validate')]
    #[RequiresMethod(SchemaValidator::class, 'validate')]
    public function testGeneratedSchemaAcceptsImportsParametersAndServicesInTheBlockOfAnEnvironment()
    {
        $schemaFile = $this->tempDir.'/when_schema.json';
        $container = $this->createContainer();

        (new JsonSchemaConfigDumpPass($schemaFile, new ExtensionConfigTrees([JsonSchemaTestBundle::class => ['all' => true], JsonSchemaDevBundle::class => ['dev' => true]])))->process($container);

        $config = Yaml::parse(<<<YAML
            when@dev:
                imports:
                    - { resource: services_dev.yaml }
                parameters:
                    app.debug: true
                services:
                    App\Debug\Collector: ~
                json_schema_dev:
                    toolbar: true
            YAML);

        $this->assertSame([], (new SchemaValidator())->validate($config, $schemaFile));

        $config = Yaml::parse(<<<YAML
            when@dev:
                unknown_extension: ~
            YAML);

        $this->assertNotSame([], (new SchemaValidator())->validate($config, $schemaFile));
    }

    #[RequiresMethod(Validator::class, 'validate')]
    #[RequiresMethod(SchemaValidator::class, 'validate')]
    public function testGeneratedSchemaAcceptsTheDocumentedPlacesAndTransitionsOfWorkflows()
    {
        $schemaFile = $this->tempDir.'/workflow_schema.json';
        $container = $this->createContainer();

        (new JsonSchemaConfigDumpPass($schemaFile, new ExtensionConfigTrees([WorkflowBundle::class => ['all' => true]])))->process($container);

        $config = Yaml::parse(<<<YAML
            workflow:
                workflows:
                    blog_publishing:
                        type: workflow
                        initial_marking: draft
                        places: [draft, reviewed, published]
                        transitions:
                            to_review:
                                from: draft
                                to: reviewed
                            publish:
                                from: [draft, reviewed]
                                to: published
                    pull_request:
                        places:
                            start: ~
                            review:
                                metadata:
                                    description: Human review
                        transitions:
                            - name: submit
                              from: start
                              to: [review, { place: start, weight: 2 }]
            YAML);

        $this->assertSame([], (new SchemaValidator())->validate($config, $schemaFile));
    }

    #[RequiresMethod(Validator::class, 'validate')]
    #[RequiresMethod(SchemaValidator::class, 'validate')]
    public function testGeneratedSchemaAcceptsTheDocumentedShapesOfRetriedHttpCodes()
    {
        $schemaFile = $this->tempDir.'/http_client_schema.json';
        $container = $this->createContainer();

        (new JsonSchemaConfigDumpPass($schemaFile, new ExtensionConfigTrees([HttpClientBundle::class => ['all' => true]])))->process($container);

        $validator = new SchemaValidator();

        foreach ($this->validRetriedHttpCodesConfigs() as $name => $yaml) {
            $this->assertSame([], $validator->validate(Yaml::parse($yaml), $schemaFile), $name);
        }

        foreach ($this->invalidRetriedHttpCodesConfigs() as $name => $yaml) {
            $this->assertNotSame([], $validator->validate(Yaml::parse($yaml), $schemaFile), $name);
        }
    }

    public static function validRetriedHttpCodesConfigs(): iterable
    {
        yield 'documented map' => <<<YAML
            http_client:
                default_options:
                    retry_failed:
                        http_codes:
                            0: [GET, HEAD]
                            429: true
                            500: [GET, HEAD]
            YAML;

        yield 'list of status codes' => <<<YAML
            http_client:
                default_options:
                    retry_failed:
                        http_codes: [429, 500]
            YAML;

        yield 'list of numeric strings' => <<<YAML
            http_client:
                default_options:
                    retry_failed:
                        http_codes: ['429', '500']
            YAML;

        yield 'scoped client map from the issue' => <<<YAML
            http_client:
                scoped_clients:
                    repro.client:
                        base_uri: 'https://example.com'
                        retry_failed:
                            http_codes:
                                429: [GET, HEAD]
            YAML;
    }

    public static function invalidRetriedHttpCodesConfigs(): iterable
    {
        yield 'status code mapped to another status code' => <<<YAML
            http_client:
                default_options:
                    retry_failed:
                        http_codes:
                            429: 500
            YAML;

        yield 'list of code/methods objects' => <<<YAML
            http_client:
                default_options:
                    retry_failed:
                        http_codes:
                            - { code: 429, methods: [GET] }
            YAML;

        yield 'typo on an explicit item' => <<<YAML
            http_client:
                default_options:
                    retry_failed:
                        http_codes:
                            - { code: 429, typo: GET }
            YAML;

        yield 'value key on an explicit item' => <<<YAML
            http_client:
                default_options:
                    retry_failed:
                        http_codes:
                            - { code: 429, value: 500 }
            YAML;

        yield 'list item missing the code key' => <<<YAML
            http_client:
                default_options:
                    retry_failed:
                        http_codes:
                            - { methods: [GET] }
            YAML;
    }

    #[RequiresMethod(Validator::class, 'validate')]
    #[RequiresMethod(SchemaValidator::class, 'validate')]
    public function testGeneratedSchemaAcceptsTheDocumentedShapesOfProfilerExcludedHttpCodes()
    {
        $schemaFile = $this->tempDir.'/profiler_excluded_http_codes_schema.json';
        $container = $this->createContainer();
        $container->setParameter('kernel.debug', true);

        (new JsonSchemaConfigDumpPass($schemaFile, new ExtensionConfigTrees([FrameworkBundle::class => ['all' => true]])))->process($container);

        $validator = new SchemaValidator();

        foreach ($this->validProfilerExcludedHttpCodesConfigs() as $name => $yaml) {
            $this->assertSame([], $validator->validate(Yaml::parse($yaml), $schemaFile), $name);
        }

        foreach ($this->invalidProfilerExcludedHttpCodesConfigs() as $name => $yaml) {
            $this->assertNotSame([], $validator->validate(Yaml::parse($yaml), $schemaFile), $name);
        }
    }

    public static function validProfilerExcludedHttpCodesConfigs(): iterable
    {
        yield 'documented map' => <<<YAML
            framework:
                profiler:
                    excluded_http_codes:
                        404: ~
                        400: ['^/foo', '^/bar']
                        403: false
                        405: true
                        401: '^/baz'
                        402: []
            YAML;

        yield 'bare status code' => <<<YAML
            framework:
                profiler:
                    excluded_http_codes: 404
            when@dev:
                framework:
                    profiler:
                        excluded_http_codes: '404'
            YAML;

        yield 'list of status codes' => <<<YAML
            framework:
                profiler:
                    excluded_http_codes: [404, 405]
            when@dev:
                framework:
                    profiler:
                        excluded_http_codes: ['404', '405']
            YAML;

        yield 'empty, null, and parameterized values' => <<<YAML
            framework:
                profiler:
                    excluded_http_codes: [404, '%extra_code%']
            when@dev:
                framework:
                    profiler:
                        excluded_http_codes:
                            404: '%env(PROFILER_EXCLUDED_PATTERN)%'
                            400: ['%my_pattern%']
            when@test:
                framework:
                    profiler:
                        excluded_http_codes: ~
            when@prod:
                framework:
                    profiler:
                        excluded_http_codes: []
            YAML;
    }

    public static function invalidProfilerExcludedHttpCodesConfigs(): iterable
    {
        yield 'status code mapped to another status code' => <<<YAML
            framework:
                profiler:
                    excluded_http_codes:
                        404: 500
            YAML;

        yield 'list of booleans' => <<<YAML
            framework:
                profiler:
                    excluded_http_codes: [true]
            YAML;

        yield 'list of pattern lists without status codes' => <<<YAML
            framework:
                profiler:
                    excluded_http_codes: [['^/foo']]
            YAML;

        yield 'list of objects' => <<<YAML
            framework:
                profiler:
                    excluded_http_codes:
                        - { code: 404 }
            YAML;

        yield 'status code mapped to a non-scalar pattern' => <<<YAML
            framework:
                profiler:
                    excluded_http_codes:
                        404: { pattern: ['^/foo'] }
            YAML;
    }

    #[RequiresMethod(Validator::class, 'validate')]
    #[RequiresMethod(SchemaValidator::class, 'validate')]
    public function testGeneratedSchemaAcceptsAListOfTheScalarsWrappedIntoAListByAcceptAndWrap()
    {
        $schemaFile = $this->tempDir.'/wrapped_scalars_schema.json';
        $container = $this->createContainer();

        (new JsonSchemaConfigDumpPass($schemaFile, new ExtensionConfigTrees([RateLimiterBundle::class => ['all' => true], SecurityBundle::class => ['all' => true]])))->process($container);

        $config = Yaml::parse(<<<YAML
            rate_limiter:
                limiters:
                    login:
                        policy: compound
                        limiters: [ip, user]
            security:
                firewalls:
                    main:
                        logout:
                            delete_cookies: [foo, bar]
            when@test:
                rate_limiter:
                    login:
                        policy: compound
                        limiters: [ip, user]
            YAML);

        $this->assertSame([], (new SchemaValidator())->validate($config, $schemaFile));
    }

    #[RequiresMethod(Validator::class, 'validate')]
    #[RequiresMethod(SchemaValidator::class, 'validate')]
    public function testGeneratedSchemaRejectsUnknownKeysInPlacesAndTransitionsGivenAsMaps()
    {
        $schemaFile = $this->tempDir.'/workflow_schema.json';
        $container = $this->createContainer();

        (new JsonSchemaConfigDumpPass($schemaFile, new ExtensionConfigTrees([WorkflowBundle::class => ['all' => true]])))->process($container);

        $config = Yaml::parse(<<<YAML
            workflow:
                workflows:
                    blog_publishing:
                        places:
                            draft:
                                unknown_key: { description: Draft }
            YAML);

        $this->assertNotSame([], (new SchemaValidator())->validate($config, $schemaFile));

        $config = Yaml::parse(<<<YAML
            workflow:
                workflows:
                    blog_publishing:
                        transitions:
                            publish:
                                form: draft
                                to: published
            YAML);

        $this->assertNotSame([], (new SchemaValidator())->validate($config, $schemaFile));
    }

    #[RequiresMethod(Validator::class, 'validate')]
    #[RequiresMethod(SchemaValidator::class, 'validate')]
    public function testGeneratedSchemaAcceptsTheCollectionOfASectionGivenDirectlyUnderItsRoot()
    {
        $schemaFile = $this->tempDir.'/shorthand_schema.json';
        $container = $this->createContainer();

        (new JsonSchemaConfigDumpPass($schemaFile, new ExtensionConfigTrees([RateLimiterBundle::class => ['all' => true], LockBundle::class => ['all' => true], SemaphoreBundle::class => ['all' => true], WorkflowBundle::class => ['all' => true]])))->process($container);

        $config = Yaml::parse(<<<YAML
            rate_limiter:
                builder:
                    cache_pool: cache.app
                mailer:
                    policy: sliding_window
                    limit: 60
                    interval: '1 minute'
            lock:
                service_id: doctrine.dbal.default_connection
                advisory: true
            semaphore:
                enabled: true
                invoice: 'redis://r2.docker'
            workflow:
                blog_publishing:
                    type: workflow
                    marking_store:
                        type: method
                        property: currentPlace
                    initial_marking: draft
            when@test:
                lock:
                    invoice: ['semaphore', 'redis://r2.docker']
                    report: semaphore
            YAML);

        $this->assertSame([], (new SchemaValidator())->validate($config, $schemaFile));
    }

    #[RequiresMethod(Validator::class, 'validate')]
    #[RequiresMethod(SchemaValidator::class, 'validate')]
    public function testGeneratedSchemaRejectsUnknownKeysNextToTheCollectionOfASection()
    {
        $schemaFile = $this->tempDir.'/shorthand_schema.json';
        $container = $this->createContainer();

        (new JsonSchemaConfigDumpPass($schemaFile, new ExtensionConfigTrees([RateLimiterBundle::class => ['all' => true], LockBundle::class => ['all' => true], WorkflowBundle::class => ['all' => true]])))->process($container);

        $config = Yaml::parse(<<<YAML
            rate_limiter:
                limiters:
                    mailer:
                        policy: no_limit
                unknown:
                    cache_pool: cache.app
            YAML);

        $this->assertNotSame([], (new SchemaValidator())->validate($config, $schemaFile));

        $config = Yaml::parse(<<<YAML
            lock:
                resources:
                    invoice: semaphore
                report: semaphore
            YAML);

        $this->assertNotSame([], (new SchemaValidator())->validate($config, $schemaFile));

        $config = Yaml::parse(<<<YAML
            workflow:
                workflows:
                    blog_publishing:
                        initial_marking: draft
                unknown:
                    initial_marking: draft
            YAML);

        $this->assertNotSame([], (new SchemaValidator())->validate($config, $schemaFile));
    }

    #[Group('not-root')]
    public function testProcessIgnoresFileWriteErrors()
    {
        $container = $this->createContainer();

        $pass = new JsonSchemaConfigDumpPass($this->readOnlyDir.'/schema.json', new ExtensionConfigTrees([
            JsonSchemaTestBundle::class => ['all' => true],
        ]));
        $pass->process($container);

        $this->assertFileDoesNotExist($this->readOnlyDir.'/schema.json');
        $this->assertEquals([new FileResource(realpath($this->tempDir).'/config.yaml')], $container->getResources());
    }

    private function createContainer(): ContainerBuilder
    {
        touch($this->tempDir.'/config.yaml');
        $container = new ContainerBuilder();
        $container->addResource(new FileResource($this->tempDir.'/config.yaml'));

        return $container;
    }
}

class JsonSchemaTestBundle extends Bundle
{
    public function getContainerExtension(): ?ExtensionInterface
    {
        return new JsonSchemaTestExtension();
    }
}

class JsonSchemaTestExtension extends Extension
{
    public function load(array $configs, ContainerBuilder $container): void
    {
    }

    public function getAlias(): string
    {
        return 'json_schema_test';
    }

    public function getConfiguration(array $config, ContainerBuilder $container): ConfigurationInterface
    {
        return new JsonSchemaTestConfiguration();
    }
}

class JsonSchemaTestConfiguration implements ConfigurationInterface
{
    public function getConfigTreeBuilder(): TreeBuilder
    {
        $treeBuilder = new TreeBuilder('json_schema_test');
        $treeBuilder->getRootNode()
            ->children()
                ->scalarNode('name')->end()
                ->booleanNode('enabled')->defaultFalse()->end()
                ->variableNode('dev')->aliasOf('json_schema_dev')->end()
            ->end();

        return $treeBuilder;
    }
}

class JsonSchemaDevBundle extends Bundle
{
    public function getContainerExtension(): ?ExtensionInterface
    {
        return new JsonSchemaDevExtension();
    }
}

class JsonSchemaDevExtension extends Extension
{
    public function load(array $configs, ContainerBuilder $container): void
    {
    }

    public function getAlias(): string
    {
        return 'json_schema_dev';
    }

    public function getConfiguration(array $config, ContainerBuilder $container): ConfigurationInterface
    {
        return new JsonSchemaDevConfiguration();
    }
}

class JsonSchemaDevConfiguration implements ConfigurationInterface
{
    public function getConfigTreeBuilder(): TreeBuilder
    {
        $treeBuilder = new TreeBuilder('json_schema_dev');
        $treeBuilder->getRootNode()
            ->children()
                ->booleanNode('toolbar')->defaultTrue()->end()
            ->end();

        return $treeBuilder;
    }
}

class JsonSchemaShortcutBundle extends Bundle
{
    public function getContainerExtension(): ?ExtensionInterface
    {
        return new JsonSchemaShortcutExtension();
    }
}

class JsonSchemaShortcutExtension extends Extension
{
    public function load(array $configs, ContainerBuilder $container): void
    {
    }

    public function getAlias(): string
    {
        return 'json_schema_shortcut';
    }

    public function getConfiguration(array $config, ContainerBuilder $container): ConfigurationInterface
    {
        return new JsonSchemaShortcutConfiguration();
    }
}

class JsonSchemaShortcutConfiguration implements ConfigurationInterface
{
    public function getConfigTreeBuilder(): TreeBuilder
    {
        $treeBuilder = new TreeBuilder('json_schema_shortcut');
        $treeBuilder->getRootNode()
            ->children()
                ->scalarNode('name')->isRequired()->end()
                ->arrayNode('dbal')
                    ->beforeNormalization()
                        ->ifTrue(static fn ($v): bool => \is_array($v) && !isset($v['connections']))
                        ->then(static fn ($v): array => ['connections' => ['default' => $v]])
                    ->end()
                    ->children()
                        ->arrayNode('connections')
                            ->useAttributeAsKey('name')
                            ->arrayPrototype()
                                ->children()
                                    ->scalarNode('url')->end()
                                ->end()
                            ->end()
                        ->end()
                    ->end()
                ->end()
            ->end();

        return $treeBuilder;
    }
}
