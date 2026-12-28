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

/**
 * Thrown when a reset password token was valid, but is used too late.
 */
class ExpiredResetPasswordTokenException extends InvalidResetPasswordTokenException
{
    public function getMessageKey(): string
    {
        return 'Password reset link has expired.';
    }
}
