<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Form\Tests\Extension\Validator\Constraints;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\CallbackTransformer;
use Symfony\Component\Form\Exception\TransformationFailedException;
use Symfony\Component\Form\Extension\Core\Type\CollectionType;
use Symfony\Component\Form\Extension\Core\Type\DateType;
use Symfony\Component\Form\Extension\Core\Type\FormType;
use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\Extension\Validator\ValidatorExtension;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormFactoryBuilder;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints\Collection;
use Symfony\Component\Validator\Constraints\Count;
use Symfony\Component\Validator\Constraints\Expression;
use Symfony\Component\Validator\Constraints\GroupSequence;
use Symfony\Component\Validator\Constraints\Length;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\Constraints\Valid;
use Symfony\Component\Validator\Context\ExecutionContext;
use Symfony\Component\Validator\Mapping\ClassMetadata;
use Symfony\Component\Validator\Mapping\Factory\LazyLoadingMetadataFactory;
use Symfony\Component\Validator\Mapping\Loader\StaticMethodLoader;
use Symfony\Component\Validator\Validation;
use Symfony\Component\Validator\Validator\ValidatorInterface;

class FormValidatorFunctionalTest extends TestCase
{
    private ValidatorInterface $validator;
    private FormFactoryInterface $formFactory;

    protected function setUp(): void
    {
        $this->validator = Validation::createValidatorBuilder()
            ->setMetadataFactory(new LazyLoadingMetadataFactory(new StaticMethodLoader()))
            ->getValidator();
        $this->formFactory = (new FormFactoryBuilder())
            ->addExtension(new ValidatorExtension($this->validator))
            ->getFormFactory();
    }

    public function testDataConstraintsInvalidateFormEvenIfFieldIsNotSubmitted()
    {
        $form = $this->formFactory->create(FooType::class);
        $form->submit(['baz' => 'foobar'], false);

        $this->assertTrue($form->isSubmitted());
        $this->assertFalse($form->isValid());
        $this->assertFalse($form->get('bar')->isSubmitted());
        $this->assertCount(1, $form->get('bar')->getErrors());
    }

    public function testFieldConstraintsDoNotInvalidateFormIfFieldIsNotSubmitted()
    {
        $form = $this->formFactory->create(FooType::class);
        $form->submit(['bar' => 'foobar'], false);

        $this->assertTrue($form->isSubmitted());
        $this->assertTrue($form->isValid());
    }

    public function testFieldConstraintsInvalidateFormIfFieldIsSubmitted()
    {
        $form = $this->formFactory->create(FooType::class);
        $form->submit(['bar' => 'foobar', 'baz' => ''], false);

        $this->assertTrue($form->isSubmitted());
        $this->assertFalse($form->isValid());
        $this->assertTrue($form->get('bar')->isSubmitted());
        $this->assertTrue($form->get('bar')->isValid());
        $this->assertTrue($form->get('baz')->isSubmitted());
        $this->assertFalse($form->get('baz')->isValid());
    }

    public function testNonCompositeConstraintValidatedOnce()
    {
        $form = $this->formFactory->create(TextType::class, null, [
            'constraints' => [new NotBlank(groups: ['foo', 'bar'])],
            'validation_groups' => ['foo', 'bar'],
        ]);
        $form->submit('');

        $violations = $this->validator->validate($form);

        $this->assertCount(1, $violations);
        $this->assertSame('This value should not be blank.', $violations[0]->getMessage());
        $this->assertSame('data', $violations[0]->getPropertyPath());
    }

    public function testValidateAllGroupsChecksDataAndFieldConstraints()
    {
        $form = $this->formFactory->create(FormType::class, new Foo(), ['validation_groups' => ['first', '*']]);
        $form->add('bar', TextType::class, [
            'constraints' => [
                new NotBlank(groups: ['first', 'second']),
                new NotBlank(groups: ['other']),
                new NotBlank(groups: []),
            ],
        ]);
        $form->submit(['bar' => '']);

        $violations = $this->validator->validate($form);

        // Before Validator 9.0, "*" is a literal group and "first" must still apply.
        if (!method_exists(ExecutionContext::class, 'getWildcardGroups')) {
            $this->assertCount(1, $violations);
            $this->assertSame('children[bar].data', $violations[0]->getPropertyPath());

            return;
        }

        $this->assertCount(3, $violations);
        $this->assertSame('data.bar', $violations[0]->getPropertyPath());
        $this->assertSame('children[bar].data', $violations[1]->getPropertyPath());
        $this->assertSame('children[bar].data', $violations[2]->getPropertyPath());
    }

