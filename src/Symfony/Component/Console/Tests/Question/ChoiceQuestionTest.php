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
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Exception\InvalidArgumentException;
use Symfony\Component\Console\Question\ChoiceQuestion;

class ChoiceQuestionTest extends TestCase
{
    #[DataProvider('provideReturnKeys')]
    public function testReturnKeys(array $choices, string $answer, bool $multiselect, mixed $expected)
    {
        $question = new ChoiceQuestion('Pick a choice', $choices);
        $question->setReturnKeys(true);
        $question->setMultiselect($multiselect);

        $this->assertSame($expected, $question->getValidator()($answer));
    }

    public static function provideReturnKeys(): iterable
    {
        yield 'list by index' => [['red', 'blue'], '1', false, '1'];
        yield 'list by value' => [['red', 'blue'], 'blue', false, '1'];
        yield 'numeric identifiers' => [[10 => 'red', 20 => 'blue'], '20', false, '20'];
        yield 'duplicate labels by key' => [[10 => 'same', 20 => 'same'], '20', false, '20'];
        yield 'multiple keys' => [['red', 'green', 'blue'], '2, 0', true, ['2', '0']];
        yield 'multiple labels' => [['red', 'blue'], 'blue, red', true, ['1', '0']];
        yield 'mixed keys' => [[0 => 'red', 'blue' => 'Blue'], '0', false, '0'];
        yield 'stringable label' => [[new StringChoice('Red')], 'Red', false, '0'];
    }

    public function testReturnValuesCanBeRequestedForStringKeys()
    {
        $question = new ChoiceQuestion('Pick a choice', ['r' => 'red', 'b' => 'blue']);
        $question->setReturnKeys(false);

        $this->assertSame('blue', $question->getValidator()('b'));
        $this->assertSame('red', $question->getValidator()('red'));
    }

    #[DataProvider('provideChoiceValues')]
    public function testReturningValuesPreservesTheirTypes(mixed $value)
    {
        $question = new ChoiceQuestion('Pick a choice', ['key' => $value]);
        $question->setReturnKeys(false);

        $this->assertSame($value, $question->getValidator()('key'));
    }

    public static function provideChoiceValues(): iterable
    {
        yield 'false' => [false];
        yield 'integer' => [42];
        yield 'stringable' => [new StringChoice('Label')];
    }

    public function testReturnKeysCanBeResetToAutomaticBehavior()
    {
        $question = new ChoiceQuestion('Pick a choice', ['red', 'blue']);
        $question->setReturnKeys(true);
        $this->assertSame('1', $question->getValidator()('1'));

        $question->setReturnKeys(null);
        $this->assertSame('blue', $question->getValidator()('1'));

        $question = new ChoiceQuestion('Pick a choice', ['r' => 'red', 'b' => 'blue']);
        $question->setReturnKeys(false);
        $question->setReturnKeys(null);
        $this->assertSame('b', $question->getValidator()('blue'));
    }

    public function testReturnKeysKeepsValidationAndCustomErrorMessages()
    {
        $question = new ChoiceQuestion('Pick a choice', ['red', 'blue']);
        $question->setMultiselect(true);
        $question->setReturnKeys(true);
        $question->setErrorMessage('Unknown choice: %s');
        $this->assertSame(['1', '0'], $question->getValidator()('1,0'));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Unknown choice: missing');
        $question->getValidator()('missing');
    }

    #[DataProvider('selectUseCases')]
    public function testSelectUseCases($multiSelect, $answers, $expected, $message, $default = null)
    {
        $question = new ChoiceQuestion('A question', [
            'First response',
            'Second response',
            'Third response',
            'Fourth response',
            null,
        ], $default);

        $question->setMultiselect($multiSelect);

        foreach ($answers as $answer) {
            $validator = $question->getValidator();
            $actual = $validator($answer);

            $this->assertEquals($actual, $expected, $message);
        }
    }

    public static function selectUseCases()
    {
        return [
            [
                false,
                ['First response', 'First response ', ' First response', ' First response '],
                'First response',
                'When passed single answer on singleSelect, the defaultValidator must return this answer as a string',
            ],
            [
                true,
                ['First response', 'First response ', ' First response', ' First response '],
                ['First response'],
                'When passed single answer on MultiSelect, the defaultValidator must return this answer as an array',
            ],
            [
                true,
                ['First response,Second response', ' First response , Second response '],
                ['First response', 'Second response'],
                'When passed multiple answers on MultiSelect, the defaultValidator must return these answers as an array',
            ],
            [
                false,
                [null],
                null,
                'When used null as default single answer on singleSelect, the defaultValidator must return this answer as null',
            ],
            [
                false,
                ['First response'],
                'First response',
                'When used a string as default single answer on singleSelect, the defaultValidator must return this answer as a string',
                'First response',
            ],
            [
                false,
                [0],
                'First response',
                'When passed single answer using choice\'s key, the defaultValidator must return the choice value',
            ],
            [
                true,
                ['0, 2'],
                ['First response', 'Third response'],
                'When passed multiple answers using choices\' key, the defaultValidator must return the choice values in an array',
            ],
        ];
    }

