<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Form\Util;

use Symfony\Component\Form\FormInterface;
use Symfony\Component\PropertyInfo\Extractor\ReflectionExtractor;
use Symfony\Component\PropertyInfo\PropertyWriteInfo;

/**
 * Derives "empty_data" from the type of the property a field is mapped to, when it refuses null.
 *
 * Since "empty_data" is view data, the guess is expressed in view space and is
 * restricted to types that map a scalar to a single control.
 *
 * @internal
 */
final class EmptyDataGuesser
{
    private ReflectionExtractor $writeInfoExtractor;

    /** @var array<string, string|bool|\Closure|null> */
    private array $guesses = [];

    public function __construct()
    {
        // the same extractor as PropertyAccessor, so that the guess follows what it will write to
        $this->writeInfoExtractor = new ReflectionExtractor(['set'], null, null, false);
    }

    /**
     * @return string|bool|\Closure|null The value to use as "empty_data", or null when nothing can be guessed
     */
    public function guess(string $class, string $property): string|bool|\Closure|null
    {
        // the guess does not depend on the form type, so a class and a property are enough to identify it
        $key = $class.'::'.$property;

        if (\array_key_exists($key, $this->guesses)) {
            return $this->guesses[$key];
        }

        $writeTargetType = $this->getWriteTargetType($class, $property);

        if (!$writeTargetType instanceof \ReflectionNamedType || $writeTargetType->allowsNull()) {
            return $this->guesses[$key] = null;
        }

        return $this->guesses[$key] = match ($writeTargetType->getName()) {
            'string' => '',
            // unlike an empty string, zero is not blank for the validator, so a property that is still null is left as is
            'int', 'float' => $this->isNullByDefault($class, $property) ? static fn (FormInterface $form): ?string => null === $form->getData() ? null : '0' : '0',
            'bool' => false,
            default => null,
        };
    }

    /**
     * Resolves the type of the target that the mapped value is written to.
     *
     * Only a publicly writable mutator method or property is a write target, or the constructor argument of a promoted readonly property.
     * The type of an accessor or of another constructor argument says nothing about what the value is written through.
     */
    private function getWriteTargetType(string $class, string $property): ?\ReflectionType
    {
        $writeInfo = $this->writeInfoExtractor->getWriteInfo($class, $property, [
            'enable_getter_setter_extraction' => true,
            'enable_constructor_extraction' => false,
            'enable_adder_remover_extraction' => false,
        ]);

        if (null === $writeInfo) {
            return null;
        }

        try {
            // PropertyWriteInfo names the target without describing it, so the target is reflected here
            $target = match ($writeInfo->getType()) {
                PropertyWriteInfo::TYPE_METHOD => (new \ReflectionMethod($class, $writeInfo->getName()))->getParameters()[0] ?? null,
                PropertyWriteInfo::TYPE_PROPERTY => new \ReflectionProperty($class, $writeInfo->getName()),
                default => null,
            };
        } catch (\ReflectionException) {
            return null;
        }

        // the visibility is carried by the write info only, the target does not tell whether it can be written to
        if (null === $target || PropertyWriteInfo::VISIBILITY_PUBLIC !== $writeInfo->getVisibility()) {
            return $this->getPromotedReadonlyPropertyType($class, $property);
        }

        if ($target instanceof \ReflectionProperty) {
            $target = $target->getHook(\PropertyHookType::Set)?->getParameters()[0] ?? $target;
        }

        return $target->getType();
    }

    /**
     * Resolves the type of a promoted readonly property, which the form writes to through the constructor.
     */
    private function getPromotedReadonlyPropertyType(string $class, string $property): ?\ReflectionType
    {
        $property = $this->getProperty($class, $property);

        return $property?->isPromoted() && $property->isReadOnly() ? $property->getType() : null;
    }

    /**
     * Tells whether the property accepts null and starts with it, although its mutator refuses null.
     */
    private function isNullByDefault(string $class, string $property): bool
    {
        if (!$property = $this->getProperty($class, $property)) {
            return false;
        }

        if ($property->isPromoted()) {
            $parameter = new \ReflectionParameter([$property->class, '__construct'], $property->name);

            return $parameter->allowsNull() && (!$parameter->isDefaultValueAvailable() || null === $parameter->getDefaultValue());
        }

        return ($property->getType()?->allowsNull() ?? true) && null === $property->getDefaultValue();
    }

    private function getProperty(string $class, string $property): ?\ReflectionProperty
    {
        try {
            $reflector = new \ReflectionClass($class);
            // a child class does not list the private properties of its parent classes
            while (!$reflector->hasProperty($property) && $reflector->getParentClass()) {
                $reflector = $reflector->getParentClass();
            }

            return $reflector->getProperty($property);
        } catch (\ReflectionException) {
            return null;
        }
    }
}
