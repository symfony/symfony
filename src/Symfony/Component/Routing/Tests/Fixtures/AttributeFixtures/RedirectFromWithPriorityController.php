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

class RedirectFromWithPriorityController
{
    #[Route('/blog/{slug}', name: 'blog_show')]
    public function show()
    {
    }

    #[Route('/blog/list', name: 'blog_list', priority: 2)]
    #[RedirectFrom('/blog/all')]
    public function list()
    {
    }
}
