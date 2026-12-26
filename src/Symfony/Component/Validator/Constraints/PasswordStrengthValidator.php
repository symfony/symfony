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
use Symfony\Component\Validator\Exception\InvalidArgumentException;
use Symfony\Component\Validator\Exception\UnexpectedTypeException;
use Symfony\Component\Validator\Exception\UnexpectedValueException;

final class PasswordStrengthValidator extends ConstraintValidator
{
    private const ALGORITHMS = ['alphabet', 'patterns'];
    private const MAX_LENGTH = 128;
    /**
     * The rows of the qwerty, azerty, qwertz, BÉPO and Dvorak layouts, lowercase and without dead keys.
     */
    private const KEYBOARD_ROWS = [
        '1234567890', '!@#$%^&*()', 'qwertyuiop[]', "asdfghjkl;'", 'zxcvbnm,./',
        '&é"\'(-è_çà)=', 'azertyuiop', 'qsdfghjklmù', 'wxcvbn,;:!',
        '!"§$%&/()=', 'qwertzuiopü', 'asdfghjklöä', 'yxcvbnm,.-',
        'bépoèvdljzw', 'auie,ctsrnmç', "êàyx.k'qghf",
        "',.pyfgcrl/=", 'aoeuidhtns-', ';qjkxbmwvz',
    ];
    private const LEET = ['4' => 'a', '@' => 'a', '3' => 'e', '1' => 'i', '!' => 'i', '0' => 'o', '5' => 's', '$' => 's', '7' => 't'];
    private const DATES = [
        '/^(?:19|20)\d\d/',
        '/^(?:0[1-9]|[12]\d|3[01])([-\/._ ]?)(?:0[1-9]|1[0-2])\1(?:(?:19|20)\d\d|\d\d)/',
        '/^(?:0[1-9]|1[0-2])([-\/._ ]?)(?:0[1-9]|[12]\d|3[01])\1(?:(?:19|20)\d\d|\d\d)/',
        '/^(?:(?:19|20)\d\d|\d\d)([-\/._ ]?)(?:0[1-9]|1[0-2])\1(?:0[1-9]|[12]\d|3[01])/',
    ];

    /**
     * @param (\Closure(string):PasswordStrength::STRENGTH_*)|null $passwordStrengthEstimator
     * @param 'alphabet'|'patterns'|null                           $algorithm                 The built-in estimator, when no closure is given; null means "alphabet" and is deprecated
     */
    public function __construct(
        private readonly ?\Closure $passwordStrengthEstimator = null,
        private readonly ?string $algorithm = null,
    ) {
        if (null !== $algorithm && !\in_array($algorithm, self::ALGORITHMS, true)) {
            throw new InvalidArgumentException(\sprintf('The "%s" password strength algorithm is not supported. Use one of "%s".', $algorithm, implode('", "', self::ALGORITHMS)));
        }

        if (null !== $algorithm && null !== $passwordStrengthEstimator) {
            throw new InvalidArgumentException('Pass either a password strength estimator or an algorithm, not both.');
        }
    }

