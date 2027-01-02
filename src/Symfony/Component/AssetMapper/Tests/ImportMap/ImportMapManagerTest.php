<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\AssetMapper\Tests\ImportMap;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\AssetMapper\AssetMapperInterface;
use Symfony\Component\AssetMapper\Exception\RuntimeException;
use Symfony\Component\AssetMapper\ImportMap\ImportMapConfigReader;
use Symfony\Component\AssetMapper\ImportMap\ImportMapEntries;
use Symfony\Component\AssetMapper\ImportMap\ImportMapEntry;
use Symfony\Component\AssetMapper\ImportMap\ImportMapManager;
use Symfony\Component\AssetMapper\ImportMap\ImportMapType;
use Symfony\Component\AssetMapper\ImportMap\PackageRequireOptions;
use Symfony\Component\AssetMapper\ImportMap\RemotePackageDownloader;
use Symfony\Component\AssetMapper\ImportMap\Resolver\PackageResolverInterface;
use Symfony\Component\AssetMapper\ImportMap\Resolver\ResolvedImportMapPackage;
use Symfony\Component\AssetMapper\MappedAsset;
use Symfony\Component\Filesystem\Filesystem;

class ImportMapManagerTest extends TestCase
{
    private AssetMapperInterface $assetMapper;
    private PackageResolverInterface $packageResolver;
    private ImportMapConfigReader&MockObject $configReader;
    private RemotePackageDownloader $remotePackageDownloader;

    private Filesystem $filesystem;
    private static ?string $writableRoot = null;

    private static function getWritableRoot(): string
    {
        // a data provider needs it before setUp()
        return self::$writableRoot ??= sys_get_temp_dir().'/sf_asset-mapper_'.hash('xxh32', __FILE__);
    }

    protected function setUp(): void
    {
        $this->filesystem = new Filesystem();
        if (!file_exists(self::getWritableRoot().'/assets')) {
            $this->filesystem->mkdir(self::$writableRoot.'/assets');
        }
    }

    protected function tearDown(): void
    {
        $this->filesystem->remove(self::$writableRoot);
    }

    #[DataProvider('getRequirePackageTests')]
    public function testRequire(array $packages, int $expectedProviderPackageArgumentCount, array $resolvedPackages, array $expectedImportMap)
    {
        $this->packageResolver = $this->createMock(PackageResolverInterface::class);
        $manager = $this->createImportMapManager();
        // physical file we point to in one test
        $this->writeFile('assets/some_file.js', 'some file contents');

        $this->assetMapper
            ->method('getAssetFromSourcePath')
            ->willReturnCallback(static function (string $sourcePath) {
                if (str_ends_with($sourcePath, 'some_file.js')) {
                    // physical file we point to in one test
                    return new MappedAsset('some_file.js', $sourcePath);
                }

                return null;
            })
        ;

        $this->configReader
            ->method('convertPathToFilesystemPath')
            ->willReturnCallback(static function ($path) {
                if (str_ends_with($path, 'some_file.js')) {
                    return '/path/to/assets/some_file.js';
                }

                throw new \Exception(\sprintf('Unexpected path "%s"', $path));
            });
        $this->configReader
            ->method('convertFilesystemPathToPath')
            ->willReturnCallback(static function ($path) {
                return match ($path) {
                    '/path/to/assets/some_file.js' => './assets/some_file.js',
                    default => throw new \Exception(\sprintf('Unexpected path "%s"', $path)),
                };
            });
        $this->configReader->expects($this->once())
            ->method('getEntries')
            ->willReturn(new ImportMapEntries())
        ;

        $this->configReader->expects($this->once())
            ->method('writeEntries')
            ->with($this->callback(function (ImportMapEntries $entries) use ($expectedImportMap) {
                // assert the $entries look as expected
                $this->assertCount(\count($expectedImportMap), $entries);
                $simplifiedEntries = [];
                foreach ($entries as $entry) {
                    $simplifiedEntries[$entry->importName] = [
                        'path' => $entry->path,
                        'type' => $entry->type->value,
                        'entrypoint' => $entry->isEntrypoint,
                    ];
                    if ($entry->isRemotePackage()) {
                        $simplifiedEntries[$entry->importName]['version'] = $entry->version;
                        $simplifiedEntries[$entry->importName]['packageModuleSpecifier'] = $entry->packageModuleSpecifier;
                    }
                }

                $this->assertSame(array_keys($expectedImportMap), array_keys($simplifiedEntries));
                foreach ($expectedImportMap as $name => $expectedData) {
                    foreach ($expectedData as $key => $val) {
                        // correct windows paths for comparison
                        $actualPath = str_replace('\\', '/', $simplifiedEntries[$name][$key]);
                        $this->assertSame($val, $actualPath);
                    }
                }

                return true;
            }))
        ;

        $this->packageResolver->expects($this->exactly(0 === $expectedProviderPackageArgumentCount ? 0 : 1))
            ->method('resolvePackages')
            ->with($this->callback(static fn (array $packages) => \count($packages) === $expectedProviderPackageArgumentCount))
            ->willReturn($resolvedPackages)
        ;

        $manager->require($packages);
    }

