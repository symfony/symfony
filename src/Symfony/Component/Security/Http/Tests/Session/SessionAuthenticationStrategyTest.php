<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Security\Http\Tests\Session;

use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Symfony\Component\HttpFoundation\Session\Storage\NativeSessionStorage;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Csrf\TokenStorage\ClearableTokenStorageInterface;
use Symfony\Component\Security\Http\Session\SessionAuthenticationStrategy;

class SessionAuthenticationStrategyTest extends TestCase
{
    private $savePath;

    public function testSessionIsNotChanged()
    {
        $request = $this->getRequest();
        $request->expects($this->never())->method('getSession');

        $strategy = new SessionAuthenticationStrategy(SessionAuthenticationStrategy::NONE);
        $strategy->onAuthentication($request, $this->createMock(TokenInterface::class));
    }

    public function testUnsupportedStrategy()
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Invalid session authentication strategy "foo"');
        $request = $this->getRequest();
        $request->expects($this->never())->method('getSession');

        $strategy = new SessionAuthenticationStrategy('foo');
        $strategy->onAuthentication($request, $this->createMock(TokenInterface::class));
    }

    public function testSessionIsMigrated()
    {
        $session = $this->createMock(SessionInterface::class);
        $session->expects($this->once())->method('migrate')->with($this->equalTo(true));

        $strategy = new SessionAuthenticationStrategy(SessionAuthenticationStrategy::MIGRATE);
        $strategy->onAuthentication($this->getRequest($session), $this->createMock(TokenInterface::class));
    }

    public function testSessionIsInvalidated()
    {
        $session = $this->createMock(SessionInterface::class);
        $session->expects($this->once())->method('invalidate');

        $strategy = new SessionAuthenticationStrategy(SessionAuthenticationStrategy::INVALIDATE);
        $strategy->onAuthentication($this->getRequest($session), $this->createMock(TokenInterface::class));
    }

    public function testCsrfTokensAreCleared()
    {
        $session = $this->createMock(SessionInterface::class);
        $session->expects($this->once())->method('migrate')->with($this->equalTo(true));

        $csrfStorage = $this->createMock(ClearableTokenStorageInterface::class);
        $csrfStorage->expects($this->once())->method('clear');

        $strategy = new SessionAuthenticationStrategy(SessionAuthenticationStrategy::MIGRATE, $csrfStorage);
        $strategy->onAuthentication($this->getRequest($session), $this->createMock(TokenInterface::class));
    }

    /**
     * @dataProvider provideNativeSessionCases
     *
     * @runInSeparateProcess
     *
     * @preserveGlobalState disabled
     */
    public function testNativeSessionIdIsChanged(string $strategy, string $state)
    {
        ini_set('session.save_handler', 'files');
        ini_set('session.save_path', $this->savePath = sys_get_temp_dir().'/sf_session_strategy');

        if (!is_dir($this->savePath)) {
            mkdir($this->savePath);
        }

        $session = new Session(new NativeSessionStorage());
        $session->set('foo', 'bar');
        $session->save();
        $id = $session->getId();

        $session = new Session(new NativeSessionStorage());
        $session->setId($id);

        if ('saved' === $state) {
            $session->start();
            $session->save();
        } elseif ('opened by PHP' === $state) {
            session_start();
        }

        $strategy = new SessionAuthenticationStrategy($strategy);
        $strategy->onAuthentication($this->getRequest($session), $this->createMock(TokenInterface::class));

        $this->assertNotSame($id, $session->getId());
        $this->assertFileDoesNotExist($this->savePath.'/sess_'.$id);
    }

    public static function provideNativeSessionCases(): iterable
    {
        foreach ([SessionAuthenticationStrategy::MIGRATE, SessionAuthenticationStrategy::INVALIDATE] as $strategy) {
            yield $strategy.', not read' => [$strategy, 'not read'];
            yield $strategy.', saved' => [$strategy, 'saved'];
            yield $strategy.', opened by PHP' => [$strategy, 'opened by PHP'];
        }
    }

    protected function tearDown(): void
    {
        if (null === $this->savePath) {
            return;
        }

        session_write_close();
        array_map('unlink', glob($this->savePath.'/*'));
        rmdir($this->savePath);
        $this->savePath = null;
    }

    private function getRequest($session = null)
    {
        $request = $this->createMock(Request::class);

        if (null !== $session) {
            $request->expects($this->any())->method('getSession')->willReturn($session);
        }

        return $request;
    }
}
