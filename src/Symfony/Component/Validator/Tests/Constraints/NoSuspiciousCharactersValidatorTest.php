<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Validator\Tests\Constraints;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use Symfony\Component\Validator\Constraints\NoSuspiciousCharacters;
use Symfony\Component\Validator\Constraints\NoSuspiciousCharactersValidator;
use Symfony\Component\Validator\Test\ConstraintValidatorTestCase;

/**
 * @extends ConstraintValidatorTestCase<NoSuspiciousCharactersValidator>
 */
#[RequiresPhpExtension('intl')]
class NoSuspiciousCharactersValidatorTest extends ConstraintValidatorTestCase
{
    protected function createValidator(): NoSuspiciousCharactersValidator
    {
        return new NoSuspiciousCharactersValidator();
    }

    #[DataProvider('provideNonSuspiciousStrings')]
    public function testNonSuspiciousStrings(string $string, array $options = [])
    {
        $this->validate($string, new NoSuspiciousCharacters(...$options));

        $this->assertNoViolation();
    }

    public static function provideNonSuspiciousStrings(): iterable
    {
        yield 'Characters from Common script can only fail RESTRICTION_LEVEL_ASCII' => [
            'I ❤️ Unicode',
            ['restrictionLevel' => NoSuspiciousCharacters::RESTRICTION_LEVEL_SINGLE_SCRIPT],
        ];

        yield 'RESTRICTION_LEVEL_MINIMAL cannot fail without configured locales' => [
            'àㄚԱπ৪',
            [
                'restrictionLevel' => NoSuspiciousCharacters::RESTRICTION_LEVEL_MINIMAL,
                'locales' => [],
            ],
        ];

        yield 'Zero-width non-joiner in a Persian word' => ["می\u{200C}خواهم"];

        yield 'Zero-width joiner in a Sinhala word' => ["ශ්\u{200D}රී"];

        yield 'Emoji with joiners, variation selectors and the tags of a flag' => ["\u{1F469}\u{200D}\u{1F4BB} \u{2764}\u{FE0F} \u{1F3F4}\u{E0067}\u{E0062}\u{E0077}\u{E006C}\u{E0073}\u{E007F}"];

        yield 'Hangul choseong and jungseong fillers in incomplete syllables' => ["\u{1100}\u{1160} \u{115F}\u{119E} \u{115F}\u{1160}\u{11AB}"];

        yield 'Arabic letter mark in an Arabic date' => ["\u{0661}\u{0662}\u{061C}/\u{0660}\u{0663}"];

        yield 'Mongolian free variation selector and vowel separator' => ["\u{182D}\u{180B}\u{1820} \u{182C}\u{1820}\u{1837}\u{180E}\u{1820}"];

        yield 'Combining grapheme joiner between the points of a Hebrew word' => ["\u{05DC}\u{05B7}\u{034F}\u{05B4}\u{05DD}"];

        yield 'Braille words separated by blank patterns' => ["\u{2813}\u{280A}\u{2800}\u{2800}\u{2801}\u{2807}\u{2807}"];

        yield 'Braille paragraph that starts with blank patterns' => ["\u{2800}\u{2800}\u{2813}\u{280A}"];

        yield 'Invisible characters are allowed when CHECK_INVISIBLE is disabled' => [
            "ad\u{200B}min",
            ['checks' => NoSuspiciousCharacters::CHECK_MIXED_NUMBERS | NoSuspiciousCharacters::CHECK_HIDDEN_OVERLAY],
        ];
    }

    #[DataProvider('provideSuspiciousStrings')]
    public function testSuspiciousStrings(string $string, array $options, array $errors)
    {
        $this->validate($string, new NoSuspiciousCharacters(...$options));

        $violations = null;

        foreach ($errors as $code => $message) {
            if (null === $violations) {
                $violations = $this->buildViolation($message);
            } else {
                $violations = $violations->buildNextViolation($message);
            }

            $violations = $violations
                ->setCode($code)
                ->setParameter('{{ value }}', '"'.$string.'"')
            ;
        }

        $violations->assertRaised();
    }

