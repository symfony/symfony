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
 * Stores the requests of the users who forgot their password.
 *
 * Expired requests should be kept for some time, as this allows telling a user that their token has expired.
 * It is up to the implementations to remove them afterwards.
 */
interface ResetPasswordRequestStorageInterface
{
    /**
     * Saves a request, unless another one already has the same selector.
     *
     * Parallel requests of a user have the same selector, so that only one of them is accepted.
     * Checking the selector and saving the request must then be a single atomic operation.
     *
     * @return bool Whether the request was saved
     */
    public function save(ResetPasswordRequest $request): bool;

    public function find(string $selector): ?ResetPasswordRequest;

    /**
     * Returns the last request of a user, whether it has expired or not.
     */
    public function findLatest(string $userIdentifier): ?ResetPasswordRequest;

    /**
     * Removes all the requests of a user.
     */
    public function removeAll(string $userIdentifier): void;
}
