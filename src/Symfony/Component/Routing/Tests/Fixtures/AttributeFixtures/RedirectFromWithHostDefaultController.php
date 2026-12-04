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

#[Route(host: '{tenant}.example.com', defaults: ['tenant' => 'www'])]
class RedirectFromWithHostDefaultController
{
    #[Route('/new', name: 'new')]
    #[RedirectFrom('/old')]
    public function action()
    {
    }
}