    public static function provideSuspiciousStrings(): iterable
    {
        yield 'Fails RESTRICTION_LEVEL check because of character outside ASCII range' => [
            'à',
            ['restrictionLevel' => NoSuspiciousCharacters::RESTRICTION_LEVEL_ASCII],
            [NoSuspiciousCharacters::RESTRICTION_LEVEL_ERROR => 'This value contains characters that are not allowed by the current restriction-level.'],
        ];

        yield 'Fails RESTRICTION_LEVEL check because of mixed-script string' => [
            'àㄚ',
            [
                'restrictionLevel' => NoSuspiciousCharacters::RESTRICTION_LEVEL_SINGLE_SCRIPT,
                'locales' => ['en', 'zh_Hant_TW'],
            ],
            [NoSuspiciousCharacters::RESTRICTION_LEVEL_ERROR => 'This value contains characters that are not allowed by the current restriction-level.'],
        ];

        yield 'Fails RESTRICTION_LEVEL check because RESTRICTION_LEVEL_HIGH disallows Armenian script' => [
            'àԱ',
            [
                'restrictionLevel' => NoSuspiciousCharacters::RESTRICTION_LEVEL_HIGH,
                'locales' => ['en', 'hy_AM'],
            ],
            [NoSuspiciousCharacters::RESTRICTION_LEVEL_ERROR => 'This value contains characters that are not allowed by the current restriction-level.'],
        ];

        yield 'Fails RESTRICTION_LEVEL check because RESTRICTION_LEVEL_MODERATE disallows Greek script' => [
            'àπ',
            [
                'restrictionLevel' => NoSuspiciousCharacters::RESTRICTION_LEVEL_MODERATE,
                'locales' => ['en', 'el_GR'],
            ],
            [NoSuspiciousCharacters::RESTRICTION_LEVEL_ERROR => 'This value contains characters that are not allowed by the current restriction-level.'],
        ];

        yield 'Fails RESTRICTION_LEVEL check because of characters missing from the configured locales’ scripts' => [
            'àπ',
            [
                'restrictionLevel' => NoSuspiciousCharacters::RESTRICTION_LEVEL_MINIMAL,
                'locales' => ['en'],
            ],
            [NoSuspiciousCharacters::RESTRICTION_LEVEL_ERROR => 'This value contains characters that are not allowed by the current restriction-level.'],
        ];

        yield 'Fails INVISIBLE check because of duplicated non-spacing mark' => [
            'à̀',
            [
                'checks' => NoSuspiciousCharacters::CHECK_INVISIBLE,
            ],
            [NoSuspiciousCharacters::INVISIBLE_ERROR => 'Using invisible characters is not allowed.'],
        ];

        foreach ([
            'zero-width space' => "ad\u{200B}min",
            'zero-width no-break space' => "admin\u{FEFF}",
            'word joiner' => "ad\u{2060}min",
            'right-to-left override' => "\u{202E}nimda",
            'right-to-left isolate' => "\u{2067}nimda\u{2069}",
            'tag character' => "admin\u{E0072}",
            'tag characters after a black flag' => "\u{1F3F4}\u{E0061}\u{E0064}\u{E006D}\u{E0069}\u{E006E}\u{E007F}",
            'zero-width space next to invalid UTF-8' => "ad\u{200B}min\xFF",
            'Hangul filler' => "admin\u{3164}",
            'halfwidth Hangul filler' => "admin\u{FFA0}",
            'Hangul choseong filler' => "admin\u{115F}",
            'Hangul jungseong filler' => "admin\u{1160}",
            'Hangul choseong and jungseong fillers without a final consonant' => "admin\u{115F}\u{1160}",
            'Khmer inherent vowel aq' => "admin\u{17B4}",
            'Khmer inherent vowel aa' => "\u{1780}\u{17B5}",
            'combining grapheme joiner' => "admin\u{034F}",
            'combining grapheme joiner between letters' => "ad\u{034F}min",
            'blank Braille pattern after a word' => "admin\u{2800}",
            'blank Braille pattern before a word' => "\u{2800}admin",
            'blank Braille patterns only' => "\u{2800}\u{2800}",
        ] as $name => $string) {
            yield 'Fails INVISIBLE check because of '.$name => [
                $string,
                [],
                [NoSuspiciousCharacters::INVISIBLE_ERROR => 'Using invisible characters is not allowed.'],
            ];
        }

        yield 'Fails INVISIBLE check whatever the restriction level' => [
            "ad\u{200B}min",
            ['restrictionLevel' => NoSuspiciousCharacters::RESTRICTION_LEVEL_NONE],
            [NoSuspiciousCharacters::INVISIBLE_ERROR => 'Using invisible characters is not allowed.'],
        ];

        yield 'Fails MIXED_NUMBERS check because of different numbering systems' => [
            '8৪',
            [
                'checks' => NoSuspiciousCharacters::CHECK_MIXED_NUMBERS,
            ],
            [NoSuspiciousCharacters::MIXED_NUMBERS_ERROR => 'Mixing numbers from different scripts is not allowed.'],
        ];

        yield 'Fails HIDDEN_OVERLAY check because of hidden combining character' => [
            'i̇',
            [
                'checks' => NoSuspiciousCharacters::CHECK_HIDDEN_OVERLAY,
            ],
            [NoSuspiciousCharacters::HIDDEN_OVERLAY_ERROR => 'Using hidden overlay characters is not allowed.'],
        ];

        yield 'Fails both HIDDEN_OVERLAY and RESTRICTION_LEVEL checks' => [
            'i̇',
            [
                'checks' => NoSuspiciousCharacters::CHECK_HIDDEN_OVERLAY,
                'restrictionLevel' => NoSuspiciousCharacters::RESTRICTION_LEVEL_ASCII,
            ],
            [
                NoSuspiciousCharacters::RESTRICTION_LEVEL_ERROR => 'This value contains characters that are not allowed by the current restriction-level.',
                NoSuspiciousCharacters::HIDDEN_OVERLAY_ERROR => 'Using hidden overlay characters is not allowed.',
            ],
        ];

        yield 'Fails both RESTRICTION_LEVEL and INVISIBLE checks' => [
            "ad\u{200B}min",
            ['restrictionLevel' => NoSuspiciousCharacters::RESTRICTION_LEVEL_ASCII],
            [
                NoSuspiciousCharacters::RESTRICTION_LEVEL_ERROR => 'This value contains characters that are not allowed by the current restriction-level.',
                NoSuspiciousCharacters::INVISIBLE_ERROR => 'Using invisible characters is not allowed.',
            ],
        ];
    }

