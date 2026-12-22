<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Asset\Tests\VersionStrategy;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Asset\VersionStrategy\StaticVersionStrategy;

class StaticVersionStrategyTest extends TestCase
{
    public function testGetVersion()
    {
        $version = 'v1';
        $path = 'test-path';
        $staticVersionStrategy = new StaticVersionStrategy($version);
        $this->assertSame($version, $staticVersionStrategy->getVersion($path));
    }

    #[DataProvider('getConfigs')]
    public function testApplyVersion($path, $version, $format)
    {
        $staticVersionStrategy = new StaticVersionStrategy($version, $format);
        $formatted = \sprintf($format ?: '%s?%s', $path, $version);
        $this->assertSame($formatted, $staticVersionStrategy->applyVersion($path));
    }

    #[DataProvider('getPathsWithFragment')]
    public function testApplyVersionKeepsTheFragmentAfterTheVersion(string $path, ?string $format, string $expected)
    {
        $this->assertSame($expected, (new StaticVersionStrategy('v1', $format))->applyVersion($path));
    }

    public static function getPathsWithFragment(): iterable
    {
        yield ['sprite.svg#icon', null, 'sprite.svg?v1#icon'];
        yield ['/sprite.svg#icon', null, '/sprite.svg?v1#icon'];
        yield ['sprite.svg#icon', '%2$s/%1$s', 'v1/sprite.svg#icon'];
        yield ['sprite.svg#', null, 'sprite.svg?v1#'];
    }

    public static function getConfigs()
    {
        return [
            ['test-path', 'v1', null],
            ['test-path', 'v2', '%s?test%s'],
        ];
    }
}
