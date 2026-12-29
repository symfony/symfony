<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\JsonStreamer\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Exception\RuntimeException;
use Symfony\Component\DependencyInjection\Exception\ServiceNotFoundException;
use Symfony\Component\DependencyInjection\Kernel\AbstractKernel;
use Symfony\Component\DependencyInjection\Kernel\KernelTrait;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\JsonStreamer\JsonStreamerBundle;
use Symfony\Component\JsonStreamer\JsonStreamReader;
use Symfony\Component\JsonStreamer\JsonStreamWriter;
use Symfony\Component\JsonStreamer\StreamReaderInterface;
use Symfony\Component\JsonStreamer\StreamWriterInterface;
use Symfony\Component\JsonStreamer\Tests\Fixtures\Model\CamelCaseDummy;
use Symfony\Component\JsonStreamer\Tests\Fixtures\Model\StreamableDummy;
use Symfony\Component\JsonStreamer\Tests\Fixtures\Transformer\HeightValueObjectTransformer;
use Symfony\Component\JsonStreamer\Tests\Fixtures\ValueObject\Height;
use Symfony\Component\Serializer\NameConverter\CamelCaseToSnakeCaseNameConverter;
use Symfony\Component\TypeInfo\Type;
use Symfony\Component\TypeInfo\TypeInfoBundle;

class JsonStreamerBundleTest extends TestCase
{
    private string $varDir;

