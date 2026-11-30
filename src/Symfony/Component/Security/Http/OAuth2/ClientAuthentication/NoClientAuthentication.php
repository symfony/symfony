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

use Symfony\Component\Security\OAuth\ClientAuthentication\NoClientAuthentication as BaseNoClientAuthentication;

trigger_deprecation('symfony/security-http', '8.3', 'The "%s" class is deprecated, use "%s" instead.', 'Symfony\Component\Security\Http\OAuth2\ClientAuthentication\NoClientAuthentication', BaseNoClientAuthentication::class);

class_exists(BaseNoClientAuthentication::class);

if (false) {
    /**
     * @deprecated since Symfony 8.3, use Symfony\Component\Security\OAuth\ClientAuthentication\NoClientAuthentication instead
     */
    class NoClientAuthentication
    {
    }
}
