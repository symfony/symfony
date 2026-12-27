<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HttpClient\Internal;

use Symfony\Component\HttpClient\Exception\InvalidArgumentException;
use Symfony\Component\HttpClient\Response\StreamableInterface;

/**
 * Casts the values of an array body the same way for all clients and decorators.
 *
 * @internal
 */
final class ArrayBodyCaster
{
    /**
     * Turns objects into arrays of their properties or into strings, and streams into what $onStream returns.
     *
     * @param \Closure(resource): mixed $onStream Called with each stream, including the ones created from StreamableInterface values
     */
    public static function cast(array $body, \Closure $onStream, ?\SplObjectStorage $parents = null): array
    {
        $result = [];
        foreach ($body as $key => $v) {
            if (\is_array($v)) {
                if (null !== \ReflectionReference::fromArrayElement($body, $key)) {
                    // Let PHP reject recursive arrays before descending into a reference.
                    array_walk_recursive($v, static function () {});
                }
                $v = self::cast($v, $onStream, $parents);
            } elseif (\is_resource($v) || $v instanceof StreamableInterface) {
                $v = $onStream($v instanceof StreamableInterface ? $v->toStream(false) : $v);
            } elseif (\is_object($v)) {
                if ($vars = get_object_vars($v)) {
                    $parents ??= new \SplObjectStorage();
                    if (isset($parents[$v])) {
                        throw new InvalidArgumentException(\sprintf('Circular reference to "%s" in the request body.', $v::class));
                    }

                    $parents[$v] = true;
                    $vars = self::cast($vars, $onStream, $parents);
                    unset($parents[$v]);
                    $v = $vars;
                } elseif ($v instanceof \Stringable) {
                    $v = (string) $v;
                } else {
                    $v = [];
                }
            }
            $result[$key] = $v;
        }

        return $result;
    }
}
