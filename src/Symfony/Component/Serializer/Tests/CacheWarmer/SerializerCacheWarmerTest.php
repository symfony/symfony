<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Serializer\Tests\CacheWarmer;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Adapter\NullAdapter;
use Symfony\Component\Cache\Adapter\PhpArrayAdapter;
use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Serializer\CacheWarmer\SerializerCacheWarmer;
use Symfony\Component\Serializer\Mapping\Loader\AttributeLoader;
use Symfony\Component\Serializer\Mapping\Loader\LoaderChain;
use Symfony\Component\Serializer\Mapping\Loader\PhpFileLoader;
use Symfony\Component\Serializer\Mapping\Loader\XmlFileLoader;
use Symfony\Component\Serializer\Mapping\Loader\YamlFileLoader;

class SerializerCacheWarmerTest extends TestCase
{
    private PhpArrayAdapter $arrayPool;

    protected function tearDown(): void
    {
        parent::tearDown();

        if (isset($this->arrayPool)) {
            $this->arrayPool->clear();
            unset($this->arrayPool);
        }
    }

    private function getArrayPool(string $file): PhpArrayAdapter
    {
        return $this->arrayPool = new PhpArrayAdapter($file, new NullAdapter());
    }

    #[DataProvider('loaderProvider')]
    public function testWarmUp(array $loaders)
    {
        $file = sys_get_temp_dir().'/sf_serializer_'.hash('xxh32', __FILE__).'/cache-serializer.php';
        @unlink($file);

        $warmer = new SerializerCacheWarmer($loaders, $file);
        $warmer->warmUp(\dirname($file), \dirname($file));

        $this->assertFileExists($file);

        $arrayPool = $this->getArrayPool($file);

        $this->assertTrue($arrayPool->getItem('Symfony_Component_Serializer_Tests_Fixtures_Serialization_Person')->isHit());
        $this->assertTrue($arrayPool->getItem('Symfony_Component_Serializer_Tests_Fixtures_Serialization_Author')->isHit());
    }

    #[DataProvider('loaderProvider')]
    public function testWarmUpAbsoluteFilePath(array $loaders)
    {
        $tmpDir = sys_get_temp_dir().'/sf_serializer_'.hash('xxh32', __FILE__);
        $file = $tmpDir.'/0/cache-serializer.php';
        @unlink($file);

        $cacheDir = $tmpDir.'/1';

        $warmer = new SerializerCacheWarmer($loaders, $file);
        $warmer->warmUp($cacheDir, $cacheDir);

        $this->assertFileExists($file);
        $this->assertFileDoesNotExist($cacheDir.'/cache-serializer.php');

        $arrayPool = $this->getArrayPool($file);

        $this->assertTrue($arrayPool->getItem('Symfony_Component_Serializer_Tests_Fixtures_Serialization_Person')->isHit());
        $this->assertTrue($arrayPool->getItem('Symfony_Component_Serializer_Tests_Fixtures_Serialization_Author')->isHit());
    }

    #[DataProvider('loaderProvider')]
    public function testWarmUpWithoutBuildDir(array $loaders)
    {
        $file = sys_get_temp_dir().'/sf_serializer_'.hash('xxh32', __FILE__).'/cache-serializer.php';
        @unlink($file);

        $warmer = new SerializerCacheWarmer($loaders, $file);
        $warmer->warmUp(\dirname($file));

        $this->assertFileDoesNotExist($file);

        $arrayPool = $this->getArrayPool($file);

        $this->assertFalse($arrayPool->getItem('Symfony_Component_Serializer_Tests_Fixtures_Serialization_Person')->isHit());
        $this->assertFalse($arrayPool->getItem('Symfony_Component_Serializer_Tests_Fixtures_Serialization_Author')->isHit());
    }

    public static function loaderProvider(): array
    {
        return [
            [
                [
                    new LoaderChain([
                        new XmlFileLoader(__DIR__.'/../Fixtures/Serialization/Resources/person.xml'),
                        new YamlFileLoader(__DIR__.'/../Fixtures/Serialization/Resources/author.yml'),
                    ]),
                ],
            ],
            [
                [
                    new XmlFileLoader(__DIR__.'/../Fixtures/Serialization/Resources/person.xml'),
                    new YamlFileLoader(__DIR__.'/../Fixtures/Serialization/Resources/author.yml'),
                ],
            ],
            [
                [
                    new PhpFileLoader(__DIR__.'/../Fixtures/Serialization/Resources/person.php'),
                    new PhpFileLoader(__DIR__.'/../Fixtures/Serialization/Resources/author.php'),
                ],
            ],
        ];
    }

