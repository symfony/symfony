<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Security\OAuth\Exception;

/**
 * Thrown when a token response holds no access token the client can use.
 *
 * @author Florent Morselli <florent.morselli@spomky-labs.com>
 */
class InvalidTokenResponseException extends \RuntimeException implements ExceptionInterface
{
}
