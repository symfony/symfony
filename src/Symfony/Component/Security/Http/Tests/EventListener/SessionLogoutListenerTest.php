<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Security\Http\Tests\EventListener;

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\NativeSessionStorage;
use Symfony\Component\Security\Http\Event\LogoutEvent;
use Symfony\Component\Security\Http\EventListener\SessionLogoutListener;

class SessionLogoutListenerTest extends TestCase
{
    private ?string $savePath = null;

    protected function tearDown(): void
    {
        if (null === $this->savePath) {
            return;
        }

        session_write_close();
        \array_map('unlink', glob($this->savePath.'/*'));
        rmdir($this->savePath);
        $this->savePath = null;
    }

    public function testOnLogoutIfHasNoSession()
    {
        $request = $this->createMock(Request::class);
        $request->method('hasSession')->willReturn(false);
        $request->expects($this->never())->method('getSession');

        $sessionLogoutListener = new SessionLogoutListener();
        $sessionLogoutListener->onLogout(new LogoutEvent($request, null));
    }

    public function testOnLogoutMigratesTheSessionWhenItIsNotInvalidated()
    {
        $session = $this->createMock(Session::class);
        $session->expects($this->never())->method('invalidate');
        $session->expects($this->once())->method('migrate')->with(true);

        $request = new Request();
        $request->setSession($session);

        $sessionLogoutListener = new SessionLogoutListener(false);
        $sessionLogoutListener->onLogout(new LogoutEvent($request, null));
    }

    public function testOnLogoutIfHasSession()
    {
        $session = $this->createMock(Session::class);
        $session->expects($this->once())->method('invalidate');

        $request = new Request();
        $request->setSession($session);

        $sessionLogoutListener = new SessionLogoutListener();
        $sessionLogoutListener->onLogout(new LogoutEvent($request, null));
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testOnLogoutDestroysASessionThatWasSaved()
    {
        ini_set('session.save_handler', 'files');
        ini_set('session.save_path', $this->savePath = sys_get_temp_dir().'/sf_session_logout');

        if (!is_dir($this->savePath)) {
            mkdir($this->savePath);
        }

        $session = new Session(new NativeSessionStorage());
        $session->set('foo', 'bar');
        $session->save();
        $id = $session->getId();

        $session = new Session(new NativeSessionStorage());
        $session->setId($id);
        $session->start();
        $session->save();

        $request = new Request();
        $request->cookies->set($session->getName(), $id);
        $request->setSession($session);

        (new SessionLogoutListener())->onLogout(new LogoutEvent($request, null));

        $this->assertFileDoesNotExist($this->savePath.'/sess_'.$id);
    }
}
