<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Console\ArgumentResolver\ValueResolver;

use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\MapInput;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Attribute\Reflection\ReflectionMember;
use Symfony\Component\Console\Exception\InputValidationFailedException;
use Symfony\Component\Console\Input\File\InputFileType;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Uid\AbstractUid;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * Resolves the value of a input argument/option to an object holding the #[MapInput] attribute.
 *
 * @author Yonel Ceruto <open@yceruto.dev>
 * @author Robin Chalas <robin.chalas@gmail.com>
 */
final class MapInputValueResolver implements ValueResolverInterface
{
    public function __construct(
        private readonly ValueResolverInterface $builtinTypeResolver,
        private readonly ValueResolverInterface $backedEnumResolver,
        private readonly ValueResolverInterface $dateTimeResolver,
        private readonly ?ValidatorInterface $validator = null,
        private readonly ?ValueResolverInterface $inputFileResolver = null,
        private readonly ?ValueResolverInterface $uidResolver = null,
    ) {
    }

    public function resolve(string $argumentName, InputInterface $input, ReflectionMember $member): iterable
    {
        if (!$attribute = MapInput::tryFrom($member->getMember())) {
            return [];
        }

        $instance = $this->resolveMapInput($attribute, $input);
        $violations = $this->validator?->validate($instance, null, $attribute->validationGroups) ?? [];

        if (!\count($violations)) {
            return [$instance];
        }

        $map = $this->buildPropertyToInputMap($attribute);
        $messages = [];
        foreach ($violations as $violation) {
            $path = $violation->getPropertyPath();
            $label = $map[$path] ?? $path;
            $messages[] = $label.': '.$violation->getMessage();
        }

        throw new InputValidationFailedException(implode("\n", $messages), $violations);
    }

    private function resolveMapInput(MapInput $mapInput, InputInterface $input): object
    {
        $instance = $mapInput->getClass()->newInstanceWithoutConstructor();

        foreach ($mapInput->getDefinition() as $name => $spec) {
            // ignore required arguments that are not set yet (may happen in interactive mode)
            if ($spec instanceof Argument && $spec->isRequired() && \in_array($input->getArgument($spec->name), [null, []], true)) {
                continue;
            }

            $property = $mapInput->getClass()->getProperty($name);
            $property->setValue($instance, match (true) {
                $spec instanceof Argument => $this->resolveArgumentSpec($spec, $property, $input),
                $spec instanceof Option => $this->resolveOptionSpec($spec, $property, $input),
                $spec instanceof MapInput => $this->resolveMapInput($spec, $input),
            });
        }

        return $instance;
    }

    /**
     * @return array<string, string>
     */
    private function buildPropertyToInputMap(MapInput $mapInput, string $prefix = ''): array
    {
        $map = [];
        foreach ($mapInput->getDefinition() as $propertyName => $spec) {
            $path = $prefix.$propertyName;
            $map[$path] = match (true) {
                $spec instanceof Argument => $spec->name,
                $spec instanceof Option => '--'.$spec->name,
                default => $path,
            };
            if ($spec instanceof MapInput) {
                $map += $this->buildPropertyToInputMap($spec, $path.'.');
            }
        }

        return $map;
    }

    private function resolveArgumentSpec(Argument $argument, \ReflectionProperty $property, InputInterface $input): mixed
    {
        $member = new ReflectionMember($property);

        if ($this->inputFileResolver && (InputFileType::isInputFile($member) || InputFileType::isInputFileCollection($member))) {
            return iterator_to_array($this->inputFileResolver->resolve($property->name, $input, $member))[0] ?? null;
        }

        if ($enums = iterator_to_array($this->backedEnumResolver->resolve($property->name, $input, new ReflectionMember($property)))) {
            return $enums[0];
        }

        if (is_a($argument->typeName, \DateTimeInterface::class, true)) {
            return iterator_to_array($this->dateTimeResolver->resolve($property->name, $input, new ReflectionMember($property)))[0] ?? null;
        }

        if ($this->uidResolver && is_subclass_of($argument->typeName, AbstractUid::class)) {
            return iterator_to_array($this->uidResolver->resolve($property->name, $input, new ReflectionMember($property)))[0] ?? null;
        }

        return iterator_to_array($this->builtinTypeResolver->resolve($property->name, $input, new ReflectionMember($property)))[0] ?? null;
    }

    private function resolveOptionSpec(Option $option, \ReflectionProperty $property, InputInterface $input): mixed
    {
        $member = new ReflectionMember($property);

        if ($this->inputFileResolver && (InputFileType::isInputFile($member) || InputFileType::isInputFileCollection($member))) {
            return iterator_to_array($this->inputFileResolver->resolve($property->name, $input, $member))[0] ?? null;
        }

        if ($enums = iterator_to_array($this->backedEnumResolver->resolve($property->name, $input, new ReflectionMember($property)))) {
            return $enums[0];
        }

        if (is_a($option->typeName, \DateTimeInterface::class, true)) {
            return iterator_to_array($this->dateTimeResolver->resolve($property->name, $input, new ReflectionMember($property)))[0] ?? null;
        }

        if ($this->uidResolver && is_subclass_of($option->typeName, AbstractUid::class)) {
            return iterator_to_array($this->uidResolver->resolve($property->name, $input, new ReflectionMember($property)))[0] ?? null;
        }

        return iterator_to_array($this->builtinTypeResolver->resolve($property->name, $input, new ReflectionMember($property)))[0] ?? null;
    }
}