    public static function getRequirePackageTests(): iterable
    {
        yield 'require single lodash package' => [
            'packages' => [new PackageRequireOptions('lodash')],
            'expectedProviderPackageArgumentCount' => 1,
            'resolvedPackages' => [
                self::resolvedPackage('lodash', '1.2.3'),
            ],
            'expectedImportMap' => [
                'lodash' => [
                    'version' => '1.2.3',
                ],
            ],
        ];

        yield 'require two packages' => [
            'packages' => [new PackageRequireOptions('lodash'), new PackageRequireOptions('cowsay')],
            'expectedProviderPackageArgumentCount' => 2,
            'resolvedPackages' => [
                self::resolvedPackage('lodash', '1.2.3'),
                self::resolvedPackage('cowsay', '4.5.6'),
            ],
            'expectedImportMap' => [
                'lodash' => [
                    'version' => '1.2.3',
                ],
                'cowsay' => [
                    'version' => '4.5.6',
                ],
            ],
        ];

        yield 'single_package_that_returns_as_two' => [
            'packages' => [new PackageRequireOptions('lodash')],
            'expectedProviderPackageArgumentCount' => 1,
            'resolvedPackages' => [
                self::resolvedPackage('lodash', '1.2.3'),
                self::resolvedPackage('lodash-dependency', '9.8.7'),
            ],
            'expectedImportMap' => [
                'lodash' => [
                    'version' => '1.2.3',
                ],
                'lodash-dependency' => [
                    'version' => '9.8.7',
                ],
            ],
        ];

        yield 'single_package_with_version_constraint' => [
            'packages' => [new PackageRequireOptions('lodash', '^1.2.3')],
            'expectedProviderPackageArgumentCount' => 1,
            'resolvedPackages' => [
                self::resolvedPackage('lodash', '1.2.7'),
            ],
            'expectedImportMap' => [
                'lodash' => [
                    'version' => '1.2.7',
                ],
            ],
        ];

        yield 'single_package_with_a_path' => [
            'packages' => [new PackageRequireOptions('some/module', path: self::getWritableRoot().'/assets/some_file.js')],
            'expectedProviderPackageArgumentCount' => 0,
            'resolvedPackages' => [],
            'expectedImportMap' => [
                'some/module' => [
                    // converted to relative path
                    'path' => './assets/some_file.js',
                ],
            ],
        ];
    }

    #[DataProvider('provideEntriesNamedLikeADependency')]
    public function testRequireKeepsTheEntriesNamedLikeADependency(ImportMapEntry $vueEntry)
    {
        $this->packageResolver = $this->createStub(PackageResolverInterface::class);
        $this->packageResolver->method('resolvePackages')->willReturn([
            self::resolvedPackage('vue-router', '4.5.1'),
            self::resolvedPackage('vue', '3.5.13'),
            self::resolvedPackage('@vue/devtools-api', '6.6.4'),
        ]);
        $manager = $this->createImportMapManager();
        $this->mockImportMap([$vueEntry]);

        $this->configReader->expects($this->once())
            ->method('writeEntries')
            ->with($this->callback(function (ImportMapEntries $entries) use ($vueEntry) {
                $this->assertCount(3, $entries);
                $this->assertSame($vueEntry, $entries->get('vue'));

                return true;
            }))
        ;

        $addedEntries = $manager->require([new PackageRequireOptions('vue-router')]);

        $this->assertSame(['vue-router', '@vue/devtools-api'], array_column($addedEntries, 'importName'));
    }

