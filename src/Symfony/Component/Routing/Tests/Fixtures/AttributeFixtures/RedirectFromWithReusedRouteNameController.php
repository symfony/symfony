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

class RedirectFromWithReusedRouteNameController
{
    #[Route('/v1/items', name: 'items')]
    public function legacyList()
    {
    }

    #[Route('/v2/items', name: 'items')]
    #[RedirectFrom('/old-items')]
    public function list()
    {
    }
}
