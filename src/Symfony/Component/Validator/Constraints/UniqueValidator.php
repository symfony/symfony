<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Validator\Constraints;

use Symfony\Component\PropertyAccess\Exception\AccessException;
use Symfony\Component\PropertyAccess\PropertyAccess;
use Symfony\Component\PropertyAccess\PropertyAccessorInterface;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;
use Symfony\Component\Validator\Exception\LogicException;
use Symfony\Component\Validator\Exception\UnexpectedTypeException;
use Symfony\Component\Validator\Exception\UnexpectedValueException;

/**
 * @author Yevgeniy Zholkevskiy <zhenya.zholkevskiy@gmail.com>
 */
class UniqueValidator extends ConstraintValidator
{
    public function __construct(
        private ?PropertyAccessorInterface $propertyAccessor = null,
    ) {
    }

    public function validate(mixed $value, Constraint $constraint): void
    {
        if (!$constraint instanceof Unique) {
            throw new UnexpectedTypeException($constraint, Unique::class);
        }

        $fields = (array) $constraint->fields;

        if (null === $value) {
            return;
        }

        if (!\is_array($value) && !$value instanceof \IteratorAggregate) {
            throw new UnexpectedValueException($value, 'array|IteratorAggregate');
        }

        $collectionElements = [];
        $instants = [];
        $normalizer = $constraint->normalizer;
        foreach ($value as $index => $element) {
            if (null !== $normalizer) {
                $element = $normalizer($element);
            }

            if ($fields && !((\is_array($element) || \is_object($element)) && $element = $this->reduceElementKeys($fields, $element))) {
                continue;
            }

            if (\is_string($element)) {
                $key = 's'.$element;
            } elseif (\is_int($element)) {
                $key = $element;
            } else {
                $element = self::canonicalizeDateTimes($element, $instants);

                if (null === $key = self::getIdentityKey($element)) {
                    continue;
                }
            }

            if (!\array_key_exists($key, $collectionElements)) {
                // keep the element so that its objects keep their ids
                $collectionElements[$key] = $element;
                continue;
            }

            $violationBuilder = $this->context->buildViolation($constraint->message)
                ->setParameter('{{ value }}', $this->formatValue($element))
                ->setCode(Unique::IS_NOT_UNIQUE);

            if (!$constraint->stopOnFirstError || null !== $constraint->errorPath) {
                $violationBuilder->atPath("[$index]".(null !== $constraint->errorPath ? ".{$constraint->errorPath}" : ''));
            }

            $violationBuilder->addViolation();

            if ($constraint->stopOnFirstError) {
                return;
            }
        }
    }

    /**
     * Returns a key that two values share if and only if they are identical (===).
     *
     * Returns null for values holding NAN, as they are identical to no other value.
     */
    private static function getIdentityKey(mixed $value): ?string
    {
        if (\is_array($value)) {
            $key = '[';
            foreach ($value as $k => $v) {
                if (null === $v = self::getIdentityKey($v)) {
                    return null;
                }
                $key .= serialize($k).$v;
            }

            return $key.']';
        }

        if (\is_object($value)) {
            return 'o'.spl_object_id($value).';';
        }

        if (\is_float($value)) {
            // 0.0 and -0.0 are identical
            return is_nan($value) ? null : 'd'.pack('E', 0.0 === $value ? 0.0 : $value);
        }

        if (null === $value || \is_scalar($value)) {
            return serialize($value);
        }

        return 'r'.(int) $value.';';
    }

    private function reduceElementKeys(array $fields, array|object $element): array
    {
        $output = [];
        $elementAsArray = null;
        foreach ($fields as $field) {
            if (!\is_string($field)) {
                throw new UnexpectedTypeException($field, 'string');
            }

            if (\is_array($element)) {
                if (\array_key_exists($field, $element)) {
                    $output[$field] = $element[$field];
                    continue;
                }
            } elseif (property_exists($element, $field)) {
                $elementAsArray ??= (array) $element;
                if (\array_key_exists($field, $elementAsArray)) {
                    $output[$field] = $elementAsArray[$field];
                    continue;
                }
            }

            // A getter can change properties that will be read next.
            $elementAsArray = null;
            try {
                $output[$field] = $this->getPropertyAccessor()->getValue($element, $field);
            } catch (AccessException) {
                // fields are optional
            }
        }

        return $output;
    }

    private function getPropertyAccessor(): PropertyAccessorInterface
    {
        if (!class_exists(PropertyAccess::class)) {
            throw new LogicException('Property path requires symfony/property-access package to be installed. Try running "composer require symfony/property-access".');
        }

        return $this->propertyAccessor ??= PropertyAccess::createPropertyAccessor();
    }

    /**
     * Replaces date-time objects by the first one seen for the same instant, so that === finds them identical.
     */
    private static function canonicalizeDateTimes(mixed $value, array &$instants): mixed
    {
        if ($value instanceof \DateTimeInterface) {
            return $instants[$value->format('U.u')] ??= $value;
        }

        if (\is_array($value)) {
            foreach ($value as $key => $item) {
                if ($item !== $canonical = self::canonicalizeDateTimes($item, $instants)) {
                    $value[$key] = $canonical;
                }
            }
        }

        return $value;
    }
}
