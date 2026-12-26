<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Mime\Tests\Encoder;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Mime\Encoder\QpContentEncoder;

class QpContentEncoderTest extends TestCase
{
    public function testReplaceLastChar()
    {
        $encoder = new QpContentEncoder();

        $this->assertSame('message=09', $encoder->encodeString('message'.\chr(0x09)));
        $this->assertSame('message=20', $encoder->encodeString('message'.\chr(0x20)));
    }

    public function testLinesEndingWithASpaceAreNotLongerThan76Characters()
    {
        $encoder = new QpContentEncoder();
        $line = str_repeat('word ', 15);
        $encodedLine = rtrim($line)."=\r\n=20";

        $this->assertSame($encodedLine, $encoder->encodeString($line));
        $this->assertSame($encodedLine."\r\nend", $encoder->encodeString($line."\nend"));
        $this->assertSame($encodedLine."\r\nend", $encoder->encodeString($line."\r\nend"));
    }

    public function testLineLengthIsCountedFromTheLastLineEnding()
    {
        $encoder = new QpContentEncoder();
        $lines = array_fill(0, 10, 'A short line');

        $this->assertSame(implode("\r\n", $lines), $encoder->encodeString(implode("\n", $lines)));
        $this->assertSame(implode("\r\n", $lines), $encoder->encodeString(implode("\r", $lines)));
        $this->assertSame(implode("\r\n", $lines), $encoder->encodeString(implode("\r\n", $lines)));
    }

    public function testMixedLineEndings()
    {
        $this->assertSame("a\r\n\r\nb\r\n\r\nc=09\r\n", (new QpContentEncoder())->encodeString("a\n\r\nb\r\rc\t\n"));
    }
}
