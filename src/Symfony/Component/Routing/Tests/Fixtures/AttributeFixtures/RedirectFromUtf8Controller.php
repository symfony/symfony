<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Routing\Tests\Fixtures\AttributeFixtures;

use Symfony\Component\Routing\Attribute\RedirectFrom;
use Symfony\Component\Routing\Attribute\Route;

class RedirectFromUtf8Controller
{
    #[Route('/café', name: 'cafe', utf8: true)]
    #[RedirectFrom('/vieux-café')]
    public function cafe()
    {
    }

    #[Route('/tea', name: 'tea')]
    #[RedirectFrom('/old-tea')]
    public function tea()
    {
    }
}
