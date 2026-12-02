<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\AssetMapper\Tests\Command;

use PHPUnit\Framework\Attributes\BackupGlobals;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\IgnoreDeprecations;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\AssetMapper\AssetMapperInterface;
use Symfony\Component\AssetMapper\Command\ImportMapUpdateCommand;
use Symfony\Component\AssetMapper\ImportMap\ImportMapConfigReader;
use Symfony\Component\AssetMapper\ImportMap\ImportMapManager;
use Symfony\Component\AssetMapper\ImportMap\ImportMapUpdateChecker;
use Symfony\Component\AssetMapper\ImportMap\ImportMapUpdateTarget;
use Symfony\Component\AssetMapper\ImportMap\ImportMapVersionChecker;
use Symfony\Component\AssetMapper\ImportMap\PackageVersionProblem;
use Symfony\Component\AssetMapper\ImportMap\RemotePackageDownloader;
use Symfony\Component\AssetMapper\ImportMap\RemotePackageStorage;
use Symfony\Component\AssetMapper\ImportMap\Resolver\JsDelivrEsmResolver;
use Symfony\Component\Console\Tester\CommandCompletionTester;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\HttpClient\Response\MockResponse;

class ImportMapUpdateCommandTest extends TestCase
{
    #[DataProvider('provideTargets')]
    public function testUpdateWithTarget(string $target)
    {
        $manager = $this->createMock(ImportMapManager::class);
        $manager->expects($this->once())->method('update')->with(['bootstrap'], ImportMapUpdateTarget::from($target))->willReturn([]);

        $tester = new CommandTester(new ImportMapUpdateCommand($manager, $this->createStub(ImportMapVersionChecker::class)));
        $tester->execute(['packages' => ['bootstrap'], '--target' => $target]);

        $tester->assertCommandIsSuccessful();
        $this->assertStringNotContainsString('Not passing "--target" is deprecated.', $tester->getDisplay());
    }

    public static function provideTargets(): iterable
    {
        yield ['patch'];
        yield ['minor'];
        yield ['latest'];
        yield ['compatible'];
    }

    #[IgnoreDeprecations]
    public function testOmittingTargetIsDeprecated()
    {
        $this->expectUserDeprecationMessage('Since symfony/asset-mapper 8.3: Not passing the "--target" option to the "importmap:update" command is deprecated. Its default will change from "latest" to "compatible" in Symfony 9.0.');

        $manager = $this->createMock(ImportMapManager::class);
        $manager->expects($this->once())->method('update')->with([], ImportMapUpdateTarget::LATEST)->willReturn([]);

        $tester = new CommandTester(new ImportMapUpdateCommand($manager, $this->createStub(ImportMapVersionChecker::class)));
        $tester->execute([]);

        $tester->assertCommandIsSuccessful();
        $output = preg_replace('/\s+/', ' ', $tester->getDisplay());
        $this->assertStringContainsString('[WARNING]', $output);
        $this->assertStringContainsString('Not passing "--target" is deprecated.', $output);
        $this->assertStringContainsString('--target=latest', $output);
        $this->assertStringContainsString('--target=compatible', $output);
        $this->assertStringContainsString('Symfony 9.0', $output);
    }

    public function testInvalidTargetDoesNotUpdatePackages()
    {
        $manager = $this->createMock(ImportMapManager::class);
        $manager->expects($this->never())->method('update');

        $tester = new CommandTester(new ImportMapUpdateCommand($manager, $this->createStub(ImportMapVersionChecker::class)));

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid update target "invalid". Expected "patch", "minor", "latest" or "compatible".');

        $tester->execute(['--target' => 'invalid']);
    }

    public function testCompleteTargets()
    {
        $tester = new CommandCompletionTester(new ImportMapUpdateCommand($this->createStub(ImportMapManager::class), $this->createStub(ImportMapVersionChecker::class)));

        $this->assertSame(['patch', 'minor', 'latest', 'compatible'], $tester->complete(['--target', '']));
    }

