<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Translation\Tests\Loader;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Resource\FileResource;
use Symfony\Component\Translation\Exception\InvalidResourceException;
use Symfony\Component\Translation\Exception\NotFoundResourceException;
use Symfony\Component\Translation\Loader\JsonFileLoader;

class JsonFileLoaderTest extends TestCase
{
    public function testLoad()
    {
        $loader = new JsonFileLoader();
        $resource = __DIR__.'/../Fixtures/resources.json';
        $catalogue = $loader->load($resource, 'en', 'domain1');

        $this->assertEquals(['foo' => 'bar'], $catalogue->all('domain1'));
        $this->assertEquals('en', $catalogue->getLocale());
        $this->assertEquals([new FileResource($resource)], $catalogue->getResources());
    }

    #[TestWith(['{"menu":{"count":"0","label":""}}', ['menu.count' => '0', 'menu.label' => '']])]
    #[TestWith(['{"menu":{"hidden":null,"visible":"Show"}}', ['menu.visible' => 'Show']])]
    #[TestWith(['{"menu":[{"title":"First"}]}', ['menu.0.title' => 'First']])]
    public function testLoadNestedMessages(string $json, array $expected)
    {
        $resource = tempnam(sys_get_temp_dir(), 'translation');

        try {
            file_put_contents($resource, $json);
            $catalogue = (new JsonFileLoader())->load($resource, 'en', 'menu');

            $this->assertSame($expected, $catalogue->all('menu'));
        } finally {
            unlink($resource);
        }
    }

    public function testLoadDoesNothingIfEmpty()
    {
        $loader = new JsonFileLoader();
        $resource = __DIR__.'/../Fixtures/empty.json';
        $catalogue = $loader->load($resource, 'en', 'domain1');

        $this->assertEquals([], $catalogue->all('domain1'));
        $this->assertEquals('en', $catalogue->getLocale());
        $this->assertEquals([new FileResource($resource)], $catalogue->getResources());
    }

    public function testLoadNonExistingResource()
    {
        $this->expectException(NotFoundResourceException::class);

        (new JsonFileLoader())->load(__DIR__.'/../Fixtures/non-existing.json', 'en', 'domain1');
    }

    #[DataProvider('provideScalarJsonResources')]
    public function testLoadScalarJsonResource(string $contents)
    {
        $resource = tempnam(sys_get_temp_dir(), 'translation');

        try {
            file_put_contents($resource, $contents);

            $this->expectException(InvalidResourceException::class);
            $this->expectExceptionMessage(\sprintf('Unable to load file "%s".', $resource));

            (new JsonFileLoader())->load($resource, 'en');
        } finally {
            unlink($resource);
        }
    }

    public static function provideScalarJsonResources(): iterable
    {
        yield 'zero' => ['0'];
        yield 'integer' => ['42'];
        yield 'true' => ['true'];
        yield 'false' => ['false'];
        yield 'null' => ['null'];
        yield 'string' => ['"foo"'];
    }

    public function testParseException()
    {
        $this->expectException(InvalidResourceException::class);
        $this->expectExceptionMessage('Error parsing JSON: Syntax error, malformed JSON');

        (new JsonFileLoader())->load(__DIR__.'/../Fixtures/malformed.json', 'en', 'domain1');
    }
}
