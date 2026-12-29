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
use Symfony\Component\Validator\Constraints\PasswordStrength;
use Symfony\Component\Validator\Constraints\PasswordStrengthValidator;
use Symfony\Component\Validator\Exception\InvalidArgumentException;
use Symfony\Component\Validator\Test\ConstraintValidatorTestCase;
use Symfony\Component\Validator\Tests\Constraints\Fixtures\StringableValue;

class PasswordStrengthValidatorWithPatternsTest extends ConstraintValidatorTestCase
{
    protected function createValidator(): PasswordStrengthValidator
    {
        return new PasswordStrengthValidator(null, 'patterns');
    }

    #[DataProvider('provideCorpus')]
    public function testCorpus(string $password, int $alphabetStrength, int $patternsStrength)
    {
        $this->assertSame($patternsStrength, $this->estimate($password));
    }

    #[DataProvider('provideCorpus')]
    public function testTheAlphabetEstimatorIsUnchangedOnTheCorpus(string $password, int $alphabetStrength, int $patternsStrength)
    {
        $this->assertSame($alphabetStrength, PasswordStrengthValidator::estimateStrength($password));
    }

    /**
     * The weak passwords come first: the cases of the issue, years and dates, leet, keyboard rows of every
     * supported layout, repetitions and sequences. Then come random lowercase passwords, one with a symbol at
     * 80 bits for the alphabet estimator, passphrases of four and five words with and without accents, a random
     * password of all classes and the pre-existing cases.
     */
    public static function provideCorpus(): iterable
    {
        yield ['Password1234567', PasswordStrength::STRENGTH_MEDIUM, PasswordStrength::STRENGTH_VERY_WEAK];
        yield ['abcdefghijklmno', PasswordStrength::STRENGTH_WEAK, PasswordStrength::STRENGTH_VERY_WEAK];
        yield ['1234567890abcdef', PasswordStrength::STRENGTH_MEDIUM, PasswordStrength::STRENGTH_VERY_WEAK];
        yield ['azertyuiop123', PasswordStrength::STRENGTH_WEAK, PasswordStrength::STRENGTH_VERY_WEAK];
        yield ['pâtisserie', PasswordStrength::STRENGTH_WEAK, PasswordStrength::STRENGTH_VERY_WEAK];
        yield ['patisserie', PasswordStrength::STRENGTH_VERY_WEAK, PasswordStrength::STRENGTH_VERY_WEAK];
        yield ['florent.morselli', PasswordStrength::STRENGTH_MEDIUM, PasswordStrength::STRENGTH_MEDIUM];
        yield ['passwordpasswor', PasswordStrength::STRENGTH_VERY_WEAK, PasswordStrength::STRENGTH_VERY_WEAK];
        yield ['1987', PasswordStrength::STRENGTH_VERY_WEAK, PasswordStrength::STRENGTH_VERY_WEAK];
        yield ['Soleil1987', PasswordStrength::STRENGTH_VERY_WEAK, PasswordStrength::STRENGTH_VERY_WEAK];
        yield ['motdepasse2024', PasswordStrength::STRENGTH_WEAK, PasswordStrength::STRENGTH_WEAK];
        yield ['14071989', PasswordStrength::STRENGTH_VERY_WEAK, PasswordStrength::STRENGTH_VERY_WEAK];
        yield ['25/12/2026', PasswordStrength::STRENGTH_VERY_WEAK, PasswordStrength::STRENGTH_VERY_WEAK];
        yield ['1999-12-31', PasswordStrength::STRENGTH_VERY_WEAK, PasswordStrength::STRENGTH_VERY_WEAK];
        yield ['P@ssw0rd', PasswordStrength::STRENGTH_VERY_WEAK, PasswordStrength::STRENGTH_VERY_WEAK];
        yield ['P@ssw0rd!', PasswordStrength::STRENGTH_VERY_WEAK, PasswordStrength::STRENGTH_VERY_WEAK];
        yield ['p4ssw0rd123', PasswordStrength::STRENGTH_VERY_WEAK, PasswordStrength::STRENGTH_VERY_WEAK];
        yield ['Tr0ub4dor&3', PasswordStrength::STRENGTH_WEAK, PasswordStrength::STRENGTH_WEAK];
        yield ['qw3rtyu1op', PasswordStrength::STRENGTH_VERY_WEAK, PasswordStrength::STRENGTH_VERY_WEAK];
        yield ['@bcd3fgh1jklmn0pqr5tuvwxyz', PasswordStrength::STRENGTH_VERY_STRONG, PasswordStrength::STRENGTH_VERY_WEAK];
        yield ['qwertyuiop', PasswordStrength::STRENGTH_VERY_WEAK, PasswordStrength::STRENGTH_VERY_WEAK];
        yield ['qwerty123456', PasswordStrength::STRENGTH_WEAK, PasswordStrength::STRENGTH_VERY_WEAK];
        yield ['asdfghjkl', PasswordStrength::STRENGTH_VERY_WEAK, PasswordStrength::STRENGTH_VERY_WEAK];
        yield ['zxcvbnm', PasswordStrength::STRENGTH_VERY_WEAK, PasswordStrength::STRENGTH_VERY_WEAK];
        yield ['azertyuiopqsdfghjklm', PasswordStrength::STRENGTH_MEDIUM, PasswordStrength::STRENGTH_VERY_WEAK];
        yield ['wxcvbn', PasswordStrength::STRENGTH_VERY_WEAK, PasswordStrength::STRENGTH_VERY_WEAK];
        yield ['qwertzuiop', PasswordStrength::STRENGTH_VERY_WEAK, PasswordStrength::STRENGTH_VERY_WEAK];
        yield ['yxcvbnm', PasswordStrength::STRENGTH_VERY_WEAK, PasswordStrength::STRENGTH_VERY_WEAK];
        yield ['!@#$%^&*()', PasswordStrength::STRENGTH_VERY_WEAK, PasswordStrength::STRENGTH_VERY_WEAK];
        yield ['bépoèvdl', PasswordStrength::STRENGTH_WEAK, PasswordStrength::STRENGTH_VERY_WEAK];
        yield ['auie,ctsrn', PasswordStrength::STRENGTH_VERY_WEAK, PasswordStrength::STRENGTH_VERY_WEAK];
        yield ['auie2024', PasswordStrength::STRENGTH_VERY_WEAK, PasswordStrength::STRENGTH_VERY_WEAK];
        yield ['bépoèvdljzwauie,ctsrnmç', PasswordStrength::STRENGTH_VERY_STRONG, PasswordStrength::STRENGTH_VERY_WEAK];
        yield ['aoeuidhtns', PasswordStrength::STRENGTH_VERY_WEAK, PasswordStrength::STRENGTH_VERY_WEAK];
        yield ['pyfgcrl', PasswordStrength::STRENGTH_VERY_WEAK, PasswordStrength::STRENGTH_VERY_WEAK];
        yield ['aoeuidhtns;qjkxbmwvz', PasswordStrength::STRENGTH_STRONG, PasswordStrength::STRENGTH_VERY_WEAK];
        yield ['aaaaaaaaaaaaaaaa', PasswordStrength::STRENGTH_VERY_WEAK, PasswordStrength::STRENGTH_VERY_WEAK];
        yield ['abcabcabcabcabc', PasswordStrength::STRENGTH_VERY_WEAK, PasswordStrength::STRENGTH_VERY_WEAK];
        yield ['987654321', PasswordStrength::STRENGTH_VERY_WEAK, PasswordStrength::STRENGTH_VERY_WEAK];
        yield ['zyxwvutsrqponm', PasswordStrength::STRENGTH_WEAK, PasswordStrength::STRENGTH_VERY_WEAK];
        yield ['Welcome2024!', PasswordStrength::STRENGTH_WEAK, PasswordStrength::STRENGTH_VERY_WEAK];
        yield ['iloveyou1234', PasswordStrength::STRENGTH_WEAK, PasswordStrength::STRENGTH_VERY_WEAK];
        yield ['x7#Kp2!q', PasswordStrength::STRENGTH_VERY_WEAK, PasswordStrength::STRENGTH_VERY_WEAK];
        yield ['qmfhtxbwkzrjpva', PasswordStrength::STRENGTH_WEAK, PasswordStrength::STRENGTH_MEDIUM];
        yield ['nngpsjanzcnecjx', PasswordStrength::STRENGTH_WEAK, PasswordStrength::STRENGTH_MEDIUM];
        yield ['olrihdzdtxdyqxf', PasswordStrength::STRENGTH_WEAK, PasswordStrength::STRENGTH_MEDIUM];
        yield ['qmfhtxbw-kzrjq', PasswordStrength::STRENGTH_MEDIUM, PasswordStrength::STRENGTH_MEDIUM];
        yield ['correct horse battery staple', PasswordStrength::STRENGTH_VERY_STRONG, PasswordStrength::STRENGTH_VERY_STRONG];
        yield ['cheval-correct-pile-agrafe', PasswordStrength::STRENGTH_VERY_STRONG, PasswordStrength::STRENGTH_VERY_STRONG];
        yield ['orange tulipe marteau vélo nuage', PasswordStrength::STRENGTH_VERY_STRONG, PasswordStrength::STRENGTH_VERY_STRONG];
        yield ['crème-brûlée-forêt-éléphant-château', PasswordStrength::STRENGTH_VERY_STRONG, PasswordStrength::STRENGTH_VERY_STRONG];
        yield ['hôpital fenêtre garçon élève', PasswordStrength::STRENGTH_VERY_STRONG, PasswordStrength::STRENGTH_VERY_STRONG];
        yield ['кошка спит на окне', PasswordStrength::STRENGTH_VERY_STRONG, PasswordStrength::STRENGTH_STRONG];
        yield ['G7#kP2!xQ9@mZ4$wR8&n', PasswordStrength::STRENGTH_VERY_STRONG, PasswordStrength::STRENGTH_STRONG];
        yield ['How-is-this', PasswordStrength::STRENGTH_WEAK, PasswordStrength::STRENGTH_WEAK];
        yield ['Reasonable-pwd', PasswordStrength::STRENGTH_MEDIUM, PasswordStrength::STRENGTH_MEDIUM];
        yield ['This 1s a very g00d Pa55word! ;-)', PasswordStrength::STRENGTH_VERY_STRONG, PasswordStrength::STRENGTH_VERY_STRONG];
        yield ['pudding-smack-👌🏼-fox-😎', PasswordStrength::STRENGTH_VERY_STRONG, PasswordStrength::STRENGTH_VERY_STRONG];
    }

