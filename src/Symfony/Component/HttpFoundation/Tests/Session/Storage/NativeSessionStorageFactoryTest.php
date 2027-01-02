<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HttpFoundation\Tests\Session\Storage;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Storage\NativeSessionStorageFactory;

/**
 * These tests require separate processes.
 */
#[PreserveGlobalState(false)]
#[RunTestsInSeparateProcesses]
class NativeSessionStorageFactoryTest extends TestCase
{
    public function testAutoSecureFollowsEachRequest()
    {
        ini_set('session.cookie_secure', false);
        $factory = new NativeSessionStorageFactory([], null, null, true);

        $factory->createStorage(Request::create('https://example.com/'));
        $this->assertTrue((bool) \ini_get('session.cookie_secure'));

        // A long-running process (FrankenPHP worker mode, RoadRunner...) keeps ini settings between requests
        $factory->createStorage(Request::create('http://example.com/'));
        $this->assertFalse((bool) \ini_get('session.cookie_secure'));
    }

    public function testAutoSecureKeepsTheIniSettingForNonSecureRequests()
    {
        // e.g. session.cookie_secure=1 in php.ini, .user.ini or a pool configuration
        ini_set('session.cookie_secure', true);
        $factory = new NativeSessionStorageFactory([], null, null, true);

        $factory->createStorage(Request::create('http://example.com/'));
        $this->assertTrue((bool) \ini_get('session.cookie_secure'));

        $factory->createStorage(Request::create('https://example.com/'));
        $factory->createStorage(Request::create('http://example.com/'));
        $this->assertTrue((bool) \ini_get('session.cookie_secure'));
    }

    public function testCookieSecureIsLeftAloneWithoutAuto()
    {
        ini_set('session.cookie_secure', true);
        $factory = new NativeSessionStorageFactory([], null, null, false);

        $factory->createStorage(Request::create('http://example.com/'));
        $this->assertTrue((bool) \ini_get('session.cookie_secure'));
    }

    public function testCookieSecureIsLeftAloneWithoutRequest()
    {
        ini_set('session.cookie_secure', true);
        $factory = new NativeSessionStorageFactory([], null, null, true);

        $factory->createStorage(null);
        $this->assertTrue((bool) \ini_get('session.cookie_secure'));
    }

    #[DataProvider('providePrefixedNames')]
    public function testAutoSecureRemovesThePrefixOfTheNameForNonSecureRequests(string $name, string $expected)
    {
        ini_set('session.cookie_secure', false);
        $factory = new NativeSessionStorageFactory(['name' => $name], null, null, true);

        $this->assertSame($name, $factory->createStorage(Request::create('https://example.com/'))->getName());
        $this->assertSame($expected, $factory->createStorage(Request::create('http://example.com/'))->getName());
        $this->assertSame($name, $factory->createStorage(Request::create('https://example.com/'))->getName());
    }

    public static function providePrefixedNames(): iterable
    {
        yield ['__Host-SID', 'SID'];
        yield ['__Secure-SID', 'SID'];
        yield ['__Http-SID', 'SID'];
        yield ['__Host-Http-SID', 'SID'];
        yield ['__host-SID', 'SID'];
        yield ['__Host-', '__Host-'];
        yield ['__HostSID', '__HostSID'];
        yield ['X__Host-SID', 'X__Host-SID'];
        yield ['SID', 'SID'];
    }

    public function testThePrefixOfTheNameIsKeptWhenTheIniSettingMakesTheCookieSecure()
    {
        ini_set('session.cookie_secure', true);
        $factory = new NativeSessionStorageFactory(['name' => '__Host-SID'], null, null, true);

        $this->assertSame('__Host-SID', $factory->createStorage(Request::create('http://example.com/'))->getName());
    }

    public function testThePrefixOfTheNameIsKeptWithoutAuto()
    {
        $factory = new NativeSessionStorageFactory(['name' => '__Host-SID', 'cookie_secure' => true], null, null, false);

        $this->assertSame('__Host-SID', $factory->createStorage(Request::create('http://example.com/'))->getName());
    }
}
