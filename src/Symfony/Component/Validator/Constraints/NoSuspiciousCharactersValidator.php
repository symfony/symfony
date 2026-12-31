<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Validator\Constraints;

use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;
use Symfony\Component\Validator\Exception\LogicException;
use Symfony\Component\Validator\Exception\UnexpectedTypeException;
use Symfony\Component\Validator\Exception\UnexpectedValueException;

/**
 * @author Mathieu Lechat <math.lechat@gmail.com>
 */
class NoSuspiciousCharactersValidator extends ConstraintValidator
{
    private const CHECK_RESTRICTION_LEVEL = 16;
    private const CHECK_SINGLE_SCRIPT = 16;
    private const CHECK_CHAR_LIMIT = 64;

    private const CHECK_ERROR = [
        self::CHECK_RESTRICTION_LEVEL => [
            'code' => NoSuspiciousCharacters::RESTRICTION_LEVEL_ERROR,
            'messageProperty' => 'restrictionLevelMessage',
        ],
        NoSuspiciousCharacters::CHECK_INVISIBLE => [
            'code' => NoSuspiciousCharacters::INVISIBLE_ERROR,
            'messageProperty' => 'invisibleMessage',
        ],
        self::CHECK_CHAR_LIMIT => [
            'code' => NoSuspiciousCharacters::RESTRICTION_LEVEL_ERROR,
            'messageProperty' => 'restrictionLevelMessage',
        ],
        NoSuspiciousCharacters::CHECK_MIXED_NUMBERS => [
            'code' => NoSuspiciousCharacters::MIXED_NUMBERS_ERROR,
            'messageProperty' => 'mixedNumbersMessage',
        ],
        NoSuspiciousCharacters::CHECK_HIDDEN_OVERLAY => [
            'code' => NoSuspiciousCharacters::HIDDEN_OVERLAY_ERROR,
            'messageProperty' => 'hiddenOverlayMessage',
        ],
    ];

    /**
     * Matches the default ignorable code points that restriction levels let through as part of the Common script:
     * zero-width spaces, word joiner, invisible operators, bidirectional embeddings, overrides and isolates, deprecated,
     * shorthand and musical format characters, tag characters, and the code points reserved for such characters.
     * Also matches the Hangul fillers, the deprecated Khmer inherent vowels, the combining grapheme joiner and the blank
     * Braille pattern, as restriction levels allow them next to Latin letters.
     *
     * Tag characters are skipped in the flags of England, Scotland and Wales. Hangul choseong and jungseong fillers are
     * skipped when they are part of a syllable. The combining grapheme joiner is skipped before a combining mark, and the
     * blank Braille pattern next to another Braille pattern. Soft hyphens, direction marks, zero-width joiners and
     * non-joiners, variation selectors and the Mongolian vowel separator are not matched, as some scripts and emoji need
     * them.
     */
    private const INVISIBLE_CHARACTERS = '/
        \x{1F3F4}\x{E0067}\x{E0062}(?:\x{E0065}\x{E006E}\x{E0067}|\x{E0073}\x{E0063}\x{E0074}|\x{E0077}\x{E006C}\x{E0073})\x{E007F}(*SKIP)(*FAIL)
        | [\x{17B4}\x{17B5}\x{200B}\x{202A}-\x{202E}\x{2060}-\x{206F}\x{3164}\x{FEFF}\x{FFA0}\x{FFF0}-\x{FFF8}\x{1BCA0}-\x{1BCA3}\x{1D173}-\x{1D17A}\x{E0000}-\x{E00FF}\x{E01F0}-\x{E0FFF}]
        | \x{115F}(?![\x{1161}-\x{11A7}\x{D7B0}-\x{D7C6}]|\x{1160}[\x{11A8}-\x{11FF}\x{D7CB}-\x{D7FB}])
        | (?<![\x{1100}-\x{115F}\x{A960}-\x{A97C}])\x{1160}
        | \x{034F}(?!\p{M})
        | (?<![\x{2800}-\x{28FF}])\x{2800}++(?![\x{2801}-\x{28FF}])
    /xu';

    /**
     * @param string[] $defaultLocales
     */
    public function __construct(private readonly array $defaultLocales = [])
    {
    }

    public function validate(mixed $value, Constraint $constraint): void
    {
        if (!$constraint instanceof NoSuspiciousCharacters) {
            throw new UnexpectedTypeException($constraint, NoSuspiciousCharacters::class);
        }

        if (null === $value || '' === $value) {
            return;
        }

        if (!\is_scalar($value) && !$value instanceof \Stringable) {
            throw new UnexpectedValueException($value, 'string');
        }

        if ('' === $value = (string) $value) {
            return;
        }

        $checker = new \Spoofchecker();
        $checks = $constraint->checks;

        if (method_exists($checker, 'setRestrictionLevel')) {
            $checks |= self::CHECK_RESTRICTION_LEVEL;
            $checker->setRestrictionLevel($constraint->restrictionLevel ?? NoSuspiciousCharacters::RESTRICTION_LEVEL_MODERATE);
        } elseif (NoSuspiciousCharacters::RESTRICTION_LEVEL_MINIMAL === $constraint->restrictionLevel) {
            $checks |= self::CHECK_CHAR_LIMIT;
        } elseif (NoSuspiciousCharacters::RESTRICTION_LEVEL_SINGLE_SCRIPT === $constraint->restrictionLevel) {
            $checks |= self::CHECK_SINGLE_SCRIPT | self::CHECK_CHAR_LIMIT;
        } elseif ($constraint->restrictionLevel) {
            throw new LogicException('You can only use one of RESTRICTION_LEVEL_NONE, RESTRICTION_LEVEL_MINIMAL or RESTRICTION_LEVEL_SINGLE_SCRIPT with intl compiled against ICU < 58.');
        } else {
            $checks |= self::CHECK_SINGLE_SCRIPT;
        }

        $checker->setAllowedLocales(implode(',', $constraint->locales ?? $this->defaultLocales));

        $checker->setChecks($checks);

        // ICU only looks for repeated non-spacing marks; mb_scrub() keeps invalid UTF-8 from hiding the rest of the value
        $hasInvisibleCharacters = ($checks & NoSuspiciousCharacters::CHECK_INVISIBLE) && preg_match(self::INVISIBLE_CHARACTERS, mb_scrub($value, 'UTF-8'));

        if (!$checker->isSuspicious($value, $errorCode) && !$hasInvisibleCharacters) {
            return;
        }

        foreach (self::CHECK_ERROR as $check => $error) {
            if (\PHP_VERSION_ID < 80204) {
                if (!($checks & $check)) {
                    continue;
                }

                if (NoSuspiciousCharacters::CHECK_INVISIBLE !== $check || !$hasInvisibleCharacters) {
                    $checker->setChecks($check);

                    if (!$checker->isSuspicious($value)) {
                        continue;
                    }
                }
            } elseif (!($errorCode & $check) && (NoSuspiciousCharacters::CHECK_INVISIBLE !== $check || !$hasInvisibleCharacters)) {
                continue;
            }

            $this->context->buildViolation($constraint->{$error['messageProperty']})
                ->setParameter('{{ value }}', $this->formatValue($value))
                ->setCode($error['code'])
                ->addViolation()
            ;
        }
    }
}
