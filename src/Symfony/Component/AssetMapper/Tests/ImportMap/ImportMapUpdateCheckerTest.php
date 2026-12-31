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
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Bridge\PhpUnit\ClockMock;
use Symfony\Component\AssetMapper\ImportMap\ImportMapConfigReader;
use Symfony\Component\AssetMapper\ImportMap\ImportMapEntries;
use Symfony\Component\AssetMapper\ImportMap\ImportMapEntry;
use Symfony\Component\AssetMapper\ImportMap\ImportMapType;
use Symfony\Component\AssetMapper\ImportMap\ImportMapUpdateChecker;
use Symfony\Component\AssetMapper\ImportMap\ImportMapUpdateTarget;
use Symfony\Component\AssetMapper\ImportMap\PackageUpdateInfo;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\HttpClient\Response\MockResponse;

class ImportMapUpdateCheckerTest extends TestCase
{
    private const SEVEN_DAYS_IN_SECONDS = 604800;
    private const NOW = '2026-01-20T00:00:00Z';

    private ImportMapConfigReader $importMapConfigReader;
    private ImportMapUpdateChecker $updateChecker;

    protected function setUp(): void
    {
        $this->importMapConfigReader = $this->createStub(ImportMapConfigReader::class);
        $httpClient = new MockHttpClient();
        $httpClient->setResponseFactory(self::responseFactory(...));
        $this->updateChecker = new ImportMapUpdateChecker($this->importMapConfigReader, $httpClient);
    }

    public function testGetAvailableUpdates()
    {
        $this->importMapConfigReader->method('getEntries')->willReturn(new ImportMapEntries([
            '@hotwired/stimulus' => self::createRemoteEntry(
                importName: '@hotwired/stimulus',
                version: '3.2.1',
                packageSpecifier: '@hotwired/stimulus',
            ),
            'json5' => self::createRemoteEntry(
                importName: 'json5',
                version: '1.0.0',
                packageSpecifier: 'json5',
            ),
            'bootstrap' => self::createRemoteEntry(
                importName: 'bootstrap',
                version: '5.3.1',
                packageSpecifier: 'bootstrap',
            ),
            'bootstrap/dist/css/bootstrap.min.css' => self::createRemoteEntry(
                importName: 'bootstrap/dist/css/bootstrap.min.css',
                version: '5.3.1',
                type: ImportMapType::CSS,
                packageSpecifier: 'bootstrap',
            ),
            'lodash' => self::createRemoteEntry(
                importName: 'lodash',
                version: '4.17.21',
                packageSpecifier: 'lodash',
            ),
            // Local package won't appear in update list
            'app' => ImportMapEntry::createLocal(
                'app',
                ImportMapType::JS,
                'assets/app.js',
                false,
            ),
        ]));

        $updates = $this->updateChecker->getAvailableUpdates();

        $this->assertEquals([
            '@hotwired/stimulus' => new PackageUpdateInfo(
                '@hotwired/stimulus',
                '3.2.1',
                '4.0.1',
                'major'
            ),
            'json5' => new PackageUpdateInfo(
                'json5',
                '1.0.0',
                '1.2.0',
                'minor',
                null,
                '1.2.0'
            ),
            'bootstrap' => new PackageUpdateInfo(
                'bootstrap',
                '5.3.1',
                '5.3.2',
                'patch',
                null,
                '5.3.2'
            ),
            'bootstrap/dist/css/bootstrap.min.css' => new PackageUpdateInfo(
                'bootstrap',
                '5.3.1',
                '5.3.2',
                'patch',
                null,
                '5.3.2'
            ),
            'lodash' => new PackageUpdateInfo(
                'lodash',
                '4.17.21',
                '4.17.21',
                'up-to-date'
            ),
        ], $updates);
    }