    #[DataProvider('provideThresholds')]
    public function testThresholds(string $password, int $expectedStrength)
    {
        $this->assertSame($expectedStrength, $this->estimate($password));
    }

    /**
     * Each password is just below or just above a threshold: 10 and 11 characters around 2^50 guesses,
     * 13 and 14 around 2^65, 17 and 18 around 2^80, 21 and 22 around 2^100, and digits at log2(10) bits each.
     */
    public static function provideThresholds(): iterable
    {
        yield ['irorsbrynz', PasswordStrength::STRENGTH_VERY_WEAK];
        yield ['mrlwkxjvcpp', PasswordStrength::STRENGTH_WEAK];
        yield ['vkoyqzfwvttuz', PasswordStrength::STRENGTH_WEAK];
        yield ['fqsawrmoedsfoj', PasswordStrength::STRENGTH_MEDIUM];
        yield ['qyqucedkboxtlhcsp', PasswordStrength::STRENGTH_MEDIUM];
        yield ['jogjgecvciznedkbry', PasswordStrength::STRENGTH_STRONG];
        yield ['txbwewlfytfygomakaabf', PasswordStrength::STRENGTH_STRONG];
        yield ['uuoyznldemgsirbblhoegx', PasswordStrength::STRENGTH_VERY_STRONG];
        yield ['938373173707689', PasswordStrength::STRENGTH_VERY_WEAK];
        yield ['5792900355709482', PasswordStrength::STRENGTH_WEAK];
    }

