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

#[Map(ProfileView::class)]
#[Map(null, ProfileInput::class)]
class Profile
{
    #[Map('name', null, null, 'strtoupper')]
    public string $firstName = '';
}
