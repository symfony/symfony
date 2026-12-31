<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Serializer\Tests;

use Doctrine\Common\Collections\ArrayCollection;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Bridge\Doctrine\Serializer\Normalizer\CollectionDenormalizer;
use Symfony\Bridge\PhpUnit\ClassExistsMock;
use Symfony\Component\Config\Definition\Configuration;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Config\Definition\Processor;
use Symfony\Component\Config\Resource\FileResource;
use Symfony\Component\DependencyInjection\Argument\TaggedIteratorArgument;
use Symfony\Component\DependencyInjection\Compiler\DecoratorServicePass;
use Symfony\Component\DependencyInjection\Compiler\MergeExtensionConfigurationPass;
use Symfony\Component\DependencyInjection\Compiler\RemoveMissingDependenciesPass as ContainerRemoveMissingDependenciesPass;
use Symfony\Component\DependencyInjection\Compiler\ResolveBindingsPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Kernel\AbstractKernel;
use Symfony\Component\DependencyInjection\Kernel\KernelTrait;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\DependencyInjection\Parameter;
use Symfony\Component\DependencyInjection\ParameterBag\EnvPlaceholderParameterBag;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Serializer\DependencyInjection\RemoveMissingDependenciesPass;
use Symfony\Component\Serializer\DependencyInjection\SerializerPass;
use Symfony\Component\Serializer\Encoder\JsonDecode;
use Symfony\Component\Serializer\Mapping\ClassMetadata;
use Symfony\Component\Serializer\Mapping\Factory\SharedClassMetadataFactory;
use Symfony\Component\Serializer\Mapping\Loader\PhpFileLoader;
use Symfony\Component\Serializer\Mapping\Loader\YamlFileLoader;
use Symfony\Component\Serializer\Normalizer\BackedEnumNormalizer;
use Symfony\Component\Serializer\Normalizer\ConstraintViolationListNormalizer;
use Symfony\Component\Serializer\Normalizer\DataUriNormalizer;
use Symfony\Component\Serializer\Normalizer\DateIntervalNormalizer;
use Symfony\Component\Serializer\Normalizer\DateTimeNormalizer;
use Symfony\Component\Serializer\Normalizer\FormErrorNormalizer;
use Symfony\Component\Serializer\Normalizer\JsonSerializableNormalizer;
use Symfony\Component\Serializer\Normalizer\ObjectNormalizer;
use Symfony\Component\Serializer\Normalizer\TranslatableNormalizer;
use Symfony\Component\Serializer\SerializerBundle;
use Symfony\Component\Serializer\Tests\Fixtures\Attributes\ContextDummy;
use Symfony\Component\Serializer\Tests\Fixtures\Attributes\GroupDummy;

class SerializerBundleTest extends TestCase
{
    public function testSerializerDisabled()
    {
        $container = $this->load([]);
        // the bundle is registered on its own now, so the serializer is on unless it is turned off
        $this->assertTrue($container->has('serializer'));
    }

    public function testNamedSerializerNamesWithDashesAreNotNormalized()
    {
        $config = (new Processor())->processConfiguration(new Configuration(new SerializerBundle(), null, 'serializer'), [['named_serializers' => ['my-serializer' => []]]]);

        $this->assertSame(['my-serializer'], array_keys($config['named_serializers']));
    }

    public function testSerializerEnabled()
    {
        $container = $this->load(['enable_attributes' => true, 'name_converter' => 'serializer.name_converter.camel_case_to_snake_case', 'circular_reference_handler' => 'my.circular.reference.handler', 'max_depth_handler' => 'my.max.depth.handler', 'default_context' => ['enable_max_depth' => true], 'named_serializers' => ['api' => ['include_built_in_normalizers' => true, 'include_built_in_encoders' => true, 'default_context' => ['enable_max_depth' => false]]]]);
        $this->assertTrue($container->has('serializer'));

        $argument = $container->getDefinition('serializer.mapping.chain_loader')->getArgument(0);

        // discovery of per-bundle mapping files is covered by FrameworkExtensionTestCase::testSerializerMapping,
        // where the bundle metadata and the files it scans for live
        $this->assertCount(1, $argument);
        $this->assertEquals(new Reference('serializer.mapping.attribute_loader'), $argument[0]);
        $this->assertEquals(new Reference('serializer.name_converter.camel_case_to_snake_case'), $container->getDefinition('serializer.name_converter.metadata_aware')->getArgument(1));
        $this->assertEquals(new Reference('property_info', ContainerBuilder::IGNORE_ON_INVALID_REFERENCE), $container->getDefinition('serializer.normalizer.object')->getArgument(3));
    }

