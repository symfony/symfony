<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Bundle\SecurityBundle\DependencyInjection\Compiler;

use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Exception\InvalidArgumentException;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\Security\Core\Attribute\AsVoter;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\CallableVoter;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;

/**
 * Registers the methods and invokable classes marked with #[AsVoter] as voters.
 *
 * @internal
 */
final class RegisterCallableVotersPass implements CompilerPassInterface
{
    private const SUBJECT_BUILTIN_TYPES = ['null', 'bool', 'int', 'float', 'string', 'array', 'object'];
    private const RETURN_TYPES = ['bool', 'true', 'false', 'null', 'mixed'];

    public function process(ContainerBuilder $container): void
    {
        $marked = [];
        foreach ($container->getDefinitions() as $definition) {
            if ($definition->isAutoconfigured() && !$definition->isAbstract() && !$definition->hasTag('container.ignore_attributes') && $r = $container->getReflectionClass($definition->getClass(), false)) {
                // the voter of a service decorated by its id calls the decorator, whatever the decorator declares
                $calledRules = array_filter(self::getDecoratedRules($container, $definition), static fn ($rules) => array_any($rules, static fn ($rule) => null === $rule[3]));

                self::checkAttributesCanBeHonored($r, $marked, $calledRules);
            }
        }

        $voters = $container->findTaggedServiceIds('.security.callable_voter', true);

        foreach ($voters as $id => $tags) {
            $definition = $container->getDefinition($id);
            $decoratedRules = self::getDecoratedRules($container, $definition);
            $class = $container->getParameterBag()->resolveValue($definition->getClass());

            if (!$r = $container->getReflectionClass($class)) {
                throw new InvalidArgumentException(\sprintf('Class "%s" used for service "%s" cannot be found.', $class, $id));
            }

            if ($definition->hasTag('security.voter')) {
                throw new InvalidArgumentException(\sprintf('Cannot use "#[AsVoter]" on "%s": the service "%s" is already a voter. To set its priority, use "#[AsTaggedItem]".', $r->name, $id));
            }

            foreach ($tags as $tag) {
                $method = $tag['method'] ?? '__invoke';

                if (!$r->hasMethod($method) || !$r->getMethod($method)->isPublic()) {
                    throw new InvalidArgumentException(\sprintf('Invalid voter "%s": method "%s::%s()" does not exist or is not public.', $id, $r->name, $method));
                }

                $attributes = (array) ($tag['attributes'] ?? []);

                if (!$attributes || !array_is_list($attributes) || array_any($attributes, static fn ($attribute) => !\is_string($attribute) || '' === $attribute)) {
                    throw new InvalidArgumentException(\sprintf('The "attributes" of the voter "%s::%s()" must be a non-empty string or a non-empty list of non-empty strings.', $r->name, $method));
                }

                $reflector = $r->getMethod($method);
                $priority = $tag['priority'] ?? 0;

                foreach ($decoratedRules[$method] ?? [] as [$decoratedAttributes, $decoratedMethod, $decoratedPriority, $alias, $aliasedId]) {
                    if (!$repeated = array_intersect($attributes, $decoratedAttributes)) {
                        continue;
                    }

                    if (null !== $alias) {
                        throw new InvalidArgumentException(\sprintf('The voter "%s::%s()" repeats a rule of "%s" but decorates it through the alias "%s": the rule would still be called on the service "%s", without its decorator. Decorate the service instead of its alias.', $r->name, $method, $decoratedMethod->class, $alias, $aliasedId));
                    }

                    self::checkDecoratorRepeatsRule($reflector, $priority, $decoratedMethod, $decoratedPriority, $repeated);

                    // the voter declared by the decorated service already calls the decorator
                    $attributes = array_values(array_diff($attributes, $repeated));
                }

                if (!$attributes) {
                    continue;
                }

                if ($container->has($voterId = '.security.voter.'.$id.'.'.$method)) {
                    throw new InvalidArgumentException(\sprintf('The voter "%s::%s()" is declared twice. Mark it with "#[AsVoter]" once: on a class, the attribute declares the "__invoke()" method.', $r->name, $method));
                }

                self::checkReturnType($reflector);
                [$arguments, $subject] = self::resolveArguments($reflector);

                $callable = (new Definition(\Closure::class))->setFactory([\Closure::class, 'fromCallable']);

                if ($reflector->isStatic()) {
                    $callable->setArguments([[$r->name, $method]]);
                } else {
                    // defers building the service until the voter calls it, without making it lazy elsewhere
                    $callable->setArguments([[new Reference($id), $method]])->setLazy(true);
                }

                $container->register($voterId, CallableVoter::class)
                    ->setArguments([
                        $callable,
                        $arguments,
                        $attributes,
                        $subject ? self::getSubjectTypes($reflector, $subject) : null,
                        $r->name.'::'.$method,
                    ])
                    ->addTag('security.voter', ['priority' => $priority]);
            }
        }

        foreach ($voters as $id => $tags) {
            $container->getDefinition($id)->clearTag('.security.callable_voter');
        }
    }

