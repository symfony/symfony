<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\ObjectMapper\Tests\Fixtures\PromotedPropertiesWithInstanceHook;

use Symfony\Component\ObjectMapper\Attribute\Map;

#[Map(target: Profile::class, transform: [Profile::class, 'create'])]
class ProfileSource
{
    public string $fullName = 'Ana';
    public ?string $nickname = null;
}
