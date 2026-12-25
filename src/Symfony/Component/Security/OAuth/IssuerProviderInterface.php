<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Security\OAuth;

/**
 * Gives the issuer identifier of an authorization server (RFC 8414, Section 2).
 *
 * It is read each time it is needed, so an implementation may fetch it.
 *
 * @author Florent Morselli <florent.morselli@spomky-labs.com>
 */
interface IssuerProviderInterface
{
    public function getIssuer(): string;
}
