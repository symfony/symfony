<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Tui\Tests\Widget\Figlet;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Tui\Exception\InvalidArgumentException;
use Symfony\Component\Tui\Widget\Figlet\FigletFont;

class FigletFontTest extends TestCase
{
    private const FONTS_DIR = __DIR__.'/../../../Widget/Figlet/fonts';

    /**
     * @return iterable<string, array{string, int}>
     */
    public static function bundledFontProvider(): iterable
    {
        yield 'big' => ['big', 8];
        yield 'small' => ['small', 5];
        yield 'slant' => ['slant', 6];
        yield 'standard' => ['standard', 6];
        yield 'mini' => ['mini', 4];
    }

    #[DataProvider('bundledFontProvider')]
    public function testLoadBundledFont(string $name, int $expectedHeight)
    {
        $font = FigletFont::load(self::FONTS_DIR.'/'.$name.'.flf');

        $this->assertSame($expectedHeight, $font->getHeight());

        // Every bundled font must cover the full printable ASCII range
        for ($code = 32; $code <= 126; ++$code) {
            $this->assertTrue(
                $font->hasCharacter($code),
                \sprintf('Font "%s" is missing character %d (%s)', $name, $code, \chr($code)),
            );
        }
    }

    /**
     * @return iterable<string, array{string, int[]}>
     */
    public static function bundledFontCodeTagProvider(): iterable
    {
        yield 'big' => ['big', [160, 255, 0x0391, 0x03D6, -5]];
        yield 'small' => ['small', [160, 255]];
        yield 'slant' => ['slant', [160, 255]];
        yield 'standard' => ['standard', [160, 255, 0x0100, 0x0CA0]];
        yield 'mini' => ['mini', [160, 255]];
    }

    #[DataProvider('bundledFontCodeTagProvider')]
    public function testLoadBundledFontNonAsciiCharacters(string $name, array $codeTags)
    {
        $font = FigletFont::load(self::FONTS_DIR.'/'.$name.'.flf');

        foreach ([196, 214, 220, 228, 246, 252, 223, ...$codeTags] as $code) {
            $this->assertTrue($font->hasCharacter($code), \sprintf('Font "%s" is missing character %d', $name, $code));
        }
    }

    public function testDeutschCharactersFollowAsciiCharacters()
    {
        $font = FigletFont::load(self::FONTS_DIR.'/standard.flf');

        $this->assertSame([
            '   ___ ',
            '  / _ \\',
            ' | |/ /',
            ' | |\\ \\',
            ' | ||_/',
            ' |_|   ',
        ], $font->getCharacter(223));
    }

    public function testParseCodeTags()
    {
        $font = FigletFont::parse(self::buildFont([
            'Ä@@', 'Ö@@', 'Ü@@', 'ä@@', 'ö@@', 'ü@@', 'ß@@',
            '161  INVERTED EXCLAMATION MARK', '¡@@',
            '0x0100  LATIN CAPITAL LETTER A WITH MACRON', 'Ā@@',
            '0X101', 'ā@@',
            '0402', 'Ă@@',
            '-0x2', 'x@@',
            '-3', 'y@@',
        ]));

        $this->assertSame(['Ä'], $font->getCharacter(196));
        $this->assertSame(['Ö'], $font->getCharacter(214));
        $this->assertSame(['Ü'], $font->getCharacter(220));
        $this->assertSame(['ä'], $font->getCharacter(228));
        $this->assertSame(['ö'], $font->getCharacter(246));
        $this->assertSame(['ü'], $font->getCharacter(252));
        $this->assertSame(['ß'], $font->getCharacter(223));
        $this->assertSame(['¡'], $font->getCharacter(161));
        $this->assertSame(['Ā'], $font->getCharacter(256));
        $this->assertSame(['ā'], $font->getCharacter(257));
        $this->assertSame(['Ă'], $font->getCharacter(258));
        $this->assertSame(['x'], $font->getCharacter(-2));
        $this->assertSame(['y'], $font->getCharacter(-3));
    }

    public function testParseFontWithoutDeutschCharacters()
    {
        $font = FigletFont::parse(self::buildFont());

        $this->assertTrue($font->hasCharacter(126));
        $this->assertFalse($font->hasCharacter(196));
    }

    public function testGetCharacterReturnsCorrectHeight()
    {
        $font = FigletFont::load(self::FONTS_DIR.'/big.flf');
        $charLines = $font->getCharacter(65); // A

        $this->assertCount(8, $charLines);
    }

    public function testGetCharacterForUnknownCodepoint()
    {
        $font = FigletFont::load(self::FONTS_DIR.'/big.flf');
        $charLines = $font->getCharacter(9999);

        $this->assertCount(8, $charLines);
        foreach ($charLines as $line) {
            $this->assertSame('', $line);
        }
    }

    public function testHardblankIsReplacedWithSpace()
    {
        $font = FigletFont::load(self::FONTS_DIR.'/big.flf');

        // Space character (ASCII 32); in the .flf file it uses $ (hardblank)
        $spaceLines = $font->getCharacter(32);

        // No $ should remain in the output
        foreach ($spaceLines as $line) {
            $this->assertStringNotContainsString('$', $line);
        }
    }

    public function testParseInvalidHeader()
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('missing flf2 signature');

        FigletFont::parse("not a figlet font\n");
    }

    public function testLoadNonExistentFile()
    {
        $this->expectException(InvalidArgumentException::class);

        FigletFont::load('/nonexistent/path/to/font.flf');
    }

    #[RequiresPhpExtension('zip')]
    public function testLoadZipRejectsOversizedDecompressedEntry()
    {
        $path = tempnam(sys_get_temp_dir(), 'flf_zip_').'.zip';
        try {
            $zip = new \ZipArchive();
            $this->assertTrue(true === $zip->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE));
            $zip->addFromString('bomb.flf', str_repeat('A', 5 * 1024 * 1024));
            $zip->close();

            $this->expectException(InvalidArgumentException::class);
            $this->expectExceptionMessageMatches('/too large/i');
            FigletFont::load($path);
        } finally {
            @unlink($path);
        }
    }

    private static function buildFont(array $lines = []): string
    {
        return implode("\n", ['flf2a$ 1 1 4 0 0', ...array_fill(0, 95, 'a@@'), ...$lines]);
    }
}
