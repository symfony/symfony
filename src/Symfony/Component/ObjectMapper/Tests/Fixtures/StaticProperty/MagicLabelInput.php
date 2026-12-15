<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\ObjectMapper\Tests\Fixtures\StaticProperty;

use Symfony\Component\ObjectMapper\Attribute\Map;

#[Map(target: Label::class)]
class MagicLabelInput
{
    public static string $prefix = 'v1';

    public function __get(string $name): mixed
    {
        return 'from-magic';
    }
}
