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

class RedirectFromWithSeveralRoutesInAnotherEnvController
{
    #[Route('/one', name: 'one', env: 'prod')]
    #[Route('/two', name: 'two', env: 'prod')]
    #[RedirectFrom('/old')]
    public function action()
    {
    }
}
