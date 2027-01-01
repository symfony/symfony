<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Validator\Tests\Validator;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Symfony\Component\Translation\IdentityTranslator;
use Symfony\Component\Translation\Loader\ArrayLoader;
use Symfony\Component\Translation\Translator;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\Constraints\All;
use Symfony\Component\Validator\Constraints\AtLeastOneOf;
use Symfony\Component\Validator\Constraints\Callback;
use Symfony\Component\Validator\Constraints\Cascade;
use Symfony\Component\Validator\Constraints\Collection;
use Symfony\Component\Validator\Constraints\Expression;
use Symfony\Component\Validator\Constraints\GroupSequence;
use Symfony\Component\Validator\Constraints\IsFalse;
use Symfony\Component\Validator\Constraints\IsNull;
use Symfony\Component\Validator\Constraints\IsTrue;
use Symfony\Component\Validator\Constraints\Length;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\Constraints\NotNull;
use Symfony\Component\Validator\Constraints\Optional;
use Symfony\Component\Validator\Constraints\Required;
use Symfony\Component\Validator\Constraints\Traverse;
use Symfony\Component\Validator\Constraints\Type;
use Symfony\Component\Validator\Constraints\Valid;
use Symfony\Component\Validator\ConstraintValidator;
use Symfony\Component\Validator\ConstraintValidatorFactory;
use Symfony\Component\Validator\ConstraintViolationInterface;
use Symfony\Component\Validator\Context\ExecutionContextFactory;
use Symfony\Component\Validator\Context\ExecutionContextInterface;
use Symfony\Component\Validator\Exception\ConstraintDefinitionException;
use Symfony\Component\Validator\Exception\InvalidArgumentException;
use Symfony\Component\Validator\Exception\LogicException;
use Symfony\Component\Validator\Exception\NoSuchMetadataException;
use Symfony\Component\Validator\Exception\RuntimeException;
use Symfony\Component\Validator\Exception\ValidatorException;
use Symfony\Component\Validator\Mapping\ClassMetadata;
use Symfony\Component\Validator\Mapping\Factory\MetadataFactoryInterface;
use Symfony\Component\Validator\ObjectInitializerInterface;
use Symfony\Component\Validator\Tests\Constraints\Fixtures\ChildA;
use Symfony\Component\Validator\Tests\Constraints\Fixtures\ChildB;
use Symfony\Component\Validator\Tests\Dummy\DummyChildGroupProvider;
use Symfony\Component\Validator\Tests\Dummy\DummyGroupProvider;
use Symfony\Component\Validator\Tests\Fixtures\Attribute\GroupProviderChildDto;
use Symfony\Component\Validator\Tests\Fixtures\Attribute\GroupProviderDto;
use Symfony\Component\Validator\Tests\Fixtures\Attribute\GroupSequenceProviderCascadeChild;
use Symfony\Component\Validator\Tests\Fixtures\Attribute\GroupSequenceProviderCascadeChildEntity;
use Symfony\Component\Validator\Tests\Fixtures\Attribute\GroupSequenceProviderCascadeEntity;
use Symfony\Component\Validator\Tests\Fixtures\CascadedChild;
use Symfony\Component\Validator\Tests\Fixtures\CascadingEntity;
use Symfony\Component\Validator\Tests\Fixtures\CascadingEntityWithInterfaces;
use Symfony\Component\Validator\Tests\Fixtures\EntityWithGroupedConstraintOnMethods;
use Symfony\Component\Validator\Tests\Fixtures\FailingConstraint;
use Symfony\Component\Validator\Tests\Fixtures\FakeMetadataFactory;
use Symfony\Component\Validator\Tests\Fixtures\NestedAttribute\Entity;
use Symfony\Component\Validator\Tests\Fixtures\NestedAttribute\EntityParent;
use Symfony\Component\Validator\Tests\Fixtures\NestedAttribute\GroupSequenceProviderEntity;
use Symfony\Component\Validator\Tests\Fixtures\Reference;
use Symfony\Component\Validator\Validation;
use Symfony\Component\Validator\Validator\ContextualValidatorInterface;
use Symfony\Component\Validator\Validator\LazyProperty;
use Symfony\Component\Validator\Validator\RecursiveValidator;
use Symfony\Component\Validator\Validator\ValidatorInterface;
use Symfony\Contracts\Service\ServiceLocatorTrait;

class RecursiveValidatorTest extends TestCase
{
    private const ENTITY_CLASS = Entity::class;
    private const REFERENCE_CLASS = Reference::class;

    private FakeMetadataFactory $metadataFactory;
    private ClassMetadata $metadata;
    private ClassMetadata $referenceMetadata;
    private ValidatorInterface $validator;

    protected function setUp(): void
    {
        $this->metadataFactory = new FakeMetadataFactory();
        $this->metadata = new ClassMetadata(self::ENTITY_CLASS);
        $this->referenceMetadata = new ClassMetadata(self::REFERENCE_CLASS);
        $this->metadataFactory->addMetadata($this->metadata);
        $this->metadataFactory->addMetadata($this->referenceMetadata);
        $this->metadataFactory->addMetadata(new ClassMetadata(LazyProperty::class));

        $this->validator = $this->createValidator($this->metadataFactory);
    }

    protected function validate($value, $constraints = null, $groups = null)
    {
        return $this->validator->validate($value, $constraints, $groups);
    }

    protected function validateProperty($object, $propertyName, $groups = null)
    {
        return $this->validator->validateProperty($object, $propertyName, $groups);
    }

    protected function validatePropertyValue($object, $propertyName, $value, $groups = null)
    {
        return $this->validator->validatePropertyValue($object, $propertyName, $value, $groups);
    }

    public function testValidate()
    {
        $callback = function ($value, ExecutionContextInterface $context) {
            $this->assertNull($context->getClassName());
            $this->assertNull($context->getPropertyName());
            $this->assertSame('', $context->getPropertyPath());
            $this->assertSame('Group', $context->getGroup());
            $this->assertSame('Bernhard', $context->getRoot());
            $this->assertSame('Bernhard', $context->getValue());
            $this->assertSame('Bernhard', $value);

            $context->addViolation('Message %param%', ['%param%' => 'value']);
        };

        $constraint = new Callback(
            callback: $callback,
            groups: ['Group'],
        );

        /** @var ConstraintViolationInterface[] $violations */
        $violations = $this->validate('Bernhard', $constraint, 'Group');

        $this->assertCount(1, $violations);
        $this->assertSame('Message value', $violations[0]->getMessage());
        $this->assertSame('Message %param%', $violations[0]->getMessageTemplate());
        $this->assertSame(['%param%' => 'value'], $violations[0]->getParameters());
        $this->assertSame('', $violations[0]->getPropertyPath());
        $this->assertSame('Bernhard', $violations[0]->getRoot());
        $this->assertSame('Bernhard', $violations[0]->getInvalidValue());
        $this->assertNull($violations[0]->getPlural());
        $this->assertNull($violations[0]->getCode());
    }

    public function testClassConstraint()
    {
        $entity = new Entity();

        $callback = function ($value, ExecutionContextInterface $context) use ($entity) {
            $this->assertSame($this::ENTITY_CLASS, $context->getClassName());
            $this->assertNull($context->getPropertyName());
            $this->assertSame('', $context->getPropertyPath());
            $this->assertSame('Group', $context->getGroup());
            $this->assertSame($this->metadata, $context->getMetadata());
            $this->assertSame($entity, $context->getRoot());
            $this->assertSame($entity, $context->getValue());
            $this->assertSame($entity, $value);

            $context->addViolation('Message %param%', ['%param%' => 'value']);
        };

        $this->metadata->addConstraint(new Callback(
            callback: $callback,
            groups: ['Group'],
        ));

        /** @var ConstraintViolationInterface[] $violations */
        $violations = $this->validate($entity, null, 'Group');

        $this->assertCount(1, $violations);
        $this->assertSame('Message value', $violations[0]->getMessage());
        $this->assertSame('Message %param%', $violations[0]->getMessageTemplate());
        $this->assertSame(['%param%' => 'value'], $violations[0]->getParameters());
        $this->assertSame('', $violations[0]->getPropertyPath());
        $this->assertSame($entity, $violations[0]->getRoot());
        $this->assertSame($entity, $violations[0]->getInvalidValue());
        $this->assertNull($violations[0]->getPlural());
        $this->assertNull($violations[0]->getCode());
    }

    public function testPropertyConstraint()
    {
        $entity = new Entity();
        $entity->firstName = 'Bernhard';

        $callback = function ($value, ExecutionContextInterface $context) use ($entity) {
            $propertyMetadatas = $this->metadata->getPropertyMetadata('firstName');

            $this->assertSame($this::ENTITY_CLASS, $context->getClassName());
            $this->assertSame('firstName', $context->getPropertyName());
            $this->assertSame('firstName', $context->getPropertyPath());
            $this->assertSame('Group', $context->getGroup());
            $this->assertSame($propertyMetadatas[0], $context->getMetadata());
            $this->assertSame($entity, $context->getRoot());
            $this->assertSame('Bernhard', $context->getValue());
            $this->assertSame('Bernhard', $value);

            $context->addViolation('Message %param%', ['%param%' => 'value']);
        };

        $this->metadata->addPropertyConstraint('firstName', new Callback(
            callback: $callback,
            groups: ['Group'],
        ));

        /** @var ConstraintViolationInterface[] $violations */
        $violations = $this->validate($entity, null, 'Group');

        $this->assertCount(1, $violations);
        $this->assertSame('Message value', $violations[0]->getMessage());
        $this->assertSame('Message %param%', $violations[0]->getMessageTemplate());
        $this->assertSame(['%param%' => 'value'], $violations[0]->getParameters());
        $this->assertSame('firstName', $violations[0]->getPropertyPath());
        $this->assertSame($entity, $violations[0]->getRoot());
        $this->assertSame('Bernhard', $violations[0]->getInvalidValue());
        $this->assertNull($violations[0]->getPlural());
        $this->assertNull($violations[0]->getCode());
    }

    public function testGetterConstraint()
    {
        $entity = new Entity();
        $entity->setLastName('Schussek');

        $callback = function ($value, ExecutionContextInterface $context) use ($entity) {
            $propertyMetadatas = $this->metadata->getPropertyMetadata('lastName');

            $this->assertSame($this::ENTITY_CLASS, $context->getClassName());
            $this->assertSame('lastName', $context->getPropertyName());
            $this->assertSame('lastName', $context->getPropertyPath());
            $this->assertSame('Group', $context->getGroup());
            $this->assertSame($propertyMetadatas[0], $context->getMetadata());
            $this->assertSame($entity, $context->getRoot());
            $this->assertSame('Schussek', $context->getValue());
            $this->assertSame('Schussek', $value);

            $context->addViolation('Message %param%', ['%param%' => 'value']);
        };

        $this->metadata->addGetterConstraint('lastName', new Callback(
            callback: $callback,
            groups: ['Group'],
        ));

        /** @var ConstraintViolationInterface[] $violations */
        $violations = $this->validate($entity, null, 'Group');

        $this->assertCount(1, $violations);
        $this->assertSame('Message value', $violations[0]->getMessage());
        $this->assertSame('Message %param%', $violations[0]->getMessageTemplate());
        $this->assertSame(['%param%' => 'value'], $violations[0]->getParameters());
        $this->assertSame('lastName', $violations[0]->getPropertyPath());
        $this->assertSame($entity, $violations[0]->getRoot());
        $this->assertSame('Schussek', $violations[0]->getInvalidValue());
        $this->assertNull($violations[0]->getPlural());
        $this->assertNull($violations[0]->getCode());
    }

    public function testArray()
    {
        $entity = new Entity();
        $array = ['key' => $entity];

        $callback = function ($value, ExecutionContextInterface $context) use ($entity, $array) {
            $this->assertSame($this::ENTITY_CLASS, $context->getClassName());
            $this->assertNull($context->getPropertyName());
            $this->assertSame('[key]', $context->getPropertyPath());
            $this->assertSame('Group', $context->getGroup());
            $this->assertSame($this->metadata, $context->getMetadata());
            $this->assertSame($array, $context->getRoot());
            $this->assertSame($entity, $context->getValue());
            $this->assertSame($entity, $value);

            $context->addViolation('Message %param%', ['%param%' => 'value']);
        };

        $this->metadata->addConstraint(new Callback(
            callback: $callback,
            groups: ['Group'],
        ));

        /** @var ConstraintViolationInterface[] $violations */
        $violations = $this->validate($array, null, 'Group');

        $this->assertCount(1, $violations);
        $this->assertSame('Message value', $violations[0]->getMessage());
        $this->assertSame('Message %param%', $violations[0]->getMessageTemplate());
        $this->assertSame(['%param%' => 'value'], $violations[0]->getParameters());
        $this->assertSame('[key]', $violations[0]->getPropertyPath());
        $this->assertSame($array, $violations[0]->getRoot());
        $this->assertSame($entity, $violations[0]->getInvalidValue());
        $this->assertNull($violations[0]->getPlural());
        $this->assertNull($violations[0]->getCode());
    }

    public function testRecursiveArray()
    {
        $entity = new Entity();
        $array = [2 => ['key' => $entity]];

        $callback = function ($value, ExecutionContextInterface $context) use ($entity, $array) {
            $this->assertSame($this::ENTITY_CLASS, $context->getClassName());
            $this->assertNull($context->getPropertyName());
            $this->assertSame('[2][key]', $context->getPropertyPath());
            $this->assertSame('Group', $context->getGroup());
            $this->assertSame($this->metadata, $context->getMetadata());
            $this->assertSame($array, $context->getRoot());
            $this->assertSame($entity, $context->getValue());
            $this->assertSame($entity, $value);

            $context->addViolation('Message %param%', ['%param%' => 'value']);
        };

        $this->metadata->addConstraint(new Callback(
            callback: $callback,
            groups: ['Group'],
        ));

        /** @var ConstraintViolationInterface[] $violations */
        $violations = $this->validate($array, null, 'Group');

        $this->assertCount(1, $violations);
        $this->assertSame('Message value', $violations[0]->getMessage());
        $this->assertSame('Message %param%', $violations[0]->getMessageTemplate());
        $this->assertSame(['%param%' => 'value'], $violations[0]->getParameters());
        $this->assertSame('[2][key]', $violations[0]->getPropertyPath());
        $this->assertSame($array, $violations[0]->getRoot());
        $this->assertSame($entity, $violations[0]->getInvalidValue());
        $this->assertNull($violations[0]->getPlural());
        $this->assertNull($violations[0]->getCode());
    }

