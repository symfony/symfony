<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Config\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Exception\FileLocatorFileNotFoundException;
use Symfony\Component\Config\FileLocator;

class FileLocatorTest extends TestCase
{
    #[DataProvider('getIsAbsolutePathTests')]
    public function testIsAbsolutePath(string $path)
    {
        $loader = new FileLocator([]);
        $r = new \ReflectionObject($loader);
        $m = $r->getMethod('isAbsolutePath');

        $this->assertTrue($m->invoke($loader, $path), '->isAbsolutePath() returns true for an absolute path');
    }

    public static function getIsAbsolutePathTests(): array
    {
        return [
            ['/foo.xml'],
            ['c:\\\\foo.xml'],
            ['c:/foo.xml'],
            ['\\server\\foo.xml'],
            ['https://server/foo.xml'],
            ['phar://server/foo.xml'],
            ['phar:///server/foo.xml'],
        ];
    }

    public function testLocate()
    {
        $loader = new FileLocator(__DIR__.'/Fixtures');

        $this->assertEquals(
            __DIR__.\DIRECTORY_SEPARATOR.'FileLocatorTest.php',
            $loader->locate('FileLocatorTest.php', __DIR__),
            '->locate() returns the absolute filename if the file exists in the given path'
        );

        $this->assertEquals(
            __DIR__.'/Fixtures'.\DIRECTORY_SEPARATOR.'foo.xml',
            $loader->locate('foo.xml', __DIR__),
            '->locate() returns the absolute filename if the file exists in one of the paths given in the constructor'
        );

        $this->assertEquals(
            __DIR__.'/Fixtures'.\DIRECTORY_SEPARATOR.'foo.xml',
            $loader->locate(__DIR__.'/Fixtures'.\DIRECTORY_SEPARATOR.'foo.xml', __DIR__),
            '->locate() returns the absolute filename if the file exists in one of the paths given in the constructor'
        );
    }

    public function testCurrentPathTakesPrecedenceOnlyForTheCurrentLookup()
    {
        $first = __DIR__.'/Fixtures';
        $second = __DIR__.'/Fixtures/Again';
        $locator = new FileLocator([$first, $second]);

        $this->assertSame($second.\DIRECTORY_SEPARATOR.'foo.xml', $locator->locate('foo.xml', $second));
        $this->assertSame($first.\DIRECTORY_SEPARATOR.'foo.xml', $locator->locate('foo.xml'));
    }

    #[DataProvider('provideSearchPaths')]
    public function testLocateReturnsAllMatchesInSearchOrderWithoutDuplicates(array $paths, string $currentPath)
    {
        $locator = new FileLocator($paths);

        $this->assertSame([
            __DIR__.'/Fixtures'.\DIRECTORY_SEPARATOR.'foo.xml',
            __DIR__.'/Fixtures/Again'.\DIRECTORY_SEPARATOR.'foo.xml',
        ], $locator->locate('foo.xml', $currentPath, false));
    }

    public static function provideSearchPaths(): iterable
    {
        $first = __DIR__.'/Fixtures';
        $second = __DIR__.'/Fixtures/Again';

        yield 'no match in the current path' => [[$first, $second], __DIR__];
        yield 'current path already first' => [[$first, $second], $first];
        yield 'current path already last' => [[$second, $first], $first];
        yield 'current path outside the configured paths' => [[$second], $first];
        yield 'repeated first directory' => [[$first, $first, $second], __DIR__];
        yield 'repeated last directory' => [[$first, $second, $second], __DIR__];
        yield 'non-adjacent duplicates' => [[$first, $second, $first], __DIR__];
    }

    #[DataProvider('provideMissingFiles')]
    public function testMissingFileReportsThePathsSearchedInOrder(string $name, array $expectedPaths)
    {
        $locator = new FileLocator([__DIR__.'/Fixtures', __DIR__]);

        try {
            $locator->locate($name, __DIR__);
            $this->fail('Locating a missing file should throw.');
        } catch (FileLocatorFileNotFoundException $e) {
            $this->assertStringContainsString(\sprintf('The file "%s" does not exist', $name), $e->getMessage());
            $this->assertSame($expectedPaths, $e->getPaths());
        }
    }

    public static function provideMissingFiles(): iterable
    {
        yield 'relative path' => ['foobar.xml', [
            __DIR__.\DIRECTORY_SEPARATOR.'foobar.xml',
            __DIR__.'/Fixtures'.\DIRECTORY_SEPARATOR.'foobar.xml',
        ]];

        $path = __DIR__.'/Fixtures/foobar.xml';
        yield 'absolute path' => [$path, [$path]];
    }

    public function testLocateEmpty()
    {
        $loader = new FileLocator([__DIR__.'/Fixtures']);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('An empty file name is not valid to be located.');

        $loader->locate('', __DIR__);
    }
}
