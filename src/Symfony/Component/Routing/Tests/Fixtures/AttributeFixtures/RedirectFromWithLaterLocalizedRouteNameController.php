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

class RedirectFromWithLaterLocalizedRouteNameController
{
    #[Route('/home', name: 'home')]
    #[RedirectFrom('/index', name: 'about')]
    public function home()
    {
    }

    #[Route(['en' => '/about', 'fr' => '/a-propos'], name: 'about')]
    public function about()
    {
    }
}
