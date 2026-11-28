<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\ObjectMapper\Tests\Fixtures\ClassMap;

use Symfony\Component\ObjectMapper\Attribute\Map;

#[Map(transform: [self::class, 'create'])]
class ParcelSummary
{
    #[Map(source: 'label')]
    public string $title = '';

    public bool $created = false;

    public static function create(): self
    {
        $summary = new self();
        $summary->created = true;

        return $summary;
    }
}