    public static function provideEntriesNamedLikeADependency(): iterable
    {
        yield 'another file of the package' => [self::createRemoteEntry('vue', '3.5.13', null, ImportMapType::JS, 'vue/dist/vue.esm-bundler.js')];
        yield 'local file' => [self::createLocalEntry('vue', './assets/vue.js')];
        yield 'local file with the same logical path' => [self::createLocalEntry('vue', 'vue')];
    }

    public function testUpdateKeepsTheEntriesNamedLikeADependency()
    {
        $this->packageResolver = $this->createStub(PackageResolverInterface::class);
        $this->packageResolver->method('resolvePackages')->willReturn([
            new ResolvedImportMapPackage(new PackageRequireOptions('vue/dist/vue.esm-bundler.js', null, 'vue'), '3.5.14', ImportMapType::JS),
            self::resolvedPackage('vue-router', '4.5.1'),
            self::resolvedPackage('vue', '3.5.13'),
        ]);
        $manager = $this->createImportMapManager();
        $this->mockImportMap([
            self::createRemoteEntry('vue', '3.5.13', null, ImportMapType::JS, 'vue/dist/vue.esm-bundler.js'),
            self::createRemoteEntry('vue-router', '4.5.0'),
        ]);

        $this->configReader->expects($this->once())
            ->method('writeEntries')
            ->with($this->callback(function (ImportMapEntries $entries) {
                $this->assertCount(2, $entries);
                $this->assertSame('vue/dist/vue.esm-bundler.js', $entries->get('vue')->packageModuleSpecifier);
                $this->assertSame('3.5.14', $entries->get('vue')->version);

                return true;
            }))
        ;

        $manager->update();
    }

    public function testRequireReplacesTheEntryOfARequiredPackage()
    {
        $this->packageResolver = $this->createStub(PackageResolverInterface::class);
        $this->packageResolver->method('resolvePackages')->willReturn([self::resolvedPackage('vue', '3.5.13')]);
        $manager = $this->createImportMapManager();
        $this->mockImportMap([self::createRemoteEntry('vue', '3.5.13', null, ImportMapType::JS, 'vue/dist/vue.esm-bundler.js')]);

        $this->configReader->expects($this->once())
            ->method('writeEntries')
            ->with($this->callback(function (ImportMapEntries $entries) {
                $this->assertSame('vue', $entries->get('vue')->packageModuleSpecifier);

                return true;
            }))
        ;

        $manager->require([new PackageRequireOptions('vue')]);
    }

    public function testRemove()
    {
        $manager = $this->createImportMapManager();
        $this->mockImportMap([
            self::createRemoteEntry('lodash', version: '1.2.3', path: '/vendor/lodash.js'),
            self::createRemoteEntry('cowsay', version: '4.5.6', path: '/vendor/cowsay.js'),
            self::createRemoteEntry('chance', version: '7.8.9', path: '/vendor/chance.js'),
            self::createLocalEntry('app', path: './app.js'),
            self::createLocalEntry('other', path: './other.js'),
        ]);

        $this->configReader->expects($this->once())
            ->method('writeEntries')
            ->with($this->callback(function (ImportMapEntries $entries) {
                $this->assertCount(3, $entries);
                $this->assertTrue($entries->has('lodash'));
                $this->assertTrue($entries->has('chance'));
                $this->assertTrue($entries->has('other'));

                return true;
            }))
        ;

        $manager->remove(['cowsay', 'app']);
    }

