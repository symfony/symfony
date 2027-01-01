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
use Symfony\Component\String\AbstractString;
use Symfony\Component\String\UnicodeString;

class UnicodeStringTestToStringGadget
{
    public static bool $fired = false;

    public function __toString(): string
    {
        self::$fired = true;

        return '';
    }
}

class UnicodeStringTest extends AbstractUnicodeTestCase
{
    public function testUnserializeRejectsObjectInTypedStringProperty()
    {
        $payload = \sprintf(
            'O:%d:"%s":1:{s:6:"string";O:%d:"%s":0:{}}',
            \strlen(UnicodeString::class), UnicodeString::class,
            \strlen(UnicodeStringTestToStringGadget::class), UnicodeStringTestToStringGadget::class,
        );
        UnicodeStringTestToStringGadget::$fired = false;

        try {
            unserialize($payload);
            $this->fail('Expected BadMethodCallException.');
        } catch (\BadMethodCallException $e) {
        }

        $this->assertFalse(UnicodeStringTestToStringGadget::$fired, '__toString gadget must not fire during unserialize');
    }

    #[DataProvider('provideTrimNormalization')]
    public function testTrimPrefixNormalization(string $edge, $prefix)
    {
        $this->assertSame('abc', (new UnicodeString($edge.'abc'))->trimPrefix($prefix)->toString());
    }

    #[DataProvider('provideTrimNormalization')]
    public function testTrimSuffixNormalization(string $edge, $suffix)
    {
        $this->assertSame('abc', (new UnicodeString('abc'.$edge))->trimSuffix($suffix)->toString());
    }

    public function testTrimPrefixAndTrimSuffixNormalizeListsWhenIgnoringCase()
    {
        $str = (new UnicodeString("\u{e9}abc\u{e9}"))->ignoreCase();

        $this->assertSame("abc\u{e9}", $str->trimPrefix(['x', "E\u{301}"])->toString());
        $this->assertSame("\u{e9}abc", $str->trimSuffix(['x', "E\u{301}"])->toString());
    }

    public static function provideTrimNormalization(): iterable
    {
        $nfc = "\u{00E9}";
        $nfd = "e\u{0301}";

        yield 'composed input' => [$nfc, $nfd];
        yield 'decomposed input' => [$nfd, $nfc];
        yield 'UnicodeString' => [$nfc, new UnicodeString($nfd)];
        yield 'decomposed UnicodeString' => [$nfc, (new UnicodeString($nfc))->normalize(UnicodeString::NFD)];
        yield 'array' => [$nfc, ['x', $nfd]];
        yield 'iterator' => [$nfc, new \ArrayIterator(['x', $nfd])];
        yield 'stringable' => [$nfc, new class($nfd) implements \Stringable {
            public function __construct(private string $s)
            {
            }

            public function __toString(): string
            {
                return $this->s;
            }
        }];
    }

    #[DataProvider('provideTrimPrefixGraphemeClusters')]
    public function testTrimPrefixGraphemeClusters(string $expected, string $string, $prefix)
    {
        $this->assertSame($expected, (new UnicodeString($string))->trimPrefix($prefix)->toString());
        $this->assertSame($expected, (new UnicodeString($string))->ignoreCase()->trimPrefix($prefix)->toString());
    }

    public static function provideTrimPrefixGraphemeClusters(): iterable
    {
        yield ["q\u{0301}x", "q\u{0301}x", 'q'];
        yield ['x', "q\u{0301}x", "q\u{0301}"];
        yield ["\r\nx", "\r\nx", "\r"];
        yield ['x', "\r\nx", ["\r", "\r\n"]];
    }

    #[DataProvider('provideTrimSuffixGraphemeClusters')]
    public function testTrimSuffixGraphemeClusters(string $expected, string $string, $suffix)
    {
        $this->assertSame($expected, (new UnicodeString($string))->trimSuffix($suffix)->toString());
        $this->assertSame($expected, (new UnicodeString($string))->ignoreCase()->trimSuffix($suffix)->toString());
    }

