<?php

namespace Symfony\Component\Routing\Tests\Fixtures\AttributeFixtures;

use Symfony\Component\Routing\Attribute\Route;

class UnlocalizedActionController
{
    #[Route('/dashboard', name: 'dashboard')]
    public function dashboard(): void
    {
    }

    #[Route('/.well-known/jwks.json', name: 'public_jwks', locale: false)]
    public function jwks(): void
    {
    }
}
