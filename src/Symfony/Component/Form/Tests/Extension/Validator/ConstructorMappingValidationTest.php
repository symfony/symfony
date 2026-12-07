<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Form\Tests\Extension\Validator;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Form\Extension\Core\Type\DateType;
use Symfony\Component\Form\Extension\Core\Type\FormType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\Extension\Validator\ValidatorExtension;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\Form\Forms;
use Symfony\Component\Form\Tests\Fixtures\ConstructorMapping\ReadonlySignUp;
use Symfony\Component\Validator\Validation;

class ConstructorMappingValidationTest extends TestCase
{
    private FormFactoryInterface $factory;

    protected function setUp(): void
    {
        $this->factory = Forms::createFormFactoryBuilder()
            ->addExtension(new ValidatorExtension(Validation::createValidatorBuilder()->enableAttributeMapping()->getValidator()))
            ->getFormFactory();
    }

    public function testConstraintsOfTheArgumentAreReportedOnItsEmptyField()
    {
        $form = $this->createSignUpForm();

        $form->submit(['email' => '', 'birthDate' => '2000-01-02']);

        $this->assertFalse($form->isValid());
        $this->assertSame([], $this->getMessages($form));
        $this->assertSame(['This value should not be blank.'], $this->getMessages($form->get('email')));
    }

    public function testInvalidMessageOfAnEmptyFieldIsReportedWhenTheConstraintsOfTheArgumentPass()
    {
        $form = $this->createSignUpForm();

        $form->submit(['email' => 'fabien@example.com', 'birthDate' => '']);

        $this->assertFalse($form->isValid());
        $this->assertSame([], $this->getMessages($form));
        $this->assertSame(['Please enter a valid date.'], $this->getMessages($form->get('birthDate')));
    }

    public function testAllEmptyFieldsAreReported()
    {
        $form = $this->createSignUpForm();

        $form->submit(['email' => '', 'birthDate' => '']);

        $this->assertSame([], $this->getMessages($form));
        $this->assertSame(['This value should not be blank.'], $this->getMessages($form->get('email')));
        $this->assertSame(['Please enter a valid date.'], $this->getMessages($form->get('birthDate')));
    }

    public function testEmptyFieldIsReportedNextToAnUnsynchronizedField()
    {
        $form = $this->createSignUpForm();

        $form->submit(['email' => '', 'birthDate' => 'tomorrow']);

        $this->assertSame([], $this->getMessages($form));
        $this->assertSame(['This value should not be blank.'], $this->getMessages($form->get('email')));
        $this->assertSame(['Please enter a valid date.'], $this->getMessages($form->get('birthDate')));
    }

    public function testEmptyFieldIsReportedWhenTheDataIsReplaced()
    {
        $form = $this->createSignUpForm(new ReadonlySignUp('fabien@example.com', new \DateTimeImmutable('2000-01-02')));

        $form->submit(['email' => '', 'birthDate' => '2000-01-02']);

        $this->assertSame([], $this->getMessages($form));
        $this->assertSame(['This value should not be blank.'], $this->getMessages($form->get('email')));
    }

    public function testConstraintsOfTheArgumentAreValidatedInTheGroupsOfTheForm()
    {
        $form = $this->createSignUpForm(null, ['validation_groups' => ['Other']]);

        $form->submit(['email' => '', 'birthDate' => '2000-01-02']);

        $this->assertSame([], $this->getMessages($form));
        $this->assertSame(['This value is not valid.'], $this->getMessages($form->get('email')));
    }

    public function testUnsynchronizedFieldOfAFormInheritingDataIsReported()
    {
        $form = $this->createSignUpFormWithIdentity()->getForm();

        $form->submit(['email' => 'fabien@example.com', 'identity' => ['birthDate' => 'tomorrow']]);

        $this->assertFalse($form->isValid());
        $this->assertSame([], $this->getMessages($form));
        $this->assertSame(['Please enter a valid date.'], $this->getMessages($form->get('identity')->get('birthDate')));
    }

