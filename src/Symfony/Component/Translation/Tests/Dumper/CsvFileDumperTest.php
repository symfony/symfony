<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Translation\Tests\Dumper;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Translation\Dumper\CsvFileDumper;
use Symfony\Component\Translation\Loader\CsvFileLoader;
use Symfony\Component\Translation\MessageCatalogue;

class CsvFileDumperTest extends TestCase
{
    public function testFormatCatalogue()
    {
        $catalogue = new MessageCatalogue('en');
        $catalogue->add(['foo' => 'bar', 'bar' => 'foo
foo', 'foo;foo' => 'bar']);

        $dumper = new CsvFileDumper();

        $this->assertStringEqualsFile(__DIR__.'/../Fixtures/valid.csv', $dumper->formatCatalogue($catalogue, 'messages'));
    }

    public function testRoundTripWithBackslashesAndEnclosures()
    {
        $messages = [
            'key\\"suffix' => 'value\\"suffix',
            'path' => 'C:\\temp\\',
            'quoted' => '"quoted"; value',
        ];
        $catalogue = new MessageCatalogue('en', ['messages' => $messages]);
        $resource = tempnam(sys_get_temp_dir(), 'translation');

        try {
            file_put_contents($resource, (new CsvFileDumper())->formatCatalogue($catalogue, 'messages'));

            $this->assertSame($messages, (new CsvFileLoader())->load($resource, 'en')->all('messages'));
        } finally {
            unlink($resource);
        }
    }
}