    public function validate(#[\SensitiveParameter] mixed $value, Constraint $constraint): void
    {
        if (!$constraint instanceof PasswordStrength) {
            throw new UnexpectedTypeException($constraint, PasswordStrength::class);
        }

        if (null === $value) {
            return;
        }

        if (!\is_string($value) && !$value instanceof \Stringable) {
            throw new UnexpectedValueException($value, 'string');
        }
        $strengthWithoutPatterns = null;

        if ('patterns' === $this->algorithm) {
            [$strength, $strengthWithoutPatterns] = self::estimatePatternStrength((string) $value);
        } else {
            if (null === $this->passwordStrengthEstimator && null === $this->algorithm) {
                trigger_deprecation('symfony/validator', '8.3', 'Validating a password without choosing its strength algorithm is deprecated, the default will change from "alphabet" to "patterns" in 9.0. Set the "validation.password_strength.algorithm" option or the "$algorithm" argument of "%s".', self::class);
            }

            $passwordStrengthEstimator = $this->passwordStrengthEstimator ?? self::estimateStrength(...);
            $strength = $passwordStrengthEstimator((string) $value);
        }

        if ($strength >= $constraint->minScore) {
            return;
        }

        if (null !== $strengthWithoutPatterns && $strengthWithoutPatterns >= $constraint->minScore) {
            $this->context->buildViolation($constraint->patternMessage)
                ->setCode(PasswordStrength::PREDICTABLE_PATTERN_ERROR)
                ->setParameter('{{ strength }}', $strength)
                ->addViolation();

            return;
        }

        $this->context->buildViolation($constraint->message)
            ->setCode(PasswordStrength::PASSWORD_STRENGTH_ERROR)
            ->setParameter('{{ strength }}', $strength)
            ->addViolation();
    }

    /**
     * Returns the estimated strength of a password.
     *
     * The higher the value, the stronger the password.
     *
     * @return PasswordStrength::STRENGTH_*
     */
    public static function estimateStrength(#[\SensitiveParameter] string $password): int
    {
        if (!$length = \strlen($password)) {
            return PasswordStrength::STRENGTH_VERY_WEAK;
        }
        $password = count_chars($password, 1);
        $chars = \count($password);

        $control = $digit = $upper = $lower = $symbol = $other = 0;
        foreach ($password as $chr => $count) {
            match (true) {
                $chr < 32 || 127 === $chr => $control = 33,
                48 <= $chr && $chr <= 57 => $digit = 10,
                65 <= $chr && $chr <= 90 => $upper = 26,
                97 <= $chr && $chr <= 122 => $lower = 26,
                128 <= $chr => $other = 128,
                default => $symbol = 33,
            };
        }

        $pool = $lower + $upper + $digit + $symbol + $control + $other;
        $entropy = $chars * log($pool, 2) + ($length - $chars) * log($chars, 2);

        return match (true) {
            $entropy >= 120 => PasswordStrength::STRENGTH_VERY_STRONG,
            $entropy >= 100 => PasswordStrength::STRENGTH_STRONG,
            $entropy >= 80 => PasswordStrength::STRENGTH_MEDIUM,
            $entropy >= 60 => PasswordStrength::STRENGTH_WEAK,
            default => PasswordStrength::STRENGTH_VERY_WEAK,
        };
    }

    /**
     * Estimates the strength of a password from its effective length.
     *
     * Each sequence, repetition, keyboard row, year or date counts as one character, leet included, like any
     * other code point. A character is worth log2(26) bits, or log2(10) when the password only has digits.
     * Mixing character classes adds nothing, since NIST SP 800-63B-4 and the NCSC advise against composition
     * rules. The thresholds are 2^50 guesses (CNIL 2022-100 with limited attempts), 2^65 (ANSSI-PG-078, low
     * to medium), 2^80 (CNIL, password alone) and 2^100 (ANSSI, strong to very strong).
     *
     * @return array{PasswordStrength::STRENGTH_*, PasswordStrength::STRENGTH_*} The strength, and the strength the password would have without its patterns
     */
    private static function estimatePatternStrength(#[\SensitiveParameter] string $password): array
    {
        $password = mb_substr($password, 0, self::MAX_LENGTH, 'UTF-8');

        if (class_exists(\Normalizer::class) && false !== $normalized = \Normalizer::normalize($password)) {
            $password = $normalized;
        }

        $chars = mb_str_split(mb_strtolower($password, 'UTF-8'), 1, 'UTF-8');
        $length = \count($chars);
        $bits = log(preg_match('/^\p{N}+$/u', $password) ? 10 : 26, 2);
        $decoded = self::decodeLeet($chars);
        $tokens = [$length => 0];

        for ($i = $length - 1; $i >= 0; --$i) {
            $tokens[$i] = $tokens[$i + 1] + 1;

            foreach (self::findPatterns($chars, $decoded, $i) as $patternLength) {
                $tokens[$i] = min($tokens[$i], $tokens[$i + $patternLength] + 1);
            }
        }

        return [self::bitsToStrength($tokens[0] * $bits), self::bitsToStrength($length * $bits)];
    }

    /**
     * Yields the lengths of the patterns starting at the given position.
     *
     * Sequences, runs and keyboard rows need four characters when they contain a letter, three otherwise,
     * so that random passwords rarely contain one. Repetitions of an earlier substring need three.
     *
     * @param list<string> $chars   The lowercase code points
     * @param list<string> $decoded The same code points, with their leet characters decoded
     *
     * @return iterable<int>
     */
    private static function findPatterns(array $chars, array $decoded, int $i): iterable
    {
        $length = \count($decoded);
        $min = preg_match('/\p{L}/u', implode('', \array_slice($decoded, $i, 3))) ? 4 : 3;

        if ($i + 2 < $length && 1 >= abs($step = mb_ord($decoded[$i + 1], 'UTF-8') - mb_ord($decoded[$i], 'UTF-8'))) {
            for ($j = $i + 2; $j < $length && mb_ord($decoded[$j], 'UTF-8') - mb_ord($decoded[$j - 1], 'UTF-8') === $step; ++$j) {
            }

            for ($l = $min; $l <= $j - $i; ++$l) {
                yield $l;
            }
        }

        for ($l = 3; $i + $l <= $length && self::isOnKeyboardRow(\array_slice($decoded, $i, $l)); ++$l) {
            if ($l >= $min) {
                yield $l;
            }
        }

        $repeat = 0;
        for ($j = 0; $j < $i; ++$j) {
            for ($l = 0; $i + $l < $length && $decoded[$j + $l] === $decoded[$i + $l]; ++$l) {
            }
            $repeat = max($repeat, $l);
        }

        for ($l = 3; $l <= $repeat; ++$l) {
            yield $l;
        }

        $window = implode('', \array_slice($chars, $i, 10));
        foreach (self::DATES as $date) {
            if (preg_match($date, $window, $matches)) {
                yield \strlen($matches[0]);
            }
        }
    }

    /**
     * @param list<string> $chars
     */
    private static function isOnKeyboardRow(array $chars): bool
    {
        $forward = implode('', $chars);
        $backward = implode('', array_reverse($chars));

        foreach (self::KEYBOARD_ROWS as $row) {
            if (str_contains($row, $forward) || str_contains($row, $backward)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Decodes the runs of leet characters that sit between letters, or between a letter and an end of the password.
     *
     * @param list<string> $chars
     *
     * @return list<string>
     */
    private static function decodeLeet(array $chars): array
    {
        $length = \count($chars);
        $isLetterOrEnd = static fn (?string $char): bool => null === $char || 1 === preg_match('/^\p{L}$/u', $char);

        for ($i = 0; $i < $length; $i = $j + 1) {
            for ($j = $i; $j < $length && isset(self::LEET[$chars[$j]]); ++$j) {
            }

            if ($j > $i && ($i > 0 || $j < $length) && $isLetterOrEnd($chars[$i - 1] ?? null) && $isLetterOrEnd($chars[$j] ?? null)) {
                for ($k = $i; $k < $j; ++$k) {
                    $chars[$k] = self::LEET[$chars[$k]];
                }
            }
        }

        return $chars;
    }

    /**
     * @return PasswordStrength::STRENGTH_*
     */
    private static function bitsToStrength(float $bits): int
    {
        return match (true) {
            $bits >= 100 => PasswordStrength::STRENGTH_VERY_STRONG,
            $bits >= 80 => PasswordStrength::STRENGTH_STRONG,
            $bits >= 65 => PasswordStrength::STRENGTH_MEDIUM,
            $bits >= 50 => PasswordStrength::STRENGTH_WEAK,
            default => PasswordStrength::STRENGTH_VERY_WEAK,
        };
    }
}
