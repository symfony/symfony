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

use PHPUnit\Framework\TestCase;
use Symfony\Component\Form\Exception\LogicException;
use Symfony\Component\Form\Exception\OutOfBoundsException;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\Form\Forms;
use Symfony\Component\Validator\ConstraintViolation;

class FormErrorIteratorTest extends TestCase
{
    private FormInterface $form;

    protected function setUp(): void
    {
        $this->form = Forms::createFormFactory()->create();
    }

    public function testFindByCodes()
    {
        $first = new FormError('First', null, [], null, new ConstraintViolation('First', null, [], null, '', null, null, '01'));
        $second = new FormError('Second', null, [], null, new ConstraintViolation('Second', null, [], null, '', null, null, '1'));
        $third = new FormError('Third', null, [], null, new ConstraintViolation('Third', null, [], null, '', null, null, '01'));
        $this->form->addError($first);
        $this->form->addError(new FormError('Manual error'));
        $this->form->addError($second);
        $this->form->addError($third);
        $errors = $this->form->getErrors();

        $matches = $errors->findByCodes('01');

        $this->assertSame($this->form, $matches->getForm());
        $this->assertSame([$first, $third], iterator_to_array($matches));
        $this->assertSame([$first, $second, $third], iterator_to_array($errors->findByCodes(['1', '01'])));
        $this->assertCount(0, $errors->findByCodes('unknown'));
        $this->assertCount(4, $errors);
    }

    public function testSeekBetweenErrorsAndChildren()
    {
        $this->form->add('name', TextType::class);
        $this->form->addError($first = new FormError('First'));
        $this->form->get('name')->addError($nested = new FormError('Nested'));
        $errors = $this->form->getErrors(true, false);

        $errors->seek(1);
        $this->assertSame(1, $errors->key());
        $this->assertTrue($errors->hasChildren());
        $this->assertSame($this->form->get('name'), $errors->getChildren()->getForm());
        $this->assertSame($nested, $errors->getChildren()[0]);

        $errors->seek(0);
        $this->assertSame($first, $errors->current());
        $this->assertFalse($errors->hasChildren());

        $this->expectException(LogicException::class);
        $errors->getChildren();
    }

    public function testSeekToMissingPosition()
    {
        $this->form->addError(new FormError('Error'));
        $errors = $this->form->getErrors();

        $this->expectException(OutOfBoundsException::class);
        $errors->seek(1);
    }

    public function testReadMissingOffset()
    {
        $this->form->addError(new FormError('Error'));
        $errors = $this->form->getErrors();

        $this->assertTrue(isset($errors[0]));
        $this->assertFalse(isset($errors[1]));

        $this->expectException(OutOfBoundsException::class);
        $errors->offsetGet(1);
    }
}
