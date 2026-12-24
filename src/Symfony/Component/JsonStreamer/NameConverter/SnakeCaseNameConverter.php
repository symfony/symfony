<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\JsonStreamer\NameConverter;

/**
 * Converts camelCase property names to snake_case.
 */
final class SnakeCaseNameConverter implements NameConverterInterface
{
    public function convert(string $propertyName, string $className): string
    {
        return strtolower(preg_replace('/[A-Z]/', '_\\0', lcfirst($propertyName)));
    }
}
