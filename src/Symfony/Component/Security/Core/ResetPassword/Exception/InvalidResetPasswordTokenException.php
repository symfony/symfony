<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Security\Core\ResetPassword\Exception;

use Symfony\Component\HttpKernel\Attribute\WithHttpStatus;
use Symfony\Component\Security\Core\Exception\RuntimeException;

/**
 * Thrown when a reset password token is malformed, unknown, or not valid anymore for its user.
 */
#[WithHttpStatus(404)]
class InvalidResetPasswordTokenException extends RuntimeException
{
    /**
     * Returns the message to show to the user, to be translated with the "security" domain.
     */
    public function getMessageKey(): string
    {
        return 'Invalid or already used password reset link.';
    }
}
