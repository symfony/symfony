<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Serializer\Tests\Mapping\Loader;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Serializer\Exception\MappingException;
use Symfony\Component\Serializer\Mapping\ClassMetadata;
use Symfony\Component\Serializer\Mapping\Loader\LoaderChain;
use Symfony\Component\Serializer\Mapping\Loader\PhpFileLoader;
use Symfony\Component\Serializer\Mapping\Loader\YamlFileLoader;
use Symfony\Component\Serializer\Tests\Fixtures\Attributes\AbstractDummy;
use Symfony\Component\Serializer\Tests\Fixtures\Attributes\ContextDummy;
use Symfony\Component\Serializer\Tests\Fixtures\Attributes\ContextDummyParent;
use Symfony\Component\Serializer\Tests\Fixtures\Attributes\GroupDummy;
use Symfony\Component\Serializer\Tests\Fixtures\Attributes\IgnoreDummy;
use Symfony\Component\Serializer\Tests\Fixtures\Attributes\MaxDepthDummy;
use Symfony\Component\Serializer\Tests\Fixtures\Attributes\SerializedNameDummy;
use Symfony\Component\Serializer\Tests\Fixtures\Attributes\SerializedPathDummy;
use Symfony\Component\Serializer\Tests\Fixtures\Attributes\SerializedPathInConstructorDummy;
use Symfony\Component\Serializer\Tests\Fixtures\SerializerMappingLoadCounter;
use Symfony\Component\Serializer\Tests\Mapping\TestClassMetadataFactory;

class PhpFileLoaderTest extends TestCase
{
    private ClassMetadata $metadata;

    protected function setUp(): void
    {
        $this->metadata = new ClassMetadata(GroupDummy::class);
    }

    public function testLoadClassMetadataReturnsFalseWhenEmpty()
    {
        $loader = new PhpFileLoader(__DIR__.'/../../Fixtures/empty-mapping.php');
        $this->assertFalse($loader->loadClassMetadata($this->metadata));
    }

    public function testLoadClassMetadataThrowsInvalidMapping()
    {
        $loader = new PhpFileLoader(__DIR__.'/../../Fixtures/invalid-mapping.php');

        $this->expectException(MappingException::class);

        $loader->loadClassMetadata($this->metadata);
    }

    public function testLoadClassMetadataThrowsWhenTheFileDoesNotReturnAnArray()
    {
        $loader = new PhpFileLoader(__DIR__.'/../../Fixtures/missing-return.php');

        $this->expectException(MappingException::class);

        $loader->loadClassMetadata($this->metadata);
    }

    public function testLoadInvalidIgnore()
    {
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage('The "ignore" value must be a boolean');

        (new PhpFileLoader(__DIR__.'/../../Fixtures/invalid-ignore.php'))->loadClassMetadata(new ClassMetadata(IgnoreDummy::class));
    }

    public function testScalarGroupsAreRejected()
    {
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage('The "groups" key must be an array of strings');

        (new PhpFileLoader(__DIR__.'/../../Fixtures/invalid-groups.php'))->loadClassMetadata($this->metadata);
    }

    public function testPhpAndYamlProduceEquivalentMetadata()
    {
        $yamlLoader = new YamlFileLoader(__DIR__.'/../../Fixtures/serialization.yml');
        $phpLoader = new PhpFileLoader(__DIR__.'/../../Fixtures/serialization.php');

        foreach ([
            GroupDummy::class,
            MaxDepthDummy::class,
            SerializedNameDummy::class,
            SerializedPathDummy::class,
            SerializedPathInConstructorDummy::class,
            AbstractDummy::class,
            IgnoreDummy::class,
            ContextDummyParent::class,
            ContextDummy::class,
        ] as $class) {
            $yamlMetadata = new ClassMetadata($class);
            $phpMetadata = new ClassMetadata($class);

            $yamlLoader->loadClassMetadata($yamlMetadata);
            $phpLoader->loadClassMetadata($phpMetadata);

            $this->assertEquals($yamlMetadata, $phpMetadata, $class);
        }

        $metadata = new ClassMetadata(GroupDummy::class);
        $phpLoader->loadClassMetadata($metadata);
        $this->assertEquals(TestClassMetadataFactory::createXmlCLassMetadata(), $metadata);
    }

    public function testGetMappedClasses()
    {
        $loader = new PhpFileLoader(__DIR__.'/../../Fixtures/serialization.php');

        $this->assertSame([
            GroupDummy::class,
            MaxDepthDummy::class,
            SerializedNameDummy::class,
            SerializedPathDummy::class,
            SerializedPathInConstructorDummy::class,
            AbstractDummy::class,
            IgnoreDummy::class,
            ContextDummyParent::class,
            ContextDummy::class,
        ], $loader->getMappedClasses());
    }