    #[DataProvider('providePatterns')]
    public function testPatterns(string $password, int $expectedStrength)
    {
        $this->assertSame($expectedStrength, $this->estimate($password));
    }

    /**
     * Each password would get another level if its pattern were detected differently.
     */
    public static function providePatterns(): iterable
    {
        yield 'ascending sequence' => ['abcdefghijklmno', PasswordStrength::STRENGTH_VERY_WEAK];
        yield 'descending sequence' => ['zyxwvutsrqponm', PasswordStrength::STRENGTH_VERY_WEAK];
        yield 'run' => ['vxjcxdrkhlaeffffff', PasswordStrength::STRENGTH_WEAK];
        yield 'repetition' => ['passwordpasswor', PasswordStrength::STRENGTH_VERY_WEAK];
        yield 'qwerty and azerty rows' => ['azertyuiopqsdfghjklm', PasswordStrength::STRENGTH_VERY_WEAK];
        yield 'qwertz rows' => ['qwertzuiopüasdfghjklöä', PasswordStrength::STRENGTH_VERY_WEAK];
        yield 'BÉPO rows' => ['bépoèvdljzwauie,ctsrnmç', PasswordStrength::STRENGTH_VERY_WEAK];
        yield 'uppercase BÉPO rows' => ['BÉPOÈVDLJZWAUIE,CTSRNMÇ', PasswordStrength::STRENGTH_VERY_WEAK];
        yield 'decomposed BÉPO rows' => ["be\u{301}poe\u{300}vdljzwauie,ctsrnmc\u{327}", PasswordStrength::STRENGTH_VERY_WEAK];
        yield 'Dvorak rows' => ['aoeuidhtns;qjkxbmwvz', PasswordStrength::STRENGTH_VERY_WEAK];
        yield 'reversed azerty rows' => ['lkjhgfdsqnbvcxw', PasswordStrength::STRENGTH_VERY_WEAK];
        yield 'reversed BÉPO rows' => ['ldvèopébnrstc,eiua', PasswordStrength::STRENGTH_VERY_WEAK];
        yield 'reversed Dvorak rows' => ['snthdiueoazvwmbxkjq', PasswordStrength::STRENGTH_VERY_WEAK];
        yield 'year' => ['motdepasse2024', PasswordStrength::STRENGTH_WEAK];
        yield 'date' => ['qmfhtxbwk25/12/2026', PasswordStrength::STRENGTH_VERY_WEAK];
        yield 'date with mixed separators' => ['qmfhtxbwk25/12-2026', PasswordStrength::STRENGTH_MEDIUM];
        yield 'leet' => ['@bcd3fgh1jklmn0pqr5tuvwxyz', PasswordStrength::STRENGTH_VERY_WEAK];
        yield 'digits that are leet characters' => ['07573544345347133555', PasswordStrength::STRENGTH_WEAK];
        yield 'three digits' => ['vxjcxdrkhlae123', PasswordStrength::STRENGTH_WEAK];
        yield 'three letters' => ['vxjcxdrkhlaexyz', PasswordStrength::STRENGTH_MEDIUM];
        yield 'three characters ending with a letter' => ['vxjcxdrkhla,.p', PasswordStrength::STRENGTH_MEDIUM];
        yield 'non-ASCII digits' => ['٣٨٠٢٩٤٧١٥٦٢٨٣٠٤٩١٧٥٦', PasswordStrength::STRENGTH_MEDIUM];
    }