    public static function provideTrimSuffixGraphemeClusters(): iterable
    {
        yield ["a\r\n", "a\r\n", "\n"];
        yield ['a', "a\r\n", "\r\n"];
        yield ["xq\u{0301}", "xq\u{0301}", "\u{0301}"];
        yield ["\u{1F469}\u{200D}\u{2764}\u{FE0F}\u{200D}\u{1F469}", "\u{1F469}\u{200D}\u{2764}\u{FE0F}\u{200D}\u{1F469}", "\u{1F469}"];
        yield ["\u{1F1EB}\u{1F1F7}\u{1F1EB}", "\u{1F1EB}\u{1F1F7}\u{1F1EB}", "\u{1F1F7}\u{1F1EB}"];
        yield ["\u{1F1EB}\u{1F1F7}", "\u{1F1EB}\u{1F1F7}\u{1F1EB}", ["\u{1F1F7}\u{1F1EB}", "\u{1F1EB}"]];
    }

    #[DataProvider('provideNormalizedResults')]
    public function testResultsAreNormalized(string $expected, string $origin, string $method, array $arguments = [])
    {
        $this->assertSame($expected, (new UnicodeString($origin))->$method(...$arguments)->toString());
    }

    public static function provideNormalizedResults(): iterable
    {
        yield 'upper' => ["\u{03AA}\u{0301}", "\u{0390}", 'upper'];
        yield 'upper dotted i' => ["\u{0130}", "i\u{0307}", 'upper'];
        yield 'lower' => ["\u{01F0}", "J\u{030C}", 'lower'];
        yield 'title' => ["S\u{015B}", "\u{00DF}\u{0301}", 'title'];
        yield 'folded' => ["\u{01F0}", "J\u{030C}", 'folded', [false]];
        yield 'reverse' => ["\u{AC00}", "\u{1161}\u{1100}", 'reverse'];
        yield 'camel' => ["a\u{AC00}", "a\u{1100} \u{1161}", 'camel'];
        yield 'snake' => ["a_\u{01F0}", "a \u{01F0}", 'snake'];
        yield 'repeat' => ["\u{1161}\u{AC00}\u{1100}", "\u{1161}\u{1100}", 'repeat', [2]];
        yield 'wordwrap' => ["a\u{00E9}b", 'a b', 'wordwrap', [1, "e\u{0301}"]];
        yield 'wordwrap without break' => ["\u{AC01}", "\u{AC00} \u{11A8}", 'wordwrap', [1, '', true]];
    }

    #[DataProvider('provideNormalizedLocaleResults')]
    #[RequiresPhpExtension('intl')]
    public function testLocaleResultsAreNormalized(string $expected, string $origin, string $method)
    {
        $this->assertSame($expected, (new UnicodeString($origin))->$method('en')->toString());
    }

    public static function provideNormalizedLocaleResults(): iterable
    {
        yield 'localeUpper' => ["\u{0130}", "i\u{0307}", 'localeUpper'];
        yield 'localeLower' => ["\u{01F0}", "J\u{030C}", 'localeLower'];
        yield 'localeTitle' => ["S\u{015B}", "\u{00DF}\u{0301}", 'localeTitle'];
    }

    protected static function createFromString(string $string): AbstractString
    {
        return new UnicodeString($string);
    }

    public static function provideWrap(): array
    {
        return array_merge(
            parent::provideWrap(),
            [
                [
                    ['Käse' => static::createFromString('köstlich'), 'fromage' => static::createFromString('délicieux')],
                    ["Ka\u{0308}se" => "ko\u{0308}stlich", 'fromage' => 'délicieux'],
                ],
                [
                    ['a' => 1, 'ä' => ['ö' => 2, 'ü' => 3]],
                    ['a' => 1, "a\u{0308}" => ["o\u{0308}" => 2, 'ü' => 3]],
                ],
            ]
        );
    }

    public static function provideLength(): array
    {
        return array_merge(
            parent::provideLength(),
            [
                // 5 letters + 3 combining marks
                [5, 'अनुच्छेद'],
            ]
        );
    }

    public static function provideSplit(): array
    {
        return array_merge(
            parent::provideSplit(),
            [
                [
                    str_repeat('a', 130).',,x,y',
                    ',',
                    [
                        static::createFromString(str_repeat('a', 130)),
                        static::createFromString(''),
                        static::createFromString('x,y'),
                    ],
                    3,
                ],
                [
                    'अ.नु.च्.छे.द',
                    '.',
                    [
                        static::createFromString('अ'),
                        static::createFromString('नु'),
                        static::createFromString('च्'),
                        static::createFromString('छे'),
                        static::createFromString('द'),
                    ],
                    null,
                ],
                [
                    "ab\u{200B}é",
                    "\u{200B}",
                    [
                        static::createFromString('ab'),
                        static::createFromString('é'),
                    ],
                    null,
                ],
                [
                    'café',
                    "\u{200B}",
                    [
                        static::createFromString('café'),
                    ],
                    null,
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
                    str_repeat('a', 64).str_repeat('b', 64).'end',
                    [
                        static::createFromString(str_repeat('a', 64)),
                        static::createFromString(str_repeat('b', 64)),
                        static::createFromString('end'),
                    ],
                    64,
                ],
                [
                    "a\r\nb",
                    [
                        static::createFromString("a\r\n"),
                        static::createFromString('b'),
                    ],
                    2,
                ],
                [
                    'अनुच्छेद',
                    [
                        static::createFromString('अ'),
                        static::createFromString('नु'),
                        static::createFromString('च्'),
                        static::createFromString('छे'),
                        static::createFromString('द'),
                    ],
                    1,
                ],
            ]
        );
    }

