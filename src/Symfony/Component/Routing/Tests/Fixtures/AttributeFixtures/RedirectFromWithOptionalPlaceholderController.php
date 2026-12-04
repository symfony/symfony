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

class RedirectFromWithOptionalPlaceholderController
{
    #[Route('/blog/{page}', name: 'blog_list')]
    #[RedirectFrom('/old-blog/{page}')]
    #[RedirectFrom('/older-blog/{page?2}')]
    #[RedirectFrom('/blog-archive', keepQueryParams: true)]
    public function list(int $page = 1)
    {
    }
}