    #[DataProvider('provideUpdateTargets')]
    public function testGetAvailableUpdatesWithTarget(string $version, ImportMapUpdateTarget $target, string $expectedVersion)
    {
        $this->importMapConfigReader->method('getEntries')->willReturn(new ImportMapEntries([
            self::createRemoteEntry('example', $version),
        ]));

        $httpClient = new MockHttpClient(new JsonMockResponse([
            'dist-tags' => ['latest' => '2.0.0'],
            'versions' => array_fill_keys(['0.0.3', '0.0.4', '0.4.2', '0.4.3', '0.5.0', '1.2.3', '1.2.4', '1.2.10', '1.3.0', '1.9.0', '1.9.9-rc.1', '2.0.0', '2.1.0-rc.1', '9.0.0'], []),
        ]));
        $checker = new ImportMapUpdateChecker($this->importMapConfigReader, $httpClient);
        $updates = $checker->getAvailableUpdates([], $target);

        $this->assertSame($expectedVersion, $updates['example']->latestVersion);
        $this->assertSame($version !== $expectedVersion, $updates['example']->hasUpdate());
        $this->assertNull($updates['example']->withheldVersion);
    }

    public static function provideUpdateTargets(): iterable
    {
        yield 'patch' => ['1.2.3', ImportMapUpdateTarget::PATCH, '1.2.10'];
        yield 'minor' => ['1.2.3', ImportMapUpdateTarget::MINOR, '1.9.0'];
        yield 'latest' => ['1.2.3', ImportMapUpdateTarget::LATEST, '2.0.0'];
        yield 'compatible' => ['1.2.3', ImportMapUpdateTarget::COMPATIBLE, '1.9.0'];
        yield 'zero major patch' => ['0.4.2', ImportMapUpdateTarget::PATCH, '0.4.3'];
        yield 'zero major minor' => ['0.4.2', ImportMapUpdateTarget::MINOR, '0.5.0'];
        yield 'zero major compatible' => ['0.4.2', ImportMapUpdateTarget::COMPATIBLE, '0.4.3'];
        yield 'zero minor patch' => ['0.0.3', ImportMapUpdateTarget::PATCH, '0.0.4'];
        yield 'zero minor minor' => ['0.0.3', ImportMapUpdateTarget::MINOR, '0.5.0'];
        yield 'zero minor compatible' => ['0.0.3', ImportMapUpdateTarget::COMPATIBLE, '0.0.3'];
        yield 'no matching update' => ['1.9.0', ImportMapUpdateTarget::PATCH, '1.9.0'];
        yield 'no downgrade' => ['3.0.0', ImportMapUpdateTarget::MINOR, '3.0.0'];
        yield 'prerelease to stable' => ['1.2.3-beta.1', ImportMapUpdateTarget::PATCH, '1.2.10'];
        yield 'build metadata' => ['1.2.3+build.1', ImportMapUpdateTarget::COMPATIBLE, '1.9.0'];
    }

    #[TestWith([ImportMapUpdateTarget::PATCH])]
    #[TestWith([ImportMapUpdateTarget::MINOR])]
    #[TestWith([ImportMapUpdateTarget::COMPATIBLE])]
    public function testUpdateTargetAllowsPrereleasesOfTheInstalledVersion(ImportMapUpdateTarget $target)
    {
        $this->importMapConfigReader->method('getEntries')->willReturn(new ImportMapEntries([
            self::createRemoteEntry('example', '2.0.0-beta.3'),
        ]));

        $checker = new ImportMapUpdateChecker($this->importMapConfigReader, new MockHttpClient(new JsonMockResponse([
            'dist-tags' => ['latest' => '2.0.0-beta.4'],
            'versions' => array_fill_keys(['1.9.0', '2.0.0-beta.3', '2.0.0-beta.4'], []),
        ])));
        $updates = $checker->getAvailableUpdates([], $target);

        $this->assertSame('2.0.0-beta.4', $updates['example']->latestVersion);
    }

    #[TestWith([ImportMapUpdateTarget::PATCH, '20.0.0', '19.0.1'])]
    #[TestWith([ImportMapUpdateTarget::MINOR, '20.0.0', '19.1.0'])]
    #[TestWith([ImportMapUpdateTarget::COMPATIBLE, '20.0.0', '19.1.0'])]
    #[TestWith([ImportMapUpdateTarget::COMPATIBLE, '19.0.0-canary-f1338f8080-20240426', '19.0.0-canary-f1338f8080-20240426'])]
    public function testUpdateTargetAcceptsAnyPrereleaseIdentifier(ImportMapUpdateTarget $target, string $latest, string $expectedVersion)
    {
        $this->importMapConfigReader->method('getEntries')->willReturn(new ImportMapEntries([
            self::createRemoteEntry('example', '19.0.0-canary-e3ebcd54b-20240405'),
        ]));

        $checker = new ImportMapUpdateChecker($this->importMapConfigReader, new MockHttpClient(new JsonMockResponse([
            'dist-tags' => ['latest' => $latest],
            'versions' => array_fill_keys(['18.3.1', '19.0.0-canary-e3ebcd54b-20240405', '19.0.0-canary-f1338f8080-20240426', '19.0.0', '19.0.1', '19.1.0', '20.0.0'], []),
        ])));
        $updates = $checker->getAvailableUpdates([], $target);

        $this->assertSame($expectedVersion, $updates['example']->latestVersion);
    }

