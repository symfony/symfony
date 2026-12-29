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
use Symfony\Component\PropertyAccess\Exception\NoSuchPropertyException;
use Symfony\Component\PropertyAccess\Exception\UnexpectedTypeException as PropertyAccessUnexpectedTypeException;
use Symfony\Component\PropertyAccess\PropertyAccess;
use Symfony\Component\PropertyAccess\PropertyAccessorInterface;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;
use Symfony\Component\Validator\Exception\ConstraintDefinitionException;
use Symfony\Component\Validator\Exception\UnexpectedTypeException;
use Symfony\Component\Validator\Exception\UnexpectedValueException;

/**
 * Compares the value and the data as lowercase, NFC normalized code points, like the "patterns" algorithm of {@see PasswordStrengthValidator}.
 *
 * Data shorter than three code points is ignored: a given string of three random lowercase letters appears in less
 * than 0.1% of random 15-letter passwords, two letters in about 2%. An email address also counts by its local part.
 *
 * @author Florent Morselli <florent.morselli@spomky-labs.com>
 */
final class NoRestrictedDataValidator extends ConstraintValidator
{
    private const MIN_LENGTH = 3;

    public function __construct(
        private ?PropertyAccessorInterface $propertyAccessor = null,
    ) {
    }

    public function validate(#[\SensitiveParameter] mixed $value, Constraint $constraint): void
    {
        if (!$constraint instanceof NoRestrictedData) {
            throw new UnexpectedTypeException($constraint, NoRestrictedData::class);
        }

        if (null === $value || '' === $value) {
            return;
        }

        if (!\is_string($value) && !$value instanceof \Stringable) {
            throw new UnexpectedValueException($value, 'string');
        }

        $value = self::normalize((string) $value);

        foreach ($this->getRestrictedData($constraint) as $data) {
            $data = self::normalize($data);
            $candidates = [$data];

            if (false !== $at = strrpos($data, '@')) {
                $candidates[] = substr($data, 0, $at);
            }

            foreach ($candidates as $candidate) {
                if (mb_strlen($candidate, 'UTF-8') >= self::MIN_LENGTH && str_contains($value, $candidate)) {
                    $this->context->buildViolation($constraint->message)
                        ->setCode(NoRestrictedData::RESTRICTED_DATA_ERROR)
                        ->addViolation();

                    return;
                }
            }
        }
    }

    /**
     * Null and uninitialized properties are ignored, and so is every property path when there is no validated object.
     *
     * @return iterable<string>
     */
    private function getRestrictedData(NoRestrictedData $constraint): iterable
    {
        yield from $constraint->words;

        if (!$constraint->propertyPaths || null === $object = $this->context->getObject()) {
            return;
        }

        foreach ($constraint->propertyPaths as $propertyPath) {
            try {
                $data = $this->getPropertyAccessor()->getValue($object, $propertyPath);
            } catch (NoSuchPropertyException $e) {
                throw new ConstraintDefinitionException(\sprintf('Invalid property path "%s" provided to "%s" constraint: ', $propertyPath, get_debug_type($constraint)).$e->getMessage(), 0, $e);
            } catch (AccessException|PropertyAccessUnexpectedTypeException) {
                continue;
            }

            if (\is_scalar($data) || $data instanceof \Stringable) {
                yield (string) $data;
            }
        }
    }

    private function getPropertyAccessor(): PropertyAccessorInterface
    {
        return $this->propertyAccessor ??= PropertyAccess::createPropertyAccessor();
    }

    private static function normalize(#[\SensitiveParameter] string $value): string
    {
        if (class_exists(\Normalizer::class) && false !== $normalized = \Normalizer::normalize($value)) {
            $value = $normalized;
        }

        return mb_strtolower($value, 'UTF-8');
    }
}