    /**
     * @return array<string, list<array{list<string>, \ReflectionMethod, int, string|null, string|null}>> The security attributes, the method and the priority of each rule, and the alias that hides it from the decorator with its target, by method name
     */
    private static function getDecoratedRules(ContainerBuilder $container, Definition $definition): array
    {
        $rules = $seen = [];
        $alias = $aliasedId = null;
        while (($id = $definition->getDecoratedService()[0] ?? null) && !isset($seen[$id]) && $container->has($id)) {
            $seen[$id] = true;

            if ($container->hasAlias($id)) {
                $alias ??= $id;
                while ($container->hasAlias($id)) {
                    $id = (string) $container->getAlias($id);
                }
                $aliasedId ??= $id;
            }

            $definition = $container->getDefinition($id);

            foreach ($definition->getTag('.security.callable_voter') as $tag) {
                $method = $tag['method'] ?? '__invoke';

                if (($r = $container->getReflectionClass($definition->getClass(), false)) && $r->hasMethod($method)) {
                    $rules[$method][] = [(array) ($tag['attributes'] ?? []), $r->getMethod($method), $tag['priority'] ?? 0, $alias, $aliasedId];
                }
            }
        }

        return $rules;
    }

    private static function checkDecoratorRepeatsRule(\ReflectionMethod $method, int $priority, \ReflectionMethod $decoratedMethod, int $decoratedPriority, array $attributes): void
    {
        if ($decoratedMethod->isStatic() && $method->class !== $decoratedMethod->class) {
            throw new InvalidArgumentException(\sprintf('The voter "%s::%s()" cannot decorate "%s::%s()": a static method is called on the class that declares it, not on its decorator.', $method->class, $method->name, $decoratedMethod->class, $decoratedMethod->name));
        }

        if ($priority !== $decoratedPriority || self::getSignature($method) !== self::getSignature($decoratedMethod)) {
            throw new InvalidArgumentException(\sprintf('The voter "%s::%s()" decorates "%s::%s()" but declares "%s" with other parameters, subject types or priority: declare the same ones, or remove "#[AsVoter]" from the decorator.', $method->class, $method->name, $decoratedMethod->class, $decoratedMethod->name, implode('", "', $attributes)));
        }
    }

    /**
     * @return array{list<string>, list<string>|null} What each parameter receives, and the sorted types of the subject
     */
    private static function getSignature(\ReflectionMethod $method): array
    {
        [$arguments, $subject] = self::resolveArguments($method);

        if ($types = $subject ? self::getSubjectTypes($method, $subject) : null) {
            sort($types);
        }

        return [$arguments, $types];
    }

