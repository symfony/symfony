<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\String\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use Symfony\Component\String\Exception\InvalidArgumentException;

abstract class AbstractUnicodeTestCase extends AbstractAsciiTestCase
{
    public static function provideWidth(): array
    {
        $unicodeWidthTests = [
            [1, '⚠'],
            [2, '⚠️'],
            [2, "\u{1F468}\u{200D}\u{1F469}\u{200D}\u{1F467}"],
            [2, "\u{1F3F3}\u{FE0F}\u{200D}\u{1F308}"],
            [2, "\u{1F44D}\u{1F3FD}"],
            [2, "\u{1F469}\u{1F3FD}\u{200D}\u{1F4BB}"],
            [2, "\u{1F3F4}\u{E0067}\u{E0062}\u{E0065}\u{E006E}\u{E0067}\u{E007F}"],
            [7, "\u{1F44D}\u{1F3FD}a\u{1F3FD}\u{1F468}\u{200D}\u{1F469}"],
            [2, "\u{0915}\u{094D}\u{200D}\u{0937}"],
            [2, "\u{1100}\u{1161}\u{11A8}"],
            [2, "\u{1100}\u{D7B0}\u{D7CB}"],
            [2, '1️⃣'],
            [5, "abc1\u{FE0F}\u{20E3}"],
            [3, "1\u{1F3FB}"],
            [3, "#\u{1F3FB}"],
            [4, "\u{1F3FB}\u{1F3FB}"],
            [2, "1\u{200D}x"],
            [3, "\u{1F600}\u{200D}a"],
            [4, "\u{1F600}\u{200D}文"],
            [3, "\u{1F600}\u{200D}1"],
            [5, "\u{1F600}\u{200D}123"],
            [4, "\u{1F600}\u{200D}1\u{FE0F}\u{20E3}"],
            [2, "\u{270C}\u{1F3FD}"],
            [2, "\u{261D}\u{FE0F}\u{1F3FD}"],
            [2, "\u{1F575}\u{1F3FD}\u{200D}\u{2642}\u{FE0F}"],
            [3, "a\u{2067}b\u{2069}c"],
            [3, "\u{FEFF}abc"],
            [2, "a\u{061C}b"],
            [14, '<<<END
This is a
multiline text
END'],
        ];

        return array_merge(
            parent::provideWidth(),
            $unicodeWidthTests
        );
    }

    public function testCreateFromStringWithInvalidUtf8Input()
    {
        $this->expectException(InvalidArgumentException::class);

        static::createFromString("\xE9");
    }

    public function testAscii()
    {
        $s = static::createFromString('Dieser Wert sollte größer oder gleich');
        $this->assertSame('Dieser Wert sollte grosser oder gleich', (string) $s->ascii());
        $this->assertSame('Dieser Wert sollte groesser oder gleich', (string) $s->ascii(['de-ASCII']));
    }

    public function testAsciiSchwa()
    {
        $this->assertSame('Azerbaycan, Elaqe', (string) static::createFromString('Azərbaycan, Əlaqə')->ascii());
    }

    #[RequiresPhpExtension('intl')]
    public function testAsciiLettersFromTransliteration()
    {
        $this->assertSame('Dorde Dokovic', (string) static::createFromString('Ђорђе Ђоковић')->ascii());
    }

    public function testAsciiClosureRule()
    {
        $rule = static fn ($c) => str_replace('ö', 'OE', $c);

        $s = static::createFromString('Dieser Wert sollte größer oder gleich');
        $this->assertSame('Dieser Wert sollte grOEsser oder gleich', (string) $s->ascii([$rule]));
    }

    #[DataProvider('provideLocaleLower')]
    #[RequiresPhpExtension('intl')]
    public function testLocaleLower(string $locale, string $expected, string $origin)
    {
        $instance = static::createFromString($origin)->localeLower($locale);

        $this->assertNotSame(static::createFromString($origin), $instance);
        $this->assertEquals(static::createFromString($expected), $instance);
        $this->assertSame($expected, (string) $instance);
    }

    #[DataProvider('provideLocaleUpper')]
    #[RequiresPhpExtension('intl')]
    public function testLocaleUpper(string $locale, string $expected, string $origin)
    {
        $instance = static::createFromString($origin)->localeUpper($locale);

        $this->assertNotSame(static::createFromString($origin), $instance);
        $this->assertEquals(static::createFromString($expected), $instance);
        $this->assertSame($expected, (string) $instance);
    }

    #[DataProvider('provideLocaleTitle')]
    #[RequiresPhpExtension('intl')]
    public function testLocaleTitle(string $locale, string $expected, string $origin)
    {
        $instance = static::createFromString($origin)->localeTitle($locale);

        $this->assertNotSame(static::createFromString($origin), $instance);
        $this->assertEquals(static::createFromString($expected), $instance);
        $this->assertSame($expected, (string) $instance);
    }

    #[DataProvider('provideLocaleLowerWithRegexp')]
    #[RequiresPhpExtension('intl')]
    public function testLocaleLowerWithRegexp(string $locale, string $expected, string $origin, string $regexp)
    {
        $this->assertSame($expected, (string) static::createFromString($origin)->localeLower($locale, $regexp));
    }

    public static function provideLocaleLowerWithRegexp(): array
    {
        return [
            // Turkish, the dotless i is only reachable with the locale
            ['tr', 'ıSTANBUL', 'ISTANBUL', '/^./'],
            ['en', 'iSTANBUL', 'ISTANBUL', '/^./'],

            // Dutch, the IJ digraph is two characters
            ['nl', 'ijSSEL', 'IJSSEL', '/^IJ|^./'],
        ];
    }

    #[DataProvider('provideLocaleUpperWithRegexp')]
    #[RequiresPhpExtension('intl')]
    public function testLocaleUpperWithRegexp(string $locale, string $expected, string $origin, string $regexp)
    {
        $this->assertSame($expected, (string) static::createFromString($origin)->localeUpper($locale, $regexp));
    }

    public static function provideLocaleUpperWithRegexp(): array
    {
        return [
            ['tr', 'İstanbul', 'istanbul', '/^./'],
            ['en', 'Istanbul', 'istanbul', '/^./'],
        ];
    }

    #[DataProvider('provideLocaleTitleWithRegexp')]
    #[RequiresPhpExtension('intl')]
    public function testLocaleTitleWithRegexp(string $locale, string $expected, string $origin, string $regexp)
    {
        $this->assertSame($expected, (string) static::createFromString($origin)->localeTitle($locale, $regexp));
    }

    public static function provideLocaleTitleWithRegexp(): array
    {
        return [
            // Dutch, titlecasing 'ij' gives 'IJ' with the locale and 'Ij' without it
            ['nl', 'IJssel is', 'ijssel is', '/^ij/'],
            ['en', 'Ijssel is', 'ijssel is', '/^ij/'],
        ];
    }

    public static function provideCreateFromCodePoint(): array
    {
        return [
            ['', []],
            ['*', [42]],
            ['AZ', [65, 90]],
            ['€', [8364]],
            ['€', [0x20AC]],
            ['Ʃ', [425]],
            ['Ʃ', [0x1A9]],
            ['☢☎❄', [0x2622, 0x260E, 0x2744]],
        ];
    }

    public static function provideBytesAt(): array
    {
        return array_merge(
            parent::provideBytesAt(),
            [
                [[0xC3, 0xA4], 'Späßchen', 2],
                [[0xC3, 0x9F], 'Späßchen', -5],
            ]
        );
    }

    #[DataProvider('provideCodePointsAt')]
    public function testCodePointsAt(array $expected, string $string, int $offset, ?int $form = null)
    {
        if (2 !== grapheme_strlen('च्छे') && 'नमस्ते' === $string) {
            $this->markTestSkipped('Skipping due to issue ICU-21661.');
        }

        $instance = static::createFromString($string);
        $instance = $form ? $instance->normalize($form) : $instance;

        $this->assertSame($expected, $instance->codePointsAt($offset));
    }

    public static function provideCodePointsAt(): array
    {
        $data = [
            [[], '', 0],
            [[], 'a', 1],
            [[0x53], 'Späßchen', 0],
            [[0xE4], 'Späßchen', 2],
            [[0xDF], 'Späßchen', -5],
        ];

        // Skip this set if we encounter an issue in PCRE2
        // @see https://github.com/PCRE2Project/pcre2/issues/361
        if (3 === grapheme_strlen('☢☎❄')) {
            $data[] = [[0x260E], '☢☎❄', 1];
        }

        return $data;
    }

    public static function provideLength(): array
    {
        return [
            [1, 'a'],
            [1, 'ß'],
            [2, 'is'],
            [3, 'PHP'],
            [3, '한국어'],
            [4, 'Java'],
            [7, 'Symfony'],
            [10, 'pineapples'],
            [22, 'Symfony is super cool!'],
        ];
    }

    public static function provideIndexOf(): array
    {
        return array_merge(
            parent::provideIndexOf(),
            [
                [1, '한국어', '국', 0],
                [1, '한국어', '국', 1],
                [null, '한국어', '국', 2],
                [8, 'der Straße nach Paris', 'ß', 4],
            ]
        );
    }

    public static function provideIndexOfIgnoreCase(): array
    {
        return array_merge(
            parent::provideIndexOfIgnoreCase(),
            [
                [3, 'DÉJÀ', 'À', 0],
                [3, 'DÉJÀ', 'à', 0],
                [1, 'DÉJÀ', 'É', 1],
                [1, 'DÉJÀ', 'é', 1],
                [1, 'aςσb', 'ΣΣ', 0],
                [16, 'der Straße nach Paris', 'Paris', 0],
                [8, 'der Straße nach Paris', 'ß', 4],
            ]
        );
    }

    public static function provideIndexOfLast(): array
    {
        return array_merge(
            parent::provideIndexOfLast(),
            [
                [null, '한국어', '', 0],
                [1, '한국어', '국', 0],
                [5, '한국어어어어국국', '어', 0],
                // these test the fix done in bugs.php.net/74264
                [15, 'abcdéf12é45abcdéf', 'é', 0],
                [8, 'abcdéf12é45abcdéf', 'é', -4],
                // multi-grapheme needle with overlapping matches: ICU still resolves these
                // too far left without the offset correction in UnicodeString::indexOfLast()
                [1, 'ééé', 'éé', -1],
                [1, 'ééé', 'éé', -2],
                [1, 'éééé', 'éé', -3],
            ]
        );
    }

    public static function provideIndexOfLastIgnoreCase(): array
    {
        return array_merge(
            parent::provideIndexOfLastIgnoreCase(),
            [
                [null, '한국어', '', 0],
                [3, 'DÉJÀ', 'à', 0],
                [3, 'DÉJÀ', 'À', 0],
                [6, 'DÉJÀÀÀÀ', 'à', 0],
                [6, 'DÉJÀÀÀÀ', 'à', 3],
                [5, 'DÉJÀÀÀÀ', 'àà', 0],
                [2, 'DÉJÀÀÀÀ', 'jà', 0],
                [2, 'DÉJÀÀÀÀ', 'jà', -5],
                [6, 'DÉJÀÀÀÀ!', 'à', -2],
                // these test the fix done in bugs.php.net/74264
                [5, 'DÉJÀÀÀÀ', 'à', -2],
                [15, 'abcdéf12é45abcdéf', 'é', 0],
                [8, 'abcdéf12é45abcdéf', 'é', -4],
                [1, 'aςσb', 'ΣΣ', 0],
                // multi-grapheme needle with overlapping matches: ICU still resolves these
                // too far left without the offset correction in UnicodeString::indexOfLast()
                [1, 'ééé', 'éé', -1],
                [1, 'éééé', 'éé', -3],
            ]
        );
    }

    public static function provideSplit(): array
    {
        return array_merge(
            parent::provideSplit(),
            [
                [
                    '會|意|文|字|/|会|意|文|字',
                    '|',
                    [
                        static::createFromString('會'),
                        static::createFromString('意'),
                        static::createFromString('文'),
                        static::createFromString('字'),
                        static::createFromString('/'),
                        static::createFromString('会'),
                        static::createFromString('意'),
                        static::createFromString('文'),
                        static::createFromString('字'),
                    ],
                    null,
                ],
                [
                    '會|意|文|字|/|会|意|文|字',
                    '|',
                    [
                        static::createFromString('會'),
                        static::createFromString('意'),
                        static::createFromString('文'),
                        static::createFromString('字'),
                        static::createFromString('/|会|意|文|字'),
                    ],
                    5,
                ],
            ]
        );
    }

    public static function provideChunk(): array
    {
        return array_merge(
            parent::provideChunk(),
            [
                [
                    'déjà',
                    [
                        static::createFromString('d'),
                        static::createFromString('é'),
                        static::createFromString('j'),
                        static::createFromString('à'),
                    ],
                    1,
                ],
                [
                    'déjà',
                    [
                        static::createFromString('dé'),
                        static::createFromString('jà'),
                    ],
                    2,
                ],
            ]
        );
    }

    public function testTrimWithInvalidUtf8CharList()
    {
        $this->expectException(InvalidArgumentException::class);

        static::createFromString('Symfony')->trim("\xE9");
    }

    public function testTrimStartWithInvalidUtf8CharList()
    {
        $this->expectException(InvalidArgumentException::class);

        static::createFromString('Symfony')->trimStart("\xE9");
    }

    public function testTrimEndWithInvalidUtf8CharList()
    {
        $this->expectException(InvalidArgumentException::class);

        static::createFromString('Symfony')->trimEnd("\xE9");
    }

    public static function provideTrim(): array
    {
        return array_merge(
            parent::provideTrim(),
            [
                ['abc', 'éàabcÿ', 'à..ÿ'],
                ['€', 'aé€zß', 'a..é'],
                ['é', "\u{A0}a\té\u{9F}", "\u{0}..\u{A0}"],
                ['abc', '😂abc🙈', '😀..🙏'],
                ['bc', 'a.bc.a', 'a..'],
                ['bc', '.abc..a', '..a'],
                ['abc', '..abc.', '...'],
                ['b.xyz.b', 'cab.xyz.bac', 'c..a'],
                ['xyz', 'ab.cxyz.cba', 'a..b..c'],
            ]
        );
    }

    public static function provideTrimStart(): array
    {
        return array_merge(
            parent::provideTrimStart(),
            [
                ['abcÿ', 'éàabcÿ', 'à..ÿ'],
                ['bc.a', 'a.bc.a', 'a..'],
            ]
        );
    }

    public static function provideTrimEnd(): array
    {
        return array_merge(
            parent::provideTrimEnd(),
            [
                ['éàabc', 'éàabcÿ', 'à..ÿ'],
                ['cab.xyz.b', 'cab.xyz.bac', 'c..a'],
            ]
        );
    }

    public static function provideLower(): array
    {
        return array_merge(
            parent::provideLower(),
            [
                // French
                ['garçon', 'garçon'],
                ['garçon', 'GARÇON'],
                ["œuvre d'art", "Œuvre d'Art"],

                // Spanish
                ['el niño', 'El Niño'],

                // Romanian
                ['împărat', 'Împărat'],

                // Random symbols
                ['déjà σσς i̇iıi', 'DÉJÀ Σσς İIıi'],
            ]
        );
    }

    public static function provideLowerWithRegexp(): array
    {
        return array_merge(
            parent::provideLowerWithRegexp(),
            [
                // French
                ['éVEIL', 'ÉVEIL', '/^./'],

                // Dutch, the IJ digraph is two characters
                ['iJSSEL', 'IJSSEL', '/^./'],
                ['ijSSEL', 'IJSSEL', '/^IJ|^./'],

                // Random symbols
                ['i̇IIıi', 'İIIıi', '/^./'],
            ]
        );
    }

    public static function provideLocaleLower(): array
    {
        return [
            // Lithuanian
            // Introduce an explicit dot above when lowercasing capital I's and J's
            // whenever there are more accents above.
            // LATIN CAPITAL LETTER I WITH OGONEK -> LATIN SMALL LETTER I WITH OGONEK
            ['lt', 'į', 'Į'],
            // LATIN CAPITAL LETTER I WITH GRAVE -> LATIN SMALL LETTER I COMBINING DOT ABOVE
            ['lt', 'i̇̀', 'Ì'],
            // LATIN CAPITAL LETTER I WITH ACUTE -> LATIN SMALL LETTER I COMBINING DOT ABOVE COMBINING ACUTE ACCENT
            ['lt', 'i̇́', 'Í'],
            // LATIN CAPITAL LETTER I WITH TILDE -> LATIN SMALL LETTER I COMBINING DOT ABOVE COMBINING TILDE
            ['lt', 'i̇̃', 'Ĩ'],

            // Turkish and Azeri
            // When lowercasing, remove dot_above in the sequence I + dot_above, which will turn into 'i'.
            // LATIN CAPITAL LETTER I WITH DOT ABOVE -> LATIN SMALL LETTER I
            ['tr', 'i', 'İ'],
            ['tr_TR', 'i', 'İ'],
            ['az', 'i', 'İ'],

            // Default casing rules
            // LATIN CAPITAL LETTER I WITH DOT ABOVE -> LATIN SMALL LETTER I COMBINING DOT ABOVE
            ['en_US', 'i̇', 'İ'],
            ['en', 'i̇', 'İ'],
        ];
    }

    public static function provideLocaleUpper(): array
    {
        return [
            // Turkish and Azeri
            // When uppercasing, i turns into a dotted capital I
            // LATIN SMALL LETTER I -> LATIN CAPITAL LETTER I WITH DOT ABOVE
            ['tr', 'İ', 'i'],
            ['tr_TR', 'İ', 'i'],
            ['az', 'İ', 'i'],

            // Greek
            // Remove accents when uppercasing
            // GREEK SMALL LETTER ALPHA WITH TONOS -> GREEK CAPITAL LETTER ALPHA
            ['el', 'Α', 'ά'],
            ['el_GR', 'Α', 'ά'],

            // Default casing rules
            // GREEK SMALL LETTER ALPHA WITH TONOS -> GREEK CAPITAL LETTER ALPHA WITH TONOS
            ['en_US', 'Ά', 'ά'],
            ['en', 'Ά', 'ά'],
        ];
    }

    public static function provideLocaleTitle(): array
    {
        return [
            // Greek
            // Titlecasing words, should keep the accents on the first letter
            ['el', 'Άδικος', 'άδικος'],
            ['el_GR', 'Άδικος', 'άδικος'],
            ['en', 'Άδικος', 'άδικος'],

            // Dutch
            // Title casing should treat 'ij' as one character
            ['nl_NL', 'IJssel', 'ijssel'],
            ['nl_BE', 'IJssel', 'ijssel'],
            ['nl', 'IJssel', 'ijssel'],

            // Default casing rules
            ['en', 'Ijssel', 'ijssel'],

            // Every word is titlecased, with or without a locale transliterator
            ['nl', 'Hello World', 'hELLO wORLD'],
            ['en', 'Hello World', 'hELLO wORLD'],
        ];
    }

    public static function provideUpper(): array
    {
        return array_merge(
            parent::provideUpper(),
            [
                // French
                ['GARÇON', 'garçon'],
                ['GARÇON', 'GARÇON'],
                ["ŒUVRE D'ART", "Œuvre d'Art"],

                // German
                ['ÄUSSERST', 'äußerst'],

                // Spanish
                ['EL NIÑO', 'El Niño'],

                // Romanian
                ['ÎMPĂRAT', 'Împărat'],

                // Random symbols
                ['DÉJÀ ΣΣΣ İIII', 'Déjà Σσς İIıi'],
            ]
        );
    }

    public static function provideUpperWithRegexp(): array
    {
        return array_merge(
            parent::provideUpperWithRegexp(),
            [
                // French
                ['Éveil', 'éveil', '/^./'],

                // Dutch, the IJ digraph is two characters
                ['Ijssel', 'ijssel', '/^./'],
                ['IJssel', 'ijssel', '/^ij|^./'],
                ['Invoer', 'invoer', '/^ij|^./'],
            ]
        );
    }

    public static function provideTitle(): array
    {
        return array_merge(
            parent::provideTitle(),
            [
                ['Deja', 'deja', false],
                ['Σσς', 'σσς', false],
                ['DEJa', 'dEJa', false],
                ['ΣσΣ', 'σσΣ', false],
                ['Deja Σσς DEJa ΣσΣ', 'deja σσς dEJa σσΣ', true],

                // Spanish
                ['Última prueba', 'última prueba', false],
                ['ÚLTIMA pRUEBA', 'úLTIMA pRUEBA', false],

                ['¡Hola spain!', '¡hola spain!', false],
                ['¡HOLA sPAIN!', '¡hOLA sPAIN!', false],

                ['¡Hola Spain!', '¡hola spain!', true],
                ['¡HOLA SPAIN!', '¡hOLA sPAIN!', true],

                ['Última Prueba', 'última prueba', true],
                ['ÚLTIMA PRUEBA', 'úLTIMA pRUEBA', true],

                // Apostrophes inside a word
                ["I'm Sure They're Bill's Friends", "i'm sure they're bill's friends", true],
                ['Don’t Stop', 'don’t stop', true],
                ["L'homme Qui Rit Aujourd'hui", "l'homme qui rit aujourd'hui", true],
                ["Mr O'brien", "mr o'brien", true],
                ["Cafe\u{301}'s 'Quoted' Text", "cafe\u{301}'s 'quoted' text", true],
                ["За\u{301}мок Двери", "за\u{301}мок двери", true],
                ["A\u{301}b\u{323}\u{302}c D", "a\u{301}b\u{323}\u{302}c d", true],
                ["Те\u{488}ст Два", "те\u{488}ст два", true],
                ["1\u{FE0F}\u{20E3}First 2\u{FE0F}\u{20E3}Second", "1\u{FE0F}\u{20E3}first 2\u{FE0F}\u{20E3}second", true],
            ]
        );
    }

    public static function provideTitleWithRegexp(): array
    {
        return array_merge(
            parent::provideTitleWithRegexp(),
            [
                // French
                ['Éveil', 'éveil', '/^./'],

                // The titlecase form of a digraph differs from its uppercase form
                ['ǲenan', 'ǳenan', '/^./'],
            ]
        );
    }

    public static function provideSlice(): array
    {
        return array_merge(
            parent::provideSlice(),
            [
                ['jà', 'déjà', 2, null],
                ['jà', 'déjà', 2, null],
                ['jà', 'déjà', -2, null],
                ['jà', 'déjà', -2, 3],
                ['', 'déjà', -1, 0],
                ['', 'déjà', 1, -4],
                ['j', 'déjà', -2, -1],
                ['', 'déjà', -2, -2],
                ['', 'déjà', 5, 0],
                ['', 'déjà', -5, 0],
            ]
        );
    }

    public static function provideAppend(): array
    {
        return array_merge(
            parent::provideAppend(),
            [
                [
                    'Déjà Σσς',
                    ['Déjà', ' ', 'Σσς'],
                ],
                [
                    'Déjà Σσς İIıi',
                    ['Déjà', ' Σσς', ' İIıi'],
                ],
            ]
        );
    }

    public function testAppendInvalidUtf8String()
    {
        $this->expectException(InvalidArgumentException::class);

        static::createFromString('Symfony')->append("\xE9");
    }

    public static function providePrepend(): array
    {
        return array_merge(
            parent::providePrepend(),
            [
                [
                    'Σσς Déjà',
                    ['Déjà', 'Σσς '],
                ],
                [
                    'İIıi Σσς Déjà',
                    ['Déjà', 'Σσς ', 'İIıi '],
                ],
            ]
        );
    }

    public function testPrependInvalidUtf8String()
    {
        $this->expectException(InvalidArgumentException::class);

        static::createFromString('Symfony')->prepend("\xE9");
    }

    public static function provideBeforeAfter(): array
    {
        return array_merge(
            parent::provideBeforeAfter(),
            [
                ['jàdéjà', 'jà', 'déjàdéjà', 0, false],
                ['dé', 'jà', 'déjàdéjà', 0, true],
            ]
        );
    }

    public static function provideBeforeAfterIgnoreCase(): array
    {
        return array_merge(
            parent::provideBeforeAfterIgnoreCase(),
            [
                ['jàdéjà', 'JÀ', 'déjàdéjà', 0, false],
                ['dé', 'jÀ', 'déjàdéjà', 0, true],
                ['éjàdéjà', 'é', 'déjàdéjà', 0, false],
                ['d', 'é', 'déjàdéjà', 0, true],
                ['déjàdéjà', 'Ç', 'déjàdéjà', 0, false],
                ['déjàdéjà', 'Ç', 'déjàdéjà', 0, true],
            ]
        );
    }

    public static function provideBeforeAfterLast(): array
    {
        return array_merge(
            parent::provideBeforeAfterLast(),
            [
                ['déjàdéjà', 'Ç', 'déjàdéjà', 0, false],
                ['déjàdéjà', 'Ç', 'déjàdéjà', 0, true],
                ['éjà', 'é', 'déjàdéjà', 0, false],
                ['déjàd', 'é', 'déjàdéjà', 0, true],
            ]
        );
    }

    public static function provideBeforeAfterLastIgnoreCase(): array
    {
        return array_merge(
            parent::provideBeforeAfterLastIgnoreCase(),
            [
                ['déjàdéjà', 'Ç', 'déjàdéjà', 0, false],
                ['éjà', 'é', 'déjàdéjà', 0, false],
                ['éjà', 'É', 'déjàdéjà', 0, false],
            ]
        );
    }

    public static function provideFolded(): array
    {
        return array_merge(
            parent::provideFolded(),
            [
                ['déjà', 'DéjÀ'],
                ['σσσ', 'Σσς'],
                ['iıi̇i', 'Iıİi'],
            ]
        );
    }

    public static function provideReplace(): array
    {
        return array_merge(
            parent::provideReplace(),
            [
                ['ΣσΣ', 1, 'Σσς', 'ς', 'Σ'],
                ['漢字はユニコード', 0, '漢字はユニコード', 'foo', 'bar'],
                ['漢字ーユニコード', 1, '漢字はユニコード', 'は', 'ー'],
                ['This is a jamais-vu situation!', 1, 'This is a déjà-vu situation!', 'déjà', 'jamais'],
            ]
        );
    }

    public static function provideReplaceMatches(): array
    {
        return array_merge(
            parent::provideReplaceMatches(),
            [
                ['This is a dj-vu situation!', 'This is a déjà-vu situation!', '/([à-ú])/', ''],
            ]
        );
    }

    public static function provideReplaceIgnoreCase(): array
    {
        return array_merge(
            parent::provideReplaceIgnoreCase(),
            [
                // σ and ς are lowercase variants for Σ
                ['ΣΣΣ', 3, 'σσσ', 'σ', 'Σ'],
                ['ΣΣΣ', 3, 'σσσ', 'ς', 'Σ'],
                ['Σσ', 1, 'σσσ', 'σσ', 'Σ'],
                ['漢字はユニコード', 0, '漢字はユニコード', 'foo', 'bar'],
                ['漢字ーユニコード', 1, '漢字はユニコード', 'は', 'ー'],
                ['This is a jamais-vu situation!', 1, 'This is a déjà-vu situation!', 'DÉjÀ', 'jamais'],
            ]
        );
    }

    public function testReplaceWithInvalidUtf8Pattern()
    {
        $this->assertEquals('Symfony', static::createFromString('Symfony')->replace("\xE9", 'p'));
    }

    public function testReplaceWithInvalidUtf8PatternReplacement()
    {
        $this->expectException(InvalidArgumentException::class);

        static::createFromString('Symfony')->replace('f', "\xE9");
    }

    public static function provideCamel()
    {
        return array_merge(
            parent::provideCamel(),
            [
                ['symfonyIstÄußerstCool', 'symfony_ist_äußerst_cool'],
                ['écOLE', 'ÉcOLE'],
                ['symfonyÉCOLE', 'symfony ÉCOLE'],
                ['symfonyǅungla', 'symfony ǆungla'],
                ['हिंदीभाषा', 'हिंदी भाषा'],
                ["за\u{301}мокДвери", "за\u{301}мок двери"],
                ["X\u{323}MLHttp", "X\u{323}MLHttp"],
                ['iSymfony', 'I ❤️ Symfony'],
                ['step1Done', 'step 1️⃣ done'],
            ]
        );
    }

    public static function providePascal(): array
    {
        return array_merge(
            parent::providePascal(),
            [
                ['SymfonyIstÄußerstCool', 'symfonyIstÄußerstCool'],
                ['SymfonyWithEmojis', 'Symfony with 😃 emojis'],
                ["За\u{301}мокДвери", "за\u{301}мок двери"],
            ]
        );
    }

    public static function provideSnake()
    {
        return array_merge(
            parent::provideSnake(),
            [
                ['symfony_ist_äußerst_cool', 'symfonyIstÄußerstCool'],
                ["за\u{301}мок_двери", "за\u{301}мок двери"],
                ["ключа\u{301}_дом", "ключа\u{301}Дом"],
                ["https\u{331}_e\u{331}rror", "HTTPS\u{331}E\u{331}rror"],
            ]
        );
    }

    public static function provideKebab(): array
    {
        return [
            ...parent::provideKebab(),
            ['symfony-ist-äußerst-cool', 'symfonyIstÄußerstCool'],
            ['symfony-with-emojis', 'Symfony with 😃 emojis'],
            ["за\u{301}мок-двери", "за\u{301}мок двери"],
        ];
    }

    public static function provideEqualsTo()
    {
        return array_merge(
            parent::provideEqualsTo(),
            [
                [true, 'äußerst', 'äußerst'],
                [false, 'BÄR', 'bär'],
                [false, 'Bär', 'Bar'],
            ]
        );
    }

    public static function provideEqualsToIgnoreCase()
    {
        return array_merge(
            parent::provideEqualsToIgnoreCase(),
            [
                [true, 'Äußerst', 'äußerst'],
                [true, 'Straße', 'STRAẞE'],
                [true, 'STRAẞE', 'Straße'],
                [false, 'Straße!', 'STRAẞE'],
                [false, 'İ!', "i\u{0307}"],
                [false, 'a', "a\xFF"],
                [false, 'Bär', 'Bar'],
            ]
        );
    }

    public static function provideEnsureStart(): array
    {
        return array_merge(
            parent::provideEnsureStart(),
            [
                ['éx', 'éééx', 'é'],
                ['가x', '가가가x', '가'],
            ]
        );
    }

    public static function provideEnsureStartIgnoreCase(): array
    {
        return array_merge(
            parent::provideEnsureStartIgnoreCase(),
            [
                ['Éx', 'ÉéÉx', 'é'],
                ['éx', 'éÉéx', 'É'],
                ['STRAẞE 1', 'STRAẞE 1', 'straße'],
            ]
        );
    }

    public static function provideEnsureEndIgnoreCase(): array
    {
        return array_merge(
            parent::provideEnsureEndIgnoreCase(),
            [
                ['HAUPTSTRAẞE', 'HAUPTSTRAẞE', 'straße'],
            ]
        );
    }

    public static function provideStartsWithIgnoreCase()
    {
        return array_merge(
            parent::provideStartsWithIgnoreCase(),
            [
                [true, 'STRAẞE', 'straße'],
            ]
        );
    }

    public static function provideEndsWithIgnoreCase()
    {
        return array_merge(
            parent::provideEndsWithIgnoreCase(),
            [
                [true, 'HAUPTSTRAẞE', 'straße'],
                [true, 'Gruß', 'Uẞ'],
                [false, 'Maß.', 'ẞ'],
            ]
        );
    }

    public static function providePadBoth(): array
    {
        return array_merge(
            parent::providePadBoth(),
            [
                [' é山  ', 'é山', 5, ' '],
                ['äußerst', 'äußerst', 7, '+'],
                ['+äußerst+', 'äußerst', 9, '+'],
                ['äö.äöä', '.', 6, 'äö'],
            ]
        );
    }

    public static function providePadEnd(): array
    {
        return array_merge(
            parent::providePadEnd(),
            [
                ['é山   ', 'é山', 5, ' '],
                ['äußerst', 'äußerst', 7, '+'],
                ['äußerst+', 'äußerst', 8, '+'],
                ['.äöä', '.', 4, 'äö'],
            ]
        );
    }

    public static function providePadStart(): array
    {
        return array_merge(
            parent::providePadStart(),
            [
                ['   é山', 'é山', 5, ' '],
                ['äußerst', 'äußerst', 7, '+'],
                ['+äußerst', 'äußerst', 8, '+'],
                ['äöä.', '.', 4, 'äö'],
            ]
        );
    }

    public static function provideReverse()
    {
        return array_merge(
            parent::provideReverse(),
            [
                [str_repeat(' cba', 40), str_repeat('abc ', 40)],
                ["b\r\na", "a\r\nb"],
                ['äuß⭐erst', 'tsre⭐ßuä'],
                ['漢字ーユニコードéèΣσς', 'ςσΣèéドーコニユー字漢'],
                // ['नमस्ते', 'तेस्मन'], this case requires a version of intl that supports Unicode 15.1
            ]
        );
    }

    #[DataProvider('provideSpliceMultibyte')]
    public function testSpliceMultibyte(string $expected, string $origin, string $replacement, int $start, ?int $length = null)
    {
        $this->assertEquals(
            static::createFromString($expected),
            static::createFromString($origin)->splice($replacement, $start, $length)
        );
    }

    public static function provideSpliceMultibyte()
    {
        return [
            ['aαb_c', 'aαbβc', '_', 3, 1],
            ['αXc', 'ααbc', 'X', 1, 2],
            ['α_δ', 'αβγδ', '_', 1, -1],
            ['αβ_δ', 'αβγδ', '_', -2, 1],
        ];
    }
}