    public function testTraversable()
    {
        $entity = new Entity();
        $traversable = new \ArrayIterator(['key' => $entity]);

        $callback = function ($value, ExecutionContextInterface $context) use ($entity, $traversable) {
            $this->assertSame($this::ENTITY_CLASS, $context->getClassName());
            $this->assertNull($context->getPropertyName());
            $this->assertSame('[key]', $context->getPropertyPath());
            $this->assertSame('Group', $context->getGroup());
            $this->assertSame($this->metadata, $context->getMetadata());
            $this->assertSame($traversable, $context->getRoot());
            $this->assertSame($entity, $context->getValue());
            $this->assertSame($entity, $value);

            $context->addViolation('Message %param%', ['%param%' => 'value']);
        };

        $this->metadata->addConstraint(new Callback(
            callback: $callback,
            groups: ['Group'],
        ));

        /** @var ConstraintViolationInterface[] $violations */
        $violations = $this->validate($traversable, null, 'Group');

        $this->assertCount(1, $violations);
        $this->assertSame('Message value', $violations[0]->getMessage());
        $this->assertSame('Message %param%', $violations[0]->getMessageTemplate());
        $this->assertSame(['%param%' => 'value'], $violations[0]->getParameters());
        $this->assertSame('[key]', $violations[0]->getPropertyPath());
        $this->assertSame($traversable, $violations[0]->getRoot());
        $this->assertSame($entity, $violations[0]->getInvalidValue());
        $this->assertNull($violations[0]->getPlural());
        $this->assertNull($violations[0]->getCode());
    }

    public function testRecursiveTraversable()
    {
        $entity = new Entity();
        $traversable = new \ArrayIterator([
            2 => new \ArrayIterator(['key' => $entity]),
        ]);

        $callback = function ($value, ExecutionContextInterface $context) use ($entity, $traversable) {
            $this->assertSame($this::ENTITY_CLASS, $context->getClassName());
            $this->assertNull($context->getPropertyName());
            $this->assertSame('[2][key]', $context->getPropertyPath());
            $this->assertSame('Group', $context->getGroup());
            $this->assertSame($this->metadata, $context->getMetadata());
            $this->assertSame($traversable, $context->getRoot());
            $this->assertSame($entity, $context->getValue());
            $this->assertSame($entity, $value);

            $context->addViolation('Message %param%', ['%param%' => 'value']);
        };

        $this->metadata->addConstraint(new Callback(
            callback: $callback,
            groups: ['Group'],
        ));

        /** @var ConstraintViolationInterface[] $violations */
        $violations = $this->validate($traversable, null, 'Group');

        $this->assertCount(1, $violations);
        $this->assertSame('Message value', $violations[0]->getMessage());
        $this->assertSame('Message %param%', $violations[0]->getMessageTemplate());
        $this->assertSame(['%param%' => 'value'], $violations[0]->getParameters());
        $this->assertSame('[2][key]', $violations[0]->getPropertyPath());
        $this->assertSame($traversable, $violations[0]->getRoot());
        $this->assertSame($entity, $violations[0]->getInvalidValue());
        $this->assertNull($violations[0]->getPlural());
        $this->assertNull($violations[0]->getCode());
    }

    public function testReferenceClassConstraint()
    {
        $entity = new Entity();
        $entity->reference = new Reference();

        $callback = function ($value, ExecutionContextInterface $context) use ($entity) {
            $this->assertSame($this::REFERENCE_CLASS, $context->getClassName());
            $this->assertNull($context->getPropertyName());
            $this->assertSame('reference', $context->getPropertyPath());
            $this->assertSame('Group', $context->getGroup());
            $this->assertSame($this->referenceMetadata, $context->getMetadata());
            $this->assertSame($entity, $context->getRoot());
            $this->assertSame($entity->reference, $context->getValue());
            $this->assertSame($entity->reference, $value);

            $context->addViolation('Message %param%', ['%param%' => 'value']);
        };

        $this->metadata->addPropertyConstraint('reference', new Valid());
        $this->referenceMetadata->addConstraint(new Callback(
            callback: $callback,
            groups: ['Group'],
        ));

        /** @var ConstraintViolationInterface[] $violations */
        $violations = $this->validate($entity, null, 'Group');

        $this->assertCount(1, $violations);
        $this->assertSame('Message value', $violations[0]->getMessage());
        $this->assertSame('Message %param%', $violations[0]->getMessageTemplate());
        $this->assertSame(['%param%' => 'value'], $violations[0]->getParameters());
        $this->assertSame('reference', $violations[0]->getPropertyPath());
        $this->assertSame($entity, $violations[0]->getRoot());
        $this->assertSame($entity->reference, $violations[0]->getInvalidValue());
        $this->assertNull($violations[0]->getPlural());
        $this->assertNull($violations[0]->getCode());
    }

    public function testReferencePropertyConstraint()
    {
        $entity = new Entity();
        $entity->reference = new Reference();
        $entity->reference->value = 'Foobar';

        $callback = function ($value, ExecutionContextInterface $context) use ($entity) {
            $propertyMetadatas = $this->referenceMetadata->getPropertyMetadata('value');

            $this->assertSame($this::REFERENCE_CLASS, $context->getClassName());
            $this->assertSame('value', $context->getPropertyName());
            $this->assertSame('reference.value', $context->getPropertyPath());
            $this->assertSame('Group', $context->getGroup());
            $this->assertSame($propertyMetadatas[0], $context->getMetadata());
            $this->assertSame($entity, $context->getRoot());
            $this->assertSame('Foobar', $context->getValue());
            $this->assertSame('Foobar', $value);

            $context->addViolation('Message %param%', ['%param%' => 'value']);
        };

        $this->metadata->addPropertyConstraint('reference', new Valid());
        $this->referenceMetadata->addPropertyConstraint('value', new Callback(
            callback: $callback,
            groups: ['Group'],
        ));

        /** @var ConstraintViolationInterface[] $violations */
        $violations = $this->validate($entity, null, 'Group');

        $this->assertCount(1, $violations);
        $this->assertSame('Message value', $violations[0]->getMessage());
        $this->assertSame('Message %param%', $violations[0]->getMessageTemplate());
        $this->assertSame(['%param%' => 'value'], $violations[0]->getParameters());
        $this->assertSame('reference.value', $violations[0]->getPropertyPath());
        $this->assertSame($entity, $violations[0]->getRoot());
        $this->assertSame('Foobar', $violations[0]->getInvalidValue());
        $this->assertNull($violations[0]->getPlural());
        $this->assertNull($violations[0]->getCode());
    }

    public function testReferenceGetterConstraint()
    {
        $entity = new Entity();
        $entity->reference = new Reference();
        $entity->reference->setPrivateValue('Bamboo');

        $callback = function ($value, ExecutionContextInterface $context) use ($entity) {
            $propertyMetadatas = $this->referenceMetadata->getPropertyMetadata('privateValue');

            $this->assertSame($this::REFERENCE_CLASS, $context->getClassName());
            $this->assertSame('privateValue', $context->getPropertyName());
            $this->assertSame('reference.privateValue', $context->getPropertyPath());
            $this->assertSame('Group', $context->getGroup());
            $this->assertSame($propertyMetadatas[0], $context->getMetadata());
            $this->assertSame($entity, $context->getRoot());
            $this->assertSame('Bamboo', $context->getValue());
            $this->assertSame('Bamboo', $value);

            $context->addViolation('Message %param%', ['%param%' => 'value']);
        };

        $this->metadata->addPropertyConstraint('reference', new Valid());
        $this->referenceMetadata->addPropertyConstraint('privateValue', new Callback(
            callback: $callback,
            groups: ['Group'],
        ));

        /** @var ConstraintViolationInterface[] $violations */
        $violations = $this->validate($entity, null, 'Group');

        $this->assertCount(1, $violations);
        $this->assertSame('Message value', $violations[0]->getMessage());
        $this->assertSame('Message %param%', $violations[0]->getMessageTemplate());
        $this->assertSame(['%param%' => 'value'], $violations[0]->getParameters());
        $this->assertSame('reference.privateValue', $violations[0]->getPropertyPath());
        $this->assertSame($entity, $violations[0]->getRoot());
        $this->assertSame('Bamboo', $violations[0]->getInvalidValue());
        $this->assertNull($violations[0]->getPlural());
        $this->assertNull($violations[0]->getCode());
    }

    public function testsIgnoreNullReference()
    {
        $entity = new Entity();
        $entity->reference = null;

        $this->metadata->addPropertyConstraint('reference', new Valid());

        /** @var ConstraintViolationInterface[] $violations */
        $violations = $this->validate($entity);

        $this->assertCount(0, $violations);
    }

    public function testFailOnScalarReferences()
    {
        $entity = new Entity();
        $entity->reference = 'string';

        $this->metadata->addPropertyConstraint('reference', new Valid());

        $this->expectException(NoSuchMetadataException::class);

        $this->validate($entity);
    }

    public function testFailOnScalarReferencesInTraversable()
    {
        $entity = new Entity();
        $entity->reference = 'string';

        $this->metadataFactory->addMetadata(new ClassMetadata('ArrayIterator'));
        $this->metadata->addPropertyConstraint('reference', new Valid());

        $this->expectException(NoSuchMetadataException::class);

        $this->validate(new \ArrayIterator(['key' => $entity]));
    }

    #[DataProvider('getConstraintMethods')]
    public function testArrayReference($constraintMethod)
    {
        $entity = new Entity();
        $entity->reference = ['key' => new Reference()];

        $callback = function ($value, ExecutionContextInterface $context) use ($entity) {
            $this->assertSame($this::REFERENCE_CLASS, $context->getClassName());
            $this->assertNull($context->getPropertyName());
            $this->assertSame('reference[key]', $context->getPropertyPath());
            $this->assertSame('Group', $context->getGroup());
            $this->assertSame($this->referenceMetadata, $context->getMetadata());
            $this->assertSame($entity, $context->getRoot());
            $this->assertSame($entity->reference['key'], $context->getValue());
            $this->assertSame($entity->reference['key'], $value);

            $context->addViolation('Message %param%', ['%param%' => 'value']);
        };

        $this->metadata->$constraintMethod('reference', new Valid());
        $this->referenceMetadata->addConstraint(new Callback(
            callback: $callback,
            groups: ['Group'],
        ));

        /** @var ConstraintViolationInterface[] $violations */
        $violations = $this->validate($entity, null, 'Group');

        $this->assertCount(1, $violations);
        $this->assertSame('Message value', $violations[0]->getMessage());
        $this->assertSame('Message %param%', $violations[0]->getMessageTemplate());
        $this->assertSame(['%param%' => 'value'], $violations[0]->getParameters());
        $this->assertSame('reference[key]', $violations[0]->getPropertyPath());
        $this->assertSame($entity, $violations[0]->getRoot());
        $this->assertSame($entity->reference['key'], $violations[0]->getInvalidValue());
        $this->assertNull($violations[0]->getPlural());
        $this->assertNull($violations[0]->getCode());
    }

    #[DataProvider('getConstraintMethods')]
    public function testRecursiveArrayReference($constraintMethod)
    {
        $entity = new Entity();
        $entity->reference = [2 => ['key' => new Reference()]];

        $callback = function ($value, ExecutionContextInterface $context) use ($entity) {
            $this->assertSame($this::REFERENCE_CLASS, $context->getClassName());
            $this->assertNull($context->getPropertyName());
            $this->assertSame('reference[2][key]', $context->getPropertyPath());
            $this->assertSame('Group', $context->getGroup());
            $this->assertSame($this->referenceMetadata, $context->getMetadata());
            $this->assertSame($entity, $context->getRoot());
            $this->assertSame($entity->reference[2]['key'], $context->getValue());
            $this->assertSame($entity->reference[2]['key'], $value);

            $context->addViolation('Message %param%', ['%param%' => 'value']);
        };

        $this->metadata->$constraintMethod('reference', new Valid());
        $this->referenceMetadata->addConstraint(new Callback(
            callback: $callback,
            groups: ['Group'],
        ));

        /** @var ConstraintViolationInterface[] $violations */
        $violations = $this->validate($entity, null, 'Group');

        $this->assertCount(1, $violations);
        $this->assertSame('Message value', $violations[0]->getMessage());
        $this->assertSame('Message %param%', $violations[0]->getMessageTemplate());
        $this->assertSame(['%param%' => 'value'], $violations[0]->getParameters());
        $this->assertSame('reference[2][key]', $violations[0]->getPropertyPath());
        $this->assertSame($entity, $violations[0]->getRoot());
        $this->assertSame($entity->reference[2]['key'], $violations[0]->getInvalidValue());
        $this->assertNull($violations[0]->getPlural());
        $this->assertNull($violations[0]->getCode());
    }

    public function testOnlyCascadedArraysAreTraversed()
    {
        $entity = new Entity();
        $entity->reference = ['key' => new Reference()];

        $callback = static function ($value, ExecutionContextInterface $context) {
            $context->addViolation('Message %param%', ['%param%' => 'value']);
        };

        $this->metadata->addPropertyConstraint('reference', new Callback(
            callback: static function () {},
            groups: ['Group'],
        ));
        $this->referenceMetadata->addConstraint(new Callback(
            callback: $callback,
            groups: ['Group'],
        ));

        /** @var ConstraintViolationInterface[] $violations */
        $violations = $this->validate($entity, null, 'Group');

        $this->assertCount(0, $violations);
    }

    #[DataProvider('getConstraintMethods')]
    public function testArrayTraversalCannotBeDisabled($constraintMethod)
    {
        $entity = new Entity();
        $entity->reference = ['key' => new Reference()];

        $callback = static function ($value, ExecutionContextInterface $context) {
            $context->addViolation('Message %param%', ['%param%' => 'value']);
        };

        $this->metadata->$constraintMethod('reference', new Valid(
            traverse: false,
        ));
        $this->referenceMetadata->addConstraint(new Callback($callback));

        /** @var ConstraintViolationInterface[] $violations */
        $violations = $this->validate($entity);

        $this->assertCount(1, $violations);
    }

