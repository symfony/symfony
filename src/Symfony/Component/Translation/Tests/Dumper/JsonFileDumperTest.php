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
use Symfony\Component\Translation\Dumper\JsonFileDumper;
use Symfony\Component\Translation\MessageCatalogue;

class JsonFileDumperTest extends TestCase
{
    public function testEncodingFailurePreservesExistingCatalogue()
    {
        $path = tempnam(sys_get_temp_dir(), 'catalogue');
        file_put_contents($path, '{"title":"Original"}');
        $dumper = new JsonFileDumper();
        $dumper->setRelativePathTemplate(basename($path));

        try {
            $dumper->dump(new MessageCatalogue('en', ['messages' => ['title' => "\xFF"]]), ['path' => \dirname($path)]);
            $this->fail('Invalid UTF-8 should fail the dump.');
        } catch (\JsonException) {
            $this->assertSame('{"title":"Original"}', file_get_contents($path));
        } finally {
            unlink($path);
        }
    }

    public function testFormatCatalogue()
    {
        $catalogue = new MessageCatalogue('en');
        $catalogue->add(['foo' => 'bar']);

        $dumper = new JsonFileDumper();

        $this->assertStringEqualsFile(__DIR__.'/../Fixtures/resources.json', $dumper->formatCatalogue($catalogue, 'messages'));
    }

    public function testDumpWithCustomEncoding()
    {
        $catalogue = new MessageCatalogue('en');
        $catalogue->add(['foo' => '"bar"']);

        $dumper = new JsonFileDumper();

        $this->assertStringEqualsFile(__DIR__.'/../Fixtures/resources.dump.json', $dumper->formatCatalogue($catalogue, 'messages', ['json_encoding' => \JSON_HEX_QUOT]));
    }
}
