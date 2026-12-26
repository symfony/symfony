<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Validator\Tests;

use Opis\JsonSchema\Validator as JsonSchemaValidator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\IgnoreDeprecations;
use PHPUnit\Framework\Attributes\RequiresMethod;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Config\Definition\Dumper\JsonSchemaDumper;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Config\Resource\FileResource;
use Symfony\Component\DependencyInjection\Argument\ServiceLocatorArgument;
use Symfony\Component\DependencyInjection\Argument\TaggedIteratorArgument;
use Symfony\Component\DependencyInjection\Compiler\MergeExtensionConfigurationPass;
use Symfony\Component\DependencyInjection\Compiler\RemoveMissingDependenciesPass as ContainerRemoveMissingDependenciesPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Extension\Extension;
use Symfony\Component\DependencyInjection\Parameter;
use Symfony\Component\DependencyInjection\ParameterBag\EnvPlaceholderParameterBag;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\PropertyInfo\PropertyInfoExtractor;
use Symfony\Component\Validator\Constraints\Email;
use Symfony\Component\Validator\Constraints\GreaterThan;
use Symfony\Component\Validator\Constraints\LessThan;
use Symfony\Component\Validator\Constraints\PasswordStrength;
use Symfony\Component\Validator\Constraints\PasswordStrengthValidator;
use Symfony\Component\Validator\Constraints\Range;
use Symfony\Component\Validator\DependencyInjection\RemoveMissingDependenciesPass;
use Symfony\Component\Validator\Tests\Fixtures\NestedAttribute\Entity;
use Symfony\Component\Validator\ValidationBundle;
use Symfony\Component\Validator\Validator\ValidatorInterface;
use Symfony\Component\Yaml\Schema\SchemaValidator;

class ValidationBundleTest extends TestCase
{
    public function testValidationEnabledByDefault()
    {
        // the bundle is registered on its own now, so the validator is on unless it is turned off
        $this->assertTrue($this->load([])->has('validator'));
    }

    public function testValidationDisabled()
    {
        $container = $this->load(['enabled' => false]);

        $this->assertFalse($container->has('validator'));
        $this->assertFalse($container->has('cache.validator'));
    }

    public function testValidatorBuilderCalls()
    {
        $calls = $this->load([])->getDefinition('validator.builder')->getMethodCalls();

        $this->assertSame('setConstraintValidatorFactory', $calls[0][0]);
        $this->assertEquals([new Reference('validator.validator_factory')], $calls[0][1]);
        $this->assertSame('setGroupProviderLocator', $calls[1][0]);
        $this->assertInstanceOf(ServiceLocatorArgument::class, $calls[1][1][0]);
        $this->assertSame('setTranslator', $calls[2][0]);
        $this->assertEquals([new Reference('translator', ContainerBuilder::IGNORE_ON_INVALID_REFERENCE)], $calls[2][1]);
        $this->assertSame('setTranslationDomain', $calls[3][0]);
        $this->assertSame(['%validator.translation_domain%'], $calls[3][1]);
        $this->assertSame('enableAttributeMapping', $calls[4][0]);
        $this->assertSame('addMethodMapping', $calls[5][0]);
        $this->assertSame(['loadValidatorMetadata'], $calls[5][1]);
        $this->assertSame('setMappingCache', $calls[6][0]);
        $this->assertEquals([new Reference('validator.mapping.cache.adapter')], $calls[6][1]);
        $this->assertSame('setSharedMetadataKey', $calls[7][0]);
        $this->assertEquals([new Parameter('container.build_id')], $calls[7][1]);
        $this->assertCount(8, $calls);
    }

    public function testAttributeMappingCanBeDisabled()
    {
        $methods = $this->methodCalls(['enable_attributes' => false]);

        $this->assertNotContains('enableAttributeMapping', $methods);
    }

    public function testMultipleStaticMethods()
    {
        $calls = $this->load(['static_method' => ['loadFoo', 'loadBar']])->getDefinition('validator.builder')->getMethodCalls();
        $calls = array_values(array_filter($calls, static fn ($call) => 'addMethodMapping' === $call[0]));

        $this->assertSame([['loadFoo'], ['loadBar']], array_column($calls, 1));
    }

