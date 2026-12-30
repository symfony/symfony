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
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\AssetMapper\Command\ImportMapOutdatedCommand;
use Symfony\Component\AssetMapper\ImportMap\ImportMapConfigReader;
use Symfony\Component\AssetMapper\ImportMap\ImportMapEntries;
use Symfony\Component\AssetMapper\ImportMap\ImportMapEntry;
use Symfony\Component\AssetMapper\ImportMap\ImportMapType;
use Symfony\Component\AssetMapper\ImportMap\ImportMapUpdateChecker;
use Symfony\Component\AssetMapper\ImportMap\PackageUpdateInfo;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;

class ImportMapOutdatedCommandTest extends TestCase
{
    #[DataProvider('provideNoOutdatedPackageCases')]
    public function testCommandWhenNoOutdatedPackages(string $display, ?string $format = null)
    {
        $updateChecker = $this->createStub(ImportMapUpdateChecker::class);
        $command = new ImportMapOutdatedCommand($updateChecker);

        $commandTester = new CommandTester($command);
        $commandTester->execute(\is_string($format) ? ['--format' => $format] : []);

        $commandTester->assertCommandIsSuccessful();
        $this->assertEquals($display, trim($commandTester->getDisplay(true)));
    }

    #[TestWith(['0.2.1', '0.2.2'])]
    #[TestWith(['0.3.0', '0.3.0'])]
    #[TestWith(['1.0.0-next.1', '1.0.0'])]
    public function testWantedVersionHonorsCompatibilityAndMinimumReleaseAge(string $current, string $wanted)
    {
        $reader = $this->createStub(ImportMapConfigReader::class);
        $reader->method('getEntries')->willReturn(new ImportMapEntries([
            ImportMapEntry::createRemote('example', ImportMapType::JS, 'example.js', $current, 'example', false),
        ]));
        $times = [
            '0.2.2' => '2026-01-01',
            '0.2.3' => '2026-01-20',
            '0.3.0' => '2026-01-01',
            '1.0.0' => '2026-01-01',
            '2.0.0' => '2026-01-01',
        ];
        $client = new MockHttpClient(new JsonMockResponse([
            'dist-tags' => ['latest' => '2.0.0'],
            'versions' => array_fill_keys(array_keys($times), []),
            'time' => $times,
        ]));
        $checker = new ImportMapUpdateChecker($reader, $client, new MockClock('2026-01-21'), 604800);
        $tester = new CommandTester(new ImportMapOutdatedCommand($checker));
        $tester->execute(['--format' => 'json']);

        $this->assertSame(1, $client->getRequestsCount());
        $row = json_decode($tester->getDisplay(), true, 512, \JSON_THROW_ON_ERROR)[0];
        $this->assertSame('2.0.0', $row['latest']);
        $this->assertSame($wanted, $row['wanted']);
    }

    #[TestWith(['1.0.0', '1.0.1', '1.1.0-beta.1', '1.0.1'])]
    #[TestWith(['1.0.0-beta.3', '1.0.0-beta.2', '2.0.0', '1.0.0-beta.3'])]
    public function testWantedVersionWithPrereleases(string $current, string $candidate, string $latest, string $wanted)
    {
        $reader = $this->createStub(ImportMapConfigReader::class);
        $reader->method('getEntries')->willReturn(new ImportMapEntries([
            ImportMapEntry::createRemote('example', ImportMapType::JS, 'example.js', $current, 'example', false),
        ]));
        $client = new MockHttpClient(new JsonMockResponse([
            'dist-tags' => ['latest' => $latest],
            'versions' => [$candidate => [], $latest => []],
        ]));
        $tester = new CommandTester(new ImportMapOutdatedCommand(new ImportMapUpdateChecker($reader, $client)));
        $tester->execute(['--format' => 'json']);

        $this->assertSame($wanted, json_decode($tester->getDisplay(), true, 512, \JSON_THROW_ON_ERROR)[0]['wanted']);
    }

    public function testCommandWithMarkupInJsonFormat()
    {
        $updateChecker = $this->createMock(ImportMapUpdateChecker::class);
        $updateChecker->expects($this->once())
            ->method('getAvailableUpdates')
            ->willReturn([
                'pkg<info>' => new PackageUpdateInfo('pkg<info>', '1.0.0', '2.0.0', PackageUpdateInfo::UPDATE_TYPE_MAJOR),
            ]);
        $command = new ImportMapOutdatedCommand($updateChecker);

        $commandTester = new CommandTester($command);
        $commandTester->execute(['--format' => 'json'], ['decorated' => true]);

        $this->assertSame(1, $commandTester->getStatusCode());
        $json = json_decode($commandTester->getDisplay(), true);
        $this->assertIsArray($json);
        $this->assertSame('pkg<info>', $json[0]['name']);
    }