    public function testGetMappedClassesAndLoadClassMetadataEvaluateTheFileOnce()
    {
        SerializerMappingLoadCounter::$count = 0;
        $loader = new PhpFileLoader(__DIR__.'/../../Fixtures/evaluation-counter.php');

        $this->assertSame([GroupDummy::class], $loader->getMappedClasses());
        $this->assertTrue($loader->loadClassMetadata($this->metadata));
        $this->assertSame(1, SerializerMappingLoadCounter::$count);
    }

    public function testIndependentLoaderInstancesCanLoadTheSameFile()
    {
        SerializerMappingLoadCounter::$count = 0;
        $file = __DIR__.'/../../Fixtures/evaluation-counter.php';

        $first = new PhpFileLoader($file);
        $second = new PhpFileLoader($file);

        $this->assertTrue($first->loadClassMetadata(new ClassMetadata(GroupDummy::class)));
        $this->assertTrue($second->loadClassMetadata(new ClassMetadata(GroupDummy::class)));
        $this->assertSame(2, SerializerMappingLoadCounter::$count);
    }

    public function testTheMappingFileCannotSeeTheLoaderScope()
    {
        $loader = new PhpFileLoader(__DIR__.'/../../Fixtures/isolated-scope.php');

        $this->assertFalse($loader->loadClassMetadata($this->metadata));
    }

    public function testLoaderChainLoadsPhpMapping()
    {
        $loader = new PhpFileLoader(__DIR__.'/../../Fixtures/serialization.php');
        $chain = new LoaderChain([$loader], [[GroupDummy::class => true]]);
        $chain->loadClassMetadata($this->metadata);

        $this->assertEquals(TestClassMetadataFactory::createXmlCLassMetadata(), $this->metadata);
    }

    public function testMissingFile()
    {
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage('does not exist');

        new PhpFileLoader(__DIR__.'/../../Fixtures/does-not-exist.php');
    }

    public function testRelativePathLoadsTheValidatedFileWhenIncludePathContainsAnotherMatch()
    {
        $root = sys_get_temp_dir().'/sf_serializer_php_include_path_'.substr(md5(__METHOD__), 0, 8);
        $projectDir = $root.'/project';
        $decoyDir = $root.'/decoy';
        @mkdir($projectDir.'/config', 0o777, true);
        @mkdir($decoyDir.'/config', 0o777, true);
        file_put_contents($projectDir.'/config/serializer.php', $this->mappingFileReturningGroup('project'));
        file_put_contents($decoyDir.'/config/serializer.php', $this->mappingFileReturningGroup('decoy'));

        $cwd = getcwd();
        $includePath = get_include_path();
        chdir($projectDir);
        set_include_path($decoyDir.\PATH_SEPARATOR.$includePath);

        try {
            $loader = new PhpFileLoader('config/serializer.php');
            $metadata = new ClassMetadata(GroupDummy::class);
            $loader->loadClassMetadata($metadata);

            $this->assertSame(['project'], $metadata->getAttributesMetadata()['foo']->getGroups());
        } finally {
            set_include_path($includePath);
            chdir($cwd);
            @unlink($projectDir.'/config/serializer.php');
            @unlink($decoyDir.'/config/serializer.php');
            @rmdir($projectDir.'/config');
            @rmdir($decoyDir.'/config');
            @rmdir($projectDir);
            @rmdir($decoyDir);
            @rmdir($root);
        }
    }

    public function testResolvedPathIsUsedWhenTheWorkingDirectoryChangesAfterConstruction()
    {
        $root = sys_get_temp_dir().'/sf_serializer_php_cwd_'.substr(md5(__METHOD__), 0, 8);
        $projectDir = $root.'/project';
        $otherDir = $root.'/other';
        @mkdir($projectDir.'/config', 0o777, true);
        @mkdir($otherDir.'/config', 0o777, true);
        file_put_contents($projectDir.'/config/serializer.php', $this->mappingFileReturningGroup('project'));
        file_put_contents($otherDir.'/config/serializer.php', $this->mappingFileReturningGroup('other'));

        $cwd = getcwd();
        chdir($projectDir);

        try {
            $loader = new PhpFileLoader('config/serializer.php');
            chdir($otherDir);
            $metadata = new ClassMetadata(GroupDummy::class);
            $loader->loadClassMetadata($metadata);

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

    private function mappingFileReturningGroup(string $group): string
    {
        return "<?php\n\nuse Symfony\\Component\\Serializer\\Tests\\Fixtures\\Attributes\\GroupDummy;\n\nreturn [\n    GroupDummy::class => [\n        'attributes' => [\n            'foo' => [\n                'groups' => ['".$group."'],\n            ],\n        ],\n    ],\n];\n";
    }
}
