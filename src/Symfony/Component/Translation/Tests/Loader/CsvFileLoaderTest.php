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

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Resource\FileResource;
use Symfony\Component\Translation\Exception\InvalidResourceException;
use Symfony\Component\Translation\Exception\NotFoundResourceException;
use Symfony\Component\Translation\Loader\CsvFileLoader;

class CsvFileLoaderTest extends TestCase
{
    public function testLoad()
    {
        $loader = new CsvFileLoader();
        $resource = __DIR__.'/../Fixtures/resources.csv';
        $catalogue = $loader->load($resource, 'en', 'domain1');

        $this->assertEquals(['foo' => 'bar'], $catalogue->all('domain1'));
        $this->assertEquals('en', $catalogue->getLocale());
        $this->assertEquals([new FileResource($resource)], $catalogue->getResources());
    }

    #[TestWith(["'one|two'|value", ['one|two' => 'value']])]
    #[TestWith(["message|'It''s ready'", ['message' => "It's ready"]])]
    #[TestWith(["message|'first\nsecond'", ['message' => "first\nsecond"]])]
    public function testLoadWithCustomCsvControls(string $csv, array $expected)
    {
        $loader = new CsvFileLoader();
        $loader->setCsvControl('|', "'");
        $file = tempnam(sys_get_temp_dir(), 'translations');

        try {
            file_put_contents($file, $csv);
            $catalogue = $loader->load($file, 'en');

            $this->assertSame($expected, $catalogue->all('messages'));
        } finally {
            unlink($file);
        }
    }

    public function testLoadWithUtf8Bom()
    {
        $catalogue = (new CsvFileLoader())->load(__DIR__.'/../Fixtures/utf8-bom.csv', 'fr');

        $this->assertSame(['hello;world' => 'Bonjour', 'next' => 'Suite'], $catalogue->all('messages'));
    }

    public function testLoadDoesNothingIfEmpty()
    {
        $loader = new CsvFileLoader();
        $resource = __DIR__.'/../Fixtures/empty.csv';
        $catalogue = $loader->load($resource, 'en', 'domain1');

        $this->assertEquals([], $catalogue->all('domain1'));
        $this->assertEquals('en', $catalogue->getLocale());
        $this->assertEquals([new FileResource($resource)], $catalogue->getResources());
    }

    public function testLoadEdgeCases()
    {
        $loader = new CsvFileLoader();
        $catalogue = $loader->load(__DIR__.'/../Fixtures/csv-edge-cases.csv', 'en', 'domain1');

        $this->assertSame([
            'foo' => 'bar',
            "multi\nline" => 'value',
            'with;delimiter' => 'ok',
        ], $catalogue->all('domain1'));
    }

    public function testLoadNonExistingResource()
    {
        $this->expectException(NotFoundResourceException::class);

        (new CsvFileLoader())->load(__DIR__.'/../Fixtures/not-exists.csv', 'en', 'domain1');
    }

    public function testLoadNonLocalResource()
    {
        $this->expectException(InvalidResourceException::class);

        (new CsvFileLoader())->load('http://example.com/resources.csv', 'en', 'domain1');
    }
}
