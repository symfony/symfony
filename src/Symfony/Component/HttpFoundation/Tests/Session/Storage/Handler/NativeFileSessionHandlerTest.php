<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HttpFoundation\Tests\Session\Storage\Handler;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Session\Storage\Handler\NativeFileSessionHandler;
use Symfony\Component\HttpFoundation\Session\Storage\NativeSessionStorage;

/**
 * Test class for NativeFileSessionHandler.
 *
 * @author Drak <drak@zikula.org>
 */
#[PreserveGlobalState(false)]
#[RunTestsInSeparateProcesses]
class NativeFileSessionHandlerTest extends TestCase
{
    public function testConstruct()
    {
        new NativeSessionStorage(['name' => 'TESTING'], new NativeFileSessionHandler(sys_get_temp_dir()));

        $this->assertEquals('user', \ini_get('session.save_handler'));

        $this->assertEquals(sys_get_temp_dir(), \ini_get('session.save_path'));
        $this->assertEquals('TESTING', \ini_get('session.name'));
    }

    #[DataProvider('savePathDataProvider')]
    public function testConstructSavePath($savePath, $expectedSavePath, $path)
    {
        new NativeFileSessionHandler($savePath);
        $this->assertEquals($expectedSavePath, \ini_get('session.save_path'));
        $this->assertDirectoryExists(realpath($path));

        rmdir($path);
    }

    public static function savePathDataProvider()
    {
        $dir = sys_get_temp_dir().'/sf_http-foundation_'.hash('xxh32', __FILE__);

        return [
            [$dir, $dir, $dir],
            ["5;$dir", "5;$dir", $dir],
            ["5;0600;$dir", "5;0600;$dir", $dir],
        ];
    }

    public function testConstructException()
    {
        $this->expectException(\InvalidArgumentException::class);
        new NativeFileSessionHandler('something;invalid;with;too-many-args');
    }

    public function testConstructDefault()
    {
        $path = \ini_get('session.save_path');
        new NativeSessionStorage(['name' => 'TESTING'], new NativeFileSessionHandler());

        $this->assertEquals($path, \ini_get('session.save_path'));
    }

    public function testClearDeletesSessionFiles()
    {
        $savePath = sys_get_temp_dir().'/sf_session_clear_test_'.uniqid('', true);
        mkdir($savePath, 0o777, true);

        touch($savePath.'/sess_abc123');
        touch($savePath.'/sess_def456');
        touch($savePath.'/not_a_session.txt');

        $handler = new NativeFileSessionHandler($savePath);
        $handler->clear();

        $this->assertFileDoesNotExist($savePath.'/sess_abc123');
        $this->assertFileDoesNotExist($savePath.'/sess_def456');
        $this->assertFileExists($savePath.'/not_a_session.txt');

        unlink($savePath.'/not_a_session.txt');
        rmdir($savePath);
    }

    public function testClearDeletesSymlinksButNotTheirTarget()
    {
        if ('\\' === \DIRECTORY_SEPARATOR) {
            $this->markTestSkipped('Creating symlinks requires extra privileges on Windows.');
        }

        $dir = sys_get_temp_dir().'/sf_session_clear_test_'.uniqid('', true);
        mkdir($dir.'/sessions', 0o777, true);
        mkdir($dir.'/other/subdir', 0o777, true);
        touch($dir.'/other/file.txt');

        symlink($dir.'/other/file.txt', $dir.'/sessions/sess_file_link');
        symlink($dir.'/other/subdir', $dir.'/sessions/sess_dir_link');
        symlink($dir.'/other/missing', $dir.'/sessions/sess_dangling_link');

        try {
            (new NativeFileSessionHandler($dir.'/sessions'))->clear();

            $this->assertFileExists($dir.'/other/file.txt');
            $this->assertDirectoryExists($dir.'/other/subdir');
            $this->assertFalse(is_link($dir.'/sessions/sess_file_link'));
            $this->assertFalse(is_link($dir.'/sessions/sess_dir_link'));
            $this->assertFalse(is_link($dir.'/sessions/sess_dangling_link'));
        } finally {
            @unlink($dir.'/sessions/sess_file_link');
            @unlink($dir.'/sessions/sess_dir_link');
            @unlink($dir.'/sessions/sess_dangling_link');
            @unlink($dir.'/other/file.txt');
            @rmdir($dir.'/other/subdir');
            @rmdir($dir.'/other');
            @rmdir($dir.'/sessions');
            @rmdir($dir);
        }
    }
}
