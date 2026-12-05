<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Security\Http\OAuth2\ClientAuthentication;

use Symfony\Component\Security\OAuth\ClientAuthentication\ClientAuthenticationInterface as BaseClientAuthenticationInterface;

trigger_deprecation('symfony/security-http', '8.3', 'The "%s" interface is deprecated, use "%s" instead.', 'Symfony\Component\Security\Http\OAuth2\ClientAuthentication\ClientAuthenticationInterface', BaseClientAuthenticationInterface::class);

interface_exists(BaseClientAuthenticationInterface::class);

if (false) {
    /**
     * @deprecated since Symfony 8.3, use Symfony\Component\Security\OAuth\ClientAuthentication\ClientAuthenticationInterface instead
     */
    interface ClientAuthenticationInterface extends BaseClientAuthenticationInterface
    {
    }
}
