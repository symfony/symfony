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

use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;
use Symfony\Component\Validator\Exception\UnexpectedTypeException;
use Symfony\Component\Validator\Exception\UnexpectedValueException;

/**
 * @author Yevgeniy Zholkevskiy <zhenya.zholkevskiy@gmail.com>
 */
class UniqueValidator extends ConstraintValidator
{
    /**
     * @return void
     */
    public function validate(mixed $value, Constraint $constraint)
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
        $normalizer = $this->getNormalizer($constraint);
        foreach ($value as $element) {
            $element = $normalizer($element);

            if ($fields && !(\is_array($element) && $element = $this->reduceElementKeys($fields, $element))) {
                continue;
            }

            if (null === $key = self::getIdentityKey($element)) {
                continue;
            }

            if (\array_key_exists($key, $collectionElements)) {
                $this->context->buildViolation($constraint->message)
                    ->setParameter('{{ value }}', $this->formatValue($element))
                    ->setCode(Unique::IS_NOT_UNIQUE)
                    ->addViolation();

                return;
            }
            // keep the element so that its objects keep their ids
            $collectionElements[$key] = $element;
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

    private function getNormalizer(Unique $unique): callable
    {
        if (null === $unique->normalizer) {
            return static fn ($value) => $value;
        }

        return $unique->normalizer;
    }

    private function reduceElementKeys(array $fields, array $element): array
    {
        $output = [];
        foreach ($fields as $field) {
            if (!\is_string($field)) {
                throw new UnexpectedTypeException($field, 'string');
            }
            if (\array_key_exists($field, $element)) {
                $output[$field] = $element[$field];
            }
        }

        return $output;
    }
}