    public function testMappingPathsContainingAPercentSign()
    {
        // two percent signs are required: "%2Fother%" is what the parameter bag reads as a reference
        $projectDir = str_replace('\\', '/', sys_get_temp_dir()).'/sf_serializer_my%2Fother%2Fbranch_'.substr(md5(__METHOD__), 0, 8);
        @mkdir($projectDir.'/config/serializer', 0o777, true);
        copy(__DIR__.'/Fixtures/serialization.xml', $projectDir.'/config/serializer/serialization.xml');

        try {
            $loaders = $this->load([], projectDir: $projectDir)->getDefinition('serializer.mapping.chain_loader')->getArgument(0);
            $files = [];
            foreach ($loaders as $loader) {
                if ($loader instanceof Definition) {
                    $files[] = str_replace(['%%', '\\'], ['%', '/'], $loader->getArgument(0));
                }
            }

            // getRealPath() expands the 8.3 short names Windows uses in the temp path
            $this->assertContains(str_replace('\\', '/', realpath($projectDir.'/config/serializer/serialization.xml')), $files);
        } finally {
            @unlink($projectDir.'/config/serializer/serialization.xml');
            @rmdir($projectDir.'/config/serializer');
            @rmdir($projectDir.'/config');
            @rmdir($projectDir);
        }
    }

    public function testSerializerWithoutTranslator()
    {
        $container = $this->load(['enabled' => true], translator: false);
        $this->assertFalse($container->hasDefinition('serializer.normalizer.translatable'));
    }

    public function testSerializerDefaultParameters()
    {
        $container = $this->load(['enabled' => true]);
        $this->assertFalse($container->hasParameter('.serializer.name_converter'));
        $this->assertFalse($container->hasParameter('serializer.default_context'));
        $this->assertTrue($container->hasParameter('.serializer.named_serializers'));
        $this->assertSame([], $container->getParameter('.serializer.named_serializers'));
    }

    public function testSerializerParametersAreSet()
    {
        $container = $this->load(['enable_attributes' => true, 'name_converter' => 'serializer.name_converter.camel_case_to_snake_case', 'circular_reference_handler' => 'my.circular.reference.handler', 'max_depth_handler' => 'my.max.depth.handler', 'default_context' => ['enable_max_depth' => true], 'named_serializers' => ['api' => ['include_built_in_normalizers' => true, 'include_built_in_encoders' => true, 'default_context' => ['enable_max_depth' => false]]]]);
        $this->assertTrue($container->hasParameter('.serializer.name_converter'));
        $this->assertSame('serializer.name_converter.camel_case_to_snake_case', $container->getParameter('.serializer.name_converter'));
        $this->assertTrue($container->hasParameter('serializer.default_context'));
        $this->assertSame(['enable_max_depth' => true], $container->getParameter('serializer.default_context'));
        $this->assertTrue($container->hasParameter('.serializer.named_serializers'));
        $this->assertSame(['api' => ['include_built_in_normalizers' => true, 'include_built_in_encoders' => true, 'default_context' => ['enable_max_depth' => false]]], $container->getParameter('.serializer.named_serializers'));
    }

    public function testSerializerCacheActivated()
    {
        $container = $this->load(['enabled' => true]);

        $this->assertTrue($container->hasDefinition('serializer.mapping.cache_class_metadata_factory'));

        $cache = $container->getDefinition('serializer.mapping.cache_class_metadata_factory')->getArgument(1);
        $this->assertEquals(new Reference('serializer.mapping.cache.symfony'), $cache);
    }

    public function testSerializerCacheWarmerCollectsClassProviders()
    {
        $warmer = $this->load(['enabled' => true])->getDefinition('serializer.mapping.cache_warmer');

        $this->assertInstanceOf(TaggedIteratorArgument::class, $warmer->getArgument(2));
        $this->assertSame('serializer.warmup_class_provider', $warmer->getArgument(2)->getTag());
        $this->assertEquals(new Reference('cache.serializer', ContainerBuilder::IGNORE_ON_INVALID_REFERENCE), $warmer->getArgument(3));
        $this->assertSame([['priority' => 50]], $warmer->getTag('kernel.cache_warmer'));
    }

