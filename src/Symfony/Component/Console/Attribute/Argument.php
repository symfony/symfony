<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Console\Attribute;

use Symfony\Component\Console\Attribute\Reflection\DocBlockTypeResolver;
use Symfony\Component\Console\Attribute\Reflection\ReflectionMember;
use Symfony\Component\Console\Completion\CompletionInput;
use Symfony\Component\Console\Completion\CompletionSuggestions;
use Symfony\Component\Console\Completion\Suggestion;
use Symfony\Component\Console\Exception\LogicException;
use Symfony\Component\Console\Input\File\InputFileType;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\String\UnicodeString;

#[\Attribute(\Attribute::TARGET_PARAMETER | \Attribute::TARGET_PROPERTY)]
class Argument
{
    public string $description;
    public mixed $default = null;
    public array|\Closure $suggestedValues;

    /**
     * @internal
     *
     * @var string|class-string<\BackedEnum>
     */
    public string $typeName = '';
    private ?int $mode = null;
    private ?InteractiveAttributeInterface $interactiveAttribute = null;
    private array $possibleValues = [];

    /**
     * Represents a console command <argument> definition.
     *
     * If unset, the `name` value will be inferred from the parameter definition.
     *
     * @param string|(callable():string)                                                                        $description     The description of the argument, displayed with the help page
     * @param array<string|Suggestion>|callable(CompletionInput, CompletionSuggestions):list<string|Suggestion> $suggestedValues The values used for input completion
     *
     * @stable-parameter-names
     */
    public function __construct(
        string|callable $description = '',
        public string $name = '',
        array|callable $suggestedValues = [],
    ) {
        $this->description = \is_string($description) ? $description : $description();
        $this->suggestedValues = \is_callable($suggestedValues) ? $suggestedValues(...) : $suggestedValues;
    }

    /**
     * @internal
     */
    public static function tryFrom(\ReflectionParameter|\ReflectionProperty $member): ?self
    {
        $reflection = new ReflectionMember($member);

        if (!$self = $reflection->getAttribute(self::class)) {
            return null;
        }

        $type = $reflection->getType();
        $name = $reflection->getName();

        if (!$type instanceof \ReflectionNamedType) {
            throw new LogicException(\sprintf('The %s "$%s" of "%s" must have a named type. Untyped, Union or Intersection types are not supported for command arguments.', $reflection->getMemberName(), $name, $reflection->getSourceName()));
        }

        $self->typeName = $type->getName();

        if (!$self->name) {
            $self->name = (new UnicodeString($name))->kebab();
        }

        $self->default = $reflection->hasDefaultValue() ? $reflection->getDefaultValue() : null;

        $isOptional = $reflection->hasDefaultValue() || $reflection->isNullable() || $reflection->isVariadic();
        $self->mode = $isOptional ? InputArgument::OPTIONAL : InputArgument::REQUIRED;
        if ('array' === $self->typeName || $reflection->isVariadic()) {
            $self->mode |= InputArgument::IS_ARRAY;
        }

        if (\is_array($self->suggestedValues) && !\is_callable($self->suggestedValues) && 2 === \count($self->suggestedValues) && ($instance = $reflection->getSourceThis()) && $instance::class === $self->suggestedValues[0] && \is_callable([$instance, $self->suggestedValues[1]])) {
            // In case that the callback is declared as a static method `[Foo::class, 'methodName']` - yet it is not callable,
            // while non-static method `[Foo $instance, 'methodName']` would be callable, we transform the callback on the fly into a non-static version.
            $self->suggestedValues = [$instance, $self->suggestedValues[1]];
        }

        if (is_subclass_of($self->typeName, \BackedEnum::class)) {
            $self->possibleValues = array_column($self->typeName::cases(), 'value');
        } elseif ('array' === $self->typeName && null !== ($itemClass = DocBlockTypeResolver::resolveArrayItemClass($member)) && is_subclass_of($itemClass, \BackedEnum::class)) {
            $self->possibleValues = array_column($itemClass::cases(), 'value');
        }

        if (!$self->suggestedValues) {
            $self->suggestedValues = $self->possibleValues;
        }

        if (!$self->suggestedValues && (InputFileType::isInputFile($reflection) || InputFileType::isInputFileCollection($reflection))) {
            $self->suggestedValues = static function (CompletionInput $input, CompletionSuggestions $suggestions): array {
                $suggestions->suggestPaths();

                return [];
            };
        }

        $self->interactiveAttribute = Ask::tryFrom($member, $self->name) ?? AskChoice::tryFrom($member, $self->name);

        // A variadic argument is optional at the CLI but, like an array argument, collects
        // values until an empty answer, so it stays compatible with an interactive attribute.
        if ($self->interactiveAttribute && $isOptional && !$reflection->isVariadic()) {
            throw new LogicException(\sprintf('The %s "$%s" argument of "%s" cannot be both interactive and optional.', $reflection->getMemberName(), $self->name, $reflection->getSourceName()));
        }

        return $self;
    }

    /**
     * @internal
     */
    public function toInputArgument(): InputArgument
    {
        $suggestedValues = \is_callable($this->suggestedValues) ? ($this->suggestedValues)(...) : $this->suggestedValues;
        $description = $this->possibleValues ? ('' !== $this->description ? $this->description.' ' : '').'[possible values: '.implode(', ', $this->possibleValues).']' : $this->description;

        return new InputArgument($this->name, $this->mode, $description, $this->default, $suggestedValues);
    }

    /**
     * @internal
     */
    public static function toInt(string $value): ?int
    {
        if (!is_numeric($value)) {
            return null;
        }

        $number = $value + 0;

        if (\is_int($number)) {
            return $number;
        }

        return false !== strpbrk($value, '.eE') && \PHP_INT_MIN <= $number && $number < \PHP_INT_MAX && floor($number) === $number ? (int) $number : null;
    }

    /**
     * @internal
     *
     * @param class-string<\BackedEnum> $typeName
     */
    public static function resolveBackedEnum(string $typeName, string|int $value): ?\BackedEnum
    {
        if (\is_string($value) && is_numeric($value) && ($backingType = (new \ReflectionEnum($typeName))->getBackingType()) instanceof \ReflectionNamedType && 'int' === $backingType->getName()) {
            if (null === $value = self::toInt($value)) {
                return null;
            }
        }

        try {
            return $typeName::tryFrom($value);
        } catch (\TypeError) {
            return null;
        }
    }

    /**
     * @internal
     */
    public function getInteractiveAttribute(): ?InteractiveAttributeInterface
    {
        return $this->interactiveAttribute;
    }

    /**
     * @internal
     */
    public function isRequired(): bool
    {
        return InputArgument::REQUIRED === (InputArgument::REQUIRED & $this->mode);
    }
}