    public function testCompositeConstraintValidatedInEachGroup()
    {
        $form = $this->formFactory->create(FormType::class, null, [
            'constraints' => [
                new Collection([
                    'field1' => new NotBlank(groups: ['field1']),
                    'field2' => new NotBlank(groups: ['field2']),
                ]),
            ],
            'validation_groups' => ['field1', 'field2'],
        ]);
        $form->add('field1');
        $form->add('field2');
        $form->submit([
            'field1' => '',
            'field2' => '',
        ]);

        $violations = $this->validator->validate($form);

        $this->assertCount(2, $violations);
        $this->assertSame('This value should not be blank.', $violations[0]->getMessage());
        $this->assertSame('data[field1]', $violations[0]->getPropertyPath());
        $this->assertSame('This value should not be blank.', $violations[1]->getMessage());
        $this->assertSame('data[field2]', $violations[1]->getPropertyPath());
    }

    public function testCompositeConstraintValidatedInSequence()
    {
        $form = $this->formFactory->create(FormType::class, null, [
            'constraints' => [
                new Collection([
                    'field1' => new NotBlank(groups: ['field1']),
                    'field2' => new NotBlank(groups: ['field2']),
                ]),
            ],
            'validation_groups' => new GroupSequence(['field1', 'field2']),
        ]);
        $form->add('field1');
        $form->add('field2');

        $form->submit([
            'field1' => '',
            'field2' => '',
        ]);

        $violations = $this->validator->validate($form);

        $this->assertCount(1, $violations);
        $this->assertSame('This value should not be blank.', $violations[0]->getMessage());
        $this->assertSame('data[field1]', $violations[0]->getPropertyPath());
    }

    public function testFieldsValidateInSequence()
    {
        $form = $this->formFactory->create(FormType::class, null, [
            'validation_groups' => new GroupSequence(['group1', 'group2']),
        ])
            ->add('foo', TextType::class, [
                'constraints' => [new Length(min: 10, groups: ['group1'])],
            ])
            ->add('bar', TextType::class, [
                'constraints' => [new NotBlank(groups: ['group2'])],
            ])
        ;

        $form->submit(['foo' => 'invalid', 'bar' => null]);

        $errors = $form->getErrors(true);

        $this->assertCount(1, $errors);
        $this->assertInstanceOf(Length::class, $errors[0]->getCause()->getConstraint());
    }

    public function testFieldsValidateInSequenceWithNestedGroupsArray()
    {
        $form = $this->formFactory->create(FormType::class, null, [
            'validation_groups' => new GroupSequence([['group1', 'group2'], 'group3']),
        ])
            ->add('foo', TextType::class, [
                'constraints' => [new Length(min: 10, groups: ['group1'])],
            ])
            ->add('bar', TextType::class, [
                'constraints' => [new Length(min: 10, groups: ['group2'])],
            ])
            ->add('baz', TextType::class, [
                'constraints' => [new NotBlank(groups: ['group3'])],
            ])
        ;

        $form->submit(['foo' => 'invalid', 'bar' => 'invalid', 'baz' => null]);

        $errors = $form->getErrors(true);

        $this->assertCount(2, $errors);
        $this->assertInstanceOf(Length::class, $errors[0]->getCause()->getConstraint());
        $this->assertInstanceOf(Length::class, $errors[1]->getCause()->getConstraint());
    }

    public function testConstraintsInDifferentGroupsOnSingleField()
    {
        $form = $this->formFactory->create(FormType::class, null, [
            'validation_groups' => new GroupSequence(['group1', 'group2']),
        ])
            ->add('foo', TextType::class, [
                'constraints' => [
                    new NotBlank(groups: ['group1']),
                    new Length(
                        groups: ['group2'],
                        max: 3,
                    ),
                ],
            ]);
        $form->submit([
            'foo' => 'test@example.com',
        ]);

        $errors = $form->getErrors(true);

        $this->assertFalse($form->isValid());
        $this->assertCount(1, $errors);
        $this->assertInstanceOf(Length::class, $errors[0]->getCause()->getConstraint());
    }