    #[DataProvider('getConstraintMethods')]
    public function testRecursiveArrayTraversalCannotBeDisabled($constraintMethod)
    {
        $entity = new Entity();
        $entity->reference = [2 => ['key' => new Reference()]];

        $callback = static function ($value, ExecutionContextInterface $context) {
            $context->addViolation('Message %param%', ['%param%' => 'value']);
        };

        $this->metadata->$constraintMethod('reference', new Valid(
            traverse: false,
        ));

        $this->referenceMetadata->addConstraint(new Callback($callback));

        /** @var ConstraintViolationInterface[] $violations */
        $violations = $this->validate($entity);

        $this->assertCount(1, $violations);
    }

    #[DataProvider('getConstraintMethods')]
    public function testIgnoreScalarsDuringArrayTraversal($constraintMethod)
    {
        $entity = new Entity();
        $entity->reference = ['string', 1234];

        $this->metadata->$constraintMethod('reference', new Valid());

        /** @var ConstraintViolationInterface[] $violations */
        $violations = $this->validate($entity);

        $this->assertCount(0, $violations);
    }

    #[DataProvider('getConstraintMethods')]
    public function testIgnoreNullDuringArrayTraversal($constraintMethod)
    {
        $entity = new Entity();
        $entity->reference = [null];

        $this->metadata->$constraintMethod('reference', new Valid());

        /** @var ConstraintViolationInterface[] $violations */
        $violations = $this->validate($entity);

        $this->assertCount(0, $violations);
    }

    public function testTraversableReference()
    {
        $entity = new Entity();
        $entity->reference = new \ArrayIterator(['key' => new Reference()]);

        $callback = function ($value, ExecutionContextInterface $context) use ($entity) {
            $this->assertSame($this::REFERENCE_CLASS, $context->getClassName());
            $this->assertNull($context->getPropertyName());
            $this->assertSame('reference[key]', $context->getPropertyPath());
            $this->assertSame('Group', $context->getGroup());
            $this->assertSame($this->referenceMetadata, $context->getMetadata());
            $this->assertSame($entity, $context->getRoot());
            $this->assertSame($entity->reference['key'], $context->getValue());
            $this->assertSame($entity->reference['key'], $value);

            $context->addViolation('Message %param%', ['%param%' => 'value']);
        };

        $this->metadata->addPropertyConstraint('reference', new Valid());
        $this->referenceMetadata->addConstraint(new Callback(
            callback: $callback,
            groups: ['Group'],
        ));

        /** @var ConstraintViolationInterface[] $violations */
        $violations = $this->validate($entity, null, 'Group');

        $this->assertCount(1, $violations);
        $this->assertSame('Message value', $violations[0]->getMessage());
        $this->assertSame('Message %param%', $violations[0]->getMessageTemplate());
        $this->assertSame(['%param%' => 'value'], $violations[0]->getParameters());
        $this->assertSame('reference[key]', $violations[0]->getPropertyPath());
        $this->assertSame($entity, $violations[0]->getRoot());
        $this->assertSame($entity->reference['key'], $violations[0]->getInvalidValue());
        $this->assertNull($violations[0]->getPlural());
        $this->assertNull($violations[0]->getCode());
    }

    public function testDisableTraversableTraversal()
    {
        $entity = new Entity();
        $entity->reference = new \ArrayIterator(['key' => new Reference()]);

        $callback = static function ($value, ExecutionContextInterface $context) {
            $context->addViolation('Message %param%', ['%param%' => 'value']);
        };

        $this->metadataFactory->addMetadata(new ClassMetadata('ArrayIterator'));
        $this->metadata->addPropertyConstraint('reference', new Valid(
            traverse: false,
        ));
        $this->referenceMetadata->addConstraint(new Callback($callback));

        /** @var ConstraintViolationInterface[] $violations */
        $violations = $this->validate($entity);

        $this->assertCount(0, $violations);
    }

    public function testMetadataMustExistIfTraversalIsDisabled()
    {
        $entity = new Entity();
        $entity->reference = new \ArrayIterator();

        $this->metadata->addPropertyConstraint('reference', new Valid(
            traverse: false,
        ));

        $this->expectException(NoSuchMetadataException::class);

        $this->validate($entity);
    }

    public function testEnableRecursiveTraversableTraversal()
    {
        $entity = new Entity();
        $entity->reference = new \ArrayIterator([
            2 => new \ArrayIterator(['key' => new Reference()]),
        ]);

        $callback = function ($value, ExecutionContextInterface $context) use ($entity) {
            $this->assertSame($this::REFERENCE_CLASS, $context->getClassName());
            $this->assertNull($context->getPropertyName());
            $this->assertSame('reference[2][key]', $context->getPropertyPath());
            $this->assertSame('Group', $context->getGroup());
            $this->assertSame($this->referenceMetadata, $context->getMetadata());
            $this->assertSame($entity, $context->getRoot());
            $this->assertSame($entity->reference[2]['key'], $context->getValue());
            $this->assertSame($entity->reference[2]['key'], $value);

            $context->addViolation('Message %param%', ['%param%' => 'value']);
        };

        $this->metadata->addPropertyConstraint('reference', new Valid(
            traverse: true,
        ));
        $this->referenceMetadata->addConstraint(new Callback(
            callback: $callback,
            groups: ['Group'],
        ));

        /** @var ConstraintViolationInterface[] $violations */
        $violations = $this->validate($entity, null, 'Group');

        $this->assertCount(1, $violations);
        $this->assertSame('Message value', $violations[0]->getMessage());
        $this->assertSame('Message %param%', $violations[0]->getMessageTemplate());
        $this->assertSame(['%param%' => 'value'], $violations[0]->getParameters());
        $this->assertSame('reference[2][key]', $violations[0]->getPropertyPath());
        $this->assertSame($entity, $violations[0]->getRoot());
        $this->assertSame($entity->reference[2]['key'], $violations[0]->getInvalidValue());
        $this->assertNull($violations[0]->getPlural());
        $this->assertNull($violations[0]->getCode());
    }

    public function testValidateProperty()
    {
        $entity = new Entity();
        $entity->firstName = 'Bernhard';
        $entity->setLastName('Schussek');

        $callback1 = function ($value, ExecutionContextInterface $context) use ($entity) {
            $propertyMetadatas = $this->metadata->getPropertyMetadata('firstName');

            $this->assertSame($this::ENTITY_CLASS, $context->getClassName());
            $this->assertSame('firstName', $context->getPropertyName());
            $this->assertSame('firstName', $context->getPropertyPath());
            $this->assertSame('Group', $context->getGroup());
            $this->assertSame($propertyMetadatas[0], $context->getMetadata());
            $this->assertSame($entity, $context->getRoot());
            $this->assertSame('Bernhard', $context->getValue());
            $this->assertSame('Bernhard', $value);

            $context->addViolation('Message %param%', ['%param%' => 'value']);
        };

        $callback2 = static function ($value, ExecutionContextInterface $context) {
            $context->addViolation('Other violation');
        };

        $this->metadata->addPropertyConstraint('firstName', new Callback(
            callback: $callback1,
            groups: ['Group'],
        ));
        $this->metadata->addPropertyConstraint('lastName', new Callback(
            callback: $callback2,
            groups: ['Group'],
        ));

        /** @var ConstraintViolationInterface[] $violations */
        $violations = $this->validateProperty($entity, 'firstName', 'Group');

        $this->assertCount(1, $violations);
        $this->assertSame('Message value', $violations[0]->getMessage());
        $this->assertSame('Message %param%', $violations[0]->getMessageTemplate());
        $this->assertSame(['%param%' => 'value'], $violations[0]->getParameters());
        $this->assertSame('firstName', $violations[0]->getPropertyPath());
        $this->assertSame($entity, $violations[0]->getRoot());
        $this->assertSame('Bernhard', $violations[0]->getInvalidValue());
        $this->assertNull($violations[0]->getPlural());
        $this->assertNull($violations[0]->getCode());
    }

    /**
     * https://github.com/symfony/symfony/issues/11604.
     */
    public function testValidatePropertyWithoutConstraints()
    {
        $entity = new Entity();
        $violations = $this->validateProperty($entity, 'lastName');

        $this->assertCount(0, $violations, '->validateProperty() returns no violations if no constraints have been configured for the property being validated');
    }

    public function testValidatePropertyValue()
    {
        $entity = new Entity();
        $entity->setLastName('Schussek');

        $callback1 = function ($value, ExecutionContextInterface $context) use ($entity) {
            $propertyMetadatas = $this->metadata->getPropertyMetadata('firstName');

            $this->assertSame($this::ENTITY_CLASS, $context->getClassName());
            $this->assertSame('firstName', $context->getPropertyName());
            $this->assertSame('firstName', $context->getPropertyPath());
            $this->assertSame('Group', $context->getGroup());
            $this->assertSame($propertyMetadatas[0], $context->getMetadata());
            $this->assertSame($entity, $context->getRoot());
            $this->assertSame('Bernhard', $context->getValue());
            $this->assertSame('Bernhard', $value);

            $context->addViolation('Message %param%', ['%param%' => 'value']);
        };

        $callback2 = static function ($value, ExecutionContextInterface $context) {
            $context->addViolation('Other violation');
        };

        $this->metadata->addPropertyConstraint('firstName', new Callback(
            callback: $callback1,
            groups: ['Group'],
        ));
        $this->metadata->addPropertyConstraint('lastName', new Callback(
            callback: $callback2,
            groups: ['Group'],
        ));

        /** @var ConstraintViolationInterface[] $violations */
        $violations = $this->validatePropertyValue(
            $entity,
            'firstName',
            'Bernhard',
            'Group'
        );

        $this->assertCount(1, $violations);
        $this->assertSame('Message value', $violations[0]->getMessage());
        $this->assertSame('Message %param%', $violations[0]->getMessageTemplate());
        $this->assertSame(['%param%' => 'value'], $violations[0]->getParameters());
        $this->assertSame('firstName', $violations[0]->getPropertyPath());
        $this->assertSame($entity, $violations[0]->getRoot());
        $this->assertSame('Bernhard', $violations[0]->getInvalidValue());
        $this->assertNull($violations[0]->getPlural());
        $this->assertNull($violations[0]->getCode());
    }

    public function testValidatePropertyValueWithClassName()
    {
        $callback1 = function ($value, ExecutionContextInterface $context) {
            $propertyMetadatas = $this->metadata->getPropertyMetadata('firstName');

            $this->assertSame($this::ENTITY_CLASS, $context->getClassName());
            $this->assertSame('firstName', $context->getPropertyName());
            $this->assertSame('', $context->getPropertyPath());
            $this->assertSame('Group', $context->getGroup());
            $this->assertSame($propertyMetadatas[0], $context->getMetadata());
            $this->assertSame('Bernhard', $context->getRoot());
            $this->assertSame('Bernhard', $context->getValue());
            $this->assertSame('Bernhard', $value);

            $context->addViolation('Message %param%', ['%param%' => 'value']);
        };

        $callback2 = static function ($value, ExecutionContextInterface $context) {
            $context->addViolation('Other violation');
        };

        $this->metadata->addPropertyConstraint('firstName', new Callback(
            callback: $callback1,
            groups: ['Group'],
        ));
        $this->metadata->addPropertyConstraint('lastName', new Callback(
            callback: $callback2,
            groups: ['Group'],
        ));

        /** @var ConstraintViolationInterface[] $violations */
        $violations = $this->validatePropertyValue(
            self::ENTITY_CLASS,
            'firstName',
            'Bernhard',
            'Group'
        );

        $this->assertCount(1, $violations);
        $this->assertSame('Message value', $violations[0]->getMessage());
        $this->assertSame('Message %param%', $violations[0]->getMessageTemplate());
        $this->assertSame(['%param%' => 'value'], $violations[0]->getParameters());
        $this->assertSame('', $violations[0]->getPropertyPath());
        $this->assertSame('Bernhard', $violations[0]->getRoot());
        $this->assertSame('Bernhard', $violations[0]->getInvalidValue());
        $this->assertNull($violations[0]->getPlural());
        $this->assertNull($violations[0]->getCode());
    }

    /**
     * https://github.com/symfony/symfony/issues/11604.
     */
    public function testValidatePropertyValueWithoutConstraints()
    {
        $entity = new Entity();
        $violations = $this->validatePropertyValue($entity, 'lastName', 'foo');

        $this->assertCount(0, $violations, '->validatePropertyValue() returns no violations if no constraints have been configured for the property being validated');
    }

    public function testValidatePropertyValueValidatesEachValueInTheSameContext()
    {
        $this->metadata->addPropertyConstraint('firstName', new NotBlank());

        $validator = $this->validator->startContext();
        $validator->validatePropertyValue(self::ENTITY_CLASS, 'firstName', 'Bernhard');
        $validator->validatePropertyValue(self::ENTITY_CLASS, 'firstName', '');

        $this->assertCount(1, $validator->getViolations());

        $entity = new Entity();
        $validator = $this->validator->startContext();
        $validator->validatePropertyValue($entity, 'firstName', 'Bernhard');
        $validator->validatePropertyValue($entity, 'firstName', '');
        $validator->validatePropertyValue($entity, 'firstName', null);

        $this->assertCount(2, $validator->getViolations());
    }

    public function testValidatePropertyValueDoesNotSkipTheValidationOfTheProperty()
    {
        $entity = new Entity();
        $entity->firstName = '';

        $this->metadata->addPropertyConstraint('firstName', new NotBlank());
        $this->metadata->addConstraint(new Callback(static function ($object, ExecutionContextInterface $context) {
            $context->getValidator()->inContext($context)->validatePropertyValue($object, 'firstName', 'Bernhard');
        }));

        $violations = $this->validate($entity);

        /* @var ConstraintViolationInterface[] $violations */
        $this->assertCount(1, $violations);
        $this->assertSame('firstName', $violations[0]->getPropertyPath());
        $this->assertSame('', $violations[0]->getInvalidValue());
    }

    public function testValidatePropertyValueValidatesConstraintInMultipleGroupsOnce()
    {
        $this->metadata->addPropertyConstraint('firstName', new NotBlank(groups: ['Group 1', 'Group 2']));

        $this->assertCount(1, $this->validatePropertyValue(self::ENTITY_CLASS, 'firstName', '', ['Group 1', 'Group 2']));
        $this->assertCount(1, $this->validatePropertyValue(new Entity(), 'firstName', '', ['Group 1', 'Group 2']));
        $this->assertCount(1, $this->validatePropertyValue(new Entity(), 'firstName', '', new GroupSequence([['Group 1', 'Group 2']])));
    }

