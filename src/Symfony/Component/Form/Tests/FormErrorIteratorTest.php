<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Form\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilder;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormErrorIterator;
use Symfony\Component\Form\FormFactory;
use Symfony\Component\Form\FormRegistry;
use Symfony\Component\Form\Forms;
use Symfony\Component\Form\ResolvedFormTypeFactory;
use Symfony\Component\Validator\ConstraintViolation;

class FormErrorIteratorTest extends TestCase
{
    #[DataProvider('findByCodesProvider')]
    public function testFindByCodes($code, $violationsCount)
    {
        $formBuilder = new FormBuilder(
            'form',
            null,
            new EventDispatcher(),
            new FormFactory(new FormRegistry([], new ResolvedFormTypeFactory())),
            []
        );

        $form = $formBuilder->getForm();

        $cause = new ConstraintViolation('Error 1!', null, [], null, '', null, null, 'code1');
        $form->addError(new FormError('Error 1!', null, [], null, $cause));
        $cause = new ConstraintViolation('Error 2!', null, [], null, '', null, null, 'code1');
        $form->addError(new FormError('Error 2!', null, [], null, $cause));
        $cause = new ConstraintViolation('Error 3!', null, [], null, '', null, null, 'code2');
        $form->addError(new FormError('Error 3!', null, [], null, $cause));
        $formErrors = $form->getErrors();

        $specificFormErrors = $formErrors->findByCodes($code);
        $this->assertInstanceOf(FormErrorIterator::class, $specificFormErrors);
        $this->assertCount($violationsCount, $specificFormErrors);
    }

    public function testFindByCodesInNestedErrors()
    {
        $form = Forms::createFormFactory()->create()
            ->add('foo', TextType::class)
            ->add('bar', TextType::class);
        $createError = static fn (string $message, string $code) => new FormError($message, null, [], null, new ConstraintViolation($message, null, [], null, '', null, null, $code));
        $form->addError($error1 = $createError('Error 1!', 'code1'));
        $form->get('foo')->addError($createError('Error 2!', 'code2'));
        $form->get('bar')->addError($createError('Error 3!', 'code2'));
        $form->get('bar')->addError($error4 = $createError('Error 4!', 'code1'));

        $errors = iterator_to_array($form->getErrors(true, false)->findByCodes('code1'));

        $this->assertCount(2, $errors);
        $this->assertSame($error1, $errors[0]);
        $this->assertSame($form->get('bar'), $errors[1]->getForm());
        $this->assertSame([$error4], iterator_to_array($errors[1]));
    }

    public static function findByCodesProvider(): array
    {
        return [
            ['code1', 2],
            [['code1', 'code2'], 3],
            ['code3', 0],
        ];
    }
}