    public function testConstraintsInDifferentGroupsOnSingleFieldWithAdditionalFieldThatHasNoConstraintsAddedBeforeTheFieldWithConstraints()
    {
        $form = $this->formFactory->create(FormType::class, null, [
            'validation_groups' => new GroupSequence(['group1', 'group2']),
        ])
            ->add('bar')
            ->add('foo', TextType::class, [
                'constraints' => [
                    new NotBlank(groups: ['group1']),
                    new Length(
                        groups: ['group2'],
                        max: 3,
                    ),
                ],
            ]);
        $form->submit([
            'foo' => 'test@example.com',
        ]);

        $errors = $form->getErrors(true);

        $this->assertFalse($form->isValid());
        $this->assertCount(1, $errors);
        $this->assertInstanceOf(Length::class, $errors[0]->getCause()->getConstraint());
    }

    public function testCascadeValidationToChildFormsUsingPropertyPaths()
    {
        $form = $this->formFactory->create(FormType::class, null, [
            'validation_groups' => ['group1', 'group2'],
        ])
            ->add('field1', null, [
                'constraints' => [new NotBlank(groups: ['group1'])],
                'property_path' => '[foo]',
            ])
            ->add('field2', null, [
                'constraints' => [new NotBlank(groups: ['group2'])],
                'property_path' => '[bar]',
            ])
        ;

        $form->submit([
            'field1' => '',
            'field2' => '',
        ]);

        $violations = $this->validator->validate($form);

        $this->assertCount(2, $violations);
        $this->assertSame('This value should not be blank.', $violations[0]->getMessage());
        $this->assertSame('children[field1].data', $violations[0]->getPropertyPath());
        $this->assertSame('This value should not be blank.', $violations[1]->getMessage());
        $this->assertSame('children[field2].data', $violations[1]->getPropertyPath());
    }

    public function testFieldConstraintsStayInTheirCollectionWithSharedPropertyPaths()
    {
        $this->assertFieldConstraintStaysInItsCollection(false, false);
        $this->assertFieldConstraintStaysInItsCollection(true, false);
    }

    public function testFieldConstraintsStayInTheirCollectionWithSharedPropertyPathsAndErrorBubbling()
    {
        $this->assertFieldConstraintStaysInItsCollection(false, true);
        $this->assertFieldConstraintStaysInItsCollection(true, true);
    }

    public function testTransformationErrorsStayOnTheirOriginatingFieldWithSharedPropertyPaths()
    {
        $form = $this->formFactory->create(FormType::class)
            ->add('first', IntegerType::class, ['property_path' => '[value]'])
            ->add('second', IntegerType::class, ['property_path' => '[value]']);

        $form->submit(['first' => 'invalid', 'second' => '175']);

        $this->assertFalse($form->isValid());
        $this->assertFalse($form->get('first')->isSynchronized());
        $this->assertTrue($form->get('second')->isSynchronized());
        $this->assertTrue($form->get('second')->isValid());
        $this->assertCount(1, $form->get('first')->getErrors());
        $this->assertCount(0, $form->get('second')->getErrors());
        $this->assertCount(1, $form->getErrors(true));
        $this->assertSame($form->get('first'), $form->get('first')->getErrors()->current()->getOrigin());
    }

    public function testDataConstraintsReachTheSubFormHavingTheFieldWithSharedPropertyPaths()
    {
        $this->assertDataConstraintReachesTheSubFormHavingTheField(false);
        $this->assertDataConstraintReachesTheSubFormHavingTheField(true);
    }

    public function testEntityConstraintsReachTheSubFormHavingTheFieldWithSharedPropertyPaths()
    {
        $profile = new Profile();
        $profile->person = new Person();
        $form = $this->formFactory->create(FormType::class, $profile, ['data_class' => Profile::class]);

        foreach (['pub' => 'name', 'home' => 'homeAddress', 'office' => 'officeAddress'] as $name => $field) {
            $form->add($name, FormType::class, ['property_path' => 'person', 'data_class' => Person::class]);
            $form->get($name)->add($field, TextType::class);
        }

        $form->submit(['pub' => ['name' => 'Jane'], 'home' => ['homeAddress' => ''], 'office' => ['officeAddress' => '']]);

        $this->assertFalse($form->isValid());
        $this->assertCount(2, $form->getErrors(true));
        $this->assertCount(0, $form->getErrors());
        $this->assertCount(0, $form->get('pub')->getErrors(true));
        $this->assertCount(0, $form->get('home')->getErrors());
        $this->assertCount(0, $form->get('office')->getErrors());
        $this->assertSame('data.person.homeAddress', $form->get('home')->get('homeAddress')->getErrors()->current()->getCause()->getPropertyPath());
        $this->assertSame('data.person.officeAddress', $form->get('office')->get('officeAddress')->getErrors()->current()->getCause()->getPropertyPath());
    }