    public static function provideBytesAt(): array
    {
        return array_merge(
            parent::provideBytesAt(),
            [
                [[0xC3, 0xA4], "Spa\u{0308}ßchen", 2],
                [[0x61, 0xCC, 0x88], "Spa\u{0308}ßchen", 2, UnicodeString::NFD],
                [[0xE0, 0xA4, 0xB8, 0xE0, 0xA5, 0x8D], 'नमस्ते', 2],
            ]
        );
    }

    public static function provideCodePointsAt(): array
    {
        return array_merge(
            parent::provideCodePointsAt(),
            [
                [[0xE4], "Spa\u{0308}ßchen", 2],
                [[0x61, 0x0308], "Spa\u{0308}ßchen", 2, UnicodeString::NFD],
                [[0x0938, 0x094D], 'नमस्ते', 2],
                [[0x1F1EB, 0x1F1F7], "a\u{1F1EB}\u{1F1F7}b", 1],
                [[0x1F44D, 0x1F3FD], "a\u{1F44D}\u{1F3FD}b", 1],
                [[0x1F469, 0x200D, 0x1F4BB], "a\u{1F469}\u{200D}\u{1F4BB}b", 1],
            ]
        );
    }

    public static function provideLower(): array
    {
        return array_merge(
            parent::provideLower(),
            [
                // Hindi
                ['अनुच्छेद', 'अनुच्छेद'],
            ]
        );
    }

    public static function provideUpper(): array
    {
        return array_merge(
            parent::provideUpper(),
            [
                // Hindi
                ['अनुच्छेद', 'अनुच्छेद'],
            ]
        );
    }

    public static function provideAppend(): array
    {
        return array_merge(
            parent::provideAppend(),
            [
                [
                    'तद्भव देशज',
                    ['तद्भव', ' ', 'देशज'],
                ],
                [
                    'तद्भव देशज विदेशी',
                    ['तद्भव', ' देशज', ' विदेशी'],
                ],
            ]
        );
    }

    public static function providePrepend(): array
    {
        return array_merge(
            parent::providePrepend(),
            [
                [
                    'देशज तद्भव',
                    ['तद्भव', 'देशज '],
                ],
                [
                    'विदेशी देशज तद्भव',
                    ['तद्भव', 'देशज ', 'विदेशी '],
                ],
            ]
        );
    }

    public static function provideIndexOf(): array
    {
        return array_merge(
            parent::provideIndexOf(),
            [
                [null, 'ab', "\u{200B}", 0],
                [null, 'ab', "\u{200D}", 0],
                [null, 'xab', "a\u{00AD}b", 0],
                [2, "ab\u{200B}é", "\u{200B}", 0],
                [1, "\u{200B}\u{200B}éa", "\u{200B}é", 0],
                [2, "ab\u{FE0F}a\u{FE0F}", "a\u{FE0F}", 1],
                [null, "a\u{200B}bab\u{0301}", 'ab', 0],
                [null, "a\u{FE0F}", "\u{FE0F}", 0],
            ]
        );
    }

    public static function provideIndexOfLast(): array
    {
        return array_merge(
            parent::provideIndexOfLast(),
            [
                [null, 'ab', "\u{FE0F}", 0],
                [null, 'ab', "\u{200B}", -1],
                [0, "a\u{200B}bab", "a\u{200B}b", 0],
                [1, "\u{200B}\u{200B}éa", "\u{200B}é", 0],
                [null, "a\u{200B}bab\u{0301}", 'ab', 0],
                [null, "a\u{FE0F}", "\u{FE0F}", 0],
            ]
        );
    }