    public function testConstants()
    {
        $this->assertSame(\Spoofchecker::INVISIBLE, NoSuspiciousCharacters::CHECK_INVISIBLE);
        $this->assertSame(\Spoofchecker::ASCII, NoSuspiciousCharacters::RESTRICTION_LEVEL_ASCII);
        $this->assertSame(\Spoofchecker::SINGLE_SCRIPT_RESTRICTIVE, NoSuspiciousCharacters::RESTRICTION_LEVEL_SINGLE_SCRIPT);
        $this->assertSame(\Spoofchecker::HIGHLY_RESTRICTIVE, NoSuspiciousCharacters::RESTRICTION_LEVEL_HIGH);
        $this->assertSame(\Spoofchecker::MODERATELY_RESTRICTIVE, NoSuspiciousCharacters::RESTRICTION_LEVEL_MODERATE);
        $this->assertSame(\Spoofchecker::MINIMALLY_RESTRICTIVE, NoSuspiciousCharacters::RESTRICTION_LEVEL_MINIMAL);
        $this->assertSame(\Spoofchecker::UNRESTRICTIVE, NoSuspiciousCharacters::RESTRICTION_LEVEL_NONE);
    }

    public function testValidatorFiltersEmptyDefaultLocales()
    {
        $this->validator = new NoSuspiciousCharactersValidator(['en', '', 'fr', null, 'de']);

        $this->validate('abc', new NoSuspiciousCharacters());

        $this->assertNoViolation();
    }
}