    public function testValidateObjectOnlyOncePerGroup()
    {
        $entity = new Entity();
        $entity->reference = new Reference();
        $entity->reference2 = $entity->reference;

        $callback = static function ($value, ExecutionContextInterface $context) {
            $context->addViolation('Message');
        };

        $this->metadata->addPropertyConstraint('reference', new Valid());
        $this->metadata->addPropertyConstraint('reference2', new Valid());
        $this->referenceMetadata->addConstraint(new Callback($callback));

        /** @var ConstraintViolationInterface[] $violations */
        $violations = $this->validate($entity);

        $this->assertCount(1, $violations);
    }

    public function testValidateDifferentObjectsSeparately()
    {
        $entity = new Entity();
        $entity->reference = new Reference();
        $entity->reference2 = new Reference();

        $callback = static function ($value, ExecutionContextInterface $context) {
            $context->addViolation('Message');
        };

        $this->metadata->addPropertyConstraint('reference', new Valid());
        $this->metadata->addPropertyConstraint('reference2', new Valid());
        $this->referenceMetadata->addConstraint(new Callback($callback));

        /** @var ConstraintViolationInterface[] $violations */
        $violations = $this->validate($entity);

        $this->assertCount(2, $violations);
    }

    public function testValidateSingleGroup()
    {
        $entity = new Entity();

        $callback = static function ($value, ExecutionContextInterface $context) {
            $context->addViolation('Message');
        };

        $this->metadata->addConstraint(new Callback(
            callback: $callback,
            groups: ['Group 1'],
        ));
        $this->metadata->addConstraint(new Callback(
            callback: $callback,
            groups: ['Group 2'],
        ));

        /** @var ConstraintViolationInterface[] $violations */
        $violations = $this->validate($entity, null, 'Group 2');

        $this->assertCount(1, $violations);
    }

    public function testValidateMultipleGroups()
    {
        $entity = new Entity();

        $callback = static function ($value, ExecutionContextInterface $context) {
            $context->addViolation('Message');
        };

        $this->metadata->addConstraint(new Callback(
            callback: $callback,
            groups: ['Group 1'],
        ));
        $this->metadata->addConstraint(new Callback(
            callback: $callback,
            groups: ['Group 2'],
        ));

        /** @var ConstraintViolationInterface[] $violations */
        $violations = $this->validate($entity, null, ['Group 1', 'Group 2']);

        $this->assertCount(2, $violations);
    }

    #[DataProvider('provideStarGroups')]
    public function testValidateAllGroups(string|array $groups)
    {
        $this->metadata->addConstraint(new Callback(static fn ($value, ExecutionContextInterface $context) => $context->addViolation($context->getGroup())));
        $this->metadata->addPropertyConstraint('firstName', new NotNull(groups: ['create', 'edit']));
        $this->metadata->addGetterConstraint('lastName', new NotBlank(groups: ['other']));

        $violations = $this->validate(new Entity(), null, $groups);

        $this->assertCount(3, $violations);
        $this->assertSame('*', $violations[0]->getMessage());
        $this->assertSame('firstName', $violations[1]->getPropertyPath());
        $this->assertSame('lastName', $violations[2]->getPropertyPath());
    }

    public static function provideStarGroups(): iterable
    {
        yield 'string' => ['*'];
        yield 'array' => [['*']];
        yield 'with other groups' => [['Default', '*', 'create']];
    }

    public function testValidateAllGroupsOnPropertyAndPropertyValue()
    {
        $this->metadata->addPropertyConstraint('firstName', new NotNull());
        $this->metadata->addPropertyConstraint('firstName', new NotBlank(groups: ['create']));

        $this->assertCount(2, $this->validateProperty(new Entity(), 'firstName', ['*']));
        $this->assertCount(2, $this->validatePropertyValue(Entity::class, 'firstName', null, '*'));
    }

    public function testValidateAllGroupsOnExplicitConstraintsOnlyOnce()
    {
        $constraints = [new NotBlank(groups: ['create', 'edit']), new NotNull()];

        $this->assertCount(2, $this->validate(null, $constraints, ['create', '*', '*']));
    }

    public function testValidateAllGroupsSkipsConstraintsThatBelongToNoGroup()
    {
        $entity = new Entity();
        $entity->reference = new Reference();
        $this->metadata->addPropertyConstraint('firstName', new NotNull(groups: []));
        $this->metadata->addPropertyConstraint('reference', new Valid(groups: [], restrictGroups: false));
        $this->referenceMetadata->addPropertyConstraint('value', new NotNull());

        $this->assertCount(0, $this->validate($entity, null, '*'));
    }

    public function testValidateAllGroupsSkipsTheDefaultGroupSequence()
    {
        $this->metadata->setGroupSequence(['Entity', 'second']);
        $this->metadata->addPropertyConstraint('firstName', new NotNull());
        $this->metadata->addPropertyConstraint('firstName', new NotBlank(groups: ['second']));
        $this->metadata->addPropertyConstraint('lastName', new NotNull(groups: ['other']));

        $this->assertCount(1, $this->validate(new Entity()));
        $this->assertCount(3, $this->validate(new Entity(), null, ['*']));
    }

    public function testValidateAllGroupsCascadesToGroupsOnlyDefinedOnTheChild()
    {
        $entity = new Entity();
        $entity->reference = [new Reference()];
        $this->metadata->addPropertyConstraint('reference', new Valid());
        $this->referenceMetadata->addPropertyConstraint('value', new NotNull(groups: ['child']));

        $violations = $this->validate($entity, null, ['*']);

        $this->assertCount(1, $violations);
        $this->assertSame('reference[0].value', $violations[0]->getPropertyPath());
    }

    #[DataProvider('provideCascadeRestrictions')]
    public function testValidateAllGroupsRespectsCascadeRestrictions(bool $restrictGroups, int $expected)
    {
        $entity = new Entity();
        $entity->reference = new Reference();
        $this->metadata->addPropertyConstraint('reference', new Valid(groups: ['trigger'], restrictGroups: $restrictGroups));
        $this->referenceMetadata->addPropertyConstraint('value', new NotNull(groups: ['trigger']));
        $this->referenceMetadata->addPropertyConstraint('value', new NotBlank(groups: ['other']));

        $this->assertCount($expected, $this->validate($entity, null, '*'));
    }

    public static function provideCascadeRestrictions(): iterable
    {
        yield 'restricted' => [true, 1];
        yield 'unrestricted' => [false, 2];
    }

    public function testValidateAllGroupsChecksRestrictedAlternativesTogether()
    {
        $entity = new Entity();
        $entity->reference = new Reference();
        $this->metadata->addPropertyConstraint('reference', new Valid(groups: ['first', 'second']));
        $this->referenceMetadata->addPropertyConstraint('value', new AtLeastOneOf([
            new IsTrue(groups: ['first']),
            new IsFalse(groups: ['second']),
            new NotNull(groups: ['other']),
        ]));

        $entity->reference->value = false;
        $this->assertCount(0, $this->validate($entity, null, '*'));

        $entity->reference->value = 'invalid';
        $this->assertCount(1, $this->validate($entity, null, '*'));
    }

    public function testValidateAllGroupsChecksRestrictedCollectionOnce()
    {
        $entity = new Entity();
        $entity->reference = new Reference();
        $entity->reference->value = [''];
        $this->metadata->addPropertyConstraint('reference', new Valid(groups: ['first', 'second']));
        $this->referenceMetadata->addPropertyConstraint('value', new All([
            new NotBlank(groups: ['first', 'second']),
            new NotBlank(groups: ['other']),
        ]));

        $violations = $this->validate($entity, null, '*');

        $this->assertCount(1, $violations);
        $this->assertSame('reference.value[0]', $violations[0]->getPropertyPath());
    }

    public function testValidateAllGroupsSkipsRestrictedChildGroupSequence()
    {
        $entity = new Entity();
        $entity->reference = new Reference();
        $this->metadata->addPropertyConstraint('reference', new Valid(groups: ['Default']));
        $this->referenceMetadata->setGroupSequence(['Reference', 'other']);
        $this->referenceMetadata->addPropertyConstraint('value', new NotNull(groups: ['other']));

        $this->assertCount(1, $this->validate($entity));
        $this->assertCount(0, $this->validate($entity, null, '*'));
    }

    public function testValidateAllGroupsIntersectsNestedRestrictions()
    {
        $entity = new Entity();
        $entity->reference = new Reference();
        $entity->reference->value = new Entity();
        $this->metadata->addPropertyConstraint('reference', new Valid(groups: ['first', 'second']));
        $this->referenceMetadata->addPropertyConstraint('value', new Valid(groups: ['second', 'third']));
        $this->metadata->addPropertyConstraint('firstName', new NotNull(groups: ['second']));
        $this->metadata->addPropertyConstraint('lastName', new NotBlank(groups: ['third']));

        $violations = $this->validateProperty($entity, 'reference', '*');

        $this->assertCount(1, $violations);
        $this->assertSame('reference.value.firstName', $violations[0]->getPropertyPath());
    }

    public function testValidateAllGroupsChecksCascadeTriggerWithinRestriction()
    {
        $entity = new Entity();
        $entity->reference = new Reference();
        $entity->reference->value = new Entity();
        $this->metadata->addPropertyConstraint('reference', new Valid(groups: ['first']));
        $this->referenceMetadata->addPropertyConstraint('value', new Valid(groups: ['other'], restrictGroups: false));
        $this->metadata->addPropertyConstraint('firstName', new NotNull(groups: ['first']));

        $this->assertCount(0, $this->validateProperty($entity, 'reference', '*'));
    }

    public function testValidateAllGroupsAppliesRestrictionsPerReference()
    {
        $entity = new Entity();
        $entity->reference = $entity->reference2 = new Reference();
        $this->metadata->addPropertyConstraint('reference', new Valid(groups: ['first']));
        $this->metadata->addPropertyConstraint('reference2', new Valid(groups: ['second']));
        $this->referenceMetadata->addPropertyConstraint('value', new NotNull(groups: ['first']));
        $this->referenceMetadata->addPropertyConstraint('value', new NotBlank(groups: ['second']));

        $violations = $this->validate($entity, null, '*');

        $this->assertCount(2, $violations);
        $this->assertSame('reference.value', $violations[0]->getPropertyPath());
        $this->assertSame('reference2.value', $violations[1]->getPropertyPath());
    }

    public function testValidateAllGroupsChecksNestedAlternatives()
    {
        $constraint = new AtLeastOneOf([
            new IsTrue(groups: ['first']),
            new IsFalse(groups: ['second']),
            new NotNull(groups: []),
        ]);

        $this->assertCount(0, $this->validate(false, $constraint, '*'));
        $this->assertCount(1, $this->validate('invalid', $constraint, '*'));
    }

    #[DataProvider('getInvalidGroups')]
    public function testValidateInvalidGroup($invalidGroup, string $type)
    {
        $entity = new Entity();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(\sprintf('The validation groups must be an array of strings or "Symfony\Component\Validator\Constraints\GroupSequence" instances, but the array contains "%s".', $type));

        $this->validate($entity, null, ['Group 1', $invalidGroup]);
    }

    public static function getInvalidGroups()
    {
        yield 'null' => [null, 'null'];
        yield 'int' => [123, 'int'];
        yield 'object' => [new \stdClass(), 'stdClass'];
    }

    public function testValidateWithStringableGroup()
    {
        $entity = new Entity();

        $this->metadata->addConstraint(new Callback(
            callback: static function ($value, ExecutionContextInterface $context) {
                $context->addViolation('Message');
            },
            groups: ['Group 1'],
        ));

        $stringableGroup = new class implements \Stringable {
            public function __toString(): string
            {
                return 'Group 1';
            }
        };

        $violations = $this->validate($entity, null, [$stringableGroup]);

        $this->assertCount(1, $violations);
    }

    public function testReplaceDefaultGroupByGroupSequenceObject()
    {
        $entity = new Entity();

        $callback1 = static function ($value, ExecutionContextInterface $context) {
            $context->addViolation('Violation in Group 2');
        };
        $callback2 = static function ($value, ExecutionContextInterface $context) {
            $context->addViolation('Violation in Group 3');
        };

        $this->metadata->addConstraint(new Callback(
            callback: static function () {},
            groups: ['Group 1'],
        ));
        $this->metadata->addConstraint(new Callback(
            callback: $callback1,
            groups: ['Group 2'],
        ));
        $this->metadata->addConstraint(new Callback(
            callback: $callback2,
            groups: ['Group 3'],
        ));

        $sequence = new GroupSequence(['Group 1', 'Group 2', 'Group 3', 'Entity']);
        $this->metadata->setGroupSequence($sequence);

        /** @var ConstraintViolationInterface[] $violations */
        $violations = $this->validate($entity, null, 'Default');

        $this->assertCount(1, $violations);
        $this->assertSame('Violation in Group 2', $violations[0]->getMessage());
    }

    public function testReplaceDefaultGroupByGroupSequenceArray()
    {
        $entity = new Entity();

        $callback1 = static function ($value, ExecutionContextInterface $context) {
            $context->addViolation('Violation in Group 2');
        };
        $callback2 = static function ($value, ExecutionContextInterface $context) {
            $context->addViolation('Violation in Group 3');
        };

        $this->metadata->addConstraint(new Callback(
            callback: static function () {},
            groups: ['Group 1'],
        ));
        $this->metadata->addConstraint(new Callback(
            callback: $callback1,
            groups: ['Group 2'],
        ));
        $this->metadata->addConstraint(new Callback(
            callback: $callback2,
            groups: ['Group 3'],
        ));

        $sequence = ['Group 1', 'Group 2', 'Group 3', 'Entity'];
        $this->metadata->setGroupSequence($sequence);

        /** @var ConstraintViolationInterface[] $violations */
        $violations = $this->validate($entity, null, 'Default');

        $this->assertCount(1, $violations);
        $this->assertSame('Violation in Group 2', $violations[0]->getMessage());
    }

    public function testValidGroupsOnlyTriggerTheCascadeWhenNotRestricting()
    {
        $entity = new Entity();
        $entity->reference = new Reference();

        $this->metadata->addPropertyConstraint('reference', new Valid(groups: ['trigger'], restrictGroups: false));
        $this->referenceMetadata->addConstraint(new Callback(
            callback: static fn ($value, ExecutionContextInterface $context) => $context->addViolation('Violation in Default group'),
            groups: ['Default'],
        ));
        $this->referenceMetadata->addConstraint(new Callback(
            callback: static fn ($value, ExecutionContextInterface $context) => $context->addViolation('Violation in other group'),
            groups: ['other'],
        ));

        $violations = $this->validate($entity, null, ['Default', 'trigger', 'other']);

        $this->assertCount(2, $violations);
        $this->assertSame('Violation in Default group', $violations[0]->getMessage());
        $this->assertSame('Violation in other group', $violations[1]->getMessage());
    }