    public static function provideBeforeAfter(): array
    {
        return array_merge(
            parent::provideBeforeAfter(),
            [
                ['द foo अनुच्छेद', 'द', 'अनुच्छेद foo अनुच्छेद', 0, false],
                ['अनुच्छे', 'द', 'अनुच्छेद foo अनुच्छेद', 0, true],
                ['ab', "\u{200B}", 'ab', 0, true],
                ['ab', "\u{200B}", 'ab', 0, false],
                ['a', "\u{200B}", "a\u{200B}b", 0, true],
                ["\u{200B}b", "\u{200B}", "a\u{200B}b", 0, false],
            ]
        );
    }

    public static function provideBeforeAfterIgnoreCase(): array
    {
        return array_merge(
            parent::provideBeforeAfterIgnoreCase(),
            [
                ['दछेच्नुअ', 'छेछे', 'दछेच्नुअ', 0, false],
                ['दछेच्नुअ', 'छेछे', 'दछेच्नुअ', 0, true],
                ['छेच्नुअ', 'छे', 'दछेच्नुअ', 0, false],
                ['द', 'छे', 'दछेच्नुअ', 0, true],
            ]
        );
    }

    public static function provideBeforeAfterLast(): array
    {
        return array_merge(
            parent::provideBeforeAfterLast(),
            [
                ['दछेच्नुअ-दछेच्नु-अदछेच्नु', 'छेछे', 'दछेच्नुअ-दछेच्नु-अदछेच्नु', 0, false],
                ['दछेच्नुअ-दछेच्नु-अदछेच्नु', 'छेछे', 'दछेच्नुअ-दछेच्नु-अदछेच्नु', 0, true],
                ['-दछेच्नु', '-द', 'दछेच्नुअ-दछेच्नु-अद-दछेच्नु', 0, false],
                ['दछेच्नुअ-दछेच्नु-अद', '-द', 'दछेच्नुअ-दछेच्नु-अद-दछेच्नु', 0, true],
            ]
        );
    }

    public static function provideBeforeAfterLastIgnoreCase(): array
    {
        return array_merge(
            parent::provideBeforeAfterLastIgnoreCase(),
            [
                ['दछेच्नुअ-दछेच्नु-अदछेच्नु', 'छेछे', 'दछेच्नुअ-दछेच्नु-अदछेच्नु', 0, false],
                ['दछेच्नुअ-दछेच्नु-अदछेच्नु', 'छेछे', 'दछेच्नुअ-दछेच्नु-अदछेच्नु', 0, true],
                ['-दछेच्नु', '-द', 'दछेच्नुअ-दछेच्नु-अद-दछेच्नु', 0, false],
                ['दछेच्नुअ-दछेच्नु-अद', '-द', 'दछेच्नुअ-दछेच्नु-अद-दछेच्नु', 0, true],
            ]
        );
    }

    public static function provideReplace(): array
    {
        $tests = array_merge(
            parent::provideReplace(),
            [
                [str_repeat('item ', 40), 40, str_repeat('sku ', 40), 'sku', 'item'],
                ['cafX', 1, 'café', 'é', 'X', UnicodeString::NFD],
                ['Das Innenministerium', 1, 'Das Außenministerium', 'Auß', 'Inn'],
                ['दछेच्नुद-दछेच्नु-ददछेच्नु', 2, 'दछेच्नुअ-दछेच्नु-अदछेच्नु', 'अ', 'द'],
                ['abXé', 1, "ab\u{200B}é", "\u{200B}", 'X'],
                ['café', 0, 'café', "\u{200B}", 'X'],
                ['caféX', 1, "café\0", "\0", 'X'],
                ["a\u{00AD}bé X", 1, "a\u{00AD}bé ab", 'ab', 'X'],
                ['می خواهم', 1, "می\u{200C}خواهم", "\u{200C}", ' '],
                [str_repeat('-', 255).'X-X', 2, str_repeat('-', 255).'é-é', 'é', 'X'],
                [str_repeat('-', 254).'X'.str_repeat('-', 300).'X', 2, str_repeat('-', 254).'abc'.str_repeat('-', 300).'abc', 'abc', 'X'],
                [str_repeat('漢', 100).'X'.str_repeat('字', 100).'X', 2, str_repeat('漢', 100).'é'.str_repeat('字', 100).'é', 'é', 'X'],
            ]
        );

        if (\extension_loaded('intl')) {
            $tests[] = ["X q\u{0303}", 1, "q q\u{0303}", 'q', 'X'];
        }

        return $tests;
    }

