<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\ObjectMapper\Tests\Fixtures\OutgoingTransform;

use Symfony\Component\ObjectMapper\Attribute\Map;

#[Map(target: View::class, transform: [View::class, 'create'])]
class Target
{
    public string $name = '';
    public string $label = '';

    public function __construct()
    {
        $this->label = 'constructed';
    }
}