    public function testUnsynchronizedFormInheritingDataIsReported()
    {
        $form = $this->createSignUpFormWithIdentity()->getForm();

        $form->submit(['email' => 'fabien@example.com', 'identity' => 'tomorrow']);

        $this->assertFalse($form->isValid());
        $this->assertSame(['This value is not valid.'], $this->getMessages($form->get('identity')));
    }

    public function testParentIsInvalidWhenAFieldOfAFormInheritingDataIsUnsynchronized()
    {
        $form = $this->factory->createBuilder()
            ->add($this->createSignUpFormWithIdentity('signUp'))
            ->getForm();

        $form->submit(['signUp' => ['email' => 'fabien@example.com', 'identity' => ['birthDate' => 'tomorrow']]]);

        $this->assertFalse($form->isValid());
        $this->assertSame(['Please enter a valid date.'], $this->getMessages($form->get('signUp')->get('identity')->get('birthDate')));
    }

    public function testUnsynchronizedFieldTwoLevelsOfInheritedDataBelowIsReported()
    {
        $form = $this->createSignUpFormWithNestedIdentity();

        $form->submit(['email' => 'fabien@example.com', 'identity' => ['dates' => ['birthDate' => 'tomorrow']]]);

        $this->assertFalse($form->isValid());
        $this->assertSame([], $this->getMessages($form));
        $this->assertSame([], $this->getMessages($form->get('identity')));
        $this->assertSame([], $this->getMessages($form->get('identity')->get('dates')));
        $this->assertSame(['Please enter a valid date.'], $this->getMessages($form->get('identity')->get('dates')->get('birthDate')));
    }

    public function testUnsynchronizedFormInheritingTheDataOfAFormInheritingDataIsReported()
    {
        $form = $this->createSignUpFormWithNestedIdentity();

        $form->submit(['email' => 'fabien@example.com', 'identity' => ['dates' => 'tomorrow']]);

        $this->assertFalse($form->isValid());
        $this->assertSame([], $this->getMessages($form));
        $this->assertSame(['This value is not valid.'], $this->getMessages($form->get('identity')->get('dates')));
    }

    private function createSignUpFormWithIdentity(string $name = 'form'): FormBuilderInterface
    {
        $builder = $this->factory->createNamedBuilder($name, FormType::class, null, ['data_class' => ReadonlySignUp::class, 'auto_initialize' => false])
            ->add('email', TextType::class);

        return $builder
            ->add($builder->create('identity', FormType::class, ['inherit_data' => true])
                ->add('birthDate', DateType::class, ['widget' => 'single_text', 'input' => 'datetime_immutable']));
    }

    private function createSignUpFormWithNestedIdentity(): FormInterface
    {
        $builder = $this->factory->createBuilder(FormType::class, null, ['data_class' => ReadonlySignUp::class])
            ->add('email', TextType::class);
        $identity = $builder->create('identity', FormType::class, ['inherit_data' => true]);

        return $builder
            ->add($identity->add($identity->create('dates', FormType::class, ['inherit_data' => true])
                ->add('birthDate', DateType::class, ['widget' => 'single_text', 'input' => 'datetime_immutable'])))
            ->getForm();
    }

    private function createSignUpForm(?ReadonlySignUp $data = null, array $options = []): FormInterface
    {
        return $this->factory->createBuilder(FormType::class, $data, ['data_class' => ReadonlySignUp::class] + $options)
            ->add('email', TextType::class)
            ->add('birthDate', DateType::class, ['widget' => 'single_text', 'input' => 'datetime_immutable'])
            ->getForm();
    }

    private function getMessages(FormInterface $form): array
    {
        $messages = [];

        foreach ($form->getErrors() as $error) {
            $messages[] = $error->getMessage();
        }

        return $messages;
    }
}