    public function testReplaceDoesNotSplitGraphemeClustersAfterManyBytes()
    {
        if (!\extension_loaded('intl')) {
            $this->markTestSkipped('Without ext-intl, a match can end inside a grapheme cluster.');
        }

        $string = new UnicodeString(str_repeat('-', 257)."q\u{0303}-q");
        $this->assertSame(str_repeat('-', 257)."q\u{0303}-X", $string->replace('q', 'X')->toString());
        $this->assertCount(2, $string->split('q'));

        $string = new UnicodeString(str_repeat('-', 257)."\r\n-\r");
        $this->assertSame(str_repeat('-', 257)."\r\n-X", $string->replace("\r", 'X')->toString());
        $this->assertCount(2, $string->split("\r"));
    }

    public function testReplaceAndSplitDoNotDependOnTheDistanceToNonAsciiChars()
    {
        $short = new UnicodeString("a\x01bab-é");
        $long = new UnicodeString("a\x01bab".str_repeat('-', 300).'é');

        $this->assertSame($short->replace('ab', 'X')->slice(0, 3)->toString(), $long->replace('ab', 'X')->slice(0, 3)->toString());
        $this->assertCount(\count($short->split('ab')), $long->split('ab'));
    }

    public function testReplaceAndSplitWithManyMatches()
    {
        $string = new UnicodeString('é'.str_repeat('@', 100000)."\r\n");

        $this->assertSame('é'.str_repeat(' at ', 100000)."\r\n", $string->replace('@', ' at ')->toString());
        $this->assertCount(100001, $string->split('@'));

        $string = (new UnicodeString(str_repeat('éQ', 50000)))->ignoreCase();

        $this->assertSame(str_repeat('é-', 50000), $string->replace('q', '-')->toString());
        $this->assertCount(50001, $string->split('q'));
    }

    public static function provideReplaceIgnoreCase(): array
    {
        return array_merge(
            parent::provideReplaceIgnoreCase(),
            [
                ['Das Aussenministerium', 1, 'Das Außenministerium', 'auß', 'Auss'],
                ['दछेच्नुद-दछेच्नु-ददछेच्नु', 2, 'दछेच्नुअ-दछेच्नु-अदछेच्नु', 'अ', 'द'],
                ['abXé', 1, "ab\u{200B}é", "\u{200B}", 'X'],
                ["A\u{00AD}Bé X", 1, "A\u{00AD}Bé AB", 'ab', 'X'],
                ['STRAXEé', 1, 'STRAẞEé', 'ß', 'X'],
                ['می خواهم', 1, "می\u{200C}خواهم", "\u{200C}", ' '],
            ]
        );
    }

    public static function provideEnsureStart(): array
    {
        return array_merge(
            parent::provideEnsureStart(),
            [
                ["qq\u{0303}x", "qqq\u{0303}x", 'q'],
                ["\r\r\nx", "\r\r\r\nx", "\r"],
                ["aba\x01b-é", "aba\x01b-é", 'ab'],
            ]
        );
    }

    public static function provideEnsureStartIgnoreCase(): array
    {
        return array_merge(
            parent::provideEnsureStartIgnoreCase(),
            [
                ["x\u{0345}é".str_repeat("\u{0303}", 10)."x\u{03B9}\u{0303}z", "x\u{0345}é".str_repeat("\u{0303}", 10)."x\u{03B9}\u{0303}z", "x\u{03B9}"],
            ]
        );
    }

    public function testEnsureStartOnNfdString()
    {
        $string = (new UnicodeString(str_repeat('가', 3).'x'))->normalize(UnicodeString::NFD);

        $this->assertSame('가x', $string->ensureStart('가')->toString());
    }

    public static function provideStartsWith()
    {
        return array_merge(
            parent::provideStartsWith(),
            [
                [false, "cle\u{0301} prive\u{0301}e", 'cle', UnicodeString::NFD],
                [true, "cle\u{0301} prive\u{0301}e", 'clé', UnicodeString::NFD],
                [true, '06', '0'],
                [true, '0', '0'],
                [true, '012', '01'],
            ]
        );
    }

