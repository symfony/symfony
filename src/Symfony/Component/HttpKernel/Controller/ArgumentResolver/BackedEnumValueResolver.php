<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HttpKernel\Controller\ArgumentResolver;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Controller\ValueResolverInterface;
use Symfony\Component\HttpKernel\ControllerMetadata\ArgumentMetadata;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Attempt to resolve backed enum cases from request attributes, for a route path parameter,
 * leading to a 404 Not Found if the attribute value isn't a valid backing value for the enum type.
 *
 * @author Maxime Steinhausser <maxime.steinhausser@gmail.com>
 */
final class BackedEnumValueResolver implements ValueResolverInterface
{
    public function resolve(Request $request, ArgumentMetadata $argument): iterable
    {
        // is_subclass_of() would try to autoload a class named like the built-in type
        if (\in_array($argument->getType(), ['int', 'float', 'string', 'bool', 'array'], true) || !is_subclass_of($argument->getType(), \BackedEnum::class)) {
            return [];
        }

        if ($argument->isVariadic()) {
            // only target route path parameters, which cannot be variadic.
            return [];
        }

        $name = $argument->getName();

        // do not support if no value can be resolved at all
        // letting the \Symfony\Component\HttpKernel\Controller\ArgumentResolver\DefaultValueResolver be used
        // or \Symfony\Component\HttpKernel\Controller\ArgumentResolver fail with a meaningful error.
        if (!$request->attributes->has($name)) {
            return [];
        }

        if (null === $value = $request->attributes->get($name)) {
            return [null];
        }

        if ($value instanceof \BackedEnum) {
            return [$value];
        }

        /** @var class-string<\BackedEnum> $type */
        $type = $argument->getType();

        if (!\is_int($value) && !\is_string($value)) {
            throw new NotFoundHttpException(\sprintf('Could not resolve the "%s $%s" controller argument: expecting an int or string, got "%s".', $type, $name, get_debug_type($value)));
        }

        if (\is_string($value) && is_numeric($value) && 'int' === (new \ReflectionEnum($type))->getBackingType()->getName()) {
            if (!\is_int($intValue = $value + 0) || !preg_match('/^[+-]?\d+$/D', $value)) {
                throw new NotFoundHttpException(\sprintf('Could not resolve the "%s $%s" controller argument: "%s" is not a valid backing value for enum "%s".', $type, $name, $value, $type));
            }

            $value = $intValue;
        }

        try {
            return [$type::from($value)];
        } catch (\ValueError|\TypeError $e) {
            throw new NotFoundHttpException(\sprintf('Could not resolve the "%s $%s" controller argument: ', $type, $name).$e->getMessage(), $e);
        }
    }
}
