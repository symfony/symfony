<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\ObjectMapper\Tests\Fixtures\RenamedConstructorArgument;

use Symfony\Component\ObjectMapper\Attribute\Map;

#[Map(source: SourceWithoutMetadata::class)]
class CopiedPropertyTarget
{
    public function __construct(
        public string $secret = 'default',
        #[Map(source: 'secret')]
        public string $copy = 'default',
    ) {
    }
}