    public function testSerializerCacheUsedWithoutAttributesAndMappingFiles()
    {
        $container = $this->load(['enable_attributes' => false], true);
        $this->assertTrue($container->hasDefinition('serializer.mapping.cache_class_metadata_factory'));
    }

    public function testSerializerCacheUsedWithoutAttributesAndMappingFilesNoDebug()
    {
        $container = $this->load(['enable_attributes' => false], false);
        $this->assertTrue($container->hasDefinition('serializer.mapping.cache_class_metadata_factory'));
    }

    public function testSerializerCacheUsedWithMappingFilesOnly()
    {
        $container = $this->load(['enable_attributes' => false, 'mapping' => ['paths' => [__DIR__.'/Fixtures/serialization.yml']]], debug: true);

        $this->assertTrue($container->hasDefinition('serializer.mapping.cache_class_metadata_factory'));
    }

    public function testSerializerCacheUsesTheClearablePoolInDebug()
    {
        $container = $this->load(['enable_attributes' => false, 'mapping' => ['paths' => [__DIR__.'/Fixtures/serialization.yml']]], debug: true);

        $cache = $container->getDefinition('serializer.mapping.cache_class_metadata_factory')->getArgument(1);
        $this->assertEquals(new Reference('cache.serializer'), $cache);
    }

    public function testTheMetadataIsSharedByTheContainersOfTheSameBuildOutsideDebugMode()
    {
        $container = $this->load(['enabled' => true]);
        new DecoratorServicePass()->process($container);
        $definition = $container->findDefinition('serializer.mapping.class_metadata_factory');

        $this->assertSame(SharedClassMetadataFactory::class, $definition->getClass());
        $this->assertEquals(new Parameter('container.build_id'), $definition->getArgument(1));
        $this->assertFalse($this->load(['enabled' => true], debug: true)->hasDefinition('serializer.mapping.shared_class_metadata_factory'));
    }

    public function testTheSerializerSharesWhichNormalizersSupportWhichTypesOutsideDebugMode()
    {
        $this->assertEquals(new Parameter('container.build_id'), $this->load(['enabled' => true])->getDefinition('serializer')->getArgument('$sharedCacheKey'));
        $this->assertArrayNotHasKey('$sharedCacheKey', $this->load(['enabled' => true], debug: true)->getDefinition('serializer')->getArguments());
    }

    public function testSerializerMappingFilesAreTrackedWhenCacheIsUsed()
    {
        $container = $this->load(['enable_attributes' => false, 'mapping' => ['paths' => [__DIR__.'/Fixtures/serialization.yml']]], debug: true);

        $this->assertContains(strtr(__DIR__.'/Fixtures/serialization.yml', '\\', '/'), $this->trackedFiles($container));
    }

    public function testSerializerMappingFilesAreTrackedWhenCacheIsNotUsed()
    {
        $container = $this->load(['enable_attributes' => true, 'mapping' => ['paths' => [__DIR__.'/Fixtures/serialization.yml']]], debug: true);

        $this->assertContains(strtr(__DIR__.'/Fixtures/serialization.yml', '\\', '/'), $this->trackedFiles($container));
    }

    public function testMappingFilesDeclareTheClassesTheyMap()
    {
        $container = $this->load(['enable_attributes' => true, 'mapping' => ['paths' => [__DIR__.'/Fixtures/serialization.yml']]]);

        $loaders = $container->getDefinition('serializer.mapping.chain_loader')->getArgument(0);
        $mappedClasses = $container->getDefinition('serializer.mapping.chain_loader')->getArgument(1);

        $this->assertEquals(new Reference('serializer.mapping.attribute_loader'), $loaders[0]);
        $this->assertArrayNotHasKey(0, $mappedClasses, 'the attribute loader is used for every class');
        $this->assertSame(YamlFileLoader::class, $loaders[1]->getClass());
        $this->assertArrayHasKey(GroupDummy::class, $mappedClasses[1]);
        $this->assertArrayHasKey(ContextDummy::class, $mappedClasses[1]);
        $this->assertArrayNotHasKey(\stdClass::class, $mappedClasses[1]);
    }