    public function testUpdateTargetHonorsMinimumReleaseAge()
    {
        $this->importMapConfigReader->method('getEntries')->willReturn(new ImportMapEntries([
            self::createRemoteEntry('example', '1.2.3'),
        ]));

        $httpClient = new MockHttpClient(new JsonMockResponse([
            'dist-tags' => ['latest' => '2.0.0'],
            'versions' => array_fill_keys(['1.2.3', '1.2.4', '1.2.5', '1.3.0', '2.0.0'], []),
            'time' => [
                '1.2.3' => '2025-12-01T00:00:00Z',
                '1.2.4' => '2026-01-10T00:00:00Z',
                '1.2.5' => '2026-01-19T00:00:00Z',
                '1.3.0' => '2026-01-10T00:00:00Z',
                '2.0.0' => '2026-01-10T00:00:00Z',
            ],
        ]));
        $checker = new ImportMapUpdateChecker($this->importMapConfigReader, $httpClient, new MockClock(self::NOW), self::SEVEN_DAYS_IN_SECONDS);
        $updates = $checker->getAvailableUpdates([], ImportMapUpdateTarget::PATCH);

        $this->assertSame('1.2.4', $updates['example']->latestVersion);
        $this->assertSame('1.2.5', $updates['example']->withheldVersion);
    }

    public function testStringTargetDoesNotRequestMetadata()
    {
        $this->importMapConfigReader->method('getEntries')->willReturn(new ImportMapEntries());
        $httpClient = new MockHttpClient();
        $checker = new ImportMapUpdateChecker($this->importMapConfigReader, $httpClient);

        $this->expectException(\TypeError::class);
        $this->expectExceptionMessage('must be of type Symfony\Component\AssetMapper\ImportMap\ImportMapUpdateTarget, string given');

        try {
            $checker->getAvailableUpdates([], 'invalid');
        } finally {
            $this->assertSame(0, $httpClient->getRequestsCount());
        }
    }

    #[TestWith([true])]
    #[TestWith([false])]
    #[Group('time-sensitive')]
    public function testGetAvailableUpdatesHonorsMinimumReleaseAge(bool $withClock)
    {
        ClockMock::withClockMock((new \DateTimeImmutable(self::NOW))->getTimestamp());

        $this->importMapConfigReader->method('getEntries')->willReturn(new ImportMapEntries([
            'bootstrap' => self::createRemoteEntry(
                importName: 'bootstrap',
                version: '5.3.1',
                packageSpecifier: 'bootstrap',
            ),
        ]));

        // Boundary is NOW - 7 days = 2026-01-13: 5.3.3 (1 day old) is too recent, 5.3.2 (10 days old) wins
        // and 5.3.3 is reported as withheld.
        $httpClient = new MockHttpClient([
            new JsonMockResponse([
                'dist-tags' => ['latest' => '5.3.3'],
                'versions' => ['5.3.1' => [], '5.3.2' => [], '5.3.3' => []],
                'time' => [
                    'created' => '2024-01-01T00:00:00.000Z',
                    'modified' => self::NOW,
                    '5.3.1' => '2025-12-21T00:00:00Z',
                    '5.3.2' => '2026-01-10T00:00:00Z',
                    '5.3.3' => '2026-01-19T00:00:00Z',
                ],
            ]),
        ]);
        $updateChecker = new ImportMapUpdateChecker($this->importMapConfigReader, $httpClient, $withClock ? new MockClock(self::NOW) : null, self::SEVEN_DAYS_IN_SECONDS);

        $this->assertEquals([
            'bootstrap' => new PackageUpdateInfo(
                'bootstrap',
                '5.3.1',
                '5.3.2',
                'patch',
                '5.3.3',
                '5.3.2'
            ),
        ], $updateChecker->getAvailableUpdates());
    }