    /**
     * Autoconfiguration reads #[AsVoter] on the class of the service and its public methods only, so the attribute anywhere else would be silently ignored.
     *
     * @param array<string, array<\ReflectionClass|\ReflectionMethod>> $marked      What each class or interface already read declares with #[AsVoter]
     * @param array<string, mixed>                                     $calledRules The methods that the voters of the decorated services call on this class, as keys
     */
    private static function checkAttributesCanBeHonored(\ReflectionClass $class, array &$marked, array $calledRules): void
    {
        $types = $class->getInterfaces();
        for ($type = $class; $type; $type = $type->getParentClass()) {
            $types[] = $type;
        }

        foreach ($types as $type) {
            $marked[$type->name] ??= array_filter([$type, ...$type->getMethods()], static fn ($r) => ($r instanceof \ReflectionClass || $r->class === $type->name) && self::isMarked($r));

            foreach ($marked[$type->name] as $method) {
                if ($method instanceof \ReflectionClass) {
                    if (!isset($calledRules['__invoke']) && !self::isMarked($class) && !($class->hasMethod('__invoke') && self::isMarked($class->getMethod('__invoke')))) {
                        throw new InvalidArgumentException(\sprintf('The "#[AsVoter]" attribute of "%s" is not inherited: declare it on "%s" instead.', $type->name, $class->name));
                    }

                    continue;
                }

                if (!$method->isPublic()) {
                    throw new InvalidArgumentException(\sprintf('The "#[AsVoter]" attribute cannot be used on the non-public method "%s::%s()".', $method->class, $method->name));
                }

                if (!isset($calledRules[$method->name]) && !self::isMarked($class->getMethod($method->name))) {
                    if (!$method->isAbstract()) {
                        throw new InvalidArgumentException(\sprintf('The "#[AsVoter]" attribute of "%s::%s()" is not inherited by "%s::%2$s()", which overrides it: repeat it there.', $method->class, $method->name, $class->name));
                    }

                    throw new InvalidArgumentException(\sprintf('The "#[AsVoter]" attribute cannot be used on the "%s" method "%s::%s()": declare it on its implementation "%s::%s()" instead.', $type->isInterface() ? 'interface' : 'abstract', $method->class, $method->name, $class->name, $method->name));
                }
            }
        }
    }

    private static function isMarked(\ReflectionClass|\ReflectionMethod $reflector): bool
    {
        return (bool) $reflector->getAttributes(AsVoter::class, \ReflectionAttribute::IS_INSTANCEOF);
    }

    private static function checkReturnType(\ReflectionMethod $method): void
    {
        if (!$type = $method->getReturnType()) {
            return;
        }

        foreach ($type instanceof \ReflectionUnionType ? $type->getTypes() : [$type] as $namedType) {
            if (!$namedType instanceof \ReflectionNamedType || !\in_array($namedType->getName(), self::RETURN_TYPES, true)) {
                throw new InvalidArgumentException(\sprintf('The voter "%s::%s()" must return a boolean or null, "%s" declared.', $method->class, $method->name, $type));
            }
        }
    }

