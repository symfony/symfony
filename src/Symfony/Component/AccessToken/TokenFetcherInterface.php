<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\AccessToken;

use Symfony\Component\AccessToken\Exception\TokenFetchException;

/**
 * Fetches a token for a configured identity.
 */
interface TokenFetcherInterface
{
    /**
     * @throws TokenFetchException If the issuer fails to provide a usable access token
     */
    public function fetch(): AccessToken;
}