    public function testNonTrimmable()
    {
        $question = new ChoiceQuestion('A question', [
            'First response ',
            ' Second response',
            '  Third response  ',
        ]);
        $question->setTrimmable(false);

        $this->assertSame('  Third response  ', $question->getValidator()('  Third response  '));

        $question->setMultiselect(true);

        $this->assertSame(['First response ', ' Second response'], $question->getValidator()('First response , Second response'));
    }

    #[DataProvider('selectAssociativeChoicesProvider')]
    public function testSelectAssociativeChoices($providedAnswer, $expectedValue)
    {
        $question = new ChoiceQuestion('A question', [
            '0' => 'First choice',
            'foo' => 'Foo',
            '99' => 'N°99',
            'string object' => new StringChoice('String Object'),
        ]);

        $this->assertSame($expectedValue, $question->getValidator()($providedAnswer));
    }

    public static function selectAssociativeChoicesProvider()
    {
        return [
            'select "0" choice by key' => ['0', '0'],
            'select "0" choice by value' => ['First choice', '0'],
            'select by key' => ['foo', 'foo'],
            'select by value' => ['Foo', 'foo'],
            'select by key, with numeric key' => ['99', '99'],
            'select by value, with numeric key' => ['N°99', '99'],
            'select by key, with string object value' => ['string object', 'string object'],
            'select by value, with string object value' => ['String Object', 'string object'],
        ];
    }

    #[DataProvider('selectByDisplayedTextProvider')]
    public function testSelectByDisplayedText(array $choices, string $answer, mixed $expected, bool $multiselect = false)
    {
        $question = new ChoiceQuestion('A question', $choices);
        $question->setMultiselect($multiselect);

        $this->assertSame($expected, $question->getValidator()($answer));
    }

    public static function selectByDisplayedTextProvider(): iterable
    {
        yield 'a longer number after an equal shorter one' => [['8.1', '8.10', '8.2'], '8.10', '8.10'];
        yield 'a trailing zero' => [['3.2', '3.20'], '3.20', '3.20'];
        yield 'an integer after an equal float' => [['1.0', '1'], '1', '1'];
        yield 'associative choices' => [['a' => '8.1', 'b' => '8.10'], '8.10', 'b'];
        yield 'multiselect' => [['8.1', '8.10', '8.2'], '8.10,8.1', ['8.10', '8.1'], true];
        yield 'an integer by its text' => [[10, 20], '20', 20];
        yield 'a float by its text' => [[1.5, 2.5], '2.5', 2.5];
        yield 'a key before a false choice' => [['enabled', false], '0', 'enabled'];
        yield 'a true choice by its text' => [['abc', true], '1', true];
        yield 'a key before a text with spaces' => [['dev' => 'Development', 'prod' => ' dev '], 'dev', 'dev'];
    }

    #[DataProvider('answerMatchingNoChoiceProvider')]
    public function testAnswerMatchingNoChoice(array $choices, string $answer)
    {
        $question = new ChoiceQuestion('A question', $choices);

        $this->expectException(\Symfony\Component\Console\Exception\InvalidArgumentException::class);
        $question->getValidator()($answer);
    }

    public static function answerMatchingNoChoiceProvider(): iterable
    {
        yield 'any text for a true choice' => [['abc', true], 'xyz'];
        yield 'any text for an associative true choice' => [['yes' => true, 'no' => false], 'nonsense'];
        yield 'another spelling of a number' => [['8.1', '8.2'], '8.10'];
        yield 'scientific notation' => [['-1', '10'], '1e1'];
        yield 'a leading zero' => [[1, 2], '01'];
        yield 'choices without a text' => [[['x'], new \stdClass()], 'x'];
    }

    public function testSelectFalseChoice()
    {
        $question = new ChoiceQuestion('A question', ['enabled', false]);

        $this->assertFalse($question->getValidator()('1'));

        $question->setTrimmable(false);
        $this->assertFalse($question->getValidator()(false));
    }

    public function testMultiselectWithFalseChoice()
    {
        $question = new ChoiceQuestion('A question', ['enabled', false]);
        $question->setMultiselect(true);

        $this->assertSame(['enabled', false], $question->getValidator()('enabled,1'));
        $this->assertSame([false], $question->getValidator()('1'));
    }

    public function testSelectAssociativeFalseChoice()
    {
        $question = new ChoiceQuestion('A question', ['enabled' => 'yes', 'disabled' => false]);

        $this->assertSame('disabled', $question->getValidator()('disabled'));
    }

    public function testInvalidChoiceWithFalseValue()
    {
        $question = new ChoiceQuestion('A question', ['enabled', false]);

        $this->expectException(InvalidArgumentException::class);
        $question->getValidator()('invalid');
    }

    public function testSelectWithNonStringChoices()
    {
        $question = new ChoiceQuestion('A question', [
            $result1 = new StringChoice('foo'),
            $result2 = new StringChoice('bar'),
            $result3 = new StringChoice('baz'),
        ]);

        $this->assertSame($result1, $question->getValidator()('foo'), 'answer can be selected by its string value');
        $this->assertSame($result1, $question->getValidator()(0), 'answer can be selected by index');

        $question->setMultiselect(true);

        $this->assertSame([$result3, $result2], $question->getValidator()('baz, bar'));
    }
}

class StringChoice
{
    private string $string;

    public function __construct(string $string)
    {
        $this->string = $string;
    }

    public function __toString(): string
    {
        return $this->string;
    }
}
