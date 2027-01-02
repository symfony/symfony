<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Form\Tests\Extension\Core\Type;

use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Form\Extension\Core\Type\BirthdayType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\CollectionType;
use Symfony\Component\Form\Extension\Core\Type\FormType;
use Symfony\Component\Form\Extension\Core\Type\HiddenType;
use Symfony\Component\Form\Extension\Core\Type\SubmitType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormView;
use Symfony\Component\Form\Test\TypeTestCase;
use Symfony\Component\OptionsResolver\Exception\InvalidOptionsException;

class FormTypeFocusFirstErrorTest extends TypeTestCase
{
    protected function setUp(): void
    {
        $this->dispatcher = new EventDispatcher();

        parent::setUp();
    }

    public function testNoFieldIsFocusedByDefault()
    {
        $form = $this->factory->createBuilder()->add('firstName', TextType::class)->getForm();
        $form->submit([]);
        $form->get('firstName')->addError(new FormError('Invalid'));

        $this->assertSame([], self::getFocusedFields($form->createView()));
    }

    public function testTheOptionMustBeABoolean()
    {
        $this->expectException(InvalidOptionsException::class);

        $this->factory->create(FormType::class, null, ['focus_first_error' => 'firstName']);
    }

    public function testTheFirstInvalidFieldIsFocused()
    {
        $form = $this->createBuilder()
            ->add('firstName', TextType::class)
            ->add('city', TextType::class)
            ->add('job', TextType::class)
            ->getForm();
        $form->submit([]);
        $form->get('job')->addError(new FormError('Invalid'));
        $form->get('city')->addError(new FormError('Invalid'));

        $this->assertSame(['form_city'], self::getFocusedFields($form->createView()));
    }

    public function testFieldsAreSearchedInTheOrderTheyAreDisplayed()
    {
        $form = $this->createBuilder()
            ->add('firstName', TextType::class)
            ->add('city', TextType::class, ['priority' => 1])
            ->getForm();
        $form->submit([]);
        $form->get('firstName')->addError(new FormError('Invalid'));
        $form->get('city')->addError(new FormError('Invalid'));

        $this->assertSame(['form_city'], self::getFocusedFields($form->createView()));
    }

    public function testTheInvalidFieldReplacesTheFocusedOne()
    {
        $builder = $this->createBuilder()
            ->add('firstName', TextType::class, ['attr' => ['autofocus' => true]])
            ->add('city', TextType::class);

        $form = $builder->getForm();
        $this->assertSame(['form_firstName'], self::getFocusedFields($form->createView()));

        $form->submit([]);
        $this->assertSame(['form_firstName'], self::getFocusedFields($form->createView()));

        $form = $builder->getForm();
        $form->submit([]);
        $form->get('city')->addError(new FormError('Invalid'));
        $this->assertSame(['form_city'], self::getFocusedFields($form->createView()));
    }

    public function testTheFocusDoesNotMoveWhenOnlyTheRootFormHasErrors()
    {
        $form = $this->createBuilder()
            ->add('firstName', TextType::class, ['attr' => ['autofocus' => true]])
            ->add('city', TextType::class)
            ->getForm();
        $form->submit([]);
        $form->addError(new FormError('Invalid'));

        $this->assertSame(['form_firstName'], self::getFocusedFields($form->createView()));
    }

    public function testTheInvalidFieldOfAGroupIsFocused()
    {
        $form = $this->createBuilder()
            ->add('address', FormType::class, ['error_bubbling' => false])
            ->getForm();
        $form->get('address')->add('street', TextType::class)->add('city', TextType::class);
        $form->submit([]);
        $form->get('address')->addError(new FormError('Invalid'));
        $form->get('address')->get('city')->addError(new FormError('Invalid'));

        $this->assertSame(['form_address_city'], self::getFocusedFields($form->createView()));
    }

    public function testTheFirstFieldOfAnInvalidGroupThatCanBeFocusedIsFocused()
    {
        $form = $this->createBuilder()
            ->add('address', FormType::class, ['error_bubbling' => false])
            ->getForm();
        $form->get('address')
            ->add('search', SubmitType::class)
            ->add('id', HiddenType::class)
            ->add('country', TextType::class, ['disabled' => true])
            ->add('city', TextType::class);
        $form->submit([]);
        $form->get('address')->addError(new FormError('Invalid'));

        $this->assertSame(['form_address_city'], self::getFocusedFields($form->createView()));
    }

    public function testAnInvalidGroupWithoutFieldsIsSkipped()
    {
        $form = $this->createBuilder()
            ->add('photos', CollectionType::class, ['error_bubbling' => false])
            ->add('city', TextType::class)
            ->getForm();
        $form->submit([]);
        $form->get('photos')->addError(new FormError('Invalid'));
        $form->get('city')->addError(new FormError('Invalid'));

        $this->assertSame(['form_city'], self::getFocusedFields($form->createView()));
    }

    #[TestWith(['dd MM yyyy', 'form_birthDate_day'])]
    #[TestWith(['MM/dd/yyyy', 'form_birthDate_month'])]
    #[TestWith(['yyyy-MM-dd', 'form_birthDate_year'])]
    public function testTheFieldOfAnInvalidDateThatIsDisplayedFirstIsFocused(string $format, string $expected)
    {
        $form = $this->createBuilder()
            ->add('birthDate', BirthdayType::class, ['widget' => 'text', 'format' => $format])
            ->getForm();
        $form->submit(['birthDate' => ['year' => '2000', 'month' => '2', 'day' => '31']]);

        $this->assertFalse($form->isValid());
        $this->assertSame([$expected], self::getFocusedFields($form->createView()));
    }

    #[TestWith([null, 'form_smoking_0'])]
    #[TestWith(['no', 'form_smoking_1'])]
    public function testTheCheckedRadioButtonIsFocused(?string $value, string $expected)
    {
        $form = $this->createBuilder()
            ->add('smoking', ChoiceType::class, ['choices' => ['Yes' => 'yes', 'No' => 'no'], 'expanded' => true])
            ->getForm();
        $form->submit(['smoking' => $value]);
        $form->get('smoking')->addError(new FormError('Invalid'));

        $this->assertSame([$expected], self::getFocusedFields($form->createView()));
    }

    private function createBuilder(): FormBuilderInterface
    {
        return $this->factory->createBuilder(FormType::class, null, ['focus_first_error' => true]);
    }

    /**
     * @return list<string>
     */
    private static function getFocusedFields(FormView $view): array
    {
        $fields = ($view->vars['attr']['autofocus'] ?? false) ? [$view->vars['id']] : [];

        foreach ($view->children as $child) {
            $fields = array_merge($fields, self::getFocusedFields($child));
        }

        return $fields;
    }
}
