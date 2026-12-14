<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Tui\Tests\Widget\Markdown;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Tui\Widget\Markdown\DarkTerminalTheme;
use Tempest\Highlight\Tokens\TokenTypeEnum;

class DarkTerminalThemeTest extends TestCase
{
    #[DataProvider('escapeProvider')]
    public function testEscapeRestoresTheColorOfTheParentToken(string $content, string $expected)
    {
        $this->assertSame($expected, (new DarkTerminalTheme())->escape($content));
    }

    public static function escapeProvider(): iterable
    {
        yield 'no color' => ['plain text', 'plain text'];
        yield 'one color' => ["\x1b[38;2;1;2;3ma\x1b[39m b", "\x1b[38;2;1;2;3ma\x1b[39m b"];
        yield 'nested colors' => ["\x1b[38;2;1;1;1ma \x1b[38;2;2;2;2mb \x1b[38;2;3;3;3mc\x1b[39m d\x1b[39m e\x1b[39m f", "\x1b[38;2;1;1;1ma \x1b[38;2;2;2;2mb \x1b[38;2;3;3;3mc\x1b[38;2;2;2;2m d\x1b[38;2;1;1;1m e\x1b[39m f"];
        yield 'unbalanced close' => ["a\x1b[39m \x1b[38;2;1;2;3mb\x1b[39m\x1b[39m c", "a\x1b[39m \x1b[38;2;1;2;3mb\x1b[39m\x1b[39m c"];
        yield 'injection markers' => ['a❿b❿', 'ab'];
    }

    public function testAfterClosesOnlyTheColorsOfBefore()
    {
        $theme = new DarkTerminalTheme();

        $this->assertSame("\x1b[39m", $theme->after(TokenTypeEnum::COMMENT));
        $this->assertSame('', $theme->before(TokenTypeEnum::INJECTION));
        $this->assertSame('', $theme->after(TokenTypeEnum::INJECTION));
    }
}