    public function testValidGroupsNotRestrictingStillHonorTraverse()
    {
        $entity = new Entity();
        $entity->reference = new \ArrayIterator(['key' => new Reference()]);

        $this->metadataFactory->addMetadata(new ClassMetadata('ArrayIterator'));
        $this->metadata->addPropertyConstraint('reference', new Valid(groups: ['trigger'], restrictGroups: false, traverse: false));
        $this->referenceMetadata->addConstraint(new Callback(
            callback: static fn ($value, ExecutionContextInterface $context) => $context->addViolation('Violation in Default group'),
            groups: ['Default'],
        ));

        $violations = $this->validate($entity, null, ['Default', 'trigger']);

        $this->assertCount(0, $violations);
    }

    public function testValidGroupsStillRestrictTheReferenceByDefault()
    {
        $entity = new Entity();
        $entity->reference = new Reference();

        $this->metadata->addPropertyConstraint('reference', new Valid(groups: ['trigger']));
        $this->referenceMetadata->addConstraint(new Callback(
            callback: static fn ($value, ExecutionContextInterface $context) => $context->addViolation('Violation in Default group'),
            groups: ['Default'],
        ));

        $violations = $this->validate($entity, null, ['Default', 'trigger']);

        $this->assertCount(0, $violations);
    }

    public function testValidGroupsNotBeingValidatedDoNotTriggerTheCascade()
    {
        $entity = new Entity();
        $entity->reference = new Reference();

        $this->metadata->addPropertyConstraint('reference', new Valid(groups: ['trigger'], restrictGroups: false));
        $this->referenceMetadata->addConstraint(new Callback(
            callback: static fn ($value, ExecutionContextInterface $context) => $context->addViolation('Violation in Default group'),
            groups: ['Default'],
        ));

        $violations = $this->validate($entity, null, ['Default']);

        $this->assertCount(0, $violations);
    }

    public function testGroupSequenceProviderReturningAnArrayCanCascadeTheCurrentGroup()
    {
        $validator = Validation::createValidatorBuilder()->enableAttributeMapping()->getValidator();

        $entity = new GroupSequenceProviderCascadeEntity();
        $entity->child = new GroupSequenceProviderCascadeChild();
        $entity->child->a = 'too long';

        $violations = $validator->validate($entity);

        $this->assertCount(1, $violations);
        $this->assertSame('child.a', $violations[0]->getPropertyPath());
    }

    public function testGroupSequenceProviderInheritedFromParentClassCanCascadeTheCurrentGroup()
    {
        $validator = Validation::createValidatorBuilder()->enableAttributeMapping()->getValidator();

        $entity = new GroupSequenceProviderCascadeChildEntity();
        $entity->child = new GroupSequenceProviderCascadeChild();
        $entity->child->a = 'too long';

        $violations = $validator->validate($entity);

        $this->assertCount(1, $violations);
        $this->assertSame('child.a', $violations[0]->getPropertyPath());
    }

    public function testPropagateDefaultGroupToReferenceWhenReplacingDefaultGroup()
    {
        $entity = new Entity();
        $entity->reference = new Reference();

        $callback1 = static function ($value, ExecutionContextInterface $context) {
            $context->addViolation('Violation in Default group');
        };
        $callback2 = static function ($value, ExecutionContextInterface $context) {
            $context->addViolation('Violation in group sequence');
        };

        $this->metadata->addPropertyConstraint('reference', new Valid());
        $this->referenceMetadata->addConstraint(new Callback(
            callback: $callback1,
            groups: ['Default'],
        ));
        $this->referenceMetadata->addConstraint(new Callback(
            callback: $callback2,
            groups: ['Group 1'],
        ));

        $sequence = new GroupSequence(['Group 1', 'Entity']);
        $this->metadata->setGroupSequence($sequence);

        /** @var ConstraintViolationInterface[] $violations */
        $violations = $this->validate($entity, null, 'Default');

        $this->assertCount(1, $violations);
        $this->assertSame('Violation in Default group', $violations[0]->getMessage());
    }

    public function testPropagateCurrentGroupToReferenceWhenReplacingDefaultGroupAndCascadingCurrentGroup()
    {
        $entity = new Entity();
        $entity->reference = new Reference();

        $callback1 = static function ($value, ExecutionContextInterface $context) {
            $context->addViolation('Violation in Default group');
        };
        $callback2 = static function ($value, ExecutionContextInterface $context) {
            $context->addViolation('Violation in group sequence');
        };

        $this->metadata->addPropertyConstraint('reference', new Valid());
        $this->referenceMetadata->addConstraint(new Callback(
            callback: $callback1,
            groups: ['Default'],
        ));
        $this->referenceMetadata->addConstraint(new Callback(
            callback: $callback2,
            groups: ['Group 1'],
        ));

        $sequence = new GroupSequence(['Group 1', 'Entity'], cascadeCurrentGroup: true);
        $this->metadata->setGroupSequence($sequence);

        $violations = $this->validate($entity, null, 'Default');

        // With "cascadeCurrentGroup" enabled, the "Group 1" constraint of the
        // referenced object is validated alongside its "Default" constraints.
        /* @var ConstraintViolationInterface[] $violations */
        $this->assertCount(2, $violations);
        $this->assertSame('Violation in Default group', $violations[0]->getMessage());
        $this->assertSame('Violation in group sequence', $violations[1]->getMessage());
    }

    public function testDoNotPropagateCurrentGroupToReferenceWhenNotCascadingCurrentGroup()
    {
        $entity = new Entity();
        $entity->reference = new Reference();

        $callback1 = static function ($value, ExecutionContextInterface $context) {
            $context->addViolation('Violation in Default group');
        };
        $callback2 = static function ($value, ExecutionContextInterface $context) {
            $context->addViolation('Violation in group sequence');
        };

        $this->metadata->addPropertyConstraint('reference', new Valid());
        $this->referenceMetadata->addConstraint(new Callback(
            callback: $callback1,
            groups: ['Default'],
        ));
        $this->referenceMetadata->addConstraint(new Callback(
            callback: $callback2,
            groups: ['Group 1'],
        ));

        $this->metadata->setGroupSequence(new GroupSequence(['Group 1', 'Entity']));

        $violations = $this->validate($entity, null, 'Default');

        // Without "cascadeCurrentGroup", the referenced object is only validated
        // in the "Default" group, as before
        /* @var ConstraintViolationInterface[] $violations */
        $this->assertCount(1, $violations);
        $this->assertSame('Violation in Default group', $violations[0]->getMessage());
    }

    #[DataProvider('provideGroupsWithStepOfReplacedDefaultGroup')]
    public function testPropagateGroupToReferenceWhenGroupIsAlsoStepOfReplacedDefaultGroup(array $groups)
    {
        $entity = new Entity();
        $entity->reference = new Reference();

        $entityCallbackCalls = 0;
        $entityCallback = static function () use (&$entityCallbackCalls) {
            ++$entityCallbackCalls;
        };
        $referenceCallback = static function ($value, ExecutionContextInterface $context) {
            $context->addViolation('Violation in Group 1');
        };

        $this->metadata->addPropertyConstraint('reference', new Valid());
        $this->metadata->addConstraint(new Callback(
            callback: $entityCallback,
            groups: ['Group 1'],
        ));
        $this->referenceMetadata->addConstraint(new Callback(
            callback: $referenceCallback,
            groups: ['Group 1'],
        ));

        $sequence = new GroupSequence(['Entity', 'Group 1']);
        $this->metadata->setGroupSequence($sequence);

        $violations = $this->validate($entity, null, $groups);

        /* @var ConstraintViolationInterface[] $violations */
        $this->assertCount(1, $violations);
        $this->assertSame('Violation in Group 1', $violations[0]->getMessage());
        $this->assertSame('reference', $violations[0]->getPropertyPath());
        $this->assertSame(1, $entityCallbackCalls);
    }

    #[DataProvider('provideGroupsWithStepOfReplacedDefaultGroup')]
    public function testPropagateGroupToNestedReferenceWhenGroupIsAlsoStepOfReplacedDefaultGroup(array $groups)
    {
        $entity = new Entity();
        $entity->reference = new Reference();
        $entity->reference->value = new CascadedChild();

        $callback = static function ($value, ExecutionContextInterface $context) {
            $context->addViolation('Violation in Group 1');
        };

        $childMetadata = new ClassMetadata(CascadedChild::class);
        $childMetadata->addConstraint(new Callback(
            callback: $callback,
            groups: ['Group 1'],
        ));
        $this->metadataFactory->addMetadata($childMetadata);

        $this->metadata->addPropertyConstraint('reference', new Valid());
        $this->metadata->setGroupSequence(new GroupSequence(['Entity']));
        $this->referenceMetadata->addPropertyConstraint('value', new Valid());
        $this->referenceMetadata->setGroupSequence(new GroupSequence(['Reference', 'Group 1']));

        $violations = $this->validate($entity, null, $groups);

        /* @var ConstraintViolationInterface[] $violations */
        $this->assertCount(1, $violations);
        $this->assertSame('Violation in Group 1', $violations[0]->getMessage());
        $this->assertSame('reference.value', $violations[0]->getPropertyPath());
    }

    public static function provideGroupsWithStepOfReplacedDefaultGroup(): array
    {
        return [
            [['Group 1']],
            [['Group 1', 'Default']],
            [['Default', 'Group 1']],
        ];
    }

    public function testValidateCustomGroupWhenDefaultGroupWasReplaced()
    {
        $entity = new Entity();

        $callback1 = static function ($value, ExecutionContextInterface $context) {
            $context->addViolation('Violation in other group');
        };
        $callback2 = static function ($value, ExecutionContextInterface $context) {
            $context->addViolation('Violation in group sequence');
        };

        $this->metadata->addConstraint(new Callback(
            callback: $callback1,
            groups: ['Other Group'],
        ));
        $this->metadata->addConstraint(new Callback(
            callback: $callback2,
            groups: ['Group 1'],
        ));

        $sequence = new GroupSequence(['Group 1', 'Entity']);
        $this->metadata->setGroupSequence($sequence);

        /** @var ConstraintViolationInterface[] $violations */
        $violations = $this->validate($entity, null, 'Other Group');

        $this->assertCount(1, $violations);
        $this->assertSame('Violation in other group', $violations[0]->getMessage());
    }

    public function testValidateGroupAfterReplacedDefaultGroupInContextOfObject()
    {
        $entity = new Entity();
        $entity->reference = new Reference();

        $callback = function ($value, ExecutionContextInterface $context) use ($entity) {
            $this->assertSame($entity, $value);
            $this->assertSame($entity, $context->getObject());
            $this->assertSame($this->metadata, $context->getMetadata());
            $this->assertSame('', $context->getPropertyPath());

            $context->buildViolation('Violation in Group 2')
                ->atPath('firstName')
                ->addViolation();
        };

        $this->metadata->addPropertyConstraint('reference', new Valid());
        $this->metadata->addConstraint(new Callback(
            callback: $callback,
            groups: ['Group 2'],
        ));

        $sequence = new GroupSequence(['Group 1', 'Entity']);
        $this->metadata->setGroupSequence($sequence);

        $violations = $this->validate($entity, null, ['Default', 'Group 2']);

        /* @var ConstraintViolationInterface[] $violations */
        $this->assertCount(1, $violations);
        $this->assertSame('Violation in Group 2', $violations[0]->getMessage());
        $this->assertSame('firstName', $violations[0]->getPropertyPath());
    }

    public function testValidateGroupAfterGroupSequenceInContextOfValue()
    {
        $entity = new Entity();
        $entity->reference = new Reference();

        $callback = function ($value, ExecutionContextInterface $context) use ($entity) {
            $this->assertSame($entity, $value);
            $this->assertSame($entity, $context->getValue());
            $this->assertNull($context->getObject());
            $this->assertSame('', $context->getPropertyPath());

            $context->addViolation('Violation in Group 2');
        };

        $this->metadata->addPropertyConstraint('reference', new Valid());

        $constraints = [new Valid(), new Callback(
            callback: $callback,
            groups: ['Group 2'],
        )];

        $violations = $this->validate($entity, $constraints, [new GroupSequence(['Default']), 'Group 2']);

        /* @var ConstraintViolationInterface[] $violations */
        $this->assertCount(1, $violations);
        $this->assertSame('Violation in Group 2', $violations[0]->getMessage());
        $this->assertSame('', $violations[0]->getPropertyPath());
    }

    #[DataProvider('getTestReplaceDefaultGroup')]
    public function testReplaceDefaultGroup($sequence, array $assertViolations)
    {
        $entity = new GroupSequenceProviderEntity($sequence);

        $callback1 = static function ($value, ExecutionContextInterface $context) {
            $context->addViolation('Violation in Group 2');
        };
        $callback2 = static function ($value, ExecutionContextInterface $context) {
            $context->addViolation('Violation in Group 3');
        };

        $metadata = new ClassMetadata($entity::class);
        $metadata->addConstraint(new Callback(
            callback: static function () {},
            groups: ['Group 1'],
        ));
        $metadata->addConstraint(new Callback(
            callback: $callback1,
            groups: ['Group 2'],
        ));
        $metadata->addConstraint(new Callback(
            callback: $callback2,
            groups: ['Group 3'],
        ));
        $metadata->setGroupSequenceProvider(true);

        $this->metadataFactory->addMetadata($metadata);

        /** @var ConstraintViolationInterface[] $violations */
        $violations = $this->validate($entity, null, 'Default');

        $this->assertCount(\count($assertViolations), $violations);
        foreach ($assertViolations as $key => $message) {
            $this->assertSame($message, $violations[$key]->getMessage());
        }
    }

    public function testGroupProvider()
    {
        $dto = new GroupProviderDto();

        $metadata = new ClassMetadata($dto::class);
        $metadata->addPropertyConstraint('firstName', new NotBlank(groups: ['foo']));
        $metadata->addPropertyConstraint('lastName', new NotBlank(groups: ['foo']));
        $metadata->setGroupProvider(DummyGroupProvider::class);
        $metadata->setGroupSequenceProvider(true);
        $this->metadataFactory->addMetadata($metadata);

        $violations = $this->validate($dto, null, 'Default');

        $this->assertCount(2, $violations);
    }

