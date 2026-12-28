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

use Symfony\Component\Security\Core\Link\LinkToken;
use Symfony\Component\Security\Core\ResetPassword\Exception\ExpiredResetPasswordTokenException;
use Symfony\Component\Security\Core\ResetPassword\Exception\InvalidResetPasswordTokenException;
use Symfony\Component\Security\Core\ResetPassword\Exception\TooManyResetPasswordRequestsException;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * Manages the tokens that let users who forgot their password choose a new one.
 */
interface ResetPasswordTokenManagerInterface
{
    /**
     * Creates a token to send to the user, typically in a link by email.
     *
     * The previous tokens of the user stay valid, so that nobody can break a link that was already sent by asking for another one.
     *
     * @param int|null $lifetime The number of seconds the token is valid for, or null to use the default lifetime
     *
     * @throws TooManyResetPasswordRequestsException If the user asked for another token too recently
     */
    public function createToken(UserInterface $user, ?int $lifetime = null): LinkToken;

    /**
     * Returns the user a token was created for.
     *
     * The token stays valid, so that it can be checked before showing a form and again when the form is submitted.
     * It is not valid anymore as soon as the password of the user changes.
     *
     * @throws ExpiredResetPasswordTokenException If the token has expired
     * @throws InvalidResetPasswordTokenException If the token is not valid for any other reason
     */
    public function validateToken(#[\SensitiveParameter] string $token): UserInterface;

    /**
     * Removes all the tokens of a user, who can then ask for a new one right away.
     */
    public function removeTokens(UserInterface $user): void;
}