    public function testCascadeValidationToChildFormsWithTwoValidConstraints()
    {
        $form = $this->formFactory->create(ReviewType::class);

        $form->submit([
            'rating' => 1,
            'title' => 'Sample Title',
        ]);

        $violations = $this->validator->validate($form);

        $this->assertCount(1, $violations);
        $this->assertSame('This value should not be blank.', $violations[0]->getMessage());
        $this->assertSame('children[author].data.email', $violations[0]->getPropertyPath());
    }

    public function testCascadeValidationToChildFormsWithTwoValidConstraints2()
    {
        $form = $this->formFactory->create(ReviewType::class);

        $form->submit([
            'title' => 'Sample Title',
        ]);

        $violations = $this->validator->validate($form);

        $this->assertCount(2, $violations);
        $this->assertSame('This value should not be blank.', $violations[0]->getMessage());
        $this->assertSame('data.rating', $violations[0]->getPropertyPath());
        $this->assertSame('This value should not be blank.', $violations[1]->getMessage());
        $this->assertSame('children[author].data.email', $violations[1]->getPropertyPath());
    }

    public function testCascadeValidationToArrayChildForm()
    {
        $form = $this->formFactory->create(FormType::class, null, [
            'data_class' => Review::class,
        ])
            ->add('title')
            ->add('customers', CollectionType::class, [
                'mapped' => false,
                'entry_type' => CustomerType::class,
                'allow_add' => true,
                'constraints' => [new Valid()],
            ]);

        $form->submit([
            'title' => 'Sample Title',
            'customers' => [
                ['email' => null],
            ],
        ]);

        $violations = $this->validator->validate($form);

        $this->assertCount(2, $violations);
        $this->assertSame('This value should not be blank.', $violations[0]->getMessage());
        $this->assertSame('data.rating', $violations[0]->getPropertyPath());
        $this->assertSame('This value should not be blank.', $violations[1]->getMessage());
        $this->assertSame('children[customers].data[0].email', $violations[1]->getPropertyPath());
    }

    public function testCascadeValidationToChildFormsUsingPropertyPathsValidatedInSequence()
    {
        $form = $this->formFactory->create(FormType::class, null, [
            'validation_groups' => new GroupSequence(['group1', 'group2']),
        ])
            ->add('field1', null, [
                'constraints' => [new NotBlank(groups: ['group1'])],
                'property_path' => '[foo]',
            ])
            ->add('field2', null, [
                'constraints' => [new NotBlank(groups: ['group2'])],
                'property_path' => '[bar]',
            ])
        ;

        $form->submit([
            'field1' => '',
            'field2' => '',
        ]);

        $violations = $this->validator->validate($form);

        $this->assertCount(1, $violations);
        $this->assertSame('This value should not be blank.', $violations[0]->getMessage());
        $this->assertSame('children[field1].data', $violations[0]->getPropertyPath());
    }

    /**
     * @param string[] $existingEmails
     */
    #[DataProvider('provideEntriesOfReindexedCollections')]
    public function testErrorsStayOnTheirEntryWhenTheModelReindexesTheCollection(object $data, array $existingEmails, bool $keepAsList, array $submittedEmails, array $expectedNames)
    {
        foreach ($existingEmails as $email) {
            $customer = new Customer();
            $customer->email = $email;
            $data->addCustomer($customer);
        }

        $form = $this->formFactory->createBuilder(FormType::class, $data)
            ->add('customers', CollectionType::class, [
                'entry_type' => CustomerType::class,
                'allow_add' => true,
                'allow_delete' => true,
                'by_reference' => false,
                'keep_as_list' => $keepAsList,
            ])
            ->getForm();

        $form->submit(['customers' => \array_map(static fn ($email) => ['email' => $email], $submittedEmails)]);

        $names = [];
        foreach ($form->getErrors(true) as $error) {
            $this->assertSame('email', $error->getOrigin()->getName());
            $this->assertNull($error->getOrigin()->getData());
            $names[] = $error->getOrigin()->getParent()->getName();
        }

        $this->assertSame($expectedNames, $names);
    }