    public function testGroupProviderOfTheClassTakesPrecedenceOverTheOneOfItsParent()
    {
        $factories = [
            DummyGroupProvider::class => static fn () => new DummyGroupProvider(),
            DummyChildGroupProvider::class => static fn () => new DummyChildGroupProvider(),
        ];
        $validator = Validation::createValidatorBuilder()
            ->enableAttributeMapping()
            ->setGroupProviderLocator(new class($factories) implements ContainerInterface {
                use ServiceLocatorTrait;
            })
            ->getValidator();

        $violations = $validator->validate(new GroupProviderChildDto());

        $this->assertCount(1, $violations);
        $this->assertSame('nickname', $violations[0]->getPropertyPath());
    }

    public static function getConstraintMethods()
    {
        return [
            ['addPropertyConstraint'],
            ['addGetterConstraint'],
        ];
    }

    public static function getTestReplaceDefaultGroup()
    {
        return [
            [
                'sequence' => new GroupSequence(['Group 1', 'Group 2', 'Group 3', 'Entity']),
                'assertViolations' => [
                    'Violation in Group 2',
                ],
            ],
            [
                'sequence' => ['Group 1', 'Group 2', 'Group 3', 'Entity'],
                'assertViolations' => [
                    'Violation in Group 2',
                ],
            ],
            [
                'sequence' => new GroupSequence(['Group 1', ['Group 2', 'Group 3'], 'Entity']),
                'assertViolations' => [
                    'Violation in Group 2',
                    'Violation in Group 3',
                ],
            ],
            [
                'sequence' => ['Group 1', ['Group 2', 'Group 3'], 'Entity'],
                'assertViolations' => [
                    'Violation in Group 2',
                    'Violation in Group 3',
                ],
            ],
        ];
    }

    public function testValidateConstraintWithoutGroup()
    {
        $violations = $this->validator->validate(null, new NotNull());

        $this->assertCount(1, $violations);
    }

    public function testValidateWithEmptyArrayAsConstraint()
    {
        $violations = $this->validator->validate('value', []);
        $this->assertCount(0, $violations);
    }

    public function testGroupSequenceAbortsAfterFailedGroup()
    {
        $entity = new Entity();

        $callback1 = static function ($value, ExecutionContextInterface $context) {
            $context->addViolation('Message 1');
        };
        $callback2 = static function ($value, ExecutionContextInterface $context) {
            $context->addViolation('Message 2');
        };

        $this->metadata->addConstraint(new Callback(
            callback: static function () {},
            groups: ['Group 1'],
        ));
        $this->metadata->addConstraint(new Callback(
            callback: $callback1,
            groups: ['Group 2'],
        ));
        $this->metadata->addConstraint(new Callback(
            callback: $callback2,
            groups: ['Group 3'],
        ));

        $sequence = new GroupSequence(['Group 1', 'Group 2', 'Group 3']);

        /** @var ConstraintViolationInterface[] $violations */
        $violations = $this->validator->validate($entity, new Valid(), $sequence);

        $this->assertCount(1, $violations);
        $this->assertSame('Message 1', $violations[0]->getMessage());
    }

    public function testGroupSequenceIncludesReferences()
    {
        $entity = new Entity();
        $entity->reference = new Reference();

        $callback1 = static function ($value, ExecutionContextInterface $context) {
            $context->addViolation('Reference violation 1');
        };
        $callback2 = static function ($value, ExecutionContextInterface $context) {
            $context->addViolation('Reference violation 2');
        };

        $this->metadata->addPropertyConstraint('reference', new Valid());
        $this->referenceMetadata->addConstraint(new Callback(
            callback: $callback1,
            groups: ['Group 1'],
        ));
        $this->referenceMetadata->addConstraint(new Callback(
            callback: $callback2,
            groups: ['Group 2'],
        ));

        $sequence = new GroupSequence(['Group 1', 'Entity']);

        /** @var ConstraintViolationInterface[] $violations */
        $violations = $this->validator->validate($entity, new Valid(), $sequence);

        $this->assertCount(1, $violations);
        $this->assertSame('Reference violation 1', $violations[0]->getMessage());
    }

    public function testValidateInSeparateContext()
    {
        $entity = new Entity();
        $entity->reference = new Reference();

        $callback1 = function ($value, ExecutionContextInterface $context) use ($entity) {
            /** @var ConstraintViolationInterface[] $violations */
            $violations = $context
                ->getValidator()
                // Since the validator is not context aware, the group must
                // be passed explicitly
                ->validate($value->reference, new Valid(), 'Group')
            ;

            $this->assertCount(1, $violations);
            $this->assertSame('Message value', $violations[0]->getMessage());
            $this->assertSame('Message %param%', $violations[0]->getMessageTemplate());
            $this->assertSame(['%param%' => 'value'], $violations[0]->getParameters());
            $this->assertSame('', $violations[0]->getPropertyPath());

            // The root is different as we're in a new context
            $this->assertSame($entity->reference, $violations[0]->getRoot());
            $this->assertSame($entity->reference, $violations[0]->getInvalidValue());
            $this->assertNull($violations[0]->getPlural());
            $this->assertNull($violations[0]->getCode());

            // Verify that this method is called
            $context->addViolation('Separate violation');
        };

        $callback2 = function ($value, ExecutionContextInterface $context) use ($entity) {
            $this->assertSame($this::REFERENCE_CLASS, $context->getClassName());
            $this->assertNull($context->getPropertyName());
            $this->assertSame('', $context->getPropertyPath());
            $this->assertSame('Group', $context->getGroup());
            $this->assertSame($this->referenceMetadata, $context->getMetadata());
            $this->assertSame($entity->reference, $context->getRoot());
            $this->assertSame($entity->reference, $context->getValue());
            $this->assertSame($entity->reference, $value);

            $context->addViolation('Message %param%', ['%param%' => 'value']);
        };

        $this->metadata->addConstraint(new Callback(
            callback: $callback1,
            groups: ['Group'],
        ));
        $this->referenceMetadata->addConstraint(new Callback(
            callback: $callback2,
            groups: ['Group'],
        ));

        /** @var ConstraintViolationInterface[] $violations */
        $violations = $this->validator->validate($entity, new Valid(), 'Group');

        $this->assertCount(1, $violations);
        $this->assertSame('Separate violation', $violations[0]->getMessage());
    }

    public function testValidateInContext()
    {
        $entity = new Entity();
        $entity->reference = new Reference();

        $callback1 = function ($value, ExecutionContextInterface $context) {
            $previousValue = $context->getValue();
            $previousObject = $context->getObject();
            $previousMetadata = $context->getMetadata();
            $previousPath = $context->getPropertyPath();
            $previousGroup = $context->getGroup();

            $context
                ->getValidator()
                ->inContext($context)
                ->atPath('subpath')
                ->validate($value->reference)
            ;

            // context changes shouldn't leak out of the validate() call
            $this->assertSame($previousValue, $context->getValue());
            $this->assertSame($previousObject, $context->getObject());
            $this->assertSame($previousMetadata, $context->getMetadata());
            $this->assertSame($previousPath, $context->getPropertyPath());
            $this->assertSame($previousGroup, $context->getGroup());
        };

        $callback2 = function ($value, ExecutionContextInterface $context) use ($entity) {
            $this->assertSame($this::REFERENCE_CLASS, $context->getClassName());
            $this->assertNull($context->getPropertyName());
            $this->assertSame('subpath', $context->getPropertyPath());
            $this->assertSame('Group', $context->getGroup());
            $this->assertSame($this->referenceMetadata, $context->getMetadata());
            $this->assertSame($entity, $context->getRoot());
            $this->assertSame($entity->reference, $context->getValue());
            $this->assertSame($entity->reference, $value);

            $context->addViolation('Message %param%', ['%param%' => 'value']);
        };

        $this->metadata->addConstraint(new Callback(
            callback: $callback1,
            groups: ['Group'],
        ));
        $this->referenceMetadata->addConstraint(new Callback(
            callback: $callback2,
            groups: ['Group'],
        ));

        /** @var ConstraintViolationInterface[] $violations */
        $violations = $this->validator->validate($entity, new Valid(), 'Group');

        $this->assertCount(1, $violations);
        $this->assertSame('Message value', $violations[0]->getMessage());
        $this->assertSame('Message %param%', $violations[0]->getMessageTemplate());
        $this->assertSame(['%param%' => 'value'], $violations[0]->getParameters());
        $this->assertSame('subpath', $violations[0]->getPropertyPath());
        $this->assertSame($entity, $violations[0]->getRoot());
        $this->assertSame($entity->reference, $violations[0]->getInvalidValue());
        $this->assertNull($violations[0]->getPlural());
        $this->assertNull($violations[0]->getCode());
    }

    public function testValidateArrayInContext()
    {
        $entity = new Entity();
        $entity->reference = new Reference();

        $callback1 = function ($value, ExecutionContextInterface $context) {
            $previousValue = $context->getValue();
            $previousObject = $context->getObject();
            $previousMetadata = $context->getMetadata();
            $previousPath = $context->getPropertyPath();
            $previousGroup = $context->getGroup();

            $context
                ->getValidator()
                ->inContext($context)
                ->atPath('subpath')
                ->validate(['key' => $value->reference])
            ;

            // context changes shouldn't leak out of the validate() call
            $this->assertSame($previousValue, $context->getValue());
            $this->assertSame($previousObject, $context->getObject());
            $this->assertSame($previousMetadata, $context->getMetadata());
            $this->assertSame($previousPath, $context->getPropertyPath());
            $this->assertSame($previousGroup, $context->getGroup());
        };

        $callback2 = function ($value, ExecutionContextInterface $context) use ($entity) {
            $this->assertSame($this::REFERENCE_CLASS, $context->getClassName());
            $this->assertNull($context->getPropertyName());
            $this->assertSame('subpath[key]', $context->getPropertyPath());
            $this->assertSame('Group', $context->getGroup());
            $this->assertSame($this->referenceMetadata, $context->getMetadata());
            $this->assertSame($entity, $context->getRoot());
            $this->assertSame($entity->reference, $context->getValue());
            $this->assertSame($entity->reference, $value);

            $context->addViolation('Message %param%', ['%param%' => 'value']);
        };

        $this->metadata->addConstraint(new Callback(
            callback: $callback1,
            groups: ['Group'],
        ));
        $this->referenceMetadata->addConstraint(new Callback(
            callback: $callback2,
            groups: ['Group'],
        ));

        /** @var ConstraintViolationInterface[] $violations */
        $violations = $this->validator->validate($entity, new Valid(), 'Group');

        $this->assertCount(1, $violations);
        $this->assertSame('Message value', $violations[0]->getMessage());
        $this->assertSame('Message %param%', $violations[0]->getMessageTemplate());
        $this->assertSame(['%param%' => 'value'], $violations[0]->getParameters());
        $this->assertSame('subpath[key]', $violations[0]->getPropertyPath());
        $this->assertSame($entity, $violations[0]->getRoot());
        $this->assertSame($entity->reference, $violations[0]->getInvalidValue());
        $this->assertNull($violations[0]->getPlural());
        $this->assertNull($violations[0]->getCode());
    }

    public function testTraverseTraversableByDefault()
    {
        $entity = new Entity();
        $traversable = new \ArrayIterator(['key' => $entity]);

        $callback = function ($value, ExecutionContextInterface $context) use ($entity, $traversable) {
            $this->assertSame($this::ENTITY_CLASS, $context->getClassName());
            $this->assertNull($context->getPropertyName());
            $this->assertSame('[key]', $context->getPropertyPath());
            $this->assertSame('Group', $context->getGroup());
            $this->assertSame($this->metadata, $context->getMetadata());
            $this->assertSame($traversable, $context->getRoot());
            $this->assertSame($entity, $context->getValue());
            $this->assertSame($entity, $value);

            $context->addViolation('Message %param%', ['%param%' => 'value']);
        };

        $this->metadataFactory->addMetadata(new ClassMetadata('ArrayIterator'));
        $this->metadata->addConstraint(new Callback(
            callback: $callback,
            groups: ['Group'],
        ));

        /** @var ConstraintViolationInterface[] $violations */
        $violations = $this->validate($traversable, new Valid(), 'Group');

        $this->assertCount(1, $violations);
        $this->assertSame('Message value', $violations[0]->getMessage());
        $this->assertSame('Message %param%', $violations[0]->getMessageTemplate());
        $this->assertSame(['%param%' => 'value'], $violations[0]->getParameters());
        $this->assertSame('[key]', $violations[0]->getPropertyPath());
        $this->assertSame($traversable, $violations[0]->getRoot());
        $this->assertSame($entity, $violations[0]->getInvalidValue());
        $this->assertNull($violations[0]->getPlural());
        $this->assertNull($violations[0]->getCode());
    }

    public function testTraversalEnabledOnClass()
    {
        $entity = new Entity();
        $traversable = new \ArrayIterator(['key' => $entity]);

        $callback = static function ($value, ExecutionContextInterface $context) {
            $context->addViolation('Message');
        };

        $traversableMetadata = new ClassMetadata('ArrayIterator');
        $traversableMetadata->addConstraint(new Traverse(true));

        $this->metadataFactory->addMetadata($traversableMetadata);
        $this->metadata->addConstraint(new Callback(
            callback: $callback,
            groups: ['Group'],
        ));

        /** @var ConstraintViolationInterface[] $violations */
        $violations = $this->validate($traversable, new Valid(), 'Group');

        $this->assertCount(1, $violations);
    }

    public function testTraversalDisabledOnClass()
    {
        $entity = new Entity();
        $traversable = new \ArrayIterator(['key' => $entity]);

        $callback = function ($value, ExecutionContextInterface $context) {
            $this->fail('Should not be called');
        };

        $traversableMetadata = new ClassMetadata('ArrayIterator');
        $traversableMetadata->addConstraint(new Traverse(false));

        $this->metadataFactory->addMetadata($traversableMetadata);
        $this->metadata->addConstraint(new Callback(
            callback: $callback,
            groups: ['Group'],
        ));

        /** @var ConstraintViolationInterface[] $violations */
        $violations = $this->validate($traversable, new Valid(), 'Group');

        $this->assertCount(0, $violations);
    }

