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
 * Converts the name of a property to the name it has in the stream.
 *
 * Names are converted when the code is generated, not when a value is read or written.
 */
interface NameConverterInterface
{
    /**
     * @param class-string $className
     */
    public function convert(string $propertyName, string $className): string;
}