    public function testGetAvailableUpdatesSkipsPrereleasesAndUnpublishedVersions()
    {
        $this->importMapConfigReader->method('getEntries')->willReturn(new ImportMapEntries([
            'bootstrap' => self::createRemoteEntry(
                importName: 'bootstrap',
                version: '5.3.1',
                packageSpecifier: 'bootstrap',
            ),
        ]));

        // Newest eligible-by-age entries must all be rejected: 5.4.0 is inside the cooldown,
        // 5.4.0-rc.1 is a prerelease, 5.3.9-canary.1 is a prerelease that sorts BELOW latest
        // (which `parseStability()` alone would accept), 6.0.0-canary.1 sorts above the
        // declared latest, and 9.9.9 is unpublished. Only the stable 5.3.2 survives.
        $httpClient = new MockHttpClient([
            new JsonMockResponse([
                'dist-tags' => ['latest' => '5.4.0'],
                'versions' => ['5.3.1' => [], '5.3.2' => [], '5.3.9-canary.1' => [], '5.4.0' => [], '5.4.0-rc.1' => [], '6.0.0-canary.1' => []],
                'time' => [
                    'created' => '2024-01-01T00:00:00.000Z',
                    'modified' => self::NOW,
                    '5.3.1' => '2025-12-20T00:00:00Z',
                    '5.3.2' => '2025-12-25T00:00:00Z',
                    '5.3.9-canary.1' => '2026-01-01T00:00:00Z',
                    '5.4.0-rc.1' => '2026-01-02T00:00:00Z',
                    '6.0.0-canary.1' => '2026-01-03T00:00:00Z',
                    '9.9.9' => '2026-01-04T00:00:00Z', // unpublished: present in time, absent from versions
                    '5.4.0' => '2026-01-19T00:00:00Z', // stable but inside the cooldown window
                ],
            ]),
        ]);
        $updateChecker = new ImportMapUpdateChecker($this->importMapConfigReader, $httpClient, new MockClock(self::NOW), self::SEVEN_DAYS_IN_SECONDS);

        $this->assertEquals([
            'bootstrap' => new PackageUpdateInfo(
                'bootstrap',
                '5.3.1',
                '5.3.2',
                'patch',
                '5.4.0',
                '5.3.2'
            ),
        ], $updateChecker->getAvailableUpdates());
    }

    public function testGetAvailableUpdatesReportsPackageWithNoEligibleVersionAsUpToDateAndWarns()
    {
        $this->importMapConfigReader->method('getEntries')->willReturn(new ImportMapEntries([
            'bootstrap' => self::createRemoteEntry(
                importName: 'bootstrap',
                version: '5.3.1',
                packageSpecifier: 'bootstrap',
            ),
        ]));

        // Every published stable version is inside the cooldown window: nothing is eligible.
        $httpClient = new MockHttpClient([
            new JsonMockResponse([
                'dist-tags' => ['latest' => '5.3.2'],
                'versions' => ['5.3.1' => [], '5.3.2' => []],
                'time' => [
                    'created' => '2024-01-01T00:00:00.000Z',
                    'modified' => self::NOW,
                    '5.3.1' => '2026-01-18T00:00:00Z',
                    '5.3.2' => '2026-01-19T00:00:00Z',
                ],
            ]),
        ]);

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())
            ->method('warning')
            ->with($this->stringContains('minimum release age'), $this->arrayHasKey('package'));

        $updateChecker = new ImportMapUpdateChecker($this->importMapConfigReader, $httpClient, new MockClock(self::NOW), self::SEVEN_DAYS_IN_SECONDS, $logger);