    public function testNoStaticMethod()
    {
        $this->assertNotContains('addMethodMapping', $this->methodCalls(['static_method' => false]));
    }

    public function testTheMappingCacheIsOnlyUsedOutsideDebugMode()
    {
        $this->assertContains('setMappingCache', $this->methodCalls([]));
        $this->assertNotContains('setMappingCache', $this->methodCalls([], debug: true));
    }

    public function testValidatorCacheWarmerCollectsClassProviders()
    {
        $warmer = $this->load([])->getDefinition('validator.mapping.cache_warmer');

        $this->assertInstanceOf(TaggedIteratorArgument::class, $warmer->getArgument(2));
        $this->assertSame('validator.warmup_class_provider', $warmer->getArgument(2)->getTag());
        $this->assertSame([['priority' => 25]], $warmer->getTag('kernel.cache_warmer'));
    }

    public function testTheMetadataIsOnlySharedOutsideDebugMode()
    {
        $this->assertContains('setSharedMetadataKey', $this->methodCalls([]));
        $this->assertNotContains('setSharedMetadataKey', $this->methodCalls([], debug: true));
    }

    public function testTranslationCanBeDisabled()
    {
        $this->assertNotContains('disableTranslation', $this->methodCalls([]));
        $this->assertContains('disableTranslation', $this->methodCalls(['disable_translation' => true]));
    }

    public function testPropertyMetadataExistenceCheck()
    {
        $this->assertNotContains('enablePropertyMetadataExistenceCheck', $this->methodCalls([]));
        $this->assertContains('enablePropertyMetadataExistenceCheck', $this->methodCalls(['property_metadata_existence_check' => true]));
    }

    #[DataProvider('provideEmailValidationModes')]
    public function testEmailValidationModeIsPassedToEmailValidator(string $mode)
    {
        $container = $this->load(['email_validation_mode' => $mode]);

        $this->assertSame($mode, $container->getDefinition('validator.email')->getArgument(0));
    }

    public static function provideEmailValidationModes(): iterable
    {
        foreach (Email::VALIDATION_MODES as $mode) {
            yield [$mode];
        }
    }

    public function testTranslationDomain()
    {
        $container = $this->load(['translation_domain' => 'messages']);

        $this->assertSame('messages', $container->getParameter('validator.translation_domain'));
    }

    public function testNotCompromisedPassword()
    {
        $definition = $this->load(['not_compromised_password' => ['enabled' => false, 'endpoint' => 'https://example.com']])->getDefinition('validator.not_compromised_password');

        $this->assertFalse($definition->getArgument(2));
        $this->assertSame('https://example.com', $definition->getArgument(3));
    }

    public function testNotCompromisedPasswordIsDisabledWhenFrameworkTestIsEnabled()
    {
        $this->assertTrue($this->load([])->getDefinition('validator.not_compromised_password')->getArgument(2));
        $this->assertTrue($this->load([], framework: ['test' => false])->getDefinition('validator.not_compromised_password')->getArgument(2));
        $this->assertFalse($this->load([], framework: ['test' => true])->getDefinition('validator.not_compromised_password')->getArgument(2));
        $this->assertFalse($this->load([], framework: ['test' => null])->getDefinition('validator.not_compromised_password')->getArgument(2));
        $this->assertFalse($this->load(['not_compromised_password' => ['endpoint' => 'https://example.com']], framework: ['test' => true])->getDefinition('validator.not_compromised_password')->getArgument(2));
        $this->assertTrue($this->load([], framework: ['test' => '%env(bool:UNDEFINED_FRAMEWORK_TEST)%'])->getDefinition('validator.not_compromised_password')->getArgument(2));
    }

