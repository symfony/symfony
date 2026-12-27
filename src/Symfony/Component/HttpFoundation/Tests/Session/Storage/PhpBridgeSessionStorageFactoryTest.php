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

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Storage\PhpBridgeSessionStorageFactory;

/**
 * These tests require separate processes.
 */
#[PreserveGlobalState(false)]
#[RunTestsInSeparateProcesses]
class PhpBridgeSessionStorageFactoryTest extends TestCase
{
    public function testAutoSecureFollowsEachRequest()
    {
        ini_set('session.cookie_secure', false);
        $factory = new PhpBridgeSessionStorageFactory(null, null, true);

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
        $factory = new PhpBridgeSessionStorageFactory(null, null, true);

        $factory->createStorage(Request::create('http://example.com/'));
        $this->assertTrue((bool) \ini_get('session.cookie_secure'));

        $factory->createStorage(Request::create('https://example.com/'));
        $factory->createStorage(Request::create('http://example.com/'));
        $this->assertTrue((bool) \ini_get('session.cookie_secure'));
    }

    public function testCookieSecureIsLeftAloneWithoutAuto()
    {
        ini_set('session.cookie_secure', true);
        $factory = new PhpBridgeSessionStorageFactory(null, null, false);

        $factory->createStorage(Request::create('http://example.com/'));
        $this->assertTrue((bool) \ini_get('session.cookie_secure'));
    }

    public function testCookieSecureIsLeftAloneWithoutRequest()
    {
        ini_set('session.cookie_secure', true);
        $factory = new PhpBridgeSessionStorageFactory(null, null, true);

        $factory->createStorage(null);
        $this->assertTrue((bool) \ini_get('session.cookie_secure'));
    }
}
