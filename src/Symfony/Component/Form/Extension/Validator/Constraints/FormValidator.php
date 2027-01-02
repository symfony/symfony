<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Form\Extension\Validator\Constraints;

use Symfony\Component\Form\Extension\Core\DataMapper\MissingConstructorArgumentsException;
use Symfony\Component\Form\Flow\FormFlowInterface;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\Constraints\Composite;
use Symfony\Component\Validator\Constraints\Expression;
use Symfony\Component\Validator\Constraints\GroupSequence;
use Symfony\Component\Validator\Constraints\Valid;
use Symfony\Component\Validator\Constraints\When;
use Symfony\Component\Validator\ConstraintValidator;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\Exception\UnexpectedTypeException;
use Symfony\Component\Validator\Mapping\ClassMetadataInterface;
use Symfony\Component\Validator\Validator\ContextualValidatorInterface;

/**
 * @author Bernhard Schussek <bschussek@gmail.com>
 */
class FormValidator extends ConstraintValidator
{
    /**
     * @var \SplObjectStorage<FormInterface, array<int, string|string[]|GroupSequence>|false>
     */
    private \SplObjectStorage $resolvedGroups;

    /**
     * @psalm-suppress ParamNameMismatch
     */
    public function validate(mixed $form, Constraint $formConstraint): void
    {
        if (!$formConstraint instanceof Form) {
            throw new UnexpectedTypeException($formConstraint, Form::class);
        }

        if (!$form instanceof FormInterface) {
            return;
        }

        /** @var FormInterface $form */
        $config = $form->getConfig();

        $validator = $this->context->getValidator()->inContext($this->context);

        if ($form->isSubmitted() && $form->isSynchronized()) {
            // Validate the form data only if transformation succeeded
            $groups = $this->getValidationGroups($form);

            // A "validation_groups" callable returning false only skips the constraints:
            // unlike the false option value, transformation failures of the children and
            // extra fields are still reported
            if (!$groups && false !== $groups) {
                return;
            }

            $data = $form->getData();
            // Validate the data of the root form and of the current step of a flow against its own constraints
            $validateDataGraph = ($form->isRoot() || (self::isCurrentFlowStep($form) && !$config->getInheritData()))
                && (\is_object($data) || \is_array($data))
                && (\is_array($groups) || ($groups instanceof GroupSequence && $groups->groups))
            ;

            // Validate the data against the constraints defined in the form
            /** @var Constraint[] $constraints */
            $constraints = false === $groups ? [] : $config->getOption('constraints', []);

            $hasChildren = $form->count() > 0;

            if ($hasChildren && $form->isRoot()) {
                $this->resolvedGroups = new \SplObjectStorage();
            }

            if ($groups instanceof GroupSequence) {
                // Validate the data, the form AND nested fields in sequence
                $violationsCount = $this->context->getViolations()->count();

                foreach ($groups->groups as $group) {
                    if ($validateDataGraph) {
                        $validator->atPath('data')->validate($data, null, $group);
                    }

                    if ($groupedConstraints = self::getConstraintsInGroups($constraints, $group)) {
                        $validator->atPath('data')->validate($data, $groupedConstraints, $group);
                    }

                    foreach ($form->all() as $field) {
                        if ($field->isSubmitted()) {
                            // remember to validate this field in one group only
                            // otherwise resolving the groups would reuse the same
                            // sequence recursively, thus some fields could fail
                            // in different steps without breaking early enough
                            $this->resolvedGroups[$field] = (array) $group;
                            $fieldFormConstraint = new Form();
                            $fieldFormConstraint->groups = $group;
                            $this->context->setNode($this->context->getValue(), $field, $this->context->getMetadata(), $this->context->getPropertyPath());
                            $validator->atPath(\sprintf('children[%s]', $field->getName()))->validate($field, $fieldFormConstraint, $group);
                        }
                    }

                    if ($violationsCount < $this->context->getViolations()->count()) {
                        break;
                    }
                }
            } else {
                if ($validateDataGraph) {
                    $validator->atPath('data')->validate($data, null, $groups);
                }

                $groupedConstraints = [];

                foreach ($constraints as $constraint) {
                    // For the "Valid" constraint, validate the data in all groups
                    if ($constraint instanceof Valid) {
                        if (\is_object($data) || \is_array($data)) {
                            $validator->atPath('data')->validate($data, $constraint, $groups);
                        }

                        continue;
                    }

                    // Otherwise validate a constraint only once for the first
                    // matching group
                    foreach ($groups as $group) {
                        if (\in_array($group, $constraint->groups, true)) {
                            $groupedConstraints[$group][] = $constraint;

                            // Prevent duplicate validation
                            if (!$constraint instanceof Composite) {
                                continue 2;
                            }
                        }
                    }
                }

                foreach ($groupedConstraints as $group => $constraint) {
                    $validator->atPath('data')->validate($data, $constraint, $group);
                }

                foreach ($form->all() as $field) {
                    if ($field->isSubmitted()) {
                        $this->resolvedGroups[$field] = $groups;
                        $this->context->setNode($this->context->getValue(), $field, $this->context->getMetadata(), $this->context->getPropertyPath());
                        $validator->atPath(\sprintf('children[%s]', $field->getName()))->validate($field, $formConstraint);
                    }
                }
            }

            if ($hasChildren && $form->isRoot()) {
                // destroy storage to avoid memory leaks
                $this->resolvedGroups = new \SplObjectStorage();
            }
        } elseif (!$form->isSynchronized()) {
            $childrenSynchronized = $this->validateUnsynchronizedChildren($form, $validator, $formConstraint);

            // Mark the form with an error if it is not synchronized BUT all
            // of its children are synchronized. If any child is not
            // synchronized, an error is displayed there already and showing
            // a second error in its parent form is pointless, or worse, may
            // lead to duplicate errors if error bubbling is enabled on the
            // child.
            // See also https://github.com/symfony/symfony/issues/4359
            $failure = $form->getTransformationFailure();

            if ($failure instanceof MissingConstructorArgumentsException) {
                $this->validateEmptyArguments($form, $failure, $validator, $formConstraint);
            } elseif ($childrenSynchronized) {
                $clientDataAsString = \is_scalar($form->getViewData())
                    ? (string) $form->getViewData()
                    : get_debug_type($form->getViewData());

                $this->context->setConstraint($formConstraint);
                $this->context->buildViolation($failure->getInvalidMessage() ?? $config->getOption('invalid_message'))
                    ->setParameters(array_replace(
                        ['{{ value }}' => $clientDataAsString],
                        $config->getOption('invalid_message_parameters'),
                        $failure->getInvalidMessageParameters()
                    ))
                    ->setInvalidValue($form->getViewData())
                    ->setCode(Form::NOT_SYNCHRONIZED_ERROR)
                    ->setCause($failure)
                    ->addViolation();
            }
        }

        // Mark the form with an error if it contains extra fields
        if (!$config->getOption('allow_extra_fields') && $form->getExtraData()) {
            $this->context->setConstraint($formConstraint);
            $this->context->buildViolation($config->getOption('extra_fields_message', ''))
                ->setParameter('{{ extra_fields }}', '"'.implode('", "', array_keys($form->getExtraData())).'"')
                ->setPlural(\count($form->getExtraData()))
                ->setInvalidValue($form->getExtraData())
                ->setCode(Form::NO_SUCH_FIELD_ERROR)
                ->addViolation();
        }
    }

