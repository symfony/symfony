<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Security\Core\EmailVerification\Exception;

use Symfony\Component\HttpKernel\Attribute\WithHttpStatus;
use Symfony\Component\Security\Core\Exception\RuntimeException;

/**
 * Thrown when an email verification token is malformed, or was created for another user or another address.
 */
#[WithHttpStatus(404)]
class InvalidEmailVerificationTokenException extends RuntimeException
{
    /**
     * Returns the message to show to the user, to be translated with the "security" domain.
     */
    public function getMessageKey(): string
    {
        return 'Invalid email verification link.';
    }
}
