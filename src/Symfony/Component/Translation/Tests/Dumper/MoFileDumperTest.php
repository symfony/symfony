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
use Symfony\Component\Translation\Dumper\MoFileDumper;
use Symfony\Component\Translation\MessageCatalogue;

class MoFileDumperTest extends TestCase
{
    public function testFormatCatalogue()
    {
        $catalogue = new MessageCatalogue('en');
        $catalogue->add(['foo' => 'bar']);

        $dumper = new MoFileDumper();

        $this->assertStringEqualsFile(__DIR__.'/../Fixtures/resources.mo', $dumper->formatCatalogue($catalogue, 'messages'));
    }

    public function testEmptyLastTranslationIsNullTerminated()
    {
        $catalogue = new MessageCatalogue('en', ['messages' => ['first' => 'First', 'last' => '']]);

        $this->assertStringEndsWith("First\0\0", (new MoFileDumper())->formatCatalogue($catalogue, 'messages'));
    }

    public function testMessagesAreSortedBySource()
    {
        $catalogue = new MessageCatalogue('en', ['messages' => [
            'b' => 'lower b',
            '9' => 'nine',
            'a' => 'lower a',
            'B' => 'upper b',
            '10' => 'ten',
        ]]);

        $this->assertStringEndsWith("\x0010\x009\x00B\x00a\x00b\x00ten\x00nine\x00upper b\x00lower a\x00lower b\x00", (new MoFileDumper())->formatCatalogue($catalogue, 'messages'));
    }
}