    /**
     * Validates the unsynchronized children of the form, including the ones of its children that inherit its data.
     *
     * @return bool Whether all these children are synchronized
     */
    private function validateUnsynchronizedChildren(FormInterface $form, ContextualValidatorInterface $validator, Form $formConstraint, string $path = ''): bool
    {
        $synchronized = true;

        foreach ($form as $child) {
            $childPath = $path.\sprintf('children[%s]', $child->getName());

            if (!$child->isSynchronized()) {
                $synchronized = false;
                $this->context->setNode($this->context->getValue(), $child, $this->context->getMetadata(), $this->context->getPropertyPath());
                $validator->atPath($childPath)->validate($child, $formConstraint);
            } elseif ($child->getConfig()->getInheritData() && !$this->validateUnsynchronizedChildren($child, $validator, $formConstraint, $childPath.'.')) {
                $synchronized = false;
            }
        }

        return $synchronized;
    }

    /**
     * Reports the fields whose empty data could not be passed to the constructor of the data class.
     *
     * There is no object to validate, so the constraints of the property a field is mapped to are validated against its data.
     * The constraints of the field are validated too.
     * The violations are reported like transformation failures of the field, since its parent form is not synchronized.
     */
    private function validateEmptyArguments(FormInterface $form, MissingConstructorArgumentsException $failure, ContextualValidatorInterface $validator, Form $formConstraint): void
    {
        $groups = $this->getValidationGroups($form);

        foreach ($failure->emptyForms as $property => $emptyForm) {
            $path = \sprintf('children[%s]', $emptyForm->getName());

            for ($parent = $emptyForm->getParent(); $parent !== $form; $parent = $parent->getParent()) {
                $path = \sprintf('children[%s].', $parent->getName()).$path;
            }

            $violations = [];
            $constraints = self::removeConstraintsReadingObject($this->getPropertyConstraints($failure->class, $property));

            foreach ($groups instanceof GroupSequence ? [$groups] : (array) ($groups ?: []) as $group) {
                array_push($violations, ...$this->context->getValidator()->validate($emptyForm->getData(), $constraints, $group));

                // Validate a constraint only once for the first matching group
                $constraints = array_filter($constraints, static fn (Constraint $constraint) => $constraint instanceof Composite || !\in_array($group, $constraint->groups, true));
            }

            $this->context->setConstraint($formConstraint);

            foreach ($violations as $violation) {
                $builder = $this->context->buildViolation($violation->getMessageTemplate(), $violation->getParameters())
                    ->atPath($path)
                    ->setInvalidValue($violation->getInvalidValue())
                    ->setCode(Form::NOT_SYNCHRONIZED_ERROR)
                    ->setCause($violation);

                if (null !== $plural = $violation->getPlural()) {
                    $builder->setPlural($plural);
                }

                $builder->addViolation();
            }

            $contextViolations = $this->context->getViolations();
            $firstViolation = $contextViolations->count();
            $this->context->setNode($this->context->getValue(), $emptyForm, $this->context->getMetadata(), $this->context->getPropertyPath());
            $validator->atPath($path)->validate($emptyForm, $formConstraint);

            for ($i = $firstViolation; $i < $contextViolations->count(); ++$i) {
                $violations[] = $violation = $contextViolations->get($i);
                $contextViolations->set($i, new ConstraintViolation($violation->getMessage(), $violation->getMessageTemplate(), $violation->getParameters(), $violation->getRoot(), $violation->getPropertyPath(), $violation->getInvalidValue(), $violation->getPlural(), Form::NOT_SYNCHRONIZED_ERROR, $formConstraint, $violation));
            }

            if (!$violations) {
                $this->context->setConstraint($formConstraint);
                $config = $emptyForm->getConfig();
                $viewData = $emptyForm->getViewData();

                $this->context->buildViolation($config->getOption('invalid_message'))
                    ->atPath($path)
                    ->setParameters(array_replace(['{{ value }}' => \is_scalar($viewData) ? (string) $viewData : get_debug_type($viewData)], $config->getOption('invalid_message_parameters')))
                    ->setInvalidValue($viewData)
                    ->setCode(Form::NOT_SYNCHRONIZED_ERROR)
                    ->setCause($failure)
                    ->addViolation();
            }
        }
    }

