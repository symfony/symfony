<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Security\OAuth\Tests\ClientAuthentication;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Security\OAuth\ClientAuthentication\SelfSignedTlsClientAuth;

class SelfSignedTlsClientAuthTest extends TestCase
{
    public function testLeavesTheRequestUntouched()
    {
        $clientAuthentication = new SelfSignedTlsClientAuth();

        $options = $clientAuthentication->authenticate('test-client-id', 'https://mtls.provider.example.com/token', ['body' => ['grant_type' => 'authorization_code']]);

        $this->assertSame(['body' => ['grant_type' => 'authorization_code']], $options);
    }

    public function testReportsItsMethod()
    {
        $this->assertSame('self_signed_tls_client_auth', (new SelfSignedTlsClientAuth())->getMethod());
    }
}
