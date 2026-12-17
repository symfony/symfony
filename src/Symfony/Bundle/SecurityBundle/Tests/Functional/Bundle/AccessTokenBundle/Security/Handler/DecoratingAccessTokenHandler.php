<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Bundle\SecurityBundle\Tests\Functional\Bundle\AccessTokenBundle\Security\Handler;

use Symfony\Component\Security\Http\AccessToken\AccessTokenHandlerInterface;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;

// does not implement reset() on purpose: decorators of resettable handlers often don't
final class DecoratingAccessTokenHandler implements AccessTokenHandlerInterface
{
    public function __construct(
        private readonly AccessTokenHandlerInterface $inner,
    ) {
    }

    public function getUserBadgeFrom(string $accessToken): UserBadge
    {
        return $this->inner->getUserBadgeFrom($accessToken);
    }
}