    public function testExplicitPhpMappingPathIsRegistered()
    {
        $path = __DIR__.'/Fixtures/serialization.php';
        $container = $this->load(['enable_attributes' => true, 'mapping' => ['paths' => [$path]]]);

        $loaders = $container->getDefinition('serializer.mapping.chain_loader')->getArgument(0);
        $mappedClasses = $container->getDefinition('serializer.mapping.chain_loader')->getArgument(1);

        $this->assertSame(PhpFileLoader::class, $loaders[1]->getClass());
        $this->assertArrayHasKey(GroupDummy::class, $mappedClasses[1]);
        $this->assertContains(strtr($path, '\\', '/'), $this->trackedFiles($container));
    }

    public function testExplicitConfigSerializerPhpMappingPathIsRegistered()
    {
        $projectDir = str_replace('\\', '/', sys_get_temp_dir()).'/sf_serializer_php_mapping_'.substr(md5(__METHOD__), 0, 8);
        @mkdir($projectDir.'/config', 0o777, true);
        copy(__DIR__.'/Fixtures/serialization.php', $projectDir.'/config/serializer.php');

        try {
            $container = $this->load(['mapping' => ['paths' => [$projectDir.'/config/serializer.php']]], false, true, true, true, false, $projectDir);
            $loaders = $container->getDefinition('serializer.mapping.chain_loader')->getArgument(0);
            $mappedClasses = $container->getDefinition('serializer.mapping.chain_loader')->getArgument(1);

            $this->assertSame(PhpFileLoader::class, $loaders[1]->getClass());
            $this->assertArrayHasKey(GroupDummy::class, $mappedClasses[1]);
        } finally {
            @unlink($projectDir.'/config/serializer.php');
            @rmdir($projectDir.'/config');
            @rmdir($projectDir);
        }
    }

    public function testBundleSerializationPhpIsNotDiscoveredAutomatically()
    {
        $bundleDir = str_replace('\\', '/', sys_get_temp_dir()).'/sf_serializer_php_bundle_'.substr(md5(__METHOD__), 0, 8);
        @mkdir($bundleDir.'/config', 0o777, true);
        copy(__DIR__.'/Fixtures/serialization.php', $bundleDir.'/config/serialization.php');

        try {
            $loaders = $this->load([], false, true, true, true, false, null, ['TestBundle' => ['path' => $bundleDir]])->getDefinition('serializer.mapping.chain_loader')->getArgument(0);
            $this->assertCount(1, $loaders);
            $this->assertEquals(new Reference('serializer.mapping.attribute_loader'), $loaders[0]);
        } finally {
            @unlink($bundleDir.'/config/serialization.php');
            @rmdir($bundleDir.'/config');
            @rmdir($bundleDir);
        }
    }

    public function testConfigSerializerPhpIsNotDiscoveredAutomatically()
    {
        $projectDir = str_replace('\\', '/', sys_get_temp_dir()).'/sf_serializer_php_auto_'.substr(md5(__METHOD__), 0, 8);
        @mkdir($projectDir.'/config', 0o777, true);
        copy(__DIR__.'/Fixtures/serialization.php', $projectDir.'/config/serializer.php');

        try {
            $loaders = $this->load([], false, true, true, true, false, $projectDir)->getDefinition('serializer.mapping.chain_loader')->getArgument(0);
            $this->assertCount(1, $loaders);
            $this->assertEquals(new Reference('serializer.mapping.attribute_loader'), $loaders[0]);
        } finally {
            @unlink($projectDir.'/config/serializer.php');
            @rmdir($projectDir.'/config');
            @rmdir($projectDir);
        }
    }

