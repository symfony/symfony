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
use Symfony\Component\Translation\Dumper\QtFileDumper;
use Symfony\Component\Translation\MessageCatalogue;

class QtFileDumperTest extends TestCase
{
    public function testFormatCatalogueWithControlCharacters()
    {
        $catalogue = new MessageCatalogue('en', ['messages' => ["a\x01b" => "c\x1fd\re\tf"]]);

        $xml = (new QtFileDumper())->formatCatalogue($catalogue, 'messages');

        $this->assertStringContainsString('<source>a<byte value="x1"/>b</source>', $xml);
        $this->assertStringContainsString("<translation>c<byte value=\"x1f\"/>d&#13;e\tf</translation>", $xml);
    }

    public function testFormatCatalogue()
    {
        $catalogue = new MessageCatalogue('en');
        $catalogue->add(['foo' => 'bar', 'foo_bar' => 'foobar', 'bar_foo' => 'barfoo'], 'resources');
        $catalogue->setMetadata('foo_bar', [
            'comments' => [
                'Comment 1',
                'Comment 2',
            ],
            'flags' => [
                'fuzzy',
                'another',
            ],
            'sources' => [
                'src/file_1',
                'src/file_2:50',
            ],
        ], 'resources');
        $catalogue->setMetadata('bar_foo', [
            'comments' => 'Comment',
            'flags' => 'fuzzy',
            'sources' => 'src/file_1',
        ], 'resources');

        $dumper = new QtFileDumper();

        $this->assertStringEqualsFile(__DIR__.'/../Fixtures/resources.ts', $dumper->formatCatalogue($catalogue, 'resources'));
    }

    public function testFormatCatalogueWithAmpersands()
    {
        $catalogue = new MessageCatalogue('en', ['sales & support' => ['save&close' => 'Save & Close', '&lt;b&gt;' => '&#169; &nbsp;']]);

        $xml = (new QtFileDumper())->formatCatalogue($catalogue, 'sales & support');

        $this->assertStringContainsString('<name>sales &amp; support</name>', $xml);
        $this->assertStringContainsString('<source>save&amp;close</source>', $xml);
        $this->assertStringContainsString('<translation>Save &amp; Close</translation>', $xml);
        $this->assertStringContainsString('<source>&amp;lt;b&amp;gt;</source>', $xml);
        $this->assertStringContainsString('<translation>&amp;#169; &amp;nbsp;</translation>', $xml);
    }
}
