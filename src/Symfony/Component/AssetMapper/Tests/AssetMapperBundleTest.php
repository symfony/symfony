<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\AssetMapper\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Asset\Package;
use Symfony\Component\Asset\VersionStrategy\EmptyVersionStrategy;
use Symfony\Component\AssetMapper\AssetMapperBundle;
use Symfony\Component\AssetMapper\AssetMapperDevServerSubscriber;
use Symfony\Component\AssetMapper\Compressor\CompressorInterface;
use Symfony\Component\AssetMapper\ImportMap\ImportMapEntry;
use Symfony\Component\AssetMapper\ImportMap\ImportMapManager;
use Symfony\Component\AssetMapper\ImportMap\ImportMapType;
use Symfony\Component\AssetMapper\MapperAwareAssetPackage;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Config\Definition\Configuration;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Config\Definition\Processor;
use Symfony\Component\DependencyInjection\Compiler\MergeExtensionConfigurationPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Kernel\AbstractKernel;
use Symfony\Component\DependencyInjection\Kernel\KernelTrait;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\RequestStack;

class AssetMapperBundleTest extends TestCase
{
    private string $varDir;

    protected function setUp(): void
    {
        $this->varDir = sys_get_temp_dir().'/sf_asset_mapper_bundle_test';
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->varDir);
    }

    public function testTheServicesAreWiredInAKernel()
    {
        $kernel = new TestAssetMapperKernel('test', true, $this->varDir);
        $kernel->boot();
        $container = $kernel->getContainer();

        $this->assertInstanceOf(MapperAwareAssetPackage::class, $container->get('test.asset_package'));
        $this->assertInstanceOf(AssetMapperDevServerSubscriber::class, $container->get('test.dev_server_subscriber'));
        $this->assertInstanceOf(ImportMapManager::class, $container->get('test.importmap_manager'));
        $this->assertInstanceOf(ArrayAdapter::class, $container->get('test.cache'));
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testTheCompiledFilesAreCachedOnlyWhenDebugIsOff(bool $debug)
    {
        $manifest = $this->varDir.'/public/assets/manifest.json';
        new Filesystem()->dumpFile($manifest, '{"app.js": "/assets/app-abc123.js"}');
        touch($manifest, time() - 10);

        $kernel = new TestAssetMapperKernel('test', $debug, $this->varDir);
        $kernel->boot();
        $container = $kernel->getContainer();

        $this->assertSame($debug ? null : '/assets/app-abc123.js', $container->get('test.asset_mapper')->getPublicPath('app.js'));
        $this->assertCount($debug ? 0 : 1, $container->get('test.cache')->getValues());
    }

    public function testTheImportMapCannotBeUsedWithoutHttpClient()
    {
        $kernel = new TestAssetMapperKernel('test', true, $this->varDir, withHttpClient: false);
        $kernel->boot();

        $this->expectExceptionMessage('You cannot use the AssetMapper integration since the HttpClient component is not enabled.');

        $kernel->getContainer()->get('test.importmap_manager');
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function testTheDevServerFollowsTheDebugMode(bool $debug)
    {
        $container = $this->createContainer([], $debug);

        $this->assertSame($debug, $container->hasDefinition('asset_mapper.dev_server_subscriber'));
    }

    public function testTheDevServerCanBeTurnedOnInProduction()
    {
        $container = $this->createContainer(['server' => true], false);

        $this->assertTrue($container->hasDefinition('asset_mapper.dev_server_subscriber'));
    }

    #[TestWith(['true', true])]
    #[TestWith(['false', false])]
    public function testTheEnvVarOfTheServerOptionIsResolvedWhenTheContainerIsCompiled(string $env, bool $enabled)
    {
        $_ENV['ASSET_MAPPER_SERVER'] = $env;

        try {
            $container = new ContainerBuilder();
            $container->setParameter('kernel.debug', !$enabled);
            $container->setParameter('kernel.project_dir', $this->varDir);
            $container->setParameter('kernel.share_dir', $this->varDir.'/shared');
            $container->setParameter('kernel.bundles_metadata', []);
            $container->registerExtension(new AssetMapperBundle()->getContainerExtension());
            $container->loadFromExtension('asset_mapper', ['server' => '%env(bool:ASSET_MAPPER_SERVER)%']);

            new MergeExtensionConfigurationPass()->process($container);
        } finally {
            unset($_ENV['ASSET_MAPPER_SERVER']);
        }

        $this->assertSame($enabled, $container->hasDefinition('asset_mapper.dev_server_subscriber'));
    }

    #[TestWith([true, 'strict'])]
    #[TestWith([false, 'warn'])]
    public function testTheMissingImportModeFollowsTheDebugMode(bool $debug, string $expectedMode)
    {
        $container = $this->createContainer([], $debug);

        $this->assertSame($expectedMode, $container->getDefinition('asset_mapper.compiler.css_asset_url_compiler')->getArgument(0));
        $this->assertSame($expectedMode, $container->getDefinition('asset_mapper.compiler.javascript_import_path_compiler')->getArgument(1));
    }

    #[TestWith(['warn', true])]
    #[TestWith(['ignore', true])]
    #[TestWith(['strict', false])]
    #[TestWith(['ignore', false])]
    public function testAnExplicitMissingImportModeIsKept(string $mode, bool $debug)
    {
        $container = $this->createContainer(['missing_import_mode' => $mode], $debug);

        $this->assertSame($mode, $container->getDefinition('asset_mapper.compiler.css_asset_url_compiler')->getArgument(0));
        $this->assertSame($mode, $container->getDefinition('asset_mapper.compiler.javascript_import_path_compiler')->getArgument(1));
    }

    #[TestWith([[], true, false])]
    #[TestWith([[], false, true])]
    #[TestWith([['server' => true], false, false])]
    public function testTheImportMapGeneratorLogsOnlyWhenTheImportMapShouldBeCompiled(array $config, bool $debug, bool $expected)
    {
        $container = $this->createContainer($config, $debug);

        $this->assertEquals(
            $expected ? new Reference('logger', ContainerInterface::NULL_ON_INVALID_REFERENCE) : null,
            $container->getDefinition('asset_mapper.importmap.generator')->getArgument(5),
        );
    }

    public function testTheAssetPackageSkipsTheVersionOfMappedAssets()
    {
        $definition = $this->createContainer(['server' => false, 'public_prefix' => '/assets_path/'])->getDefinition('asset_mapper.asset_package');

        $this->assertEquals(new Reference('assets._default_package_without_version', ContainerInterface::NULL_ON_INVALID_REFERENCE), $definition->getArgument(4));
        // unlike the dev server prefix, this one is passed whether the server runs or not
        $this->assertSame('/assets_path/', $definition->getArgument(5));
    }

    public function testThePublicDirectoryIsReadFromComposer()
    {
        $filesystem = new Filesystem();
        $filesystem->mkdir($this->varDir);
        $filesystem->dumpFile($this->varDir.'/composer.json', '{"extra":{"public-dir":"web"}}');

        $container = $this->createContainer(['public_prefix' => '/static/']);

        $this->assertSame($this->varDir.'/web', $container->getDefinition('asset_mapper.local_public_assets_filesystem')->getArgument(0));
        $this->assertSame($this->varDir.'/web/static', $container->getDefinition('asset_mapper.compiled_asset_mapper_config_reader')->getArgument(0));
    }

    public function testThePublicDirectoryIsReadFromComposerWhenTheProjectDirContainsAPercentSign()
    {
        // two percent signs are required: "%2Fother%" is what the parameter bag reads as a reference
        $this->varDir = str_replace('\\', '/', sys_get_temp_dir()).'/sf_asset_mapper_my%2Fother%2Fbranch';
        $filesystem = new Filesystem();
        $filesystem->mkdir($this->varDir);
        $filesystem->dumpFile($this->varDir.'/composer.json', '{"extra":{"public-dir":"web"}}');

        $container = $this->createContainer(['public_prefix' => '/static/']);

        $escapedVarDir = str_replace('%', '%%', $this->varDir);
        $this->assertSame($escapedVarDir.'/web', $container->getDefinition('asset_mapper.local_public_assets_filesystem')->getArgument(0));
        $this->assertSame($escapedVarDir.'/web/static', $container->getDefinition('asset_mapper.compiled_asset_mapper_config_reader')->getArgument(0));
    }

    public function testTheBundlePublicDirectoriesAreMapped()
    {
        new Filesystem()->mkdir($this->varDir.'/public');

        $container = $this->createContainer(['paths' => ['assets/']], bundles: ['AcmeBundle' => ['path' => $this->varDir]]);

        $this->assertSame([
            'assets/' => '',
            $this->varDir.'/public' => 'bundles/acme',
        ], $container->getDefinition('asset_mapper.repository')->getArgument(0));
    }

    public function testNothingIsRegisteredWhenDisabled()
    {
        $container = $this->createContainer(['enabled' => false]);

        $this->assertFalse($container->hasDefinition('asset_mapper'));
        $this->assertFalse($container->hasDefinition('cache.asset_mapper'));
    }

    #[TestWith(['%kernel.share_dir%/assets', '/shared/assets'])]
    #[TestWith(['%kernel.project_dir%/metadata', '/metadata'])]
    public function testTheMetadataDirectoryIsConfigurable(string $metadataDir, string $expectedSuffix)
    {
        $container = $this->createContainer(['paths' => ['assets/'], 'metadata_dir' => $metadataDir]);

        $this->assertSame(
            $this->varDir.$expectedSuffix,
            $container->getParameterBag()->resolveValue($container->getDefinition('asset_mapper.compiled_asset_mapper_config_reader')->getArgument(0)),
        );
        $this->assertSame($this->varDir.'/public', $container->getDefinition('asset_mapper.local_public_assets_filesystem')->getArgument(0));
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testTheMetadataDirectoryFallsBackToThePublicAssetsDirectory(bool $bundleAssets)
    {
        if ($bundleAssets) {
            new Filesystem()->mkdir($this->varDir.'/public');
        }

        $container = $this->createContainer(
            ['paths' => $bundleAssets ? [] : ['assets/'], 'public_prefix' => '/static/'],
            bundles: $bundleAssets ? ['AcmeBundle' => ['path' => $this->varDir]] : [],
        );

        $this->assertSame($this->varDir.'/public/static', $container->getDefinition('asset_mapper.compiled_asset_mapper_config_reader')->getArgument(0));
    }

    public function testTheGitHubTokenIsPassedToTheAuditor()
    {
        $this->assertNull($this->createContainer()->getDefinition('asset_mapper.importmap.auditor')->getArgument(2));

        $container = $this->createContainer(['github_token' => '%env(default::GITHUB_TOKEN)%']);

        $this->assertSame('%env(default::GITHUB_TOKEN)%', $container->getDefinition('asset_mapper.importmap.auditor')->getArgument(2));
    }

    #[TestWith([null])]
    #[TestWith([false])]
    #[TestWith([true])]
    public function testLicenseDownloadsAreOptIn(?bool $enabled)
    {
        $config = null === $enabled ? [] : ['importmap_download_licenses' => $enabled];
        $kernel = new TestAssetMapperKernel('test', true, $this->varDir, true, $config);
        $kernel->boot();
        $container = $kernel->getContainer();
        $httpClient = $container->get('test.http_client');
        $httpClient->setResponseFactory([
            new MockResponse('package contents'),
            new MockResponse('{"files":[{"type":"file","name":"LICENSE"}]}'),
            new MockResponse('package license'),
        ]);
        $entry = ImportMapEntry::createRemote('package', ImportMapType::JS, 'unused', '1.0.0', 'package', false);

        $result = $container->get('test.importmap_resolver')->downloadPackages(['package' => $entry]);

        $this->assertSame($enabled ? ['/LICENSE' => 'package license'] : [], $result['package']['extraFiles']);
        $this->assertSame($enabled ? 3 : 1, $httpClient->getRequestsCount());
    }

    public function testDefaultConfig()
    {
        $config = new Processor()->processConfiguration($this->getConfiguration(), [[]]);

        $this->assertSame([
            'enabled' => true,
            'paths' => [],
            'excluded_patterns' => [],
            'exclude_dotfiles' => true,
            'server' => '%kernel.debug%',
            'public_prefix' => '/assets/',
            'metadata_dir' => null,
            'missing_import_mode' => null,
            'extensions' => [],
            'importmap_path' => '%kernel.project_dir%/importmap.php',
            'importmap_polyfill' => 'es-module-shims',
            'importmap_entries' => 'all',
            'importmap_script_attributes' => [],
            'importmap_integrity_algorithms' => [],
            'importmap_download_licenses' => false,
            'vendor_dir' => '%kernel.project_dir%/assets/vendor',
            'minimum_release_age' => 0,
            'github_token' => null,
            'precompress' => [
                'enabled' => false,
                'formats' => [],
                'extensions' => CompressorInterface::DEFAULT_EXTENSIONS,
            ],
        ], $config);
    }

    #[DataProvider('provideImportmapPolyfillTests')]
    public function testImportmapPolyfillValue(mixed $polyfillValue, bool $isValid, mixed $expected)
    {
        if (!$isValid) {
            $this->expectException(InvalidConfigurationException::class);
            $this->expectExceptionMessage($expected);
        }

        $config = new Processor()->processConfiguration($this->getConfiguration(), [null === $polyfillValue ? [] : [
            'importmap_polyfill' => $polyfillValue,
        ]]);

        if ($isValid) {
            $this->assertSame($expected, $config['importmap_polyfill']);
        }
    }

    public static function provideImportmapPolyfillTests(): iterable
    {
        yield [true, false, 'Must be either an importmap name or false.'];
        yield [null, true, 'es-module-shims'];
        yield ['es-module-shims', true, 'es-module-shims'];
        yield ['foo', true, 'foo'];
        yield [false, true, false];
    }

    #[TestWith([['sha384'], ['sha384']])]
    #[TestWith([['sha256', 'sha512'], ['sha256', 'sha512']])]
    public function testImportmapIntegrityAlgorithms(array $algorithms, array $expected)
    {
        $config = new Processor()->processConfiguration($this->getConfiguration(), [[
            'importmap_integrity_algorithms' => $algorithms,
        ]]);

        $this->assertSame($expected, $config['importmap_integrity_algorithms']);
    }

    private function getConfiguration(): Configuration
    {
        return new Configuration(new AssetMapperBundle(), null, 'asset_mapper');
    }

    private function createContainer(array $config = [], bool $debug = true, array $bundles = []): ContainerBuilder
    {
        $container = new ContainerBuilder(new ParameterBag([
            'kernel.debug' => $debug,
            'kernel.project_dir' => str_replace('%', '%%', $this->varDir),
            'kernel.share_dir' => str_replace('%', '%%', $this->varDir).'/shared',
            'kernel.bundles_metadata' => $bundles,
        ]));
        new AssetMapperBundle()->getContainerExtension()->load([$config], $container);

        return $container;
    }
}

class TestAssetMapperKernel extends AbstractKernel
{
    use KernelTrait;

    public function __construct(
        string $env,
        bool $debug,
        private readonly string $dir,
        private readonly bool $withHttpClient = true,
        private readonly array $assetMapperConfig = [],
    ) {
        parent::__construct($env, $debug);
    }

    public function getProjectDir(): string
    {
        return $this->dir;
    }

    public function registerBundles(): iterable
    {
        yield new AssetMapperBundle();
    }

    private function configureContainer(ContainerConfigurator $container): void
    {
        $container->parameters()->set('kernel.charset', 'UTF-8');
        $container->extension('asset_mapper', $this->assetMapperConfig);

        $services = $container->services();
        $services
            ->set('logger', NullLogger::class)
            ->set('request_stack', RequestStack::class)
            ->set('cache.system', ArrayAdapter::class)
            ->set('assets.empty_version_strategy', EmptyVersionStrategy::class)
            ->set('assets._default_package', Package::class)
                ->args([new Reference('assets.empty_version_strategy')])
            ->alias('test.asset_package', 'assets._default_package')->public()
            ->alias('test.asset_mapper', 'asset_mapper')->public()
            ->alias('test.cache', 'cache.asset_mapper')->public()
            ->alias('test.importmap_manager', 'asset_mapper.importmap.manager')->public()
            ->alias('test.importmap_resolver', 'asset_mapper.importmap.resolver')->public()
        ;

        if ($this->debug) {
            $services->alias('test.dev_server_subscriber', 'asset_mapper.dev_server_subscriber')->public();
        }

        if ($this->withHttpClient) {
            $services->set('http_client', MockHttpClient::class);
            $services->alias('test.http_client', 'http_client')->public();
        }
    }
}