    public static function provideEntriesOfReindexedCollections(): iterable
    {
        foreach (['property' => CustomerList::class, 'parent property' => VipCustomerList::class, 'getter' => CustomerListValidatedByGetter::class] as $constraintOn => $class) {
            yield "gaps between new entries, constraint on $constraintOn" => [new $class(), [], false, [1 => 'a@example.com', 3 => '', 4 => 'b@example.com', 7 => ''], ['3', '7']];
            yield "new entry after a removed one, constraint on $constraintOn" => [new $class(), ['a@example.com', 'b@example.com'], false, [1 => 'b@example.com', 5 => ''], ['5']];
            yield "entries renamed by keep_as_list, constraint on $constraintOn" => [new $class(), ['a@example.com', 'b@example.com', 'c@example.com'], true, [1 => '', 2 => 'c@example.com', 3 => ''], ['0', '2']];
        }

        yield 'collection without string keys' => [new CustomerStorage(), ['a@example.com'], true, [2 => '', 5 => 'b@example.com', 7 => ''], ['0', '2']];
    }

    public function testErrorsStayOnTheirEntryWhenTheModelReindexesNestedCollections()
    {
        $builder = $this->formFactory->createBuilder(FormType::class, new CustomerList());
        $builder->add('groups', CollectionType::class, [
            'entry_type' => CustomerListType::class,
            'allow_add' => true,
            'by_reference' => false,
        ]);
        $form = $builder->getForm();

        $form->submit(['groups' => [
            2 => ['customers' => [4 => ['email' => 'a@example.com']]],
            5 => ['customers' => [1 => ['email' => 'b@example.com'], 6 => ['email' => '']]],
        ]]);

        $this->assertCount(1, $form->getErrors(true));
        $this->assertCount(1, $form->get('groups')->get('5')->get('customers')->get('6')->get('email')->getErrors());
    }

    public function testContextIsPopulatedWithFormBeingValidated()
    {
        $form = $this->formFactory->create(FormType::class)
            ->add('field1', null, [
                'constraints' => [new Expression(expression: '!this.getParent().get("field2").getData()')],
            ])
            ->add('field2')
        ;

        $form->submit([
            'field1' => '',
            'field2' => '',
        ]);

        $violations = $this->validator->validate($form);

        $this->assertCount(0, $violations);
    }

    public function testContextIsPopulatedWithFormBeingValidatedUsingGroupSequence()
    {
        $form = $this->formFactory->create(FormType::class, null, [
            'validation_groups' => new GroupSequence(['group1']),
        ])
            ->add('field1', null, [
                'constraints' => [new Expression(
                    expression: '!this.getParent().get("field2").getData()',
                    groups: ['group1'],
                )],
            ])
            ->add('field2')
        ;

        $form->submit([
            'field1' => '',
            'field2' => '',
        ]);

        $violations = $this->validator->validate($form);

        $this->assertCount(0, $violations);
    }

    public function testSubmitFormChoiceInvalid()
    {
        $form = $this->formFactory->create(DateType::class, null, [
            'widget' => 'choice',
            'years' => [2021],
        ]);

        $form->submit([
            'year' => '2020',
            'month' => '13',
            'day' => '13',
        ]);

        $this->assertTrue($form->isSubmitted());
        $this->assertFalse($form->isValid());
        $this->assertCount(2, $form->getErrors());
        $this->assertSame('Please enter a valid date.', $form->getErrors()[0]->getMessage());
        $this->assertSame($form->get('year'), $form->getErrors()[0]->getOrigin());
        $this->assertSame('Please enter a valid date.', $form->getErrors()[1]->getMessage());
        $this->assertSame($form->get('month'), $form->getErrors()[1]->getOrigin());
    }

