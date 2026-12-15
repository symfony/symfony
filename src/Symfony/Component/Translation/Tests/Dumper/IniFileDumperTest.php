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
use Symfony\Component\Translation\Dumper\IniFileDumper;
use Symfony\Component\Translation\Loader\IniFileLoader;
use Symfony\Component\Translation\MessageCatalogue;

class IniFileDumperTest extends TestCase
{
    public function testFormatCatalogue()
    {
        $catalogue = new MessageCatalogue('en');
        $catalogue->add(['foo' => 'bar']);

        $dumper = new IniFileDumper();

        $this->assertStringEqualsFile(__DIR__.'/../Fixtures/resources.ini', $dumper->formatCatalogue($catalogue, 'messages'));
    }

    public function testRoundTripPreservesLiteralValues()
    {
        $messages = [
            'path' => '\\\\server\\share',
            'placeholder' => 'Use "${name}" in your template.',
            'price' => 'The total is $5.',
            'multiline' => "Say \"hi\"\nand \"leave\"\r\n",
        ];
        $catalogue = new MessageCatalogue('en', ['messages' => $messages]);
        $resource = tempnam(sys_get_temp_dir(), 'translation');

        try {
            file_put_contents($resource, (new IniFileDumper())->formatCatalogue($catalogue, 'messages'));

            $this->assertSame($messages, (new IniFileLoader())->load($resource, 'en')->all('messages'));
        } finally {
            unlink($resource);
        }
    }
}
