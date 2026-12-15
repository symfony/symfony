<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Workflow\Tests\EventListener;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\ConstraintViolationList;
use Symfony\Component\Validator\Validator\ValidatorInterface;
use Symfony\Component\Workflow\EventListener\ExpressionLanguage;

class ExpressionLanguageTest extends TestCase
{
    #[DataProvider('provideIsValidExpressions')]
    public function testCompiledIsValidDecidesLikeEvaluated(string $expression, bool $valid, bool $expected)
    {
        $validator = $this->createStub(ValidatorInterface::class);
        $validator->method('validate')->willReturn(new ConstraintViolationList($valid ? [] : [new ConstraintViolation('error', null, [], null, null, null)]));
        $variables = ['subject' => new \stdClass(), 'validator' => $validator];
        $expressionLanguage = new ExpressionLanguage();

        $this->assertSame($expected, $expressionLanguage->evaluate($expression, $variables));

        $compiled = $expressionLanguage->compile($expression, array_keys($variables));
        $this->assertSame($expected, (static function (array $variables, string $code) {
            extract($variables);

            return eval('return '.$code.';');
        })($variables, $compiled));
    }

    public static function provideIsValidExpressions(): iterable
    {
        yield ['is_valid(subject)', true, true];
        yield ['is_valid(subject)', false, false];
        yield ['not is_valid(subject)', true, false];
        yield ['not is_valid(subject)', false, true];
        yield ['is_valid(subject) == true', true, true];
        yield ['is_valid(subject) == true', false, false];
    }
}