    public function testPhpMappingFilesInSerializerDirectoryAreIgnored()
    {
        $projectDir = str_replace('\\', '/', sys_get_temp_dir()).'/sf_serializer_php_dir_'.substr(md5(__METHOD__), 0, 8);
        @mkdir($projectDir.'/config/serializer', 0o777, true);
        copy(__DIR__.'/Fixtures/serialization.yml', $projectDir.'/config/serializer/serialization.yml');
        copy(__DIR__.'/Fixtures/serialization.php', $projectDir.'/config/serializer/serialization.php');

        try {
            $loaders = $this->load([], false, true, true, true, false, $projectDir)->getDefinition('serializer.mapping.chain_loader')->getArgument(0);
            $files = [];
            foreach ($loaders as $loader) {
                if ($loader instanceof Definition) {
                    $files[] = str_replace('\\', '/', $loader->getArgument(0));
                    $this->assertSame(YamlFileLoader::class, $loader->getClass());
                }
            }

            $this->assertContains(str_replace('\\', '/', realpath($projectDir.'/config/serializer/serialization.yml')), $files);
            $this->assertNotContains(str_replace('\\', '/', realpath($projectDir.'/config/serializer/serialization.php')), $files);
        } finally {
            @unlink($projectDir.'/config/serializer/serialization.yml');
            @unlink($projectDir.'/config/serializer/serialization.php');
            @rmdir($projectDir.'/config/serializer');
            @rmdir($projectDir.'/config');
            @rmdir($projectDir);
        }
    }

    public function testPhpMappingFilesInExplicitMappingDirectoryAreIgnored()
    {
        $dir = str_replace('\\', '/', sys_get_temp_dir()).'/sf_serializer_php_explicit_dir_'.substr(md5(__METHOD__), 0, 8);
        @mkdir($dir, 0o777, true);
        copy(__DIR__.'/Fixtures/serialization.yml', $dir.'/serialization.yml');
        copy(__DIR__.'/Fixtures/serialization.php', $dir.'/serialization.php');

        try {
            $loaders = $this->load(['mapping' => ['paths' => [$dir]]])->getDefinition('serializer.mapping.chain_loader')->getArgument(0);
            $files = [];
            foreach ($loaders as $loader) {
                if ($loader instanceof Definition) {
                    $files[] = str_replace('\\', '/', $loader->getArgument(0));
                    $this->assertSame(YamlFileLoader::class, $loader->getClass());
                }
            }

            $this->assertContains(str_replace('\\', '/', realpath($dir.'/serialization.yml')), $files);
            $this->assertNotContains(str_replace('\\', '/', realpath($dir.'/serialization.php')), $files);
        } finally {
            @unlink($dir.'/serialization.yml');
            @unlink($dir.'/serialization.php');
            @rmdir($dir);
        }
    }

    public function testRelativePhpMappingPathLoadsTheRegisteredFileAfterTheWorkingDirectoryChanges()
    {
        $root = str_replace('\\', '/', sys_get_temp_dir()).'/sf_serializer_php_relative_'.substr(md5(__METHOD__), 0, 8);
        $projectDir = $root.'/project';
        $otherDir = $root.'/other';
        @mkdir($projectDir.'/config', 0o777, true);
        @mkdir($otherDir.'/config', 0o777, true);
        file_put_contents($projectDir.'/config/serializer.php', "<?php\n\nuse Symfony\\Component\\Serializer\\Tests\\Fixtures\\Attributes\\GroupDummy;\n\nreturn [\n    GroupDummy::class => [\n        'attributes' => [\n            'foo' => [\n                'groups' => ['project'],\n            ],\n        ],\n    ],\n];\n");
        file_put_contents($otherDir.'/config/serializer.php', "<?php\n\nuse Symfony\\Component\\Serializer\\Tests\\Fixtures\\Attributes\\GroupDummy;\n\nreturn [\n    GroupDummy::class => [\n        'attributes' => [\n            'foo' => [\n                'groups' => ['other'],\n            ],\n        ],\n    ],\n];\n");

        $cwd = getcwd();
        chdir($projectDir);

        try {
            $container = $this->load(['mapping' => ['paths' => ['config/serializer.php']]], false, true, true, true, false, $projectDir);
            $loaders = $container->getDefinition('serializer.mapping.chain_loader')->getArgument(0);
            $registeredPath = $container->getParameterBag()->resolveValue($loaders[1]->getArgument(0));

            chdir($otherDir);
            $loader = new PhpFileLoader($registeredPath);
            $metadata = new ClassMetadata(GroupDummy::class);
            $loader->loadClassMetadata($metadata);

            $this->assertSame(PhpFileLoader::class, $loaders[1]->getClass());
            $this->assertSame(['project'], $metadata->getAttributesMetadata()['foo']->getGroups());
        } finally {
            chdir($cwd);
            @unlink($projectDir.'/config/serializer.php');
            @unlink($otherDir.'/config/serializer.php');
            @rmdir($projectDir.'/config');
            @rmdir($otherDir.'/config');
            @rmdir($projectDir);
            @rmdir($otherDir);
            @rmdir($root);
        }
    }