    public function testThePatternMessageIsUsedWhenThePatternsMakeThePasswordFail()
    {
        $this->validate('Password1234567', new PasswordStrength());

        $this->buildViolation('The password is too predictable. Avoid sequences, repeated characters, keyboard rows and dates.')
            ->setCode(PasswordStrength::PREDICTABLE_PATTERN_ERROR)
            ->setParameter('{{ strength }}', (string) PasswordStrength::STRENGTH_VERY_WEAK)
            ->assertRaised();
    }

    public function testThePatternMessageCanBeCustomized()
    {
        $this->validate('azertyuiopqsdfghjklm', new PasswordStrength(null, null, null, null, null, 'Avoid keyboard rows.'));

        $this->buildViolation('Avoid keyboard rows.')
            ->setCode(PasswordStrength::PREDICTABLE_PATTERN_ERROR)
            ->setParameter('{{ strength }}', (string) PasswordStrength::STRENGTH_VERY_WEAK)
            ->assertRaised();
    }

    #[DataProvider('provideGenericFailures')]
    public function testTheGenericMessageIsUsedWhenThePasswordFailsWithoutItsPatterns(string $password, int $minScore, int $expectedStrength)
    {
        $this->validate($password, new PasswordStrength(null, $minScore));

        $this->buildViolation('The password strength is too low. Please use a stronger password.')
            ->setCode(PasswordStrength::PASSWORD_STRENGTH_ERROR)
            ->setParameter('{{ strength }}', (string) $expectedStrength)
            ->assertRaised();
    }

