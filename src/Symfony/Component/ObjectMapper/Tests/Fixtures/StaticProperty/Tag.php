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

#[Map(source: TagInput::class)]
class Tag
{
    #[Map(source: 'version')]
    public string $name = 'none';
}
