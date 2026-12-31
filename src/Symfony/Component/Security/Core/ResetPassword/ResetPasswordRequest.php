<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Security\Core\ResetPassword;

/**
 * What is stored about a reset password token.
 *
 * The token cannot be computed from it.
 */
final class ResetPasswordRequest
{
    /**
     * @param string $selector    The public part of the token, that identifies the request
     * @param string $hash        The signature that covers the secret part of the token
     * @param int    $requestedAt The time of the request as a unix timestamp
     * @param int    $expiresAt   The expiry time as a unix timestamp
     */
    public function __construct(
        public readonly string $selector,
        public readonly string $userIdentifier,
        public readonly string $hash,
        public readonly int $requestedAt,
        public readonly int $expiresAt,
    ) {
    }
}