    public static function provideGenericFailures(): iterable
    {
        yield 'no pattern' => ['x7#Kp2!q', PasswordStrength::STRENGTH_MEDIUM, PasswordStrength::STRENGTH_VERY_WEAK];
        yield 'too short even without its year' => ['Soleil1987', PasswordStrength::STRENGTH_MEDIUM, PasswordStrength::STRENGTH_VERY_WEAK];
        yield 'too short for the required level even without its sequence' => ['Password1234567', PasswordStrength::STRENGTH_STRONG, PasswordStrength::STRENGTH_VERY_WEAK];
        yield 'empty string' => ['', PasswordStrength::STRENGTH_WEAK, PasswordStrength::STRENGTH_VERY_WEAK];
    }

    public function testThePasswordIsStrongEnough()
    {
        $this->validate('correct horse battery staple', new PasswordStrength(null, PasswordStrength::STRENGTH_VERY_STRONG));

        $this->assertNoViolation();
    }

    public function testNullIsValid()
    {
        $this->validate(null, new PasswordStrength());

        $this->assertNoViolation();
    }

    public function testStringableValues()
    {
        $this->assertSame(PasswordStrength::STRENGTH_VERY_WEAK, $this->estimate(new StringableValue('Password1234567')));
    }

    public function testCodePointsAreCountedInsteadOfBytes()
    {
        $this->assertSame($this->estimate('patisserie'), $this->estimate('pâtisserie'));
        $this->assertSame(PasswordStrength::STRENGTH_WEAK, $this->estimate('crème brûlée'));
    }

    public function testDecomposedCharactersAreNormalized()
    {
        $this->assertSame(PasswordStrength::STRENGTH_WEAK, $this->estimate("cre\u{300}me bru\u{302}le\u{301}e"));
    }

    public function testInvalidUtf8IsEstimated()
    {
        $this->assertSame(PasswordStrength::STRENGTH_VERY_WEAK, $this->estimate("\xff\xfe\xfd"));
    }

    public function testOnlyTheBeginningOfAVeryLongPasswordIsAnalyzed()
    {
        $this->assertSame(PasswordStrength::STRENGTH_VERY_WEAK, $this->estimate(str_repeat('a', 1000000)));
        $this->assertSame(PasswordStrength::STRENGTH_VERY_WEAK, $this->estimate(str_repeat('a', 128).'uuoyznldemgsirbblhoegx'));
        $this->assertSame(PasswordStrength::STRENGTH_VERY_STRONG, $this->estimate(str_repeat('a', 106).'uuoyznldemgsirbblhoegx'));
    }

    public function testChoosingThePatternsAlgorithmIsNotDeprecated()
    {
        $deprecations = [];
        set_error_handler(static function (int $type, string $message) use (&$deprecations): bool {
            $deprecations[] = $message;

            return true;
        }, \E_USER_DEPRECATED);

        try {
            $this->validate('password', new PasswordStrength());
        } finally {
            restore_error_handler();
        }

        $this->assertSame([], $deprecations);
    }

    public function testAnUnknownAlgorithmIsRejected()
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The "zxcvbn" password strength algorithm is not supported. Use one of "alphabet", "patterns".');

        new PasswordStrengthValidator(null, 'zxcvbn');
    }

    private function estimate(string|\Stringable $password): int
    {
        $this->context = $this->createContext();
        $this->validate($password, new PasswordStrength(null, PasswordStrength::STRENGTH_VERY_STRONG));

        $violations = $this->context->getViolations();

        return \count($violations) ? (int) $violations->get(0)->getParameters()['{{ strength }}'] : PasswordStrength::STRENGTH_VERY_STRONG;
    }
}