    public static function provideEndsWith()
    {
        return array_merge(
            parent::provideEndsWith(),
            [
                [false, "cle\u{0301} prive\u{0301}e", 'ee', UnicodeString::NFD],
                [true, "cle\u{0301} prive\u{0301}e", 'ée', UnicodeString::NFD],
                [false, '06', '0'],
                [true, '06', '6'],
                [true, '0', '0'],
                [true, '10', '0'],
                [false, "a\r\n", "\n"],
                [true, "a\r\n", "\r\n"],
                [false, "xq\u{0301}", "\u{0301}"],
                [false, "\u{1F469}\u{200D}\u{2764}\u{FE0F}\u{200D}\u{1F469}", "\u{1F469}"],
                [false, "\u{1F1EB}\u{1F1F7}\u{1F1EB}", "\u{1F1F7}\u{1F1EB}"],
                [true, "\u{1F1EB}\u{1F1F7}\u{1F1EB}\u{1F1F7}", "\u{1F1EB}\u{1F1F7}"],
            ]
        );
    }

    public static function provideEndsWithIgnoreCase(): array
    {
        return array_merge(
            parent::provideEndsWithIgnoreCase(),
            [
                [false, "a\r\n", "\n"],
                [false, "XQ\u{0301}", "\u{0301}"],
            ]
        );
    }

    public function testTruncateRespectsGraphemeBoundariesAndReturnsACopy()
    {
        $string = new UnicodeString("é\r\nZ");

        $copy = $string->truncate(5, '…');
        $this->assertNotSame($string, $copy);
        $this->assertSame("é\r\nZ", (string) $copy);
        $this->assertSame("é\r\nZ", (string) $string->truncate(3, '…'));
        $this->assertSame("é\r\n", (string) $string->truncate(2));
    }

    public function testSpacePaddingRespectsGraphemeClustersAndNormalization()
    {
        $this->assertSame(" 🇫🇷\r\n  ", (string) (new UnicodeString("🇫🇷\r\n"))->padBoth(5));

        $decomposed = (new UnicodeString('é'))->normalize(UnicodeString::NFD);
        $this->assertSame('é  ', (string) $decomposed->padEnd(3));
    }

    public static function provideTrim(): array
    {
        return array_merge(
            parent::provideTrim(),
            [
                [" \u{0301}x", " \u{0301}x ", null],
                ['x', "\r\nx\r\n", null],
                ['x', "\r\nx\r\n", "\r\n"],
                ['x', "\nx\r", "\r\n"],
                ["\r\nx\r\n", "\r\nx\r\n", "\n"],
                ['x', "e\u{0301}xé", 'é'],
                ['x', "éxe\u{0301}", "e\u{0301}"],
                ['x', "\u{3000}x\u{3000}", "\u{3000}"],
                ["q\u{0301}xq\u{0301}", "q\u{0301}xq\u{0301}", 'q'],
                ['x', "q\u{0301}xq\u{0301}", "q\u{0301}"],
                ["\u{1F1F7}\u{1F1EB}x", "\u{1F1F7}\u{1F1EB}x\u{1F1EB}\u{1F1F7}", "\u{1F1EB}\u{1F1F7}"],
                ["\u{1F469}\u{200D}\u{2764}\u{FE0F}\u{200D}\u{1F469}x", "\u{1F469}\u{200D}\u{2764}\u{FE0F}\u{200D}\u{1F469}x\u{1F469}", "\u{1F469}"],
                ['x', "\u{1F469}\u{200D}\u{2764}\u{FE0F}\u{200D}\u{1F469}x", "\u{1F469}\u{200D}\u{2764}\u{FE0F}\u{200D}\u{1F469}"],
                ["q\u{0301}xq\u{0301}", "q\u{0301}xq\u{0301}", 'a..z'],
                ['x', "q\u{0301}bxq\u{0301}a", "q\u{0301}a..c"],
                ['é', "\r\né\r\n", "\0..\u{A0}"],
                ["\u{1F64B}\u{200D}\u{2642}\u{FE0F}x", "\u{1F64B}\u{200D}\u{2642}\u{FE0F}x\u{1F600}", "\u{1F600}..\u{1F64F}"],
            ]
        );
    }

    public static function provideTrimStart(): array
    {
        return array_merge(
            parent::provideTrimStart(),
            [
                ["q\u{0301}a", "q\u{0301}a", 'q'],
                [" \u{0301}x", "  \u{0301}x", null],
                ["\r\nx", "\r\nx", "\r"],
            ]
        );
    }

    public static function provideTrimEnd(): array
    {
        return array_merge(
            parent::provideTrimEnd(),
            [
                ["x \u{0301}", "x \u{0301} \t", null],
                ["x\u{0600} ", "x\u{0600} ", null],
                ["a\r\n", "a\r\n", "\n"],
                ["a\r\n", "a\r\n", "\n..\n"],
            ]
        );
    }
}