    public function testUnsupportedMappingTypeStillFails()
    {
        $path = sys_get_temp_dir().'/sf_serializer_unsupported_'.substr(md5(__METHOD__), 0, 8).'.txt';
        file_put_contents($path, '');

        try {
            $this->expectException(\RuntimeException::class);
            $this->expectExceptionMessage('Unsupported mapping type');

            $this->load(['mapping' => ['paths' => [$path]]]);
        } finally {
            @unlink($path);
        }
    }

    /**
     * @return list<string>
     */
    private function trackedFiles(ContainerBuilder $container): array
    {
        $files = [];
        foreach ($container->getResources() as $resource) {
            if ($resource instanceof FileResource) {
                $files[] = strtr($resource->getResource(), '\\', '/');
            }
        }

        return $files;
    }

    public function testSerializerCacheNotActivatedWithAttributes()
    {
        $container = $this->load(['enable_attributes' => true], debug: true);
        $this->assertFalse($container->hasDefinition('serializer.mapping.cache_class_metadata_factory'));
    }

    public function testSerializerServiceIsRegisteredWhenEnabled()
    {
        $container = $this->load(['enabled' => true]);

        $this->assertTrue($container->hasDefinition('serializer'));
        $this->assertSame([['method' => 'shutdown', 'on_invalid' => 'ignore', 'on_shutdown' => 'only']], $container->getDefinition('serializer')->getTag('kernel.reset'));
    }

    public function testObjectNormalizersAreResetWithTheKernel()
    {
        $container = $this->load(['enabled' => true]);

        $this->assertSame([['method' => 'reset']], $container->getDefinition('serializer.normalizer.object')->getTag('kernel.reset'));
        $this->assertSame([['method' => 'reset']], $container->getDefinition('serializer.normalizer.property')->getTag('kernel.reset'));
    }

    public function testTheSerializersAreFreedWhenTheKernelShutsDown()
    {
        $kernel = new TestShutdownSerializerKernel(sys_get_temp_dir().'/sf_serializer_bundle_shutdown');

        try {
            $kernel->boot();
            $container = $kernel->getContainer();
            $serializers = [\WeakReference::create($container->get('test.serializer')), \WeakReference::create($container->get('test.serializer.api'))];

            $kernel->shutdown();

            foreach ($serializers as $serializer) {
                $this->assertNull($serializer->get());
            }
        } finally {
            new Filesystem()->remove($kernel->getProjectDir());
        }
    }

    public function testSerializerServiceIsNotRegisteredWhenDisabled()
    {
        $container = $this->load(['enabled' => false]);

        $this->assertFalse($container->hasDefinition('serializer'));
    }

    public function testDataUriNormalizerRegistered()
    {
        $container = $this->load(['enabled' => true]);

        $definition = $container->getDefinition('serializer.normalizer.data_uri');
        $tag = $definition->getTag('serializer.normalizer');

        $this->assertEquals(DataUriNormalizer::class, $definition->getClass());
        $this->assertEquals(-920, $tag[0]['priority']);
    }

    public function testDateIntervalNormalizerRegistered()
    {
        $container = $this->load(['enabled' => true]);

        $definition = $container->getDefinition('serializer.normalizer.dateinterval');
        $tag = $definition->getTag('serializer.normalizer');

        $this->assertEquals(DateIntervalNormalizer::class, $definition->getClass());
        $this->assertEquals(-915, $tag[0]['priority']);
    }

    public function testDateTimeNormalizerRegistered()
    {
        $container = $this->load(['enabled' => true]);

        $definition = $container->getDefinition('serializer.normalizer.datetime');
        $tag = $definition->getTag('serializer.normalizer');

        $this->assertEquals(DateTimeNormalizer::class, $definition->getClass());
        $this->assertEquals(-910, $tag[0]['priority']);
    }