    public function testDoNotAddInvalidMessageIfChildFormIsAlreadyNotSynchronized()
    {
        $formBuilder = $this->formFactory->createBuilder()
            ->add('field1')
            ->add('field2')
            ->addModelTransformer(new CallbackTransformer(
                static function () {
                },
                static function () {
                    throw new TransformationFailedException('This value is invalid.');
                }
            ));
        $formBuilder->get('field2')->addModelTransformer(new CallbackTransformer(
            static function () {
            },
            static function () {
                throw new TransformationFailedException('This value is invalid.');
            }
        ));
        $form = $formBuilder->getForm();

        $form->submit([
            'field1' => 'foo',
            'field2' => 'bar',
        ]);

        $this->assertTrue($form->isSubmitted());
        $this->assertFalse($form->isValid());
        $this->assertCount(0, $form->getErrors());
        $this->assertTrue($form->get('field1')->isValid());
        $this->assertCount(0, $form->get('field1')->getErrors());
        $this->assertFalse($form->get('field2')->isValid());
        $this->assertCount(1, $form->get('field2')->getErrors());
    }

    public function testDoNotAddInvalidMessageIfFieldOfChildInheritingDataIsAlreadyNotSynchronized()
    {
        $formBuilder = $this->formFactory->createBuilder()
            ->add('field1')
            ->addModelTransformer(new CallbackTransformer(
                static function () {
                },
                static function () {
                    throw new TransformationFailedException('This value is invalid.');
                }
            ));
        $formBuilder->add($formBuilder->create('group', FormType::class, ['inherit_data' => true])->add('field2'));
        $formBuilder->get('group')->get('field2')->addModelTransformer(new CallbackTransformer(
            static function () {
            },
            static function () {
                throw new TransformationFailedException('This value is invalid.');
            }
        ));
        $form = $formBuilder->getForm();

        $form->submit([
            'field1' => 'foo',
            'group' => ['field2' => 'bar'],
        ]);

        $this->assertTrue($form->isSubmitted());
        $this->assertFalse($form->isValid());
        $this->assertCount(0, $form->getErrors());
        $this->assertTrue($form->get('field1')->isValid());
        $this->assertCount(0, $form->get('group')->getErrors());
        $this->assertFalse($form->get('group')->get('field2')->isValid());
        $this->assertCount(1, $form->get('group')->get('field2')->getErrors());
    }

    private function assertFieldConstraintStaysInItsCollection(bool $reverseOrder, bool $errorBubbling): void
    {
        $builder = $this->formFactory->createBuilder(FormType::class, ['employees' => ['']]);
        $names = $reverseOrder ? ['private', 'public'] : ['public', 'private'];

        foreach ($names as $name) {
            $builder->add($name, CollectionType::class, [
                'property_path' => '[employees]',
                'entry_type' => TextType::class,
                'entry_options' => [
                    'constraints' => 'public' === $name ? [new NotBlank()] : [],
                    'error_bubbling' => $errorBubbling,
                ],
                'error_bubbling' => false,
            ]);
        }

        $form = $builder->getForm();
        $form->submit(['public' => [''], 'private' => ['175']]);

        $this->assertFalse($form->isValid());
        $this->assertFalse($form->get('public')->isValid());
        $this->assertTrue($form->get('private')->isValid());
        $this->assertCount(1, $form->get('public')->getErrors(true));
        $this->assertCount(0, $form->get('private')->getErrors(true));
        $error = $form->get('public')->getErrors(true)->current();
        $this->assertSame($form->get('public')->get('0'), $error->getOrigin());
        $this->assertSame('children[public].children[0].data', $error->getCause()->getPropertyPath());
        $view = $form->createView();
        $this->assertSame($error, ($errorBubbling ? $view['public'] : $view['public']['0'])->vars['errors']->current());
    }

    private function assertDataConstraintReachesTheSubFormHavingTheField(bool $reverseOrder): void
    {
        $builder = $this->formFactory->createBuilder(FormType::class, ['address' => ['street' => '', 'zip' => '1']], [
            'constraints' => [new Collection(['address' => new Collection(['street' => new NotBlank()], allowExtraFields: true)])],
        ]);
        $fields = ['withStreet' => 'street', 'withZip' => 'zip'];

        foreach ($reverseOrder ? array_reverse($fields) : $fields as $name => $field) {
            $builder->add($builder->create($name, FormType::class, ['property_path' => '[address]', 'error_bubbling' => false])->add($field, TextType::class));
        }

        $form = $builder->getForm();
        $form->submit(['withStreet' => ['street' => ''], 'withZip' => ['zip' => '1']]);

        $this->assertFalse($form->isValid());
        $this->assertCount(1, $form->getErrors(true));
        $this->assertCount(0, $form->getErrors());
        $this->assertCount(0, $form->get('withStreet')->getErrors());
        $this->assertCount(0, $form->get('withZip')->getErrors(true));
        $this->assertSame('data[address][street]', $form->get('withStreet')->get('street')->getErrors()->current()->getCause()->getPropertyPath());
    }
}

