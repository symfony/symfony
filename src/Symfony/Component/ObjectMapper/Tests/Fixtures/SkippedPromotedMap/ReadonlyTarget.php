<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\ObjectMapper\Tests\Fixtures\SkippedPromotedMap;

class ReadonlyTarget
{
    public function __construct(
        public readonly string $value = 'default',
    ) {
    }
}
