<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Security\Core\Link;

/**
 * A token to put in a link sent to a user, with its expiry time.
 */
final class LinkToken
{
    public function __construct(
        #[\SensitiveParameter] private string $token,
        private \DateTimeImmutable $expiresAt,
    ) {
    }

    /**
     * Returns the token, which only contains letters, digits, dashes and underscores.
     */
    public function getToken(): string
    {
        return $this->token;
    }

    public function getExpiresAt(): \DateTimeImmutable
    {
        return $this->expiresAt;
    }
}