    public function testCommandWithMarkupInTextFormat()
    {
        $updateChecker = $this->createMock(ImportMapUpdateChecker::class);
        $updateChecker->expects($this->once())
            ->method('getAvailableUpdates')
            ->willReturn([
                'pkg<info>' => new PackageUpdateInfo('pkg<info>', '1.0.0', '2.0.0', PackageUpdateInfo::UPDATE_TYPE_MAJOR),
            ]);
        $command = new ImportMapOutdatedCommand($updateChecker);

        $commandTester = new CommandTester($command);
        $commandTester->execute([], ['decorated' => false]);

        $this->assertSame(1, $commandTester->getStatusCode());
        $this->assertStringContainsString('pkg<info>', $commandTester->getDisplay());
    }

    public function testCommandWithInvalidUtf8InJsonFormat()
    {
        $updateChecker = $this->createMock(ImportMapUpdateChecker::class);
        $updateChecker->expects($this->once())
            ->method('getAvailableUpdates')
            ->willReturn([
                "pkg\xFF" => new PackageUpdateInfo("pkg\xFF", '1.0.0', '2.0.0', PackageUpdateInfo::UPDATE_TYPE_MAJOR),
            ]);

        $commandTester = new CommandTester(new ImportMapOutdatedCommand($updateChecker));
        $commandTester->execute(['--format' => 'json'], ['decorated' => false]);

        $this->assertSame("pkg\u{FFFD}", json_decode($commandTester->getDisplay(), true, 512, \JSON_THROW_ON_ERROR)[0]['name']);
    }

    /**
     * @return iterable<array{string, string|null}>
     */
    public static function provideNoOutdatedPackageCases(): iterable
    {
        yield 'default' => ['No updates found.', null];
        yield 'txt' => ['No updates found.', 'txt'];
        yield 'json' => ['[]', 'json'];
    }

    public function testCommandReportsTheVersionHeldBackByTheMinimumReleaseAge()
    {
        $updateChecker = $this->createStub(ImportMapUpdateChecker::class);
        $updateChecker->method('getMinimumReleaseAge')->willReturn(604800);
        $updateChecker->method('getAvailableUpdates')->willReturn([
            'bootstrap' => new PackageUpdateInfo('bootstrap', '5.3.1', '5.3.2', PackageUpdateInfo::UPDATE_TYPE_PATCH, '5.3.3', '5.3.2'),
        ]);

        $commandTester = new CommandTester(new ImportMapOutdatedCommand($updateChecker));
        $commandTester->execute([]);

        $display = $commandTester->getDisplay(true);
        $this->assertSame(Command::FAILURE, $commandTester->getStatusCode());
        $this->assertStringContainsString('Wanted', $display);
        $this->assertStringContainsString('Withheld', $display);
        $this->assertStringContainsString('"asset_mapper.minimum_release_age"', $display);
        $this->assertMatchesRegularExpression('/bootstrap\s+5\.3\.1\s+5\.3\.2\s+5\.3\.2\s+5\.3\.3/', $display);
    }

    public function testCommandListsAPackageWhoseOnlyUpdateIsHeldBack()
    {
        $updateChecker = $this->createStub(ImportMapUpdateChecker::class);
        $updateChecker->method('getMinimumReleaseAge')->willReturn(604800);
        $updateChecker->method('getAvailableUpdates')->willReturn([
            'bootstrap' => new PackageUpdateInfo('bootstrap', '5.3.1', '5.3.1', PackageUpdateInfo::UPDATE_TYPE_UP_TO_DATE, '5.3.2'),
        ]);

        $commandTester = new CommandTester(new ImportMapOutdatedCommand($updateChecker));
        $commandTester->execute([]);

        $commandTester->assertCommandIsSuccessful();
        $this->assertStringContainsString('5.3.2', $commandTester->getDisplay(true));
    }

    public function testCommandOmitsTheWithheldColumnWhenTheMinimumReleaseAgeIsDisabled()
    {
        $updateChecker = $this->createStub(ImportMapUpdateChecker::class);
        $updateChecker->method('getMinimumReleaseAge')->willReturn(0);
        $updateChecker->method('getAvailableUpdates')->willReturn([
            'bootstrap' => new PackageUpdateInfo('bootstrap', '5.3.1', '5.3.3', PackageUpdateInfo::UPDATE_TYPE_PATCH, null, '5.3.3'),
        ]);

        $commandTester = new CommandTester(new ImportMapOutdatedCommand($updateChecker));
        $commandTester->execute(['--format' => 'json']);

        $this->assertSame(
            [['name' => 'bootstrap', 'current' => '5.3.1', 'wanted' => '5.3.3', 'latest' => '5.3.3', 'latest-status' => 'semver-safe-update']],
            json_decode($commandTester->getDisplay(true), true)
        );
    }
}