    public function testRemoveLocalEntryAndTheEntryItImports()
    {
        $manager = $this->createImportMapManager();
        $entries = new ImportMapEntries([
            self::createLocalEntry('app', './app.js'),
            self::createRemoteEntry('sortable/sortable.min.css', '1.0.0', '/vendor/sortable.min.css', ImportMapType::CSS),
        ]);
        $this->configReader->method('getEntries')->willReturn($entries);
        $this->assetMapper
            ->method('getAsset')
            ->willReturnCallback(static function (string $path) use ($entries) {
                if ('./app.js' === $path && !$entries->has('sortable/sortable.min.css')) {
                    throw new RuntimeException('Unable to find asset "sortable/sortable.min.css" imported from "app.js".');
                }

                return new MappedAsset(basename($path), $path);
            })
        ;

        $this->configReader->expects($this->once())
            ->method('writeEntries')
            ->with($this->callback(function (ImportMapEntries $entries) {
                $this->assertCount(0, $entries);

                return true;
            }))
        ;

        $manager->remove(['app', 'sortable/sortable.min.css']);
    }

    #[DataProvider('provideRemovedPackagesNotFound')]
    public function testRemoveKeepsDownloadedFilesWhenAPackageIsNotFound(array $packages, string $notFoundPackage)
    {
        $manager = $this->createImportMapManager();
        $this->writeFile('assets/vendor/lodash.js', 'lodash contents');
        $this->assetMapper
            ->method('getAsset')
            ->willReturnCallback(static fn (string $path) => new MappedAsset(basename($path), $path))
        ;
        $this->mockImportMap([
            self::createRemoteEntry('lodash', '1.2.3', self::$writableRoot.'/assets/vendor/lodash.js'),
        ]);

        $this->configReader->expects($this->never())->method('writeEntries');

        try {
            $manager->remove($packages);
            $this->fail('An exception should have been thrown.');
        } catch (\InvalidArgumentException $e) {
            $this->assertSame(\sprintf('Package "%s" listed for removal was not found in "importmap.php".', $notFoundPackage), $e->getMessage());
        }

        $this->assertFileExists(self::$writableRoot.'/assets/vendor/lodash.js');
    }

    public static function provideRemovedPackagesNotFound(): iterable
    {
        yield 'unknown package' => [['lodash', 'cowsay'], 'cowsay'];
        yield 'package listed twice' => [['lodash', 'lodash'], 'lodash'];
    }

    public function testRemoveOnlyDeletesDownloadedFiles()
    {
        $manager = $this->createImportMapManager();
        $this->writeFile('assets/app.js', 'app contents');
        $this->writeFile('vendor/symfony/stimulus-bundle/assets/dist/loader.js', 'loader contents');
        $this->writeFile('assets/vendor/lodash.js', 'lodash contents');
        $this->assetMapper
            ->method('getAssetFromSourcePath')
            ->willReturnCallback(static fn (string $sourcePath) => new MappedAsset(basename($sourcePath), $sourcePath))
        ;
        $this->configReader
            ->method('convertPathToFilesystemPath')
            ->willReturnCallback(static fn (string $path) => str_starts_with($path, './') ? self::$writableRoot.substr($path, 1) : $path)
        ;
        $this->mockImportMap([
            self::createLocalEntry('app', './assets/app.js'),
            self::createLocalEntry('@symfony/stimulus-bundle', './vendor/symfony/stimulus-bundle/assets/dist/loader.js'),
            self::createRemoteEntry('lodash', '1.2.3', self::$writableRoot.'/assets/vendor/lodash.js'),
        ]);

        $this->configReader->expects($this->once())->method('writeEntries');

        $manager->remove(['app', '@symfony/stimulus-bundle', 'lodash']);

        $this->assertFileExists(self::$writableRoot.'/assets/app.js');
        $this->assertFileExists(self::$writableRoot.'/vendor/symfony/stimulus-bundle/assets/dist/loader.js');
        $this->assertFileDoesNotExist(self::$writableRoot.'/assets/vendor/lodash.js');
    }

