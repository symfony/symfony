<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Security\Core\Tests\Fixtures;

use Symfony\Component\Security\Core\Exception\UserNotFoundException;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Core\User\UserProviderInterface;

/**
 * @implements UserProviderInterface<ResetPasswordUser>
 */
class ResetPasswordUserProvider implements UserProviderInterface
{
    public int $loadCount = 0;

    /** @var ResetPasswordUser[] */
    public array $users;

    public function __construct(ResetPasswordUser ...$users)
    {
        $this->users = $users;
    }

    public function loadUserByIdentifier(string $identifier): UserInterface
    {
        ++$this->loadCount;

        foreach ($this->users as $user) {
            if ($identifier === $user->identifier) {
                return $user;
            }
        }

        throw new UserNotFoundException();
    }

    public function refreshUser(UserInterface $user): UserInterface
    {
        return $user;
    }

    public function supportsClass(string $class): bool
    {
        return is_a($class, ResetPasswordUser::class, true);
    }
}
