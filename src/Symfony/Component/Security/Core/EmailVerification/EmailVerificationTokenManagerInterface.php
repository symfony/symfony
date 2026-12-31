<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Security\Core\EmailVerification;

use Symfony\Component\Security\Core\EmailVerification\Exception\ExpiredEmailVerificationTokenException;
use Symfony\Component\Security\Core\EmailVerification\Exception\InvalidEmailVerificationTokenException;
use Symfony\Component\Security\Core\Link\LinkToken;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * Manages the tokens that verify the email addresses of users.
 *
 * A token must only be sent to the address it was created for, so that having it proves that the address was reached.
 */
interface EmailVerificationTokenManagerInterface
{
    /**
     * Creates a token to send to the address to verify, typically in a link by email.
     *
     * @param string   $email    The address to verify, which is not the current one of the user when they ask to change it
     * @param int|null $lifetime The number of seconds the token is valid for, or null to use the default lifetime
     */
    public function createToken(UserInterface $user, string $email, ?int $lifetime = null): LinkToken;

    /**
     * Checks that a token was created for this user and this address.
     *
     * The token stays valid until it expires, so that opening the link twice is not an error.
     * It is not valid anymore as soon as the identifier or the password of the user changes.
     *
     * @param string|null $email The address to verify, or null when the user has none, in which case no token is valid
     *
     * @throws ExpiredEmailVerificationTokenException If the token has expired
     * @throws InvalidEmailVerificationTokenException If the token is not valid for any other reason
     */
    public function validateToken(#[\SensitiveParameter] string $token, UserInterface $user, ?string $email): void;
}