    public function testFormErrorNormalizerRegistred()
    {
        $container = $this->load(['enabled' => true]);

        $definition = $container->getDefinition('serializer.normalizer.form_error');
        $tag = $definition->getTag('serializer.normalizer');

        $this->assertEquals(FormErrorNormalizer::class, $definition->getClass());
        $this->assertEquals(-915, $tag[0]['priority']);
    }

    public function testJsonSerializableNormalizerRegistered()
    {
        $container = $this->load(['enabled' => true]);

        $definition = $container->getDefinition('serializer.normalizer.json_serializable');
        $tag = $definition->getTag('serializer.normalizer');

        $this->assertEquals(JsonSerializableNormalizer::class, $definition->getClass());
        $this->assertEquals(-950, $tag[0]['priority']);
    }

    public function testObjectNormalizerRegistered()
    {
        $container = $this->load([
            'default_context' => ['enable_max_depth' => true],
            'circular_reference_handler' => 'my.circular.reference.handler',
            'max_depth_handler' => 'my.max.depth.handler',
        ], merge: false);
        $container->addCompilerPass(new SerializerPass());
        $container->addCompilerPass(new ResolveBindingsPass());
        $container->compile();

        $definition = $container->getDefinition('serializer.normalizer.object');
        $tag = $definition->getTag('serializer.normalizer');

        $this->assertEquals(ObjectNormalizer::class, $definition->getClass());
        $this->assertEquals(-1000, $tag[0]['priority']);

        $this->assertEquals([
            'enable_max_depth' => true,
            'circular_reference_handler' => new Reference('my.circular.reference.handler'),
            'max_depth_handler' => new Reference('my.max.depth.handler'),
        ], $definition->getArgument(6));
    }

    public function testConstraintViolationListNormalizerRegistered()
    {
        $container = $this->load(['enabled' => true]);

        $definition = $container->getDefinition('serializer.normalizer.constraint_violation_list');
        $tag = $definition->getTag('serializer.normalizer');

        $this->assertEquals(ConstraintViolationListNormalizer::class, $definition->getClass());
        $this->assertEquals(-915, $tag[0]['priority']);
        $this->assertEquals(new Reference('serializer.name_converter.metadata_aware'), $definition->getArgument(1));
    }

    public function testTranslatableNormalizerRegistered()
    {
        $container = $this->load(['enabled' => true]);

        $definition = $container->getDefinition('serializer.normalizer.translatable');
        $tag = $definition->getTag('serializer.normalizer');

        $this->assertSame(TranslatableNormalizer::class, $definition->getClass());
        $this->assertSame(-920, $tag[0]['priority']);
        $this->assertEquals(new Reference('translator'), $definition->getArgument('$translator'));
    }

    public function testBackedEnumNormalizerRegistered()
    {
        $container = $this->load(['enabled' => true]);

        $definition = $container->getDefinition('serializer.normalizer.backed_enum');
        $tag = $definition->getTag('serializer.normalizer');

        $this->assertSame(BackedEnumNormalizer::class, $definition->getClass());
        $this->assertSame(-915, $tag[0]['priority']);
    }

    public function testCollectionDenormalizerFollowsTheDoctrineBridge()
    {
        $container = $this->load(['enabled' => true]);

        $this->assertSame(class_exists(CollectionDenormalizer::class), $container->hasDefinition('serializer.denormalizer.doctrine_collection'));
    }

    #[RunInSeparateProcess]
    public function testCollectionDenormalizerNeedsDoctrineCollections()
    {
        ClassExistsMock::register(ContainerRemoveMissingDependenciesPass::class);
        ClassExistsMock::withMockedClasses([ArrayCollection::class => false]);

        $this->assertFalse($this->load(['enabled' => true])->hasDefinition('serializer.denormalizer.doctrine_collection'));
    }

