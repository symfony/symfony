<?php

namespace Symfony\Component\Routing\Tests\Fixtures\AttributeFixtures;

use Symfony\Component\Routing\Attribute\Route;

class InvokableMethodWithEnvController
{
    #[Route(path: '/show', name: 'show')]
    public function show()
    {
    }

    #[Route(path: '/invoke', name: 'invoke', env: 'some-env')]
    public function __invoke()
    {
    }
}
