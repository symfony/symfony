<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Security\Http\Tests\Authenticator\Debug;

use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Core\Exception\BadCredentialsException;
use Symfony\Component\Security\Http\Authenticator\AuthenticatorInterface;
use Symfony\Component\Security\Http\Authenticator\Debug\TraceableAuthenticator;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\SelfValidatingPassport;

class TraceableAuthenticatorTest extends TestCase
{
    public function testGetInfo()
    {
        $request = new Request();
        $passport = new SelfValidatingPassport(new UserBadge('robin', static function () {}));

        $authenticator = $this->createMock(AuthenticatorInterface::class);
        $authenticator->expects($this->once())
            ->method('supports')
            ->with($request)
            ->willReturn(true);

        $authenticator
            ->expects($this->once())
            ->method('authenticate')
            ->with($request)
            ->willReturn($passport);

        $traceable = new TraceableAuthenticator($authenticator);
        $this->assertTrue($traceable->supports($request));
        $this->assertSame($passport, $traceable->authenticate($request));
        $this->assertSame($passport, $traceable->getInfo()['passport']);
    }

    public function testGetInfoWithoutAuth()
    {
        $request = new Request();

        $authenticator = $this->createMock(AuthenticatorInterface::class);
        $authenticator->expects($this->once())
            ->method('supports')
            ->with($request)
            ->willReturn(false);

        $traceable = new TraceableAuthenticator($authenticator);
        $this->assertFalse($traceable->supports($request));
        $this->assertNull($traceable->getInfo()['passport']);
        $this->assertIsArray($traceable->getInfo()['badges']);
        $this->assertSame([], $traceable->getInfo()['badges']);
    }

    public function testGetInfoForgetsThePreviousRequest()
    {
        $authenticator = $this->createStub(AuthenticatorInterface::class);
        $authenticator->method('supports')->willReturn(true, false);
        $authenticator->method('authenticate')->willReturn(new SelfValidatingPassport(new UserBadge('robin')));

        $traceable = new TraceableAuthenticator($authenticator);
        $traceable->supports($request = new Request());
        $traceable->authenticate($request);
        $traceable->onAuthenticationFailure($request, $exception = new BadCredentialsException());

        $this->assertFalse($traceable->getInfo()['authenticated']);
        $this->assertSame($exception, $traceable->getInfo()['exception']);

        $traceable->supports(new Request());
        $info = $traceable->getInfo();

        $this->assertFalse($info['supports']);
        $this->assertNull($info['passport']);
        $this->assertNull($info['duration']);
        $this->assertNull($info['authenticated']);
        $this->assertSame([], $info['badges']);
        $this->assertNull($info['exception']);
    }
}
