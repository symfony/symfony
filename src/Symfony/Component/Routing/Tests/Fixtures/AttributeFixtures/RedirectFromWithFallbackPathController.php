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

class RedirectFromWithFallbackPathController
{
    #[Route(['en' => '/about-us', 'nl' => '/over-ons', '/about-us'], name: 'about_us')]
    #[RedirectFrom('/{_locale}/company')]
    #[RedirectFrom('/{_locale}/company-info', ignoreAttributes: ['ref'], keepQueryParams: true)]
    #[RedirectFrom('/{_locale}/our-company', ignoreAttributes: ['_locale'])]
    public function about()
    {
    }
}
