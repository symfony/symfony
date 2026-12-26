<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Ldap\Tests\Security;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Ldap\Security\LdapAuthenticator;
use Symfony\Component\Ldap\Security\LdapBadge;
use Symfony\Component\Ldap\Security\LdapUserProvider;

class SensitiveParameterTest extends TestCase
{
    public function testSearchPasswordIsMarkedAsSensitive()
    {
        foreach ([LdapBadge::class, LdapAuthenticator::class, LdapUserProvider::class] as $class) {
            foreach ((new \ReflectionClass($class))->getConstructor()->getParameters() as $parameter) {
                if ('searchPassword' !== $parameter->getName()) {
                    continue;
                }

                $this->assertNotEmpty($parameter->getAttributes(\SensitiveParameter::class), \sprintf('%s::__construct() must redact its search password.', $class));

                continue 2;
            }

            $this->fail(\sprintf('%s::__construct() has no searchPassword parameter.', $class));
        }
    }
}
