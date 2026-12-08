<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Validator\Tests\Fixtures\Attribute;

use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Tests\Dummy\DummyChildGroupProvider;

#[Assert\GroupSequenceProvider(provider: DummyChildGroupProvider::class)]
class GroupProviderChildDto extends GroupProviderDto
{
    #[Assert\NotBlank(groups: ['foo'])]
    public string $company = '';

    #[Assert\NotBlank(groups: ['baz'])]
    public string $nickname = '';
}
