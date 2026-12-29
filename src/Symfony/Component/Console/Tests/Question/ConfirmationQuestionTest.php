<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Console\Tests\Question;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Question\ConfirmationQuestion;

class ConfirmationQuestionTest extends TestCase
{
    #[DataProvider('normalizerUsecases')]
    public function testDefaultRegexUsecases($default, $answers, $expected, $message)
    {
        $sut = new ConfirmationQuestion('A question', $default);

        foreach ($answers as $answer) {
            $normalizer = $sut->getNormalizer();
            $actual = $normalizer($answer);
            $this->assertEquals($expected, $actual, \sprintf($message, $answer));
        }
    }

    public function testLocalizedConfirmationLabelsAndRegex()
    {
        $question = new ConfirmationQuestion('هل تريد المتابعة؟', false, '/^(?:نعم|ن)$/u', 'نعم', 'لا');

        $this->assertSame('نعم', $question->getTrueLabel());
        $this->assertSame('لا', $question->getFalseLabel());

        $normalize = $question->getNormalizer();
        $this->assertTrue($normalize('نعم'));
        $this->assertTrue($normalize('ن'));
        $this->assertFalse($normalize('لا'));
        $this->assertFalse($normalize(''));
    }

    public function testLocalizedConfirmationPreservesTrueDefault()
    {
        $question = new ConfirmationQuestion('Continue?', true, '/^oui$/iu', 'oui', 'non');
        $normalize = $question->getNormalizer();

        $this->assertTrue($normalize(''));
        $this->assertTrue($normalize('OUI'));
        $this->assertFalse($normalize('non'));
    }

    public function testDefaultRegexMatchesCustomTrueLabel()
    {
        $question = new ConfirmationQuestion('Continue?', false, null, 'oui', 'non');
        $normalize = $question->getNormalizer();

        $this->assertTrue($normalize('oui'));
        $this->assertTrue($normalize('OUI'));
        $this->assertTrue($normalize('y'));
        $this->assertTrue($normalize('yes'));
        $this->assertTrue($normalize('YES'));
        $this->assertFalse($normalize('non'));
        $this->assertFalse($normalize('no'));
        $this->assertFalse($normalize(''));

        $question = new ConfirmationQuestion('Continue?', false, null, 'نعم', 'لا');
        $normalize = $question->getNormalizer();

        $this->assertTrue($normalize('نعم'));
        $this->assertTrue($normalize('y'));
        $this->assertTrue($normalize('yes'));
        $this->assertFalse($normalize('لا'));

        $question = new ConfirmationQuestion('Continue?', false, null, 'y/es');
        $this->assertTrue(($question->getNormalizer())('y/es'));
        $this->assertTrue(($question->getNormalizer())('yes'));
    }

    #[TestWith(['ok/yes', 'ok'])]
    #[TestWith(['ok?', 'ok'])]
    #[TestWith(['o.k', 'oak'])]
    public function testCustomTrueLabelIsMatchedLiterally(string $label, string $other)
    {
        $normalize = (new ConfirmationQuestion('Continue?', false, null, $label))->getNormalizer();

        $this->assertTrue($normalize($label));
        $this->assertFalse($normalize($other));
    }

    public function testExplicitRegexTakesPrecedenceOverTrueLabel()
    {
        $question = new ConfirmationQuestion('Continue?', false, '/^y/i', 'oui', 'non');
        $normalize = $question->getNormalizer();

        $this->assertTrue($normalize('yes'));
        $this->assertFalse($normalize('oui'));
    }

    public static function normalizerUsecases()
    {
        return [
            [
                true,
                ['y', 'Y', 'yes', 'YES', 'yEs', ''],
                true,
                'When default is true, the normalizer must return true for "%s"',
            ],
            [
                true,
                ['n', 'N', 'no', 'NO', 'nO', 'foo', '1', '0'],
                false,
                'When default is true, the normalizer must return false for "%s"',
            ],
            [
                false,
                ['y', 'Y', 'yes', 'YES', 'yEs'],
                true,
                'When default is false, the normalizer must return true for "%s"',
            ],
            [
                false,
                ['n', 'N', 'no', 'NO', 'nO', 'foo', '1', '0', ''],
                false,
                'When default is false, the normalizer must return false for "%s"',
            ],
        ];
    }
}
