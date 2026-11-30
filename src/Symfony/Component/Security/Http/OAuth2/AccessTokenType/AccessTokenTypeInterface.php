<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Security\Http\OAuth2\AccessTokenType;

use Symfony\Component\Security\OAuth\AccessTokenType\AccessTokenTypeInterface as BaseAccessTokenTypeInterface;

trigger_deprecation('symfony/security-http', '8.3', 'The "%s" interface is deprecated, use "%s" instead.', 'Symfony\Component\Security\Http\OAuth2\AccessTokenType\AccessTokenTypeInterface', BaseAccessTokenTypeInterface::class);

interface_exists(BaseAccessTokenTypeInterface::class);

if (false) {
    /**
     * @deprecated since Symfony 8.3, use Symfony\Component\Security\OAuth\AccessTokenType\AccessTokenTypeInterface instead
     */
    interface AccessTokenTypeInterface extends BaseAccessTokenTypeInterface
    {
    }
}