    public function testExpectTraversableIfTraversalEnabledOnClass()
    {
        $this->metadata->addConstraint(new Traverse(true));

        $this->expectException(ConstraintDefinitionException::class);

        $this->validator->validate(new Entity());
    }

    public function testReferenceTraversalDisabledOnClass()
    {
        $entity = new Entity();
        $entity->reference = new \ArrayIterator(['key' => new Reference()]);

        $callback = function ($value, ExecutionContextInterface $context) {
            $this->fail('Should not be called');
        };

        $traversableMetadata = new ClassMetadata('ArrayIterator');
        $traversableMetadata->addConstraint(new Traverse(false));

        $this->metadataFactory->addMetadata($traversableMetadata);
        $this->referenceMetadata->addConstraint(new Callback(
            callback: $callback,
            groups: ['Group'],
        ));
        $this->metadata->addPropertyConstraint('reference', new Valid());

        /** @var ConstraintViolationInterface[] $violations */
        $violations = $this->validate($entity, new Valid(), 'Group');

        $this->assertCount(0, $violations);
    }

    public function testReferenceTraversalEnabledOnReferenceDisabledOnClass()
    {
        $entity = new Entity();
        $entity->reference = new \ArrayIterator(['key' => new Reference()]);

        $callback = function ($value, ExecutionContextInterface $context) {
            $this->fail('Should not be called');
        };

        $traversableMetadata = new ClassMetadata('ArrayIterator');
        $traversableMetadata->addConstraint(new Traverse(false));

        $this->metadataFactory->addMetadata($traversableMetadata);
        $this->referenceMetadata->addConstraint(new Callback(
            callback: $callback,
            groups: ['Group'],
        ));
        $this->metadata->addPropertyConstraint('reference', new Valid(
            traverse: true,
        ));

        /** @var ConstraintViolationInterface[] $violations */
        $violations = $this->validate($entity, new Valid(), 'Group');

        $this->assertCount(0, $violations);
    }

    public function testReferenceTraversalDisabledOnReferenceEnabledOnClass()
    {
        $entity = new Entity();
        $entity->reference = new \ArrayIterator(['key' => new Reference()]);

        $callback = function ($value, ExecutionContextInterface $context) {
            $this->fail('Should not be called');
        };

        $traversableMetadata = new ClassMetadata('ArrayIterator');
        $traversableMetadata->addConstraint(new Traverse(true));

        $this->metadataFactory->addMetadata($traversableMetadata);
        $this->referenceMetadata->addConstraint(new Callback(
            callback: $callback,
            groups: ['Group'],
        ));
        $this->metadata->addPropertyConstraint('reference', new Valid(
            traverse: false,
        ));

        /** @var ConstraintViolationInterface[] $violations */
        $violations = $this->validate($entity, new Valid(), 'Group');

        $this->assertCount(0, $violations);
    }

    public function testReferenceCascadeDisabledByDefault()
    {
        $entity = new Entity();
        $entity->reference = new Reference();

        $callback = function ($value, ExecutionContextInterface $context) {
            $this->fail('Should not be called');
        };

        $this->referenceMetadata->addConstraint(new Callback(
            callback: $callback,
            groups: ['Group'],
        ));

        /** @var ConstraintViolationInterface[] $violations */
        $violations = $this->validate($entity, new Valid(), 'Group');

        $this->assertCount(0, $violations);
    }

    public function testReferenceCascadeEnabledIgnoresUntyped()
    {
        $entity = new Entity();
        $entity->reference = new Reference();

        $this->metadata->addConstraint(new Cascade());

        $callback = function ($value, ExecutionContextInterface $context) {
            $this->fail('Should not be called');
        };

        $this->referenceMetadata->addConstraint(new Callback(
            callback: $callback,
            groups: ['Group'],
        ));

        /** @var ConstraintViolationInterface[] $violations */
        $violations = $this->validate($entity, new Valid(), 'Group');

        $this->assertCount(0, $violations);
    }

    public function testTypedReferenceCascadeEnabled()
    {
        $entity = new CascadingEntity();
        $entity->requiredChild = new CascadedChild();

        $callback = static function ($value, ExecutionContextInterface $context) {
            $context->buildViolation('Invalid child')
                ->atPath('name')
                ->addViolation()
            ;
        };

        $cascadingMetadata = new ClassMetadata(CascadingEntity::class);
        $cascadingMetadata->addConstraint(new Cascade());

        $cascadedMetadata = new ClassMetadata(CascadedChild::class);
        $cascadedMetadata->addConstraint(new Callback(
            callback: $callback,
            groups: ['Group'],
        ));

        $this->metadataFactory->addMetadata($cascadingMetadata);
        $this->metadataFactory->addMetadata($cascadedMetadata);

        /** @var ConstraintViolationInterface[] $violations */
        $violations = $this->validate($entity, new Valid(), 'Group');

        $this->assertCount(1, $violations);
        $this->assertInstanceOf(Callback::class, $violations->get(0)->getConstraint());
    }

    public function testAddCustomizedViolation()
    {
        $entity = new Entity();

        $callback = static function ($value, ExecutionContextInterface $context) {
            $context->buildViolation('Message %param%')
                ->setParameter('%param%', 'value')
                ->setInvalidValue('Invalid value')
                ->setPlural(2)
                ->setCode('42')
                ->addViolation();
        };

        $this->metadata->addConstraint(new Callback($callback));

        /** @var ConstraintViolationInterface[] $violations */
        $violations = $this->validator->validate($entity);

        $this->assertCount(1, $violations);
        $this->assertSame('Message value', $violations[0]->getMessage());
        $this->assertSame('Message %param%', $violations[0]->getMessageTemplate());
        $this->assertSame(['%param%' => 'value'], $violations[0]->getParameters());
        $this->assertSame('', $violations[0]->getPropertyPath());
        $this->assertSame($entity, $violations[0]->getRoot());
        $this->assertSame('Invalid value', $violations[0]->getInvalidValue());
        $this->assertSame(2, $violations[0]->getPlural());
        $this->assertSame('42', $violations[0]->getCode());
    }

    public function testNoDuplicateValidationIfClassConstraintInMultipleGroups()
    {
        $entity = new Entity();

        $callback = static function ($value, ExecutionContextInterface $context) {
            $context->addViolation('Message');
        };

        $this->metadata->addConstraint(new Callback(
            callback: $callback,
            groups: ['Group 1', 'Group 2'],
        ));

        /** @var ConstraintViolationInterface[] $violations */
        $violations = $this->validator->validate($entity, new Valid(), ['Group 1', 'Group 2']);

        $this->assertCount(1, $violations);
    }

    public function testNoDuplicateValidationIfPropertyConstraintInMultipleGroups()
    {
        $entity = new Entity();

        $callback = static function ($value, ExecutionContextInterface $context) {
            $context->addViolation('Message');
        };

        $this->metadata->addPropertyConstraint('firstName', new Callback(
            callback: $callback,
            groups: ['Group 1', 'Group 2'],
        ));

        /** @var ConstraintViolationInterface[] $violations */
        $violations = $this->validator->validate($entity, new Valid(), ['Group 1', 'Group 2']);

        $this->assertCount(1, $violations);
    }

    public function testValidateFailsIfNoConstraintsAndNoObjectOrArray()
    {
        $this->expectException(RuntimeException::class);
        $this->validate('Foobar');
    }

    public function testAccessCurrentObject()
    {
        $called = false;
        $entity = new Entity();
        $entity->firstName = 'Bernhard';
        $entity->data = ['firstName' => 'Bernhard'];

        $callback = function ($value, ExecutionContextInterface $context) use ($entity, &$called) {
            $called = true;
            $this->assertSame($entity, $context->getObject());
        };

        $this->metadata->addConstraint(new Callback($callback));
        $this->metadata->addPropertyConstraint('firstName', new Callback($callback));
        $this->metadata->addPropertyConstraint('data', new Collection(['firstName' => new Expression('value == this.firstName')]));

        $this->validator->validate($entity);

        $this->assertTrue($called);
    }

    public function testInitializeObjectsOnFirstValidation()
    {
        $entity = new Entity();
        $entity->initialized = false;

        // prepare initializers that set "initialized" to true
        $initializer1 = $this->createMock(ObjectInitializerInterface::class);
        $initializer2 = $this->createMock(ObjectInitializerInterface::class);

        $initializer1->expects($this->once())
            ->method('initialize')
            ->with($entity)
            ->willReturnCallback(static function ($object) {
                $object->initialized = true;
            });

        $initializer2->expects($this->once())
            ->method('initialize')
            ->with($entity);

        $this->validator = $this->createValidator($this->metadataFactory, [
            $initializer1,
            $initializer2,
        ]);

        // prepare constraint which
        // * checks that "initialized" is set to true
        // * validates the object again
        $callback = function ($object, ExecutionContextInterface $context) {
            $this->assertTrue($object->initialized);

            // validate again in same group
            $validator = $context->getValidator()->inContext($context);

            $validator->validate($object);

            // validate again in other group
            $validator->validate($object, null, 'SomeGroup');
        };

        $this->metadata->addConstraint(new Callback($callback));

        $this->validate($entity);

        $this->assertTrue($entity->initialized);
    }

    public function testPassConstraintToViolation()
    {
        $constraint = new FailingConstraint();
        $violations = $this->validate('Foobar', $constraint);

        $this->assertCount(1, $violations);
        $this->assertSame($constraint, $violations[0]->getConstraint());
    }

    public function testCollectionConstraintViolationHasCorrectContext()
    {
        $data = [
            'foo' => 'fooValue',
        ];

        // Missing field must not be the first in the collection validation
        $constraint = new Collection([
            'foo' => new NotNull(),
            'bar' => new NotNull(),
        ]);

        $violations = $this->validate($data, $constraint);

        $this->assertCount(1, $violations);
        $this->assertSame($constraint, $violations[0]->getConstraint());
    }

    public function testNestedObjectIsNotValidatedIfGroupInValidConstraintIsNotValidated()
    {
        $entity = new Entity();
        $entity->firstName = '';
        $reference = new Reference();
        $reference->value = '';
        $entity->childA = $reference;

        $this->metadata->addPropertyConstraint('firstName', new NotBlank(groups: ['group1']));
        $this->metadata->addPropertyConstraint('childA', new Valid(groups: ['group1']));
        $this->referenceMetadata->addPropertyConstraint('value', new NotBlank());

        $violations = $this->validator->validate($entity, null, []);

        $this->assertCount(0, $violations);
    }

    public function testNestedObjectIsValidatedIfGroupInValidConstraintIsValidated()
    {
        $entity = new Entity();
        $entity->firstName = '';
        $reference = new Reference();
        $reference->value = '';
        $entity->childA = $reference;

        $this->metadata->addPropertyConstraint('firstName', new NotBlank(groups: ['group1']));
        $this->metadata->addPropertyConstraint('childA', new Valid(groups: ['group1']));
        $this->referenceMetadata->addPropertyConstraint('value', new NotBlank(groups: ['group1']));

        $violations = $this->validator->validate($entity, null, ['Default', 'group1']);

        $this->assertCount(2, $violations);
    }

    public function testNestedObjectIsValidatedInMultipleGroupsIfGroupInValidConstraintIsValidated()
    {
        $entity = new Entity();
        $entity->firstName = null;

        $reference = new Reference();
        $reference->value = null;

        $entity->childA = $reference;

        $this->metadata->addPropertyConstraint('firstName', new NotBlank());
        $this->metadata->addPropertyConstraint('childA', new Valid(groups: ['group1', 'group2']));

        $this->referenceMetadata->addPropertyConstraint('value', new NotBlank(groups: ['group1']));
        $this->referenceMetadata->addPropertyConstraint('value', new NotNull(groups: ['group2']));

        $violations = $this->validator->validate($entity, null, ['Default', 'group1', 'group2']);

        $this->assertCount(3, $violations);
    }

    protected function createValidator(MetadataFactoryInterface $metadataFactory, array $objectInitializers = []): ValidatorInterface
    {
        $translator = new IdentityTranslator();
        $translator->setLocale('en');

        $contextFactory = new ExecutionContextFactory($translator);
        $validatorFactory = new ConstraintValidatorFactory();
        $factories = [
            DummyGroupProvider::class => static fn () => new DummyGroupProvider(),
        ];
        $groupProviderLocator = new class($factories) implements ContainerInterface {
            use ServiceLocatorTrait;
        };

        return new RecursiveValidator($contextFactory, $metadataFactory, $validatorFactory, $objectInitializers, $groupProviderLocator);
    }

    public function testEmptyGroupsArrayDoesNotTriggerDeprecation()
    {
        $entity = new Entity();
        $childA = new ChildA();
        $childB = new ChildB();
        $childA->name = false;
        $childB->name = 'fake';
        $entity->childA = [$childA];
        $entity->childB = [$childB];
        $validatorContext = $this->createMock(ContextualValidatorInterface::class);
        $validatorContext
            ->expects($this->once())
            ->method('validate')
            ->with($entity, null, [])
            ->willReturnSelf();

        $validator = $this
            ->getMockBuilder(RecursiveValidator::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['startContext'])
            ->getMock();
        $validator
            ->expects($this->once())
            ->method('startContext')
            ->willReturn($validatorContext);

        $validator->validate($entity, null, []);
    }

    public function testRelationBetweenChildAAndChildB()
    {
        $entity = new Entity();
        $childA = new ChildA();
        $childB = new ChildB();

        $childA->childB = $childB;
        $childB->childA = $childA;

        $childA->name = false;
        $childB->name = 'fake';
        $entity->childA = [$childA];
        $entity->childB = [$childB];

        $validatorContext = $this->createMock(ContextualValidatorInterface::class);
        $validatorContext
            ->expects($this->once())
            ->method('validate')
            ->with($entity, null, [])
            ->willReturnSelf();

        $validator = $this
            ->getMockBuilder(RecursiveValidator::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['startContext'])
            ->getMock();
        $validator
            ->expects($this->once())
            ->method('startContext')
            ->willReturn($validatorContext);

        $validator->validate($entity, null, []);
    }

    public function testCollectionConstraintValidateAllGroupsForNestedConstraints()
    {
        $this->metadata->addPropertyConstraint('data', new Collection(fields: [
            'one' => [new NotBlank(groups: ['one']), new Length(min: 2, groups: ['two'])],
            'two' => [new NotBlank(groups: ['two'])],
        ]));

        $entity = new Entity();
        $entity->data = ['one' => 't', 'two' => ''];

        $violations = $this->validator->validate($entity, null, ['one', 'two']);

        $this->assertCount(2, $violations);
        $this->assertInstanceOf(Length::class, $violations->get(0)->getConstraint());
        $this->assertInstanceOf(NotBlank::class, $violations->get(1)->getConstraint());
    }