    /**
     * Returns the validation groups of the given form.
     *
     * @return string|GroupSequence|array<string|GroupSequence>|false
     */
    private function getValidationGroups(FormInterface $form): string|GroupSequence|array|false
    {
        // Determine the clicked button of the complete form tree
        $clickedButton = null;

        if (method_exists($form, 'getClickedButton')) {
            $clickedButton = $form->getClickedButton();
        }

        if (null !== $clickedButton) {
            $groups = $clickedButton->getConfig()->getOption('validation_groups');

            if (null !== $groups) {
                return self::resolveValidationGroups($groups, $form);
            }
        }

        do {
            $groups = $form->getConfig()->getOption('validation_groups');

            if (null !== $groups) {
                return self::resolveValidationGroups($groups, $form);
            }

            if (isset($this->resolvedGroups[$form])) {
                return $this->resolvedGroups[$form];
            }

            $form = $form->getParent();
        } while (null !== $form);

        return [Constraint::DEFAULT_GROUP];
    }

    /**
     * Post-processes the validation groups option for a given form.
     *
     * @param string|GroupSequence|array<string|GroupSequence>|callable $groups The validation groups
     *
     * @param-immediately-invoked-callable $groups
     *
     * @return GroupSequence|array<string|GroupSequence>|false
     */
    private static function resolveValidationGroups(string|GroupSequence|array|callable $groups, FormInterface $form): GroupSequence|array|false
    {
        if (!\is_string($groups) && \is_callable($groups)) {
            $groups = $groups($form);
        }

        // A callable may return false to skip the constraints
        if (false === $groups) {
            return false;
        }

        if ($groups instanceof GroupSequence) {
            return $groups;
        }

        return (array) $groups;
    }

    private static function isCurrentFlowStep(FormInterface $form): bool
    {
        $parent = $form->getParent();

        return $parent instanceof FormFlowInterface && $form->getName() === $parent->getCursor()->getCurrentStep();
    }

    private static function getConstraintsInGroups(array $constraints, string|array $group): array
    {
        $groups = (array) $group;

        return array_filter($constraints, static function (Constraint $constraint) use ($groups) {
            foreach ($groups as $group) {
                if (\in_array($group, $constraint->groups, true)) {
                    return true;
                }
            }

            return false;
        });
    }

    /**
     * @return Constraint[]
     */
    private function getPropertyConstraints(string $class, string $property): array
    {
        $constraints = [];
        $metadata = $this->context->getValidator()->getMetadataFor($class);

        if ($metadata instanceof ClassMetadataInterface) {
            foreach ($metadata->getPropertyMetadata($property) as $propertyMetadata) {
                $constraints = array_merge($constraints, $propertyMetadata->getConstraints());
            }
        }

        return $constraints;
    }

    /**
     * Removes the constraints that cannot be validated without the object that holds the value.
     *
     * @param Constraint[] $constraints
     *
     * @return Constraint[]
     */
    private static function removeConstraintsReadingObject(array $constraints): array
    {
        $remaining = [];

        foreach ($constraints as $constraint) {
            if (($constraint instanceof Expression || $constraint instanceof When) && ($constraint->expression instanceof \Closure || str_contains($constraint->expression, 'this'))) {
                continue;
            }

            $nested = $constraint instanceof Composite ? $constraint->getNestedConstraints() : [];
            $remainingNested = self::removeConstraintsReadingObject($nested);

            $remaining = array_merge($remaining, $nested === $remainingNested ? [$constraint] : $remainingNested);
        }

        return $remaining;
    }
}
