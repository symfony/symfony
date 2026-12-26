<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Security\Http\Tests\AccessToken;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Security\Http\AccessToken\Cas\Cas2Handler;
use Symfony\Component\Security\Http\AccessToken\OAuth2\Oauth2TokenHandler;
use Symfony\Component\Security\Http\AccessToken\Oidc\OidcTokenHandler;
use Symfony\Component\Security\Http\AccessToken\Oidc\OidcUserInfoTokenHandler;

class SensitiveParameterTest extends TestCase
{
    public function testAccessTokenIsMarkedAsSensitive()
    {
        $methodsByClass = [
            Cas2Handler::class => ['getUserBadgeFrom', 'getValidationUrl'],
            Oauth2TokenHandler::class => ['getUserBadgeFrom'],
            OidcTokenHandler::class => ['getUserBadgeFrom', 'loadAndVerifyJws', 'decryptIfNeeded'],
            OidcUserInfoTokenHandler::class => ['getUserBadgeFrom'],
        ];

        foreach ($methodsByClass as $class => $methods) {
            foreach ($methods as $method) {
                $parameter = new \ReflectionParameter([$class, $method], 'accessToken');

                self::assertNotEmpty($parameter->getAttributes(\SensitiveParameter::class), \sprintf('%s::%s() must redact its access token.', $class, $method));
            }
        }
    }
}