    public function testUpdateAll()
    {
        $this->packageResolver = $this->createMock(PackageResolverInterface::class);
        $manager = $this->createImportMapManager();
        $this->mockImportMap([
            self::createRemoteEntry('lodash', version: '1.2.3', path: '/vendor/lodash.js'),
            self::createRemoteEntry('bootstrap', version: '5.1.3', path: '/vendor/bootstrap.js'),
            self::createLocalEntry('app', path: 'app.js'),
        ]);

        $this->packageResolver->expects($this->once())
            ->method('resolvePackages')
            ->with($this->callback(function ($packages) {
                $this->assertInstanceOf(PackageRequireOptions::class, $packages[0]);
                /* @var PackageRequireOptions[] $packages */
                $this->assertCount(2, $packages);

                $this->assertSame('lodash', $packages[0]->packageModuleSpecifier);
                $this->assertSame('bootstrap', $packages[1]->packageModuleSpecifier);

                return true;
            }))
            ->willReturn([
                self::resolvedPackage('lodash', '1.2.9'),
                self::resolvedPackage('bootstrap', '5.2.3'),
            ])
        ;

        $this->configReader->expects($this->once())
            ->method('writeEntries')
            ->with($this->callback(function (ImportMapEntries $entries) {
                $this->assertCount(3, $entries);
                $this->assertTrue($entries->has('lodash'));
                $this->assertTrue($entries->has('bootstrap'));
                $this->assertTrue($entries->has('app'));

                $this->assertSame('1.2.9', $entries->get('lodash')->version);
                $this->assertSame('5.2.3', $entries->get('bootstrap')->version);

                return true;
            }))
        ;

        $manager->update();
    }

    public function testUpdateKeepsDownloadedFilesWhenResolvingFails()
    {
        $this->packageResolver = $this->createMock(PackageResolverInterface::class);
        $manager = $this->createImportMapManager();
        $this->writeFile('assets/vendor/lodash.js', 'lodash contents');
        $this->writeFile('assets/vendor/bootstrap.css', 'bootstrap contents');
        $this->assetMapper
            ->method('getAsset')
            ->willReturnCallback(static fn (string $path) => new MappedAsset(basename($path), $path))
        ;
        $this->mockImportMap([
            self::createRemoteEntry('lodash', '1.2.3', self::$writableRoot.'/assets/vendor/lodash.js'),
            self::createRemoteEntry('bootstrap/bootstrap.css', '5.1.3', self::$writableRoot.'/assets/vendor/bootstrap.css', ImportMapType::CSS),
        ]);

        $this->packageResolver->expects($this->once())
            ->method('resolvePackages')
            ->willThrowException(new RuntimeException('Error 404 requiring packages from jsDelivr for "bootstrap/bootstrap.css".'))
        ;
        $this->configReader->expects($this->never())->method('writeEntries');

        try {
            $manager->update();
            $this->fail('An exception should have been thrown.');
        } catch (RuntimeException $e) {
            $this->assertSame('Error 404 requiring packages from jsDelivr for "bootstrap/bootstrap.css".', $e->getMessage());
        }

        $this->assertFileExists(self::$writableRoot.'/assets/vendor/lodash.js');
        $this->assertFileExists(self::$writableRoot.'/assets/vendor/bootstrap.css');
    }

    public function testUpdateWithSpecificPackages()
    {
        $this->packageResolver = $this->createMock(PackageResolverInterface::class);
        $this->remotePackageDownloader = $this->createMock(RemotePackageDownloader::class);
        $manager = $this->createImportMapManager();
        $this->mockImportMap([
            self::createRemoteEntry('lodash', version: '1.2.3'),
            self::createRemoteEntry('cowsay', version: '4.5.6'),
            self::createRemoteEntry('bootstrap', version: '5.1.3'),
            self::createLocalEntry('app', path: 'app.js'),
        ]);

        $this->packageResolver->expects($this->once())
            ->method('resolvePackages')
            ->willReturn([
                self::resolvedPackage('cowsay', '4.5.9'),
            ])
        ;

        $this->remotePackageDownloader->expects($this->once())
            ->method('downloadPackages');
        $this->configReader->expects($this->once())
            ->method('writeEntries')
            ->with($this->callback(function (ImportMapEntries $entries) {
                $this->assertCount(4, $entries);

                $this->assertSame('1.2.3', $entries->get('lodash')->version);
                $this->assertSame('4.5.9', $entries->get('cowsay')->version);

                return true;
            }))
        ;

        $manager->update(['cowsay']);
    }

