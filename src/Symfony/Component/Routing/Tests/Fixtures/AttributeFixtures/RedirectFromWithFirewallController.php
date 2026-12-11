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

class RedirectFromWithFirewallController
{
    #[Route('/api/v2/orders', name: 'api_orders', stateless: true, firewall: 'api')]
    #[RedirectFrom('/api/v1/orders', permanent: true, keepRequestMethod: true)]
    public function orders()
    {
    }
}
