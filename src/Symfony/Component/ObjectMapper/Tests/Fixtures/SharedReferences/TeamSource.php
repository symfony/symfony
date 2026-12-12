<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\ObjectMapper\Tests\Fixtures\SharedReferences;

use Symfony\Component\ObjectMapper\Attribute\Map;
use Symfony\Component\ObjectMapper\Transform\MapCollection;

#[Map(target: Team::class)]
class TeamSource
{
    /** @var MemberSource[] */
    #[Map(transform: new MapCollection())]
    public array $members = [];

    public function __construct(
        public string $name,
    ) {
    }
}