class Foo
{
    public $bar;
    public $baz;

    public static function loadValidatorMetadata(ClassMetadata $metadata): void
    {
        $metadata->addPropertyConstraint('bar', new NotBlank());
    }
}

class FooType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('bar')
            ->add('baz', null, [
                'constraints' => [new NotBlank()],
            ])
        ;
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefault('data_class', Foo::class);
    }
}

class Review
{
    public $rating;
    public $title;
    public $author;

    public static function loadValidatorMetadata(ClassMetadata $metadata): void
    {
        $metadata->addPropertyConstraint('title', new NotBlank());
        $metadata->addPropertyConstraint('rating', new NotBlank());
    }
}

class ReviewType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('rating', IntegerType::class, [
                'constraints' => [new Valid()],
            ])
            ->add('title')
            ->add('author', CustomerType::class, [
                'constraints' => [new Valid()],
            ])
        ;
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefault('data_class', Review::class);
    }
}

class Customer
{
    public $email;

    public static function loadValidatorMetadata(ClassMetadata $metadata): void
    {
        $metadata->addPropertyConstraint('email', new NotBlank());
    }
}

class CustomerType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('email')
        ;
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefault('data_class', Customer::class);
    }
}

class Profile
{
    public $person;

    public static function loadValidatorMetadata(ClassMetadata $metadata): void
    {
        $metadata->addPropertyConstraint('person', new Valid());
    }
}

class Person
{
    public $name;
    public $homeAddress;
    public $officeAddress;

    public static function loadValidatorMetadata(ClassMetadata $metadata): void
    {
        $metadata->addPropertyConstraint('homeAddress', new NotBlank());
        $metadata->addPropertyConstraint('officeAddress', new NotBlank());
    }
}

class CustomerList
{
    private array $customers = [];
    private array $groups = [];

    public static function loadValidatorMetadata(ClassMetadata $metadata): void
    {
        $metadata->addPropertyConstraint('customers', new Valid());
        $metadata->addPropertyConstraint('groups', new Valid());
    }

    public function getCustomers(): array
    {
        return array_values($this->customers);
    }

    public function addCustomer(Customer $customer): void
    {
        $this->customers[] = $customer;
    }

    public function removeCustomer(Customer $customer): void
    {
        unset($this->customers[array_search($customer, $this->customers, true)]);
    }

    public function getGroups(): array
    {
        return $this->groups;
    }

    public function addGroup(self $group): void
    {
        $this->groups[] = $group;
    }

    public function removeGroup(self $group): void
    {
        unset($this->groups[array_search($group, $this->groups, true)]);
    }
}

class VipCustomerList extends CustomerList
{
    public static function loadValidatorMetadata(ClassMetadata $metadata): void
    {
    }
}

class CustomerListValidatedByGetter
{
    private array $customers = [];

    public static function loadValidatorMetadata(ClassMetadata $metadata): void
    {
        $metadata->addPropertyConstraint('customers', new Count(max: 9));
        $metadata->addGetterConstraint('customers', new Valid());
    }

    public function getCustomers(): array
    {
        return array_values($this->customers);
    }

    public function addCustomer(Customer $customer): void
    {
        $this->customers[] = $customer;
    }

    public function removeCustomer(Customer $customer): void
    {
        unset($this->customers[array_search($customer, $this->customers, true)]);
    }
}

class CustomerStorage
{
    private \SplObjectStorage $customers;

    public function __construct()
    {
        $this->customers = new \SplObjectStorage();
    }

    public static function loadValidatorMetadata(ClassMetadata $metadata): void
    {
        $metadata->addPropertyConstraint('customers', new Valid());
    }

    public function getCustomers(): array
    {
        return iterator_to_array($this->customers, false);
    }

    public function addCustomer(Customer $customer): void
    {
        $this->customers[$customer] = null;
    }

    public function removeCustomer(Customer $customer): void
    {
        unset($this->customers[$customer]);
    }
}

class CustomerListType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder->add('customers', CollectionType::class, [
            'entry_type' => CustomerType::class,
            'allow_add' => true,
            'by_reference' => false,
        ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefault('data_class', CustomerList::class);
    }
}
