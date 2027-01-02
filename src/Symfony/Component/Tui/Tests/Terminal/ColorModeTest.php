<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Tui\Tests\Terminal;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Tui\Style\Color;
use Symfony\Component\Tui\Terminal\ColorMode;

class ColorModeTest extends TestCase
{
    /** @var array<string, string|false> */
    private array $env = [];

    protected function setUp(): void
    {
        foreach (['COLORTERM', 'TERM'] as $name) {
            $this->env[$name] = getenv($name);
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->env as $name => $value) {
            putenv(false === $value ? $name : $name.'='.$value);
        }
    }

    #[DataProvider('provideEnvironments')]
    public function testFromEnvironment(?string $colorterm, ?string $term, ColorMode $expected)
    {
        putenv(null === $colorterm ? 'COLORTERM' : 'COLORTERM='.$colorterm);
        putenv(null === $term ? 'TERM' : 'TERM='.$term);

        $this->assertSame($expected, ColorMode::fromEnvironment());
    }

    /**
     * @return iterable<string, array{?string, ?string, ColorMode}>
     */
    public static function provideEnvironments(): iterable
    {
        yield 'nothing' => [null, null, ColorMode::Ansi4];
        yield 'plain TERM' => [null, 'xterm', ColorMode::Ansi4];
        yield '256 colors in TERM' => [null, 'xterm-256color', ColorMode::Ansi8];
        yield 'true colors in TERM' => [null, 'xterm-truecolor', ColorMode::Ansi24];
        yield 'COLORTERM first' => ['truecolor', 'xterm-256color', ColorMode::Ansi24];
        yield '256 colors in COLORTERM' => ['256color', 'xterm-truecolor', ColorMode::Ansi8];
        yield 'any case' => ['TrueColor', null, ColorMode::Ansi24];
        yield 'unknown COLORTERM' => ['yes', 'xterm-256color', ColorMode::Ansi8];
    }

    #[DataProvider('provideOutputs')]
    public function testReduce(string $output, string $ansi8, string $ansi4)
    {
        $this->assertSame($output, ColorMode::Ansi24->reduce($output));
        $this->assertSame($ansi8, ColorMode::Ansi8->reduce($output));
        $this->assertSame($ansi4, ColorMode::Ansi4->reduce($output));
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function provideOutputs(): iterable
    {
        yield 'foreground' => ["\x1b[38;2;255;136;0mx", "\x1b[38;5;208mx", "\x1b[33mx"];
        yield 'background' => ["\x1b[48;2;255;136;0mx", "\x1b[48;5;208mx", "\x1b[43mx"];
        yield 'underline' => ["\x1b[58;2;255;136;0mx", "\x1b[58;5;208mx", "\x1b[58;5;3mx"];
        yield 'underline from the palette' => ["\x1b[58;5;208;4m\x1b[58;5;9mx", "\x1b[58;5;208;4m\x1b[58;5;9mx", "\x1b[58;5;3;4m\x1b[58;5;9mx"];
        yield 'gray' => ["\x1b[38;2;37;48;65mx", "\x1b[38;5;236mx", "\x1b[90mx"];
        yield 'light gray on white' => ["\x1b[38;2;204;204;204;48;2;255;255;255mx", "\x1b[38;5;252;48;5;231mx", "\x1b[37;107mx"];
        yield 'dark, bright and dull colors' => ["\x1b[38;2;0;0;60m\x1b[38;2;200;255;200m\x1b[38;2;150;130;140mx", "\x1b[38;5;17m\x1b[38;5;194m\x1b[38;5;245mx", "\x1b[30m\x1b[37m\x1b[90mx"];
        yield 'white on gray' => ["\x1b[38;2;255;255;255;48;2;128;128;128mx", "\x1b[38;5;231;48;5;244mx", "\x1b[97;100mx"];
        yield 'among other attributes' => ["\x1b[0;1;38;2;255;136;0;48;2;0;0;0;4mx", "\x1b[0;1;38;5;208;48;5;16;4mx", "\x1b[0;1;33;40;4mx"];
        yield 'with colons' => ["\x1b[38:2::255:136:0;4:3mx", "\x1b[38:5:208;4:3mx", "\x1b[33;4:3mx"];
        yield 'with colons and no color space' => ["\x1b[48:2:255:136:0mx", "\x1b[48:5:208mx", "\x1b[43mx"];
        yield 'palette' => ["\x1b[38;5;208;48;5;231mx", "\x1b[38;5;208;48;5;231mx", "\x1b[33;107mx"];
        yield 'basic colors of the palette' => ["\x1b[38;5;1;48;5;12mx", "\x1b[38;5;1;48;5;12mx", "\x1b[31;104mx"];
        yield 'basic colors' => ["\x1b[31;104mx", "\x1b[31;104mx", "\x1b[31;104mx"];
        yield 'incomplete color' => ["\x1b[38;2;1mx", "\x1b[38;2;1mx", "\x1b[38;2;1mx"];
        yield 'not a style' => ['38;2;255;136;0m', '38;2;255;136;0m', '38;2;255;136;0m'];
    }

    public function testReduceFindsTheClosestColorOfThePalette()
    {
        for ($i = 16; $i < 256; ++$i) {
            ['r' => $r, 'g' => $g, 'b' => $b] = Color::palette($i)->toRgb();

            preg_match('/^\x1b\[38;5;(\d+)m$/', ColorMode::Ansi8->reduce(\sprintf("\x1b[38;2;%d;%d;%dm", $r, $g, $b)), $match);
            $this->assertSame([$r, $g, $b], array_values(Color::palette((int) $match[1])->toRgb()));
        }
    }
}
