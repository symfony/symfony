<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Bridge\Doctrine\Attribute;

use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\User\UserInterface;

final class MapEntityContext
{
    public function __construct(
        private readonly ?TokenStorageInterface $tokenStorage = null,
    ) {
    }

    public function getUser(): ?UserInterface
    {
        if (!$this->tokenStorage) {
            throw new \LogicException('The current user is only available when resolving a controller argument with the SecurityBundle installed.');
        }

        return $this->tokenStorage->getToken()?->getUser();
    }
}