    #[TestWith(['patch', '1.2.4'])]
    #[TestWith(['minor', '1.3.0'])]
    #[TestWith(['latest', '2.0.0'])]
    #[TestWith(['compatible', '1.3.0'])]
    public function testUpdateWritesSelectedVersion(string $target, string $expectedVersion)
    {
        $directory = sys_get_temp_dir().'/sf_asset-mapper_'.hash('xxh32', __FILE__).'/'.$target;
        $filesystem = new Filesystem();
        $filesystem->mkdir($directory);
        $originalMap = [
            'app' => ['path' => './app.js', 'entrypoint' => true],
            'alias' => ['version' => '1.2.3', 'package_specifier' => 'example/dist/index.js', 'entrypoint' => true, 'esm' => false],
            'example/dist/style.css' => ['version' => '1.2.3', 'type' => 'css'],
        ];
        file_put_contents($directory.'/importmap.php', '<?php return '.var_export($originalMap, true).';');

        try {
            $storage = new RemotePackageStorage($directory.'/vendor');
            $reader = new ImportMapConfigReader($directory.'/importmap.php', $storage);
            $httpClient = new MockHttpClient(function (string $method, string $url) use ($target, $expectedVersion) {
                $this->assertSame('GET', $method);

                if (str_starts_with($url, 'https://data.jsdelivr.com/')) {
                    $this->assertSame('https://data.jsdelivr.com/v1/packages/npm/example/resolved'.('latest' === $target ? '' : '?specifier='.$expectedVersion), $url);

                    return new JsonMockResponse(['version' => $expectedVersion]);
                }

                $this->assertStringStartsWith('https://cdn.jsdelivr.net/npm/example@'.$expectedVersion.'/dist/', $url);

                return str_ends_with($url, '.css')
                    ? new MockResponse('body {}', ['response_headers' => ['content-type' => 'text/css']])
                    : new MockResponse('export default "'.$expectedVersion.'";', ['response_headers' => ['content-type' => 'application/javascript']]);
            });
            $resolver = new JsDelivrEsmResolver($httpClient);
            $downloader = new RemotePackageDownloader($storage, $reader, $resolver);
            $checker = new ImportMapUpdateChecker($reader, new MockHttpClient(static fn () => new JsonMockResponse([
                'dist-tags' => ['latest' => '2.0.0'],
                'versions' => array_fill_keys(['1.2.3', '1.2.4', '1.3.0', '2.0.0'], []),
            ])));
            $manager = new ImportMapManager($this->createStub(AssetMapperInterface::class), $reader, $downloader, $resolver, $checker);
            $tester = new CommandTester(new ImportMapUpdateCommand($manager, new ImportMapVersionChecker($reader, $downloader, new MockHttpClient())));
            $tester->execute(['--target' => $target]);

            $tester->assertCommandIsSuccessful();
            $map = require $directory.'/importmap.php';
            $this->assertSame($originalMap['app'], $map['app']);
            $this->assertEquals(['version' => $expectedVersion] + $originalMap['alias'], $map['alias']);
            $this->assertSame(['version' => $expectedVersion, 'type' => 'css'], $map['example/dist/style.css']);
            $this->assertSame('export default "'.$expectedVersion.'";', file_get_contents($directory.'/vendor/example/dist/index.js'));
        } finally {
            $filesystem->remove($directory);
        }
    }

    #[BackupGlobals(true)]
    #[TestWith([false])]
    #[TestWith([true])]
    public function testMissingDependencySuggestsTheRequireCommand(bool $formatterTags)
    {
        if ($formatterTags && '\\' === \DIRECTORY_SEPARATOR) {
            $this->markTestSkipped('Windows paths cannot contain formatter tags.');
        }

        $_SERVER['SCRIPT_FILENAME'] = __FILE__;
        $_SERVER['SYMFONY_CLI_CONSOLE_COMMAND'] = json_encode([$formatterTags ? 'symfony<info>' : 'symfony', 'console']);
        $_SERVER['SYMFONY_CLI_CONSOLE_SCRIPT'] = __FILE__;

        $manager = $this->createStub(ImportMapManager::class);
        $manager->method('update')->willReturn([]);
        $checker = $this->createStub(ImportMapVersionChecker::class);
        $checker->method('checkVersions')->willReturn([new PackageVersionProblem('bootstrap', '@popperjs/core', '^2.0', null)]);

        $tester = new CommandTester(new ImportMapUpdateCommand($manager, $checker));
        $tester->execute(['--target' => 'latest']);

        $tester->assertCommandIsSuccessful();
        $this->assertStringContainsString('You may need to run "'.($formatterTags ? "'symfony<info>'" : 'symfony').' console importmap:require @popperjs/core".', $tester->getDisplay());
    }
}
