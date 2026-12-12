<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\ObjectMapper\Tests\Fixtures\OutgoingTransform;

class View
{
    public string $name = '';

    public static function create(mixed $value, object $source, ?object $target): self
    {
        return new self();
    }
}