    #[TestWith(['true', false])]
    #[TestWith(['false', true])]
    public function testFrameworkTestSetByAnEnvVarDrivesNotCompromisedPassword(string $env, bool $enabled)
    {
        $_ENV['FRAMEWORK_TEST'] = $env;

        try {
            $container = $this->load([], framework: ['test' => '%env(bool:FRAMEWORK_TEST)%']);
        } finally {
            unset($_ENV['FRAMEWORK_TEST']);
        }

        $this->assertSame($enabled, $container->getDefinition('validator.not_compromised_password')->getArgument(2));
    }

    #[DataProvider('provideExplicitNotCompromisedPasswordConfigs')]
    public function testExplicitNotCompromisedPasswordConfigWinsOverFrameworkTest(array $config, bool $enabled)
    {
        $this->assertSame($enabled, $this->load($config, framework: ['test' => true])->getDefinition('validator.not_compromised_password')->getArgument(2));
        $this->assertSame($enabled, $this->load($config, framework: ['test' => false])->getDefinition('validator.not_compromised_password')->getArgument(2));
    }

    public static function provideExplicitNotCompromisedPasswordConfigs(): iterable
    {
        yield 'true' => [['not_compromised_password' => true], true];
        yield 'null' => [['not_compromised_password' => null], true];
        yield 'enabled' => [['not_compromised_password' => ['enabled' => true]], true];
        yield 'false' => [['not_compromised_password' => false], false];
        yield 'disabled' => [['not_compromised_password' => ['enabled' => false, 'endpoint' => 'https://example.com']], false];
    }

    #[TestWith(['alphabet'])]
    #[TestWith(['patterns'])]
    public function testPasswordStrengthAlgorithm(string $algorithm)
    {
        $definition = $this->load(['password_strength' => ['algorithm' => $algorithm]])->getDefinition('validator.password_strength');

        $this->assertSame(PasswordStrengthValidator::class, $definition->getClass());
        $this->assertSame([null, $algorithm], $definition->getArguments());
        $this->assertTrue($definition->hasTag('validator.constraint_validator'));
    }

    #[TestWith([[]])]
    #[TestWith([['password_strength' => []]])]
    #[TestWith([['password_strength' => ['algorithm' => null]]])]
    public function testThePasswordStrengthValidatorIsOnlyRegisteredWhenAnAlgorithmIsChosen(array $config)
    {
        $this->assertFalse($this->load($config)->hasDefinition('validator.password_strength'));
    }

    public function testAnUnknownPasswordStrengthAlgorithmIsRejected()
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('The value "zxcvbn" is not allowed for path "validation.password_strength.algorithm".');

