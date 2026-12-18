<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Security\Http;

use Symfony\Component\HttpFoundation\ParameterBag;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\PropertyAccess\Exception\AccessException;
use Symfony\Component\PropertyAccess\Exception\InvalidArgumentException;
use Symfony\Component\PropertyAccess\Exception\UnexpectedTypeException;
use Symfony\Component\PropertyAccess\PropertyAccess;
use Symfony\Component\PropertyAccess\PropertyAccessorInterface;

/**
 * @internal
 */
final class ParameterBagUtils
{
    private static PropertyAccessorInterface $propertyAccessor;

    /**
     * Returns a "parameter" value.
     *
     * Paths like foo[bar] will be evaluated to find deeper items in nested data structures.
     *
     * @throws InvalidArgumentException when the given path is malformed
     */
    public static function getParameterBagValue(ParameterBag $parameters, string $path): mixed
    {
        if (false === $pos = strpos($path, '[')) {
            return $parameters->all()[$path] ?? null;
        }

        $root = substr($path, 0, $pos);

        if (null === $value = $parameters->all()[$root] ?? null) {
            return null;
        }

        return self::readPath($value, substr($path, $pos));
    }

    /**
     * Returns a request "parameter" value.
     *
     * Paths like foo[bar] will be evaluated to find deeper items in nested data structures.
     *
     * @throws InvalidArgumentException when the given path is malformed
     */
    public static function getRequestParameterValue(Request $request, string $path, array $parameters = []): mixed
    {
        $get = static fn ($path) => $request->attributes->get($path) ?? $request->query->all()[$path] ?? (!\in_array($request->getMethod(), ['GET', 'HEAD'], true) ? $request->request->all()[$path] ?? null : null);

        if (false === $pos = strpos($path, '[')) {
            return $parameters[$path] ?? $get($path);
        }

        $root = substr($path, 0, $pos);

        if (null === $value = $parameters[$root] ?? $get($root)) {
            return null;
        }

        $subPath = substr($path, $pos);
        $value = self::readPath($value, $subPath);

        if (null === $value && isset($parameters[$root]) && null !== $value = $get($root)) {
            $value = self::readPath($value, $subPath);
        }

        return $value;
    }

    private static function readPath(mixed $value, string $path): mixed
    {
        // a scalar sent where the path expects a nested structure, e.g. "foo=1" for "foo[bar]"
        if (!\is_array($value) && !\is_object($value)) {
            return null;
        }

        self::$propertyAccessor ??= PropertyAccess::createPropertyAccessor();

        try {
            return self::$propertyAccessor->getValue($value, $path);
        } catch (AccessException|UnexpectedTypeException) {
            return null;
        }
    }
}