    public function testCachePoolIsRegisteredAlongsideTheSerializer()
    {
        $this->assertTrue($this->load(['enabled' => true])->has('cache.serializer'));
        $this->assertFalse($this->load(['enabled' => true], cache: false)->has('cache.serializer'));
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testDataCollectorFollowsTheProfiler(bool $debug)
    {
        $container = $this->load(['enabled' => true], debug: $debug, profiler: true);
        $this->assertTrue($container->hasDefinition('serializer.data_collector'));
        $this->assertTrue($container->hasDefinition('debug.serializer'));

        $container = $this->load(['enabled' => true], debug: $debug);
        $this->assertFalse($container->hasDefinition('serializer.data_collector'));
        $this->assertFalse($container->hasDefinition('debug.serializer'));
    }

    public function testJsonDetailedErrorMessagesEnabledInDebugMode()
    {
        $container = $this->load(['default_context' => ['foo' => 'bar']], debug: true);

        $this->assertSame(['foo' => 'bar', JsonDecode::DETAILED_ERROR_MESSAGES => true], $container->getParameter('serializer.default_context'));
    }

    public function testJsonDetailedErrorMessagesCanBeDisabledInDebugMode()
    {
        $container = $this->load(['default_context' => ['foo' => 'bar', JsonDecode::DETAILED_ERROR_MESSAGES => false]], debug: true);

        $this->assertSame(['foo' => 'bar', JsonDecode::DETAILED_ERROR_MESSAGES => false], $container->getParameter('serializer.default_context'));
    }

    public function testJsonDetailedErrorMessagesNotEnabledOutsideDebugMode()
    {
        $container = $this->load(['default_context' => ['foo' => 'bar']]);

        $this->assertSame(['foo' => 'bar'], $container->getParameter('serializer.default_context'));
    }

    public function testTheMetadataAwareNameConverterSharesTheNamesItResolvesOutsideDebugMode()
    {
        $this->assertEquals(new Parameter('container.build_id'), $this->load(['enabled' => true])->getDefinition('serializer.name_converter.metadata_aware')->getArgument('$sharedCacheKey'));
        $this->assertArrayNotHasKey('$sharedCacheKey', $this->load(['enabled' => true], debug: true)->getDefinition('serializer.name_converter.metadata_aware')->getArguments());
    }

    public function testNamedSerializersReservedName()
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('Invalid configuration for path "serializer.named_serializers": "default" is a reserved name.');

        $this->load(['named_serializers' => ['default' => ['include_built_in_normalizers' => false]]]);
    }

    /**
     * @param array<string, mixed> $config
     */
    private function load(array $config, bool $debug = false, bool $translator = true, bool $merge = true, bool $cache = true, bool $profiler = false, ?string $projectDir = null, array $bundlesMetadata = []): ContainerBuilder
    {
        $container = new ContainerBuilder(new EnvPlaceholderParameterBag([
            'kernel.debug' => $debug,
            'kernel.build_dir' => sys_get_temp_dir(),
            'kernel.project_dir' => str_replace('%', '%%', $projectDir ?? '/app'),
            'kernel.bundles_metadata' => $bundlesMetadata,
            'kernel.container_class' => 'TestContainer',
        ]));

        // what the neighbouring bundles would have registered
        $container->register('property_accessor', \stdClass::class);

        if ($cache) {
            $container->register('cache.system', \stdClass::class);
        }

        if ($profiler) {
            $container->register('profiler', \stdClass::class);
        }

        if ($translator) {
            $container->register('translator', \stdClass::class);
        }

        $container->registerExtension(new SerializerBundle()->getContainerExtension());
        $container->loadFromExtension('serializer', $config);

        if (!$merge) {
            // the caller compiles, which runs MergeExtensionConfigurationPass itself
            $container->addCompilerPass(new ContainerRemoveMissingDependenciesPass());
            $container->addCompilerPass(new RemoveMissingDependenciesPass());
            $container->getCompilerPassConfig()->setRemovingPasses([]);

            return $container;
        }

        new MergeExtensionConfigurationPass()->process($container);
        new ContainerRemoveMissingDependenciesPass()->process($container);
        new RemoveMissingDependenciesPass()->process($container);

        return $container;
    }
}

class TestShutdownSerializerKernel extends AbstractKernel
{
    use KernelTrait;

    public function __construct(private string $dir)
    {
        parent::__construct('test', false);
    }

    public function getProjectDir(): string
    {
        return $this->dir;
    }

    public function registerBundles(): iterable
    {
        yield new SerializerBundle();
    }

    private function configureContainer(ContainerConfigurator $container): void
    {
        $container->extension('serializer', [
            'named_serializers' => ['api' => ['include_built_in_normalizers' => true, 'include_built_in_encoders' => true]],
        ]);

        $container->services()
            ->alias('test.serializer', 'serializer')->public()
            ->alias('test.serializer.api', 'serializer.api')->public()
        ;
    }
}