    public function testUpdatePackageUpdatesAllItsEntries()
    {
        $this->packageResolver = $this->createMock(PackageResolverInterface::class);
        $manager = $this->createImportMapManager();
        $this->mockImportMap([
            self::createRemoteEntry('bootstrap/js/dist/modal.js', version: '5.1.3'),
            self::createRemoteEntry('bootstrap/dist/css/bootstrap.min.css', version: '5.1.3', type: ImportMapType::CSS),
            self::createRemoteEntry('bs', version: '5.1.3', packageSpecifier: 'bootstrap'),
            self::createRemoteEntry('bootstrap-icons', version: '1.10.0'),
            self::createRemoteEntry('@acme/bootstrap', version: '1.0.0'),
            self::createLocalEntry('app', path: 'app.js'),
        ]);

        $this->packageResolver->expects($this->once())
            ->method('resolvePackages')
            ->willReturnCallback(static fn (array $packages) => \array_map(static fn (PackageRequireOptions $package) => new ResolvedImportMapPackage($package, '5.3.8', ImportMapType::JS), $packages))
        ;
        $this->configReader->expects($this->once())
            ->method('writeEntries')
            ->with($this->callback(function (ImportMapEntries $entries) {
                $this->assertSame('5.3.8', $entries->get('bootstrap/js/dist/modal.js')->version);
                $this->assertSame('5.3.8', $entries->get('bootstrap/dist/css/bootstrap.min.css')->version);
                $this->assertSame('5.3.8', $entries->get('bs')->version);
                $this->assertSame('1.10.0', $entries->get('bootstrap-icons')->version);
                $this->assertSame('1.0.0', $entries->get('@acme/bootstrap')->version);

                return true;
            }))
        ;

        $manager->update(['bootstrap']);
    }

    #[DataProvider('provideUpdatesOfPackagesThatAreNotFound')]
    public function testUpdateFailsWhenAPackageIsNotFound(array $packages, string $notFoundPackage)
    {
        $this->packageResolver = $this->createMock(PackageResolverInterface::class);
        $manager = $this->createImportMapManager();
        $this->mockImportMap([
            self::createRemoteEntry('bootstrap', version: '5.1.3'),
            self::createRemoteEntry('icons', version: '1.10.0', packageSpecifier: 'bootstrap-icons'),
            self::createLocalEntry('app', path: 'app.js'),
        ]);

        $this->packageResolver->expects($this->never())->method('resolvePackages');
        $this->configReader->expects($this->never())->method('writeEntries');

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage(\sprintf('Package "%s" listed for update was not found in "importmap.php".', $notFoundPackage));

        $manager->update($packages);
    }

    public static function provideUpdatesOfPackagesThatAreNotFound(): iterable
    {
        yield 'unknown package' => [['bootstrap', 'icons', 'bootstrap-icons', 'lodash'], 'lodash'];
        yield 'local entry' => [['app'], 'app'];
    }

    #[DataProvider('getPackageNameTests')]
    public function testParsePackageName(string $packageName, array $expectedReturn)
    {
        $parsed = ImportMapManager::parsePackageName($packageName);
        $this->assertIsArray($parsed);

        // remove integer keys - they're noise
        $parsed = array_filter($parsed, static fn ($key) => !\is_int($key), \ARRAY_FILTER_USE_KEY);
        $this->assertEquals($expectedReturn, $parsed);

        $parsedWithAlias = ImportMapManager::parsePackageName($packageName.'=some_alias');
        $this->assertIsArray($parsedWithAlias);
        $parsedWithAlias = array_filter($parsedWithAlias, static fn ($key) => !\is_int($key), \ARRAY_FILTER_USE_KEY);
        $expectedReturnWithAlias = $expectedReturn + ['alias' => 'some_alias'];
        $this->assertEquals($expectedReturnWithAlias, $parsedWithAlias, 'Asserting with alias');
    }