    protected function setUp(): void
    {
        // tearDown() cleans up whatever setUp() named, so skip only once the path is known
        $this->varDir = sys_get_temp_dir().'/sf_json_streamer_bundle_test';

        if (!class_exists(TypeInfoBundle::class)) {
            // the streamer needs the type_info configuration, which only TypeInfoBundle provides
            $this->markTestSkipped('The installed TypeInfo component ships no bundle.');
        }
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->varDir);
    }

    public function testTheStreamWriterUsesTheAutoconfiguredTransformers()
    {
        $writer = $this->boot()->get('test.stream_writer');

        $dummy = new StreamableDummy();
        $dummy->height = new Height(10, 'meters');

        $this->assertInstanceOf(StreamWriterInterface::class, $writer);
        $this->assertSame('{"@id":1,"height":"10 meters"}', (string) $writer->write($dummy, Type::object(StreamableDummy::class)));
    }

    public function testTheStreamReaderUsesTheAutoconfiguredTransformers()
    {
        $reader = $this->boot()->get('test.stream_reader');

        $expected = new StreamableDummy();
        $expected->id = 2;
        $expected->height = new Height(20, 'meters');

        $this->assertInstanceOf(StreamReaderInterface::class, $reader);
        $this->assertEquals($expected, $reader->read('{"@id": 2, "height": "20 meters"}', Type::object(StreamableDummy::class)));
    }

    public function testTheDefaultOptionsAreForwarded()
    {
        $writer = $this->boot(['default_options' => ['include_null_properties' => true]])->get('test.stream_writer');

        $dummy = new StreamableDummy();
        $dummy->height = new Height(10, 'meters');

        $this->assertSame('{"@id":1,"name":null,"height":"10 meters"}', (string) $writer->write($dummy, Type::object(StreamableDummy::class)));
    }

    #[TestWith(['json_streamer.name_converter.snake_case'])]
    #[TestWith(['test.serializer_name_converter'])]
    public function testTheNameConverterIsUsedForReadingAndWriting(string $nameConverter)
    {
        $container = $this->boot(['name_converter' => $nameConverter]);

        $dummy = new CamelCaseDummy();
        $dummy->firstName = 'Felix';
        $dummy->owner = 1;

        $type = Type::object(CamelCaseDummy::class);
        $json = '{"first_name":"Felix","ownerId":1}';

        $this->assertSame($json, (string) $container->get('test.stream_writer')->write($dummy, $type));
        $this->assertEquals($dummy, $container->get('test.stream_reader')->read($json, $type));
    }

    public function testChangingTheNameConverterDoesNotReuseTheGeneratedCode()
    {
        $dummy = new CamelCaseDummy();
        $dummy->firstName = 'Felix';
        $dummy->owner = 1;

        $type = Type::object(CamelCaseDummy::class);

        foreach ([
            '{"firstName":"Felix","ownerId":1}' => [],
            '{"first_name":"Felix","ownerId":1}' => ['name_converter' => 'json_streamer.name_converter.snake_case'],
        ] as $json => $config) {
            $kernel = new TestJsonStreamerKernel('test', true, $this->varDir, $config);
            // rebuild the container but keep the generated readers and writers
            new Filesystem()->remove(glob($kernel->getCacheDir().'/*.php'));
            $kernel->boot();
            $container = $kernel->getContainer();

            $this->assertSame($json, (string) $container->get('test.stream_writer')->write($dummy, $type));
            $this->assertEquals($dummy, $container->get('test.stream_reader')->read($json, $type));
        }
    }

    public function testAMissingNameConverterIsReported()
    {
        $this->expectException(ServiceNotFoundException::class);
        $this->expectExceptionMessage('non-existent service "missing"');

        $this->boot(['name_converter' => 'missing']);
    }

    public function testTheStreamableClassesAreWarmedUp()
    {
        $container = $this->boot();
        $streamWritersDir = $container->getParameter('kernel.cache_dir').'/json_streamer/stream_writer';

        $container->get('test.cache_warmer')->warmUp($container->getParameter('kernel.cache_dir'));

        $this->assertCount(2, glob($streamWritersDir.'/*.php'));
    }

    public function testTheStreamableClassesAreWarmedUpWithTheDefaultOptions()
    {
        $container = $this->boot(['default_options' => ['cache_variant' => 'api']]);
        $cacheDir = $container->getParameter('kernel.cache_dir');

        $container->get('test.cache_warmer')->warmUp($cacheDir);

        $this->assertCount(2, $writers = glob($cacheDir.'/json_streamer/stream_writer/*.php'));
        $this->assertCount(2, preg_grep('/\.api\.php$/', $writers));
        $this->assertCount(4, $readers = glob($cacheDir.'/json_streamer/stream_reader/*.php'));
        $this->assertCount(4, preg_grep('/\.api(\.stream)?\.php$/', $readers));
    }

    public function testTypeInfoIsReportedAsRequired()
    {
        $kernel = new TestJsonStreamerKernel('no_type_info', true, $this->varDir.'/no_type_info', withTypeInfo: false);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('JsonStreamer support cannot be enabled as the TypeInfo component is not enabled. Try setting "type_info.enabled" to true.');

        $kernel->boot();
    }

    public function testNothingIsRegisteredWhenDisabled()
    {
        $container = new ContainerBuilder();
        new JsonStreamerBundle()->getContainerExtension()->load([['enabled' => false]], $container);

        $this->assertFalse($container->hasDefinition('json_streamer.stream_writer'));
        $this->assertFalse($container->hasDefinition('.json_streamer.cache_warmer.streamer'));
    }

    #[DataProvider('provideInvalidCacheVariants')]
    public function testTheCacheVariantDefaultOptionIsValidated(string $variant, string $given)
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage(\sprintf('The "cache_variant" option must match "[a-zA-Z0-9_-]+", %s given.', $given));

        new JsonStreamerBundle()->getContainerExtension()->load([['default_options' => ['cache_variant' => $variant]]], new ContainerBuilder());
    }

    public static function provideInvalidCacheVariants(): iterable
    {
        yield ['api.v2', '"api.v2"'];
        yield ["api\n", '"api\n"'];
    }

    public function testTheCacheVariantDefaultOptionAcceptsAnEnvVarWithoutDefault()
    {
        $_SERVER['JSON_STREAMER_CACHE_VARIANT'] = 'api';

        try {
            $container = $this->boot(['default_options' => ['cache_variant' => '%env(JSON_STREAMER_CACHE_VARIANT)%']]);
            $container->get('test.stream_writer')->write(new StreamableDummy(), Type::object(StreamableDummy::class));
        } finally {
            unset($_SERVER['JSON_STREAMER_CACHE_VARIANT']);
        }

        $this->assertCount(1, glob($container->getParameter('kernel.cache_dir').'/json_streamer/stream_writer/*.api.php'));
    }

    public function testTheStreamerIsAutowiredByItsInterfaces()
    {
        $container = new ContainerBuilder();
        new JsonStreamerBundle()->getContainerExtension()->load([[]], $container);

        $this->assertSame('json_streamer.stream_writer', (string) $container->getAlias(StreamWriterInterface::class));
        $this->assertSame('json_streamer.stream_reader', (string) $container->getAlias(StreamReaderInterface::class));
        $this->assertTrue($container->getAlias(JsonStreamWriter::class)->isDeprecated());
        $this->assertTrue($container->getAlias(JsonStreamReader::class)->isDeprecated());
    }

    private function boot(array $config = []): object
    {
        $kernel = new TestJsonStreamerKernel('test', true, $this->varDir.'/'.md5(serialize($config)), $config);
        $kernel->boot();

        return $kernel->getContainer();
    }
}

class TestJsonStreamerKernel extends AbstractKernel
{
    use KernelTrait;

    public function __construct(string $env, bool $debug, private string $dir, private array $config = [], private bool $withTypeInfo = true)
    {
        parent::__construct($env, $debug);
    }

    public function getProjectDir(): string
    {
        return $this->dir;
    }

    public function registerBundles(): iterable
    {
        yield new JsonStreamerBundle();
    }

    private function configureContainer(ContainerConfigurator $container): void
    {
        $container->extension('json_streamer', $this->config);

        if (!$this->withTypeInfo) {
            $container->extension('type_info', ['enabled' => false]);
        }

        $container->services()
            ->set(StreamableDummy::class)->autoconfigure()
            ->set(HeightValueObjectTransformer::class)->autoconfigure()
            ->set('test.serializer_name_converter', CamelCaseToSnakeCaseNameConverter::class)
            ->alias('test.stream_writer', 'json_streamer.stream_writer')->public()
            ->alias('test.stream_reader', 'json_streamer.stream_reader')->public()
            ->alias('test.cache_warmer', '.json_streamer.cache_warmer.streamer')->public()
        ;
    }
}