    public function testGroupedMethodConstraintValidateInSequence()
    {
        $metadata = new ClassMetadata(EntityWithGroupedConstraintOnMethods::class);
        $metadata->addPropertyConstraint('bar', new NotNull(groups: ['Foo']));
        $metadata->addGetterMethodConstraint('validInFoo', 'isValidInFoo', new IsTrue(groups: ['Foo']));
        $metadata->addGetterMethodConstraint('bar', 'getBar', new NotNull(groups: ['Bar']));

        $this->metadataFactory->addMetadata($metadata);

        $entity = new EntityWithGroupedConstraintOnMethods();
        $groups = new GroupSequence(['EntityWithGroupedConstraintOnMethods', 'Foo', 'Bar']);

        $violations = $this->validator->validate($entity, null, $groups);

        $this->assertCount(2, $violations);
        $this->assertInstanceOf(NotNull::class, $violations->get(0)->getConstraint());
        $this->assertInstanceOf(IsTrue::class, $violations->get(1)->getConstraint());
    }

    public function testValidConstraintOnGetterReturningNull()
    {
        $metadata = new ClassMetadata(EntityParent::class);
        $metadata->addGetterConstraint('child', new Valid());

        $this->metadataFactory->addMetadata($metadata);

        $violations = $this->validator->validate(new EntityParent());

        $this->assertCount(0, $violations);
    }

    public function testNotNullConstraintOnGetterReturningNull()
    {
        $metadata = new ClassMetadata(EntityParent::class);
        $metadata->addGetterConstraint('child', new NotNull());

        $this->metadataFactory->addMetadata($metadata);

        $violations = $this->validator->validate(new EntityParent());

        $this->assertCount(1, $violations);
        $this->assertInstanceOf(NotNull::class, $violations->get(0)->getConstraint());
    }

    public function testAllConstraintValidateAllGroupsForNestedConstraints()
    {
        $this->metadata->addPropertyConstraint('data', new All(constraints: [
            new NotBlank(groups: ['one']),
            new Length(
                min: 2,
                groups: ['two'],
            ),
        ]));

        $entity = new Entity();
        $entity->data = ['one' => 't', 'two' => ''];

        $violations = $this->validator->validate($entity, null, ['one', 'two']);

        $this->assertCount(3, $violations);
        $this->assertInstanceOf(NotBlank::class, $violations->get(0)->getConstraint());
        $this->assertInstanceOf(Length::class, $violations->get(1)->getConstraint());
        $this->assertInstanceOf(Length::class, $violations->get(2)->getConstraint());
    }

    public function testRequiredConstraintIsIgnored()
    {
        $violations = $this->validator->validate([], new Required());

        $this->assertCount(0, $violations);
    }

    public function testOptionalConstraintIsIgnored()
    {
        $violations = $this->validator->validate([], new Optional());

        $this->assertCount(0, $violations);
    }

    public function testValidateDoNotCascadeNestedObjectsAndArraysByDefault()
    {
        $this->metadataFactory->addMetadata(new ClassMetadata(CascadingEntity::class));
        $this->metadataFactory->addMetadata((new ClassMetadata(CascadedChild::class))
            ->addPropertyConstraint('name', new NotNull())
        );

        $entity = new CascadingEntity();
        $entity->requiredChild = new CascadedChild();
        $entity->optionalChild = new CascadedChild();
        $entity->children[] = new CascadedChild();
        CascadingEntity::$staticChild = new CascadedChild();

        $violations = $this->validator->validate($entity);

        $this->assertCount(0, $violations);

        CascadingEntity::$staticChild = null;
    }

    public function testValidateTraverseNestedArrayByDefaultIfConstrainedWithoutCascading()
    {
        $this->metadataFactory->addMetadata((new ClassMetadata(CascadingEntity::class))
            ->addPropertyConstraint('children', new All([
                new Type(CascadedChild::class),
            ]))
        );
        $this->metadataFactory->addMetadata((new ClassMetadata(CascadedChild::class))
            ->addPropertyConstraint('name', new NotNull())
        );

        $entity = new CascadingEntity();
        $entity->children[] = new \stdClass();
        $entity->children[] = new CascadedChild();

        $violations = $this->validator->validate($entity);

        $this->assertCount(1, $violations);
        $this->assertInstanceOf(Type::class, $violations->get(0)->getConstraint());
    }

    public function testValidateCascadeWithValid()
    {
        $this->metadataFactory->addMetadata((new ClassMetadata(CascadingEntity::class))
            ->addPropertyConstraint('requiredChild', new Valid())
            ->addPropertyConstraint('optionalChild', new Valid())
            ->addPropertyConstraint('staticChild', new Valid())
            ->addPropertyConstraint('children', new Valid())
        );
        $this->metadataFactory->addMetadata((new ClassMetadata(CascadedChild::class))
            ->addPropertyConstraint('name', new NotNull())
        );

        $entity = new CascadingEntity();
        $entity->requiredChild = new CascadedChild();
        $entity->children[] = new CascadedChild();
        $entity->children[] = null;
        CascadingEntity::$staticChild = new CascadedChild();

        $violations = $this->validator->validate($entity);

        $this->assertCount(3, $violations);
        $this->assertInstanceOf(NotNull::class, $violations->get(0)->getConstraint());
        $this->assertInstanceOf(NotNull::class, $violations->get(1)->getConstraint());
        $this->assertInstanceOf(NotNull::class, $violations->get(2)->getConstraint());
        $this->assertSame('requiredChild.name', $violations->get(0)->getPropertyPath());
        $this->assertSame('staticChild.name', $violations->get(1)->getPropertyPath());
        $this->assertSame('children[0].name', $violations->get(2)->getPropertyPath());

        CascadingEntity::$staticChild = null;
    }

    public function testValidateWithExplicitCascade()
    {
        $this->metadataFactory->addMetadata((new ClassMetadata(CascadingEntity::class))
            ->addConstraint(new Cascade())
        );
        $this->metadataFactory->addMetadata((new ClassMetadata(CascadedChild::class))
            ->addPropertyConstraint('name', new NotNull())
        );

        $entity = new CascadingEntity();
        $entity->requiredChild = new CascadedChild();
        $entity->children[] = new CascadedChild();
        $entity->children[] = null;
        CascadingEntity::$staticChild = new CascadedChild();

        $violations = $this->validator->validate($entity);

        $this->assertCount(3, $violations);
        $this->assertInstanceOf(NotNull::class, $violations->get(0)->getConstraint());
        $this->assertInstanceOf(NotNull::class, $violations->get(1)->getConstraint());
        $this->assertInstanceOf(NotNull::class, $violations->get(2)->getConstraint());
        $this->assertSame('requiredChild.name', $violations->get(0)->getPropertyPath());
        $this->assertSame('staticChild.name', $violations->get(1)->getPropertyPath());
        $this->assertSame('children[0].name', $violations->get(2)->getPropertyPath());

        CascadingEntity::$staticChild = null;
    }

    public function testValidateWithExplicitCascadeOnInterfaceTypedProperty()
    {
        $this->metadataFactory->addMetadata((new ClassMetadata(CascadingEntityWithInterfaces::class))
            ->addConstraint(new Cascade())
        );
        $this->metadataFactory->addMetadata((new ClassMetadata(CascadedChild::class))
            ->addPropertyConstraint('name', new NotNull())
        );

        $entity = new CascadingEntityWithInterfaces();
        $entity->interface = new \ArrayObject([new CascadedChild()]);

        $violations = $this->validator->validate($entity);

        $this->assertCount(1, $violations);
        $this->assertInstanceOf(NotNull::class, $violations->get(0)->getConstraint());
        $this->assertSame('interface[0].name', $violations->get(0)->getPropertyPath());
    }

    public function testValidatedConstraintsHashesDoNotCollide()
    {
        $metadata = new ClassMetadata(Entity::class);
        $metadata->addPropertyConstraint('initialized', new NotNull(groups: ['should_pass']));
        $metadata->addPropertyConstraint('initialized', new IsNull(groups: ['should_fail']));

        $this->metadataFactory->addMetadata($metadata);

        $entity = new Entity();
        $entity->data = new \stdClass();

        $this->assertCount(2, $this->validator->validate($entity, new TestConstraintHashesDoNotCollide()));
    }

    public function testValidatedConstraintsHashesDoNotCollideWithSameConstraintValidatingDifferentProperties()
    {
        $value = new \stdClass();

        $entity = new Entity();
        $entity->firstName = $value;
        $entity->setLastName($value);

        $validator = $this->validator->startContext($entity);

        $constraint = new IsNull();
        $validator->atPath('firstName')
            ->validate($entity->firstName, $constraint);
        $validator->atPath('lastName')
            ->validate($entity->getLastName(), $constraint);

        $this->assertCount(2, $validator->getViolations());
    }

    public function testValidatePropertyWithExistenceCheckThrowsOnNonExistentProperty()
    {
        $this->expectException(ValidatorException::class);
        $this->expectExceptionMessage(\sprintf('The property "nonExistent" does not exist in class "%s".', Entity::class));

        $translator = new IdentityTranslator();
        $translator->setLocale('en');

        $contextFactory = new ExecutionContextFactory($translator);
        $validatorFactory = new ConstraintValidatorFactory();

        $validator = new RecursiveValidator($contextFactory, $this->metadataFactory, $validatorFactory, [], null, true);

        $entity = new Entity();
        $validator->validateProperty($entity, 'nonExistent');
    }

    public function testValidatePropertyValueWithExistenceCheckThrowsOnNonExistentProperty()
    {
        $this->expectException(ValidatorException::class);
        $this->expectExceptionMessage('The property "nonExistent" does not exist');

        $translator = new IdentityTranslator();
        $translator->setLocale('en');

        $contextFactory = new ExecutionContextFactory($translator);
        $validatorFactory = new ConstraintValidatorFactory();

        $validator = new RecursiveValidator($contextFactory, $this->metadataFactory, $validatorFactory, [], null, true);

        $entity = new Entity();
        $validator->validatePropertyValue($entity, 'nonExistent', 'foo');
    }

    public function testValidatePropertyWithoutExistenceCheckDoesNotThrowOnNonExistentProperty()
    {
        $entity = new Entity();
        $violations = $this->validator->validateProperty($entity, 'nonExistent');

        $this->assertCount(0, $violations);
    }
}

final class TestConstraintHashesDoNotCollide extends Constraint
{
}

final class TestConstraintHashesDoNotCollideValidator extends ConstraintValidator
{
    public function validate($value, Constraint $constraint): void
    {
        if (!$value instanceof Entity) {
            throw new \LogicException();
        }

        $this->context->getValidator()
            ->inContext($this->context)
            ->atPath('data')
            ->validate($value, new NotNull())
            ->validate($value, new NotNull())
            ->validate($value, new IsFalse());

        $this->context->getValidator()
            ->inContext($this->context)
            ->validate($value, null, new GroupSequence(['should_pass']))
            ->validate($value, null, new GroupSequence(['should_fail']));
    }

    public function testViolationsAreTranslatedInTheGivenLocale()
    {
        $translator = $this->createGermanTranslator();
        $validator = new RecursiveValidator(new ExecutionContextFactory($translator, 'validators'), $this->metadataFactory, new ConstraintValidatorFactory());

        $constraints = [
            new NotBlank(),
            new Length(min: 3),
            new All([new NotNull()]),
            new AtLeastOneOf([new IsNull(), new IsTrue()]),
            new Callback(static function ($value, ExecutionContextInterface $context): void {
                $context->addViolation('This value is not valid.');
            }),
        ];

        $violations = $validator->startContext()
            ->inLocale('de')
            ->validate('', [$constraints[0], $constraints[1], $constraints[3], $constraints[4]])
            ->validate([null], $constraints[2])
            ->getViolations();

        $this->assertSame([
            'Dieser Wert sollte nicht leer sein.',
            'Diese Zeichenkette ist zu kurz. Sie sollte mindestens 3 Zeichen haben.',
            'Dieser Wert sollte mindestens eine der folgenden Einschränkungen erfüllen: [1] Dieser Wert sollte null sein. [2] Dieser Wert sollte true sein.',
            'Dieser Wert ist nicht gültig.',
            'Dieser Wert sollte nicht null sein.',
        ], array_map(static fn (ConstraintViolationInterface $violation) => $violation->getMessage(), iterator_to_array($violations)));
        $this->assertSame('en', $translator->getLocale());
    }

    public function testViolationsAreTranslatedInTheLocaleOfTheTranslatorByDefault()
    {
        $translator = $this->createGermanTranslator();
        $validator = new RecursiveValidator(new ExecutionContextFactory($translator, 'validators'), $this->metadataFactory, new ConstraintValidatorFactory());

        $violations = $validator->validate('', new NotBlank());

        $this->assertSame('This value should not be blank.', $violations[0]->getMessage());
    }

    public function testInLocaleRequiresAContextThatSupportsIt()
    {
        $context = $this->createStub(ExecutionContextInterface::class);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('The violations cannot be translated in the "de" locale');

        $this->validator->inContext($context)->inLocale('de');
    }

    private function createGermanTranslator(): Translator
    {
        $translator = new Translator('en');
        $translator->addLoader('array', new ArrayLoader());
        $translator->addResource('array', [
            'This value should not be blank.' => 'Dieser Wert sollte nicht leer sein.',
            'This value is too short. It should have {{ limit }} character or more.|This value is too short. It should have {{ limit }} characters or more.' => 'Diese Zeichenkette ist zu kurz. Sie sollte mindestens {{ limit }} Zeichen haben.|Diese Zeichenkette ist zu kurz. Sie sollte mindestens {{ limit }} Zeichen haben.',
            'This value should not be null.' => 'Dieser Wert sollte nicht null sein.',
            'This value should be null.' => 'Dieser Wert sollte null sein.',
            'This value should be true.' => 'Dieser Wert sollte true sein.',
            'This value should satisfy at least one of the following constraints:' => 'Dieser Wert sollte mindestens eine der folgenden Einschränkungen erfüllen:',
            'This value is not valid.' => 'Dieser Wert ist nicht gültig.',
        ], 'de', 'validators');

        return $translator;
    }
}
