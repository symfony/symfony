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

#[Route(host: '{tenant}.example.com')]
class RedirectFromConstrainedRouteController
{
    #[Route('/item/{id<\d+>}', name: 'item', options: ['foo' => 'bar'], methods: ['GET'], schemes: ['https'], condition: "request.headers.get('User-Agent') matches '/firefox/i'")]
    #[RedirectFrom('/old-item/{id}')]
    public function item()
    {
    }
}