        $this->assertEquals([
            'bootstrap' => new PackageUpdateInfo(
                'bootstrap',
                '5.3.1',
                '5.3.1',
                'up-to-date',
                '5.3.2'
            ),
        ], $updateChecker->getAvailableUpdates());
    }

    public function testGetAvailableUpdatesSkipsPackageWhenLatestTagIsMissing()
    {
        $this->importMapConfigReader->method('getEntries')->willReturn(new ImportMapEntries([
            'bootstrap' => self::createRemoteEntry(
                importName: 'bootstrap',
                version: '5.3.1',
                packageSpecifier: 'bootstrap',
            ),
        ]));

        // Without a declared `dist-tags.latest` there is no safe upper bound: skip the package.
        $httpClient = new MockHttpClient([
            new JsonMockResponse([
                'versions' => ['5.3.1' => [], '5.3.2' => []],
                'time' => [
                    'created' => '2024-01-01T00:00:00.000Z',
                    'modified' => self::NOW,
                    '5.3.1' => '2025-12-20T00:00:00Z',
                    '5.3.2' => '2025-12-25T00:00:00Z',
                ],
            ]),
        ]);
        $updateChecker = new ImportMapUpdateChecker($this->importMapConfigReader, $httpClient, new MockClock(self::NOW), self::SEVEN_DAYS_IN_SECONDS);

        $this->assertSame([], $updateChecker->getAvailableUpdates());
    }

    /**
     * @param ImportMapEntry[]    $entries
     * @param PackageUpdateInfo[] $expectedUpdateInfo
     */
    #[DataProvider('provideImportMapEntry')]
    public function testGetAvailableUpdatesForSinglePackage(array $entries, array $expectedUpdateInfo, ?\Exception $expectedException)
    {
        $this->importMapConfigReader->method('getEntries')->willReturn(new ImportMapEntries($entries));
        if (null !== $expectedException) {
            $this->expectException($expectedException::class);
            $this->updateChecker->getAvailableUpdates(\array_map(static fn ($entry) => $entry->importName, $entries));
        } else {
            $update = $this->updateChecker->getAvailableUpdates(\array_map(static fn ($entry) => $entry->importName, $entries));
            $this->assertEquals($expectedUpdateInfo, $update);
        }
    }

    public static function provideImportMapEntry(): iterable
    {
        yield [
            [self::createRemoteEntry(
                importName: '@hotwired/stimulus',
                version: '3.2.1',
                packageSpecifier: '@hotwired/stimulus',
            ),
            ],
            ['@hotwired/stimulus' => new PackageUpdateInfo(
                '@hotwired/stimulus',
                '3.2.1',
                '4.0.1',
                'major'
            ), ],
            null,
        ];
        yield [
            [
                self::createRemoteEntry(
                    importName: 'bootstrap/dist/css/bootstrap.min.css',
                    version: '5.3.1',
                    packageSpecifier: 'bootstrap',
                ),
            ],
            ['bootstrap/dist/css/bootstrap.min.css' => new PackageUpdateInfo(
                'bootstrap',
                '5.3.1',
                '5.3.2',
                'patch',
                null,
                '5.3.2'
            ), ],
            null,
        ];
        yield 'pre-release to pre-release' => [
            [self::createRemoteEntry('next-beta', '2.0.0-beta.3')],
            ['next-beta' => new PackageUpdateInfo('next-beta', '2.0.0-beta.3', '2.0.0-beta.4', 'patch')],
            null,
        ];
        yield 'pre-release without a dot to pre-release' => [
            [self::createRemoteEntry('next-beta-nodot', '5.0.0-beta1')],
            ['next-beta-nodot' => new PackageUpdateInfo('next-beta-nodot', '5.0.0-beta1', '5.0.0-beta2', 'patch')],
            null,
        ];
        yield 'pre-release to release' => [
            [self::createRemoteEntry('next-release', '2.0.0-beta.3')],
            ['next-release' => new PackageUpdateInfo('next-release', '2.0.0-beta.3', '2.0.0', 'patch', null, '2.0.0')],
            null,
        ];
        yield 'pre-release to a later patch' => [
            [self::createRemoteEntry('next-patch', '1.2.3-beta.1')],
            ['next-patch' => new PackageUpdateInfo('next-patch', '1.2.3-beta.1', '1.2.10', 'patch', null, '1.2.10')],
            null,
        ];
        yield 'pre-release named "preview" to release' => [
            [self::createRemoteEntry('next-preview', '11.0.0-preview.7.26381.103')],
            ['next-preview' => new PackageUpdateInfo('next-preview', '11.0.0-preview.7.26381.103', '11.0.0', 'patch', null, '11.0.0')],
            null,
        ];
        yield 'numeric pre-release to release' => [
            [self::createRemoteEntry('next-numeric', '1.2.3-1')],
            ['next-numeric' => new PackageUpdateInfo('next-numeric', '1.2.3-1', '1.2.3', 'patch', null, '1.2.3')],
            null,
        ];
        yield '0.x minor update' => [
            [self::createRemoteEntry('zero-minor', '0.186.0')],
            ['zero-minor' => new PackageUpdateInfo('zero-minor', '0.186.0', '0.187.0', 'major')],
            null,
        ];
        yield '0.x patch update' => [
            [self::createRemoteEntry('zero-patch', '0.186.0')],
            ['zero-patch' => new PackageUpdateInfo('zero-patch', '0.186.0', '0.186.1', 'patch', null, '0.186.1')],
            null,
        ];
        yield '0.0.x patch update' => [
            [self::createRemoteEntry('zero-zero-patch', '0.0.3')],
            ['zero-zero-patch' => new PackageUpdateInfo('zero-zero-patch', '0.0.3', '0.0.4', 'major')],
            null,
        ];
        yield [
            [
                self::createRemoteEntry(
                    importName: 'bootstrap',
                    version: 'not_a_version',
                    packageSpecifier: 'bootstrap',
                ),
            ],
            [],
            new \RuntimeException('Unable to get latest available version for package "bootstrap".'),
        ];
        yield [
            [
                self::createRemoteEntry(
                    importName: 'invalid_package_name',
                    version: '1.0.0',
                    packageSpecifier: 'invalid_package_name',
                ),
            ],
            [],
            new \RuntimeException('Unable to get latest available version for package "invalid_package_name".'),
        ];
    }

    private function responseFactory($method, $url): MockResponse
    {
        $this->assertSame('GET', $method);
        $map = [
            'https://registry.npmjs.org/@hotwired/stimulus' => new JsonMockResponse([
                'dist-tags' => ['latest' => '4.0.1'], // Major update
            ]),
            'https://registry.npmjs.org/json5' => new JsonMockResponse([
                'dist-tags' => ['latest' => '1.2.0'], // Minor update
            ]),
            'https://registry.npmjs.org/bootstrap' => new JsonMockResponse([
                'dist-tags' => ['latest' => '5.3.2'], // Patch update
            ]),
            'https://registry.npmjs.org/lodash' => new JsonMockResponse([
                'dist-tags' => ['latest' => '4.17.21'], // no update
            ]),
            'https://registry.npmjs.org/next-beta' => new JsonMockResponse([
                'dist-tags' => ['latest' => '2.0.0-beta.4'],
            ]),
            'https://registry.npmjs.org/next-beta-nodot' => new JsonMockResponse([
                'dist-tags' => ['latest' => '5.0.0-beta2'],
            ]),
            'https://registry.npmjs.org/next-release' => new JsonMockResponse([
                'dist-tags' => ['latest' => '2.0.0'],
            ]),
            'https://registry.npmjs.org/next-patch' => new JsonMockResponse([
                'dist-tags' => ['latest' => '1.2.10'],
            ]),
            'https://registry.npmjs.org/next-preview' => new JsonMockResponse([
                'dist-tags' => ['latest' => '11.0.0'],
            ]),
            'https://registry.npmjs.org/next-numeric' => new JsonMockResponse([
                'dist-tags' => ['latest' => '1.2.3'],
            ]),
            'https://registry.npmjs.org/zero-minor' => new JsonMockResponse([
                'dist-tags' => ['latest' => '0.187.0'],
            ]),
            'https://registry.npmjs.org/zero-patch' => new JsonMockResponse([
                'dist-tags' => ['latest' => '0.186.1'],
            ]),
            'https://registry.npmjs.org/zero-zero-patch' => new JsonMockResponse([
                'dist-tags' => ['latest' => '0.0.4'],
            ]),
        ];

        return $map[$url] ?? new MockResponse('Not found', ['http_code' => 404]);
    }

    private static function createRemoteEntry(string $importName, string $version, ImportMapType $type = ImportMapType::JS, ?string $packageSpecifier = null): ImportMapEntry
    {
        $packageSpecifier ??= $importName;

        return ImportMapEntry::createRemote($importName, $type, '/vendor/any-path.js', $version, $packageSpecifier, false);
    }
}
