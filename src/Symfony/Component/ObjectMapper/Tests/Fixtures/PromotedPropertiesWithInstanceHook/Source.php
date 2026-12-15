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

#[Map(target: Target::class, transform: [Target::class, 'create'])]
#[Map(target: TargetWithSetter::class, transform: [TargetWithSetter::class, 'create'])]
#[Map(target: TargetReturnedAsIs::class, transform: [TargetReturnedAsIs::class, 'returnAsIs'])]
class Source
{
    public string $id = 'source-id';
    public string $name = 'Ana';
    public string $nickname = 'ana';
    public string $email = 'ana@example.com';

    #[Map(if: false)]
    public string $role = 'admin';
}
