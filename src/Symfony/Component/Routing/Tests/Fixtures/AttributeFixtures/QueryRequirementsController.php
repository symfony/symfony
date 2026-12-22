<?php

namespace Symfony\Component\Routing\Tests\Fixtures\AttributeFixtures;

use Symfony\Component\Routing\Attribute\Route;

#[Route('/legacy', requirements: ['_query' => ['app' => 'legacy']])]
final class QueryRequirementsController
{
    #[Route('/index.php', name: 'products', requirements: ['_query' => ['page' => 'products']])]
    public function products(): void
    {
    }

    #[Route('/index.php', name: 'home')]
    public function home(): void
    {
    }

    #[Route('/index.php', name: 'modern_products', requirements: ['_query' => ['app' => 'modern', 'page' => 'products']])]
    public function modernProducts(): void
    {
    }
}