    /**
     * @return array{list<'attribute'|'subject'|'token'|'vote'>, \ReflectionParameter|null}
     */
    private static function resolveArguments(\ReflectionMethod $method): array
    {
        $arguments = [];
        $parameters = [];

        foreach ($method->getParameters() as $parameter) {
            $type = $parameter->getType();
            $typeName = $type instanceof \ReflectionNamedType ? $type->getName() : null;
            $typeNames = array_map('strval', $type instanceof \ReflectionUnionType || $type instanceof \ReflectionIntersectionType ? $type->getTypes() : [$typeName]);

            if ($parameter->isVariadic()) {
                throw new InvalidArgumentException(\sprintf('The parameter "$%s" of the voter "%s::%s()" cannot be variadic.', $parameter->name, $method->class, $method->name));
            }

            if ('attribute' === $parameter->name) {
                if ($type && !\in_array($typeName, ['string', 'mixed'], true)) {
                    throw new InvalidArgumentException(\sprintf('The parameter "$attribute" of the voter "%s::%s()" receives the security attribute: type it as "string" or leave it untyped.', $method->class, $method->name));
                }

                $role = 'attribute';
            } elseif (TokenInterface::class === $typeName) {
                $role = 'token';
            } elseif (Vote::class === $typeName) {
                if (!$type->allowsNull()) {
                    throw new InvalidArgumentException(\sprintf('The parameter "$%s" of the voter "%s::%s()" must allow null: type it as "?Vote", as a voter can be called without a vote.', $parameter->name, $method->class, $method->name));
                }

                $role = 'vote';
            } elseif (array_any($typeNames, static fn ($name) => is_a($name, TokenInterface::class, true))) {
                throw new InvalidArgumentException(\sprintf('The parameter "$%s" of the voter "%s::%s()" receives the token: type it as "TokenInterface" and check the class of the token in the method.', $parameter->name, $method->class, $method->name));
            } elseif (array_any($typeNames, static fn ($name) => is_a($name, Vote::class, true))) {
                throw new InvalidArgumentException(\sprintf('The parameter "$%s" of the voter "%s::%s()" receives the vote: type it as "?Vote".', $parameter->name, $method->class, $method->name));
            } else {
                $role = 'subject';
            }

            if ('subject' === $role && isset($parameters['subject'])) {
                throw new InvalidArgumentException(\sprintf('Cannot tell which of the parameters "$%s" and "$%s" of the voter "%s::%s()" is the subject: only the token, the vote and the "$attribute" can be declared next to it.', $parameters['subject']->name, $parameter->name, $method->class, $method->name));
            }

            if (isset($parameters[$role])) {
                throw new InvalidArgumentException(\sprintf('The parameters "$%s" and "$%s" of the voter "%s::%s()" both receive the "%s": declare it once.', $parameters[$role]->name, $parameter->name, $method->class, $method->name, $role));
            }

            $parameters[$role] = $parameter;
            $arguments[] = $role;
        }

        return [$arguments, $parameters['subject'] ?? null];
    }

    /**
     * @return list<string>|null
     */
    private static function getSubjectTypes(\ReflectionMethod $method, \ReflectionParameter $subject): ?array
    {
        if (!$type = $subject->getType()) {
            return null;
        }

        $types = [];
        foreach ($type instanceof \ReflectionUnionType ? $type->getTypes() : [$type] as $namedType) {
            if (!$namedType instanceof \ReflectionNamedType || ($namedType->isBuiltin() && !\in_array($namedType->getName(), ['mixed', ...self::SUBJECT_BUILTIN_TYPES], true))) {
                throw new InvalidArgumentException(\sprintf('Cannot deduce the subjects voted on by "%s::%s()" from the type of its parameter "$%s": use classes, "%s" or "mixed".', $method->class, $method->name, $subject->name, implode('", "', self::SUBJECT_BUILTIN_TYPES)));
            }

            if ('mixed' === $namedType->getName()) {
                return null;
            }

            // self and parent are relative to the declaring class, and reflection does not resolve them in every case, like in trait methods
            $types[] = $typeName = match ($namedType->getName()) {
                'self' => $method->getDeclaringClass()->name,
                'parent' => $method->getDeclaringClass()->getParentClass()->name,
                default => $namedType->getName(),
            };

            if (!$namedType->isBuiltin() && !class_exists($typeName) && !interface_exists($typeName)) {
                throw new InvalidArgumentException(\sprintf('The type "%s" of the parameter "$%s" of the voter "%s::%s()" is not a class or an interface: check its spelling and its "use" statement.', $typeName, $subject->name, $method->class, $method->name));
            }

            // PHP passes an int to a float parameter, even with strict types
            if ('float' === $typeName) {
                $types[] = 'int';
            }

            if ($namedType->allowsNull() && 'null' !== $namedType->getName()) {
                $types[] = 'null';
            }
        }

        return array_values(array_unique($types));
    }
}
