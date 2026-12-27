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

use PHPUnit\Framework\TestCase;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\AssetMapper\AssetMapperInterface;
use Symfony\Component\AssetMapper\AssetMapperRepository;
use Symfony\Component\AssetMapper\Command\DebugAssetMapperCommand;
use Symfony\Component\AssetMapper\Tests\Fixtures\AssetMapperTestAppKernel;
use Symfony\Component\Console\Exception\InvalidArgumentException;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;

class DebugAssetsMapperCommandTest extends TestCase
{
    protected function tearDown(): void
    {
        (new Filesystem())->remove((new AssetMapperTestAppKernel('test', true))->getProjectDir());
    }

    public function testJsonOutput()
    {
        $application = new Application(new AssetMapperTestAppKernel('test', true));
        $tester = new CommandTester($application->find('debug:asset-map'));
        $this->assertSame(0, $tester->execute(['--format' => 'json', '--ext' => 'js', 'name' => 'file6'], ['decorated' => true]));
        $data = json_decode($tester->getDisplay(), true, 512, \JSON_THROW_ON_ERROR);
        $this->assertSame(['subdir/file6.js'], array_column($data['assets'], 'logical_path'));
        $this->assertStringEndsWith('dir2'.\DIRECTORY_SEPARATOR.'subdir'.\DIRECTORY_SEPARATOR.'file6.js', $data['assets'][0]['source_path']);

        $tester->execute(['--format' => 'json', '--ext' => 'css', 'name' => 'file6']);
        $this->assertSame([], json_decode($tester->getDisplay(), true, 512, \JSON_THROW_ON_ERROR)['assets']);
    }

    public function testUnsupportedFormat()
    {
        $application = new Application(new AssetMapperTestAppKernel('test', true));
        $tester = new CommandTester($application->find('debug:asset-map'));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Supported formats are "txt" and "json".');

        $tester->execute(['--format' => 'yaml']);
    }

    public function testCommandDumpsInformation()
    {
        $application = new Application(new AssetMapperTestAppKernel('test', true));

        $command = $application->find('debug:asset-map');
        $tester = new CommandTester($command);
        $res = $tester->execute([]);
        $this->assertSame(0, $res);

        $this->assertStringContainsString('dir1', $tester->getDisplay());
        $this->assertStringContainsString('subdir/file6.js', $tester->getDisplay());
        $this->assertStringContainsString('dir2'.\DIRECTORY_SEPARATOR.'subdir'.\DIRECTORY_SEPARATOR.'file6.js', $tester->getDisplay());
    }

    public function testCommandFiltersName()
    {
        $application = new Application(new AssetMapperTestAppKernel('test', true));
        $command = $application->find('debug:asset-map');
        $tester = new CommandTester($command);
        $res = $tester->execute(['name' => 'stimulus']);

        $this->assertSame(0, $res);
        $this->assertStringContainsString('stimulus', $tester->getDisplay());
        $this->assertStringNotContainsString('lodash', $tester->getDisplay());

        $res = $tester->execute(['name' => 'lodash']);
        $this->assertSame(0, $res);
        $this->assertStringNotContainsString('stimulus', $tester->getDisplay());
        $this->assertStringContainsString('lodash', $tester->getDisplay());
    }

    public function testCommandFindsNameInTheShortenedPartOfAPath()
    {
        $projectDir = (new AssetMapperTestAppKernel('test', true))->getProjectDir();
        (new Filesystem())->mkdir($directory = $projectDir.'/assets/themes/winter-holidays/components/navigation-menu/icons');
        $mapper = $this->createStub(AssetMapperInterface::class);
        $mapper->method('allAssets')->willReturn([]);

        $tester = new CommandTester(new DebugAssetMapperCommand($mapper, new AssetMapperRepository([$directory => ''], $projectDir), $projectDir));
        $tester->execute(['name' => 'components']);

        $this->assertStringContainsString('...', $tester->getDisplay());
        $this->assertStringNotContainsString('No paths found.', $tester->getDisplay());
    }

    public function testCommandFiltersExtension()
    {
        $application = new Application(new AssetMapperTestAppKernel('test', true));
        $command = $application->find('debug:asset-map');
        $tester = new CommandTester($command);
        $res = $tester->execute(['--ext' => 'css']);

        $this->assertSame(0, $res);
        $this->assertStringNotContainsString('.js', $tester->getDisplay());

        $this->assertStringContainsString('file1.css', $tester->getDisplay());
        $this->assertStringContainsString('file3.css', $tester->getDisplay());
    }

    public function testCommandFiltersVendor()
    {
        $application = new Application(new AssetMapperTestAppKernel('test', true));
        $command = $application->find('debug:asset-map');

        $tester = new CommandTester($command);
        $res = $tester->execute(['--vendor' => true]);

        $this->assertSame(0, $res);
        $this->assertStringContainsString('vendor/lodash/', $tester->getDisplay());
        $this->assertStringContainsString('@hotwired/stimulus', $tester->getDisplay());
        $this->assertStringNotContainsString('dir2'.\DIRECTORY_SEPARATOR, $tester->getDisplay());

        $tester = new CommandTester($command);
        $res = $tester->execute(['--no-vendor' => true]);

        $this->assertSame(0, $res);
        $this->assertStringNotContainsString('vendor/lodash/', $tester->getDisplay());
        $this->assertStringNotContainsString('@hotwired/stimulus', $tester->getDisplay());
        $this->assertStringContainsString('dir2'.\DIRECTORY_SEPARATOR, $tester->getDisplay());
    }
}