    public static function getPackageNameTests(): iterable
    {
        yield 'simple' => [
            'lodash',
            [
                'package' => 'lodash',
            ],
        ];

        yield 'with_version_constraint' => [
            'lodash@^1.2.3',
            [
                'package' => 'lodash',
                'version' => '^1.2.3',
            ],
        ];

        yield 'with_version_constraint_containing_spaces' => [
            'lodash@^1.2.3 || ^2.0',
            [
                'package' => 'lodash',
                'version' => '^1.2.3 || ^2.0',
            ],
        ];

        yield 'namespaced_package_simple' => [
            '@hotwired/stimulus',
            [
                'package' => '@hotwired/stimulus',
            ],
        ];

        yield 'namespaced_package_with_version_constraint' => [
            '@hotwired/stimulus@^1.2.3',
            [
                'package' => '@hotwired/stimulus',
                'version' => '^1.2.3',
            ],
        ];

        yield 'namespaced_package_with_version_constraint_containing_spaces' => [
            '@hotwired/turbo@^7.1.0 || ^8.0',
            [
                'package' => '@hotwired/turbo',
                'version' => '^7.1.0 || ^8.0',
            ],
        ];

        yield 'namespaced_package_with_version_constraint_without_spaces_around_operator' => [
            '@hotwired/turbo@^7.1.0||^8.0',
            [
                'package' => '@hotwired/turbo',
                'version' => '^7.1.0||^8.0',
            ],
        ];
    }

    public function testUpdatePreservesEntrypointStatus()
    {
        $this->packageResolver = $this->createMock(PackageResolverInterface::class);
        $manager = $this->createImportMapManager();

        $this->mockImportMap([
            self::createRemoteEntry('my_entrypoint', version: '1.0.0', isEntrypoint: true),
            self::createRemoteEntry('standard_lib', version: '2.0.0', isEntrypoint: false),
        ]);

        $this->packageResolver->expects($this->once())
            ->method('resolvePackages')
            ->willReturn([
                self::resolvedPackage('my_entrypoint', '1.0.1', isEntrypoint: true),
                self::resolvedPackage('standard_lib', '2.1.0'),
            ]);

        $this->configReader->expects($this->once())
            ->method('writeEntries')
            ->with($this->callback(function (ImportMapEntries $entries) {
                $this->assertTrue($entries->get('my_entrypoint')->isEntrypoint, 'Entrypoint status lost!');
                $this->assertFalse($entries->get('standard_lib')->isEntrypoint);

                return true;
            }));

        $manager->update();
    }

    private function createImportMapManager(): ImportMapManager
    {
        $this->assetMapper = $this->createStub(AssetMapperInterface::class);
        $this->configReader = $this->createMock(ImportMapConfigReader::class);
        $this->packageResolver ??= $this->createStub(PackageResolverInterface::class);
        $this->remotePackageDownloader ??= $this->createStub(RemotePackageDownloader::class);

        // mock this to behave like normal
        $this->configReader
            ->method('createRemoteEntry')
            ->willReturnCallback(static function (string $importName, ImportMapType $type, string $version, string $packageModuleSpecifier, bool $isEntrypoint) {
                $path = '/path/to/vendor/'.$packageModuleSpecifier.'.js';

                return ImportMapEntry::createRemote($importName, $type, $path, $version, $packageModuleSpecifier, $isEntrypoint);
            });

        return new ImportMapManager(
            $this->assetMapper,
            $this->configReader,
            $this->remotePackageDownloader,
            $this->packageResolver,
        );
    }

    private static function resolvedPackage(string $packageName, string $version, ImportMapType $type = ImportMapType::JS, bool $isEntrypoint = false)
    {
        return new ResolvedImportMapPackage(
            new PackageRequireOptions($packageName, entrypoint: $isEntrypoint),
            $version,
            $type,
        );
    }

    private function mockImportMap(array $importMapEntries): void
    {
        $this->configReader
            ->method('getEntries')
            ->willReturn(new ImportMapEntries($importMapEntries))
        ;
    }

    private function writeFile(string $filename, string $content): void
    {
        $this->filesystem->dumpFile(self::$writableRoot.'/'.$filename, $content);
    }

    private static function createLocalEntry(string $importName, string $path, ImportMapType $type = ImportMapType::JS, bool $isEntrypoint = false): ImportMapEntry
    {
        return ImportMapEntry::createLocal($importName, $type, $path, $isEntrypoint);
    }

    private static function createRemoteEntry(string $importName, string $version, ?string $path = null, ImportMapType $type = ImportMapType::JS, ?string $packageSpecifier = null, bool $isEntrypoint = false): ImportMapEntry
    {
        $packageSpecifier ??= $importName;
        $path ??= '/vendor/any-path.js';

        return ImportMapEntry::createRemote($importName, $type, $path, $version, $packageSpecifier, $isEntrypoint);
    }
}
