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

class RedirectFromLocaleController
{
    #[Route(['en' => '/about', 'fr' => '/a-propos'], name: 'about')]
    #[RedirectFrom('/about-us', keepQueryParams: true)]
    public function about()
    {
    }

    #[Route('/privacy', name: 'privacy')]
    #[RedirectFrom('/{_locale}/privacy-policy', permanent: true)]
    public function privacy()
    {
    }

    #[Route('/{_locale}/terms', name: 'terms')]
    #[RedirectFrom('/{_locale}/conditions')]
    public function terms()
    {
    }
}