        $this->load(['password_strength' => ['algorithm' => 'zxcvbn']]);
    }

    public function testThePasswordStrengthAlgorithmCanBeSetByAnEnvVar()
    {
        $_ENV['PASSWORD_STRENGTH_ALGORITHM'] = 'patterns';

        try {
            $container = $this->load(['password_strength' => ['algorithm' => '%env(PASSWORD_STRENGTH_ALGORITHM)%']]);
        } finally {
            unset($_ENV['PASSWORD_STRENGTH_ALGORITHM']);
        }

        $this->assertSame('patterns', $container->getDefinition('validator.password_strength')->getArgument(1));
    }

    public function testTheChosenPasswordStrengthAlgorithmIsUsedByTheValidator()
    {
        $container = $this->load(['password_strength' => ['algorithm' => 'patterns']], false, false);
        $container->setAlias('validator.alias', 'validator')->setPublic(true);
        $container->compile();

        $violations = $container->get('validator.alias')->validate('Password1234567', new PasswordStrength());

        $this->assertCount(1, $violations);
        $this->assertSame(PasswordStrength::PREDICTABLE_PATTERN_ERROR, $violations->get(0)->getCode());
    }

    #[Group('legacy')]
    #[IgnoreDeprecations]
    public function testValidatingAPasswordWithoutAPasswordStrengthAlgorithmIsDeprecated()
    {
        $container = $this->load([], false, false);
        $container->setAlias('validator.alias', 'validator')->setPublic(true);
        $container->compile();

        $this->expectUserDeprecationMessage('Since symfony/validator 8.3: Validating a password without choosing its strength algorithm is deprecated, the default will change from "alphabet" to "patterns" in 9.0. Set the "validation.password_strength.algorithm" option or the "$algorithm" argument of "Symfony\Component\Validator\Constraints\PasswordStrengthValidator".');

        $violations = $container->get('validator.alias')->validate('Password1234567', new PasswordStrength());

        $this->assertCount(0, $violations);
    }

    #[RequiresMethod(JsonSchemaValidator::class, 'validate')]
    #[RequiresMethod(SchemaValidator::class, 'validate')]
    #[TestWith(['alphabet', true])]
    #[TestWith(['patterns', true])]
    #[TestWith([null, true])]
    #[TestWith(['zxcvbn', false])]
    public function testTheJsonSchemaDescribesThePasswordStrengthAlgorithm(?string $algorithm, bool $valid)
    {
        $tree = new ValidationBundle()->getContainerExtension()->getConfiguration([], new ContainerBuilder())->getConfigTreeBuilder()->buildTree();
        $schemaFile = tempnam(sys_get_temp_dir(), 'sf_validation_schema_');

        try {
            file_put_contents($schemaFile, json_encode(new JsonSchemaDumper()->dump($tree)));
            $errors = new SchemaValidator()->validate(['password_strength' => ['algorithm' => $algorithm]], $schemaFile);
        } finally {
            unlink($schemaFile);
        }

        $this->assertSame($valid, [] === $errors, json_encode($errors));
    }

    public function testAutoMapping()
    {
        $container = $this->load(['auto_mapping' => ['App\\' => ['foo', 'bar'], 'Symfony\\' => ['a', 'b'], 'Foo\\']]);

        $this->assertSame([
            'App\\' => ['services' => ['foo', 'bar']],
            'Symfony\\' => ['services' => ['a', 'b']],
            'Foo\\' => ['services' => []],
        ], $container->getParameter('validator.auto_mapping'));
        $this->assertTrue($container->hasDefinition('validator.property_info_loader'));
    }

    public function testAutoMappingAcceptsTheServicesKey()
    {
        $container = $this->load(['auto_mapping' => [
            'App\\Entity\\' => ['services' => []],
            'App\\Model\\' => ['services' => ['foo', 'bar']],
            'App\\Dto\\' => ['baz'],
            'Foo\\',
        ]]);

        $this->assertSame([
            'App\\Entity\\' => ['services' => []],
            'App\\Model\\' => ['services' => ['foo', 'bar']],
            'App\\Dto\\' => ['services' => ['baz']],
            'Foo\\' => ['services' => []],
        ], $container->getParameter('validator.auto_mapping'));
    }

    public function testAutoMappingAcceptsNullForANamespace()
    {
        $container = $this->load(['auto_mapping' => [
            'App\\Entity\\' => null,
            'Foo\\',
        ]]);

        $this->assertSame([
            'App\\Entity\\' => ['services' => []],
            'Foo\\' => ['services' => []],
        ], $container->getParameter('validator.auto_mapping'));
    }

    #[RequiresMethod(JsonSchemaValidator::class, 'validate')]
    #[RequiresMethod(SchemaValidator::class, 'validate')]
    #[DataProvider('provideAutoMappingConfigs')]
    public function testTheJsonSchemaDescribesTheShapesOfAutoMapping(mixed $autoMapping, bool $valid)
    {
        $tree = new ValidationBundle()->getContainerExtension()->getConfiguration([], new ContainerBuilder())->getConfigTreeBuilder()->buildTree();
        $schemaFile = tempnam(sys_get_temp_dir(), 'sf_validation_schema_');

        try {
            file_put_contents($schemaFile, json_encode(new JsonSchemaDumper()->dump($tree)));
            $errors = new SchemaValidator()->validate(['auto_mapping' => $autoMapping], $schemaFile);
        } finally {
            unlink($schemaFile);
        }

        $this->assertSame($valid, [] === $errors, json_encode($errors));
    }

    public static function provideAutoMappingConfigs(): iterable
    {
        yield 'documented example' => [['App\\Entity\\' => [], 'App\\WithSpecificLoaders\\' => ['validator.property_info_loader']], true];
        yield 'services key' => [['App\\Entity\\' => ['services' => []], 'App\\Model\\' => ['services' => ['foo', 'bar']]], true];
        yield 'unknown key next to services' => [['App\\Entity\\' => ['services' => ['foo'], 'unknown' => 'bar']], false];
        yield 'list of arrays' => [['App\\Entity\\' => [['service' => 'foo']]], false];
        yield 'scalar under a namespace' => [['App\\Entity\\' => 'validator.property_info_loader'], false];
        yield 'scalar' => ['App\\Entity\\', false];
    }

    public function testMappingPaths()
    {
        $dir = __DIR__.'/Fixtures/validation_mapping';
        $calls = $this->load(['mapping' => ['paths' => [$dir]]])->getDefinition('validator.builder')->getMethodCalls();

        $xmlMappings = array_column(array_filter($calls, static fn ($call) => 'addXmlMappings' === $call[0]), 1);
        $yamlMappings = array_column(array_filter($calls, static fn ($call) => 'addYamlMappings' === $call[0]), 1);

        // the finder reports the paths with the separator of the platform
        $this->assertSame([[[strtr($dir.'/validation.xml', '/', \DIRECTORY_SEPARATOR)]]], $xmlMappings);
        $this->assertSame([[[strtr($dir.'/validation.yml', '/', \DIRECTORY_SEPARATOR)]]], $yamlMappings);
    }

    public function testMappingFilesDeclareTheClassesTheyMap()
    {
        $file = __DIR__.'/Mapping/Loader/constraint-mapping.yml';
        $calls = $this->load(['mapping' => ['paths' => [$file]]])->getDefinition('validator.builder')->getMethodCalls();

        $mappedClasses = array_column(array_filter($calls, static fn ($call) => 'addMappedClasses' === $call[0]), 1)[0][0];

        $this->assertSame([$file], array_keys($mappedClasses));
        $this->assertArrayHasKey(Entity::class, $mappedClasses[$file]);
        $this->assertArrayNotHasKey(\stdClass::class, $mappedClasses[$file]);
    }

    public function testMappingFilesAreTracked()
    {
        $file = __DIR__.'/Mapping/Loader/constraint-mapping.yml';
        $container = $this->load(['mapping' => ['paths' => [$file]]]);

        $tracked = [];
        foreach ($container->getResources() as $resource) {
            if ($resource instanceof FileResource) {
                $tracked[] = strtr($resource->getResource(), '\\', '/');
            }
        }

        $this->assertContains(strtr($file, '\\', '/'), $tracked);
    }

    public function testMappingPathsContainingAPercentSign()
    {
        // two percent signs are required: "%2Fother%" is what the parameter bag reads as a reference
        $projectDir = str_replace('\\', '/', sys_get_temp_dir()).'/sf_validator_my%2Fother%2Fbranch_'.substr(md5(__METHOD__), 0, 8);
        @mkdir($projectDir.'/config/validator', 0o777, true);
        copy(__DIR__.'/Fixtures/validation_mapping/validation.xml', $projectDir.'/config/validator/validation.xml');

        try {
            $calls = $this->load([], projectDir: $projectDir)->getDefinition('validator.builder')->getMethodCalls();
            $xmlMappings = array_column(array_filter($calls, static fn ($call) => 'addXmlMappings' === $call[0]), 1);
            $files = array_map(static fn ($file) => str_replace(['%%', '\\'], ['%', '/'], $file), $xmlMappings[0][0]);

            // getRealPath() expands the 8.3 short names Windows uses in the temp path
            $this->assertContains(str_replace('\\', '/', realpath($projectDir.'/config/validator/validation.xml')), $files);
        } finally {
            @unlink($projectDir.'/config/validator/validation.xml');
            @rmdir($projectDir.'/config/validator');
            @rmdir($projectDir.'/config');
            @rmdir($projectDir);
        }
    }

    public function testAnUnsupportedMappingPathIsRejected()
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Could not open file or directory "/nowhere.yml".');

        $this->load(['mapping' => ['paths' => ['/nowhere.yml']]]);
    }

    public function testCachePoolsFollowTheCacheSystem()
    {
        $container = $this->load([]);
        $this->assertTrue($container->has('cache.validator'));
        $this->assertTrue($container->has('validator.mapping.cache.adapter'));

        $container = $this->load([], cache: false);
        $this->assertFalse($container->has('cache.validator'));
        $this->assertFalse($container->has('validator.mapping.cache.adapter'));
        $this->assertNotContains('setMappingCache', array_column($container->getDefinition('validator.builder')->getMethodCalls(), 0));
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testDataCollectorFollowsTheProfiler(bool $debug)
    {
        $container = $this->load([], debug: $debug, profiler: true);
        $this->assertTrue($container->hasDefinition('data_collector.validator'));
        $this->assertTrue($container->hasDefinition('debug.validator'));

        $container = $this->load([], debug: $debug);
        $this->assertFalse($container->hasDefinition('data_collector.validator'));
        $this->assertFalse($container->hasDefinition('debug.validator'));
    }

    public function testValidatorService()
    {
        $container = $this->load([], merge: false);
        $container->setAlias('validator.alias', 'validator')->setPublic(true);
        $container->compile();

        $this->assertInstanceOf(ValidatorInterface::class, $container->get('validator.alias'));
    }

    public function testComparisonAndRangeValidatorsUseTheClock()
    {
        $container = $this->load([], merge: false);
        $container->register('clock', MockClock::class)->setArguments(['2020-01-01 12:00:00']);
        $container->setAlias('validator.alias', 'validator')->setPublic(true);
        $container->compile();

        $validator = $container->get('validator.alias');
        $value = new \DateTimeImmutable('2020-02-01');

        $this->assertCount(0, $validator->validate($value, new Range(min: '+48 hours', max: '+1 year')));
        $this->assertCount(0, $validator->validate($value, new GreaterThan('+48 hours')));
        $this->assertCount(0, $validator->validate($value, new LessThan('+1 year')));
    }

    /**
     * @return list<string>
     */
    private function methodCalls(array $config, bool $debug = false): array
    {
        return array_column($this->load($config, $debug)->getDefinition('validator.builder')->getMethodCalls(), 0);
    }

    /**
     * @param array<string, mixed> $config
     */
    private function load(array $config, bool $debug = false, bool $merge = true, bool $cache = true, bool $profiler = false, ?string $projectDir = null, ?array $framework = null): ContainerBuilder
    {
        $container = new ContainerBuilder(new EnvPlaceholderParameterBag([
            'kernel.debug' => $debug,
            'kernel.build_dir' => sys_get_temp_dir(),
            'kernel.project_dir' => str_replace('%', '%%', $projectDir ?? __DIR__.'/Fixtures'),
            'kernel.charset' => 'UTF-8',
            'kernel.enabled_locales' => [],
            'kernel.bundles_metadata' => [],
            'kernel.container_class' => 'TestContainer',
            'container.build_id' => 'abc123',
        ]));

        // what the neighbouring bundles would have registered
        $container->register('property_info', PropertyInfoExtractor::class);

        if ($cache) {
            $container->register('cache.system', ArrayAdapter::class);
        }

        if ($profiler) {
            $container->register('profiler', \stdClass::class);
        }

        $bundle = new ValidationBundle();
        $bundle->build($container);
        $container->registerExtension($bundle->getContainerExtension());
        $container->loadFromExtension('validation', $config);

        if (null !== $framework) {
            $container->registerExtension(new class extends Extension {
                public function load(array $configs, ContainerBuilder $container): void
                {
                }

                public function getAlias(): string
                {
                    return 'framework';
                }
            });
            $container->loadFromExtension('framework', $framework);
        }

        if (!$merge) {
            // the caller compiles, which runs the passes build() registered
            $container->getCompilerPassConfig()->setRemovingPasses([]);

            return $container;
        }

        new MergeExtensionConfigurationPass()->process($container);
        new ContainerRemoveMissingDependenciesPass()->process($container);
        new RemoveMissingDependenciesPass()->process($container);

        return $container;
    }
}