    public function testWarmUpWithoutLoader()
    {
        $file = sys_get_temp_dir().'/sf_serializer_'.hash('xxh32', __FILE__).'/cache-serializer-without-loader.php';
        @unlink($file);

        $warmer = new SerializerCacheWarmer([], $file);
        $warmer->warmUp(\dirname($file), \dirname($file));

        $this->assertFileExists($file);
    }

    public function testWarmUpFromClassProvider()
    {
        $file = tempnam(sys_get_temp_dir(), __FUNCTION__);
        @unlink($file);

        $warmer = new SerializerCacheWarmer([new AttributeLoader()], $file, [new \ArrayIterator([SerializerWarmupSubject::class])]);
        $warmer->warmUp(\dirname($file), \dirname($file));

        $item = $this->getArrayPool($file)->getItem(strtr(SerializerWarmupSubject::class, '\\', '_'));
        $this->assertTrue($item->isHit());
        $this->assertSame(['api'], $item->get()->getAttributesMetadata()['name']->getGroups());
    }

    public function testWarmUpRemovesFallbackCopies()
    {
        $file = tempnam(sys_get_temp_dir(), __FUNCTION__);
        @unlink($file);

        $fallback = new ArrayAdapter();
        $key = strtr(SerializerWarmupSubject::class, '\\', '_');
        $fallback->save($fallback->getItem($key)->set('stale'));
        $fallback->save($fallback->getItem('other')->set('keep'));

        $warmer = new SerializerCacheWarmer([new AttributeLoader()], $file, [new \ArrayIterator([SerializerWarmupSubject::class])], $fallback);
        $warmer->warmUp(\dirname($file), \dirname($file));

        $this->assertFalse($fallback->hasItem($key));
        $this->assertSame('keep', $fallback->getItem('other')->get());
        $this->assertTrue($this->getArrayPool($file)->getItem($key)->isHit());
    }

    /**
     * Test that the cache warming process is not broken if a class loader
     * throws an exception (on class / file not found for example).
     */
    public function testClassAutoloadException()
    {
        $this->assertFalse(class_exists($mappedClass = 'AClassThatDoesNotExist_FWB_CacheWarmer_SerializerCacheWarmerTest', false));

        $file = tempnam(sys_get_temp_dir(), __FUNCTION__);
        @unlink($file);

        $warmer = new SerializerCacheWarmer([new YamlFileLoader(__DIR__.'/../Fixtures/Serialization/Resources/does_not_exist.yaml')], $file);

        spl_autoload_register($classLoader = static function ($class) use ($mappedClass) {
            if ($class === $mappedClass) {
                throw new \DomainException('This exception should be caught by the warmer.');
            }
        }, true, true);

        $warmer->warmUp(\dirname($file), \dirname($file));
        $this->assertFileExists($file);

        spl_autoload_unregister($classLoader);
    }

    /**
     * Test that the cache warming process is broken if a class loader throws an
     * exception but that is unrelated to the class load.
     */
    public function testClassAutoloadExceptionWithUnrelatedException()
    {
        $this->assertFalse(class_exists($mappedClass = 'AClassThatDoesNotExist_FWB_CacheWarmer_SerializerCacheWarmerTest', false));

        $file = tempnam(sys_get_temp_dir(), __FUNCTION__);
        @unlink($file);

        $warmer = new SerializerCacheWarmer([new YamlFileLoader(__DIR__.'/../Fixtures/Serialization/Resources/does_not_exist.yaml')], basename($file));

        spl_autoload_register($classLoader = function ($class) use ($mappedClass) {
            if ($class === $mappedClass) {
                eval('class '.$mappedClass.'{}');
                throw new \DomainException('This exception should not be caught by the warmer.');
            }
        }, true, true);

        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('This exception should not be caught by the warmer.');

        try {
            $warmer->warmUp(\dirname($file), \dirname($file));
        } catch (\DomainException $e) {
            $this->assertFileDoesNotExist($file);

            throw $e;
        } finally {
            spl_autoload_unregister($classLoader);
        }
    }
}

class SerializerWarmupSubject
{
    #[Groups(['api'])]
    public string $name;
}
