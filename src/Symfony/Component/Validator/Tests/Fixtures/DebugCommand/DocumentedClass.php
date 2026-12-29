<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Validator\Tests\Fixtures\DebugCommand;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * This class has the word "class" in its description.
 */
#[Assert\Expression(
    'true',
    payload: \stdClass::class
)]
class DocumentedClass
{
    #[Assert\NotBlank]
    public string $name;
}
