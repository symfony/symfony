<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Bridge\Doctrine\ArgumentResolver\Console;

use Doctrine\Persistence\ManagerRegistry;
use Doctrine\Persistence\ObjectManager;
use Symfony\Bridge\Doctrine\ArgumentResolver\EntityValueResolverTrait;
use Symfony\Bridge\Doctrine\Attribute\MapEntity;
use Symfony\Bridge\Doctrine\Attribute\MapEntityContext;
use Symfony\Component\Console\ArgumentResolver\Exception\NearMissValueResolverException;
use Symfony\Component\Console\ArgumentResolver\ValueResolver\ValueResolverInterface;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Attribute\Reflection\ReflectionMember;
use Symfony\Component\Console\Exception\RuntimeException;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\ExpressionLanguage\ExpressionLanguage;
use Symfony\Component\String\UnicodeString;

/**
 * Resolves a Command parameter holding the #[MapEntity] attribute to an Entity.
 *
 * @author Fabien Potencier <fabien@symfony.com>
 * @author Jérémy Derussé <jeremy@derusse.com>
 * @author Robin Chalas <robin.chalas@gmail.com>
 */
final class EntityValueResolver implements ValueResolverInterface
{
    use EntityValueResolverTrait;

    public function __construct(
        private ManagerRegistry $registry,
        private readonly ?ExpressionLanguage $expressionLanguage = null,
        private readonly MapEntity $defaults = new MapEntity(),
        /** @var array<class-string, class-string> */
        private readonly array $typeAliases = [],
    ) {
    }

    public function resolve(string $argumentName, InputInterface $input, ReflectionMember $member): iterable
    {
        $isOption = false;
        if (!$inputAttribute = Argument::tryFrom($member->getMember())) {
            if (!$inputAttribute = Option::tryFrom($member->getMember())) {
                return [];
            }
            $isOption = true;
        }

        $type = $member->getType();
        if (!$type instanceof \ReflectionNamedType || ($type->isBuiltin() && 'array' !== $type->getName())) {
            return [];
        }

        $inputName = $inputAttribute->name;

        if ($isOption) {
            if ($input->hasOption($inputName) && \is_object($input->getOption($inputName))) {
                return [];
            }
        } elseif ($input->hasArgument($inputName) && \is_object($input->getArgument($inputName))) {
            return [];
        }

        // #[MapEntity] is optional
        $attribute = $member->getAttribute(MapEntity::class) ?? $this->defaults;

        $options = $attribute->withDefaults($this->defaults, $type->getName());

        if (!$options->class || $options->disabled) {
            return [];
        }

        $options->class = $this->typeAliases[$options->class] ?? $options->class;

        if (!$manager = $this->getManager($this->registry, $options->objectManager, $options->class)) {
            return [];
        }

        $message = '';
        if ($options->expr instanceof \Closure) {
            if (null === $object = $this->findViaClosure($manager, $options, $input, new MapEntityContext())) {
                $message = ' The closure returned null.';
            }
        } elseif (null !== $options->expr) {
            $variables = array_merge($input->getArguments(), $input->getOptions(), ['input' => $input]);
            if (null === $object = $this->findViaExpression($this->expressionLanguage, $manager, $options, $variables)) {
                $message = \sprintf(' The expression "%s" returned null.', $options->expr);
            }
        } elseif ('array' === $type->getName() || false === $object = $this->findById($manager, $options, $this->getIdentifier($inputName, $input, $options, $isOption))) {
            if (!$criteria = $this->getCriteria($inputName, $input, $options, $manager, $isOption)) {
                throw new NearMissValueResolverException(\sprintf('Cannot find mapping for "%s": use the #[MapEntity] attribute to configure entity resolution.', $options->class));
            }

            if ('array' === $type->getName()) {
                $object = $this->findByCriteria($manager, $options, $criteria);
            } else {
                $object = $this->findOneByCriteria($manager, $options, $criteria);
            }
        }

        if (null === $object && !$member->isNullable()) {
            throw new RuntimeException($options->message ?? \sprintf('"%s" object not found by "%s".%s', $options->class, self::class, $message));
        }

        return [$object];
    }

    private function getIdentifier(string $inputName, InputInterface $input, MapEntity $options, bool $isOption): mixed
    {
        [$has, $get] = self::getInputAccessors($input, $isOption);

        if (\is_array($options->id)) {
            $id = [];
            foreach ($options->id as $field) {
                if (str_contains($field, '%s')) {
                    $field = \sprintf($field, $inputName);
                }

                $fieldName = (new UnicodeString($field))->kebab()->toString();

                if (!$has($fieldName)) {
                    return $options->stripNull ? false : null;
                }

                $id[$field] = $get($fieldName);
            }

            return $id;
        }

        if ($options->id) {
            $idName = (new UnicodeString($options->id))->kebab()->toString();

            return $has($idName) ? $get($idName) : ($options->stripNull ? false : null);
        }

        if ($has($inputName)) {
            $value = $get($inputName);
            if (\is_array($value)) {
                return false;
            }

            return $value ?? ($options->stripNull ? false : null);
        }

        if (!$isOption && $input->hasArgument('id')) {
            return $input->getArgument('id') ?? ($options->stripNull ? false : null);
        }

        return false;
    }

    private function getCriteria(string $inputName, InputInterface $input, MapEntity $options, ObjectManager $manager, bool $isOption): array
    {
        [$has, $get] = self::getInputAccessors($input, $isOption);
        $mapping = $options->mapping;

        if (!$mapping && $has($inputName) && \is_array($criteria = $get($inputName))) {
            foreach ($options->exclude ?? [] as $exclude) {
                unset($criteria[$exclude]);
            }

            if ($options->stripNull) {
                $criteria = array_filter($criteria, static fn ($value) => null !== $value);
            }

            return $criteria;
        }

        if (!$mapping) {
            return [];
        }

        if (array_is_list($mapping)) {
            /** @var list<string> $list */
            $list = $mapping;
            $mapping = array_combine($list, $list);
        }

        $values = [];
        foreach (array_keys($mapping) as $attribute) {
            $attributeName = (new UnicodeString($attribute))->kebab()->toString();
            if ($has($attributeName)) {
                $values[$attribute] = $get($attributeName);
            }
        }

        return $this->buildCriteriaFromMapping($manager, $options, $mapping, $values);
    }

    /**
     * Looks up inputs of the same kind as the parameter first, then inputs of the other kind.
     *
     * @return array{\Closure(string): bool, \Closure(string): mixed}
     */
    private static function getInputAccessors(InputInterface $input, bool $isOption): array
    {
        $has = static fn (string $name): bool => $input->hasArgument($name) || $input->hasOption($name);

        if ($isOption) {
            return [$has, static fn (string $name): mixed => $input->hasOption($name) ? $input->getOption($name) : $input->getArgument($name)];
        }

        return [$has, static fn (string $name): mixed => $input->hasArgument($name) ? $input->getArgument($name) : $input->getOption($name)];
    }
}
