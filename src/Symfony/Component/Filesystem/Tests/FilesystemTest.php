<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Filesystem\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Depends;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\IgnoreDeprecations;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use Symfony\Component\Filesystem\Exception\InvalidArgumentException;
use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Component\Filesystem\Path;
use Symfony\Component\Filesystem\Tests\Fixtures\MockStream\TakenNamesStream;
use Symfony\Component\Process\PhpExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * Test class for Filesystem.
 */
class FilesystemTest extends FilesystemTestCase
{
    #[\PHPUnit\Framework\Attributes\TestWith([false])]
    #[\PHPUnit\Framework\Attributes\TestWith([''])]
    public function testCopyReportsRemoteReadFailure(string|false $failure)
    {
        if (!\ini_get('allow_url_fopen')) {
            $this->markTestSkipped('URL wrappers are disabled.');
        }

        $wrapper = new class extends Fixtures\MockStream\MockStream {
            public static string|false $failure;
            private bool $started = false;

            public function stream_read(int $count): string|false
            {
                if ($this->started) {
                    return self::$failure;
                }

                $this->started = true;

                return 'partial';
            }

            public function stream_eof(): bool
            {
                return false;
            }

            public function stream_stat(): array
            {
                return [];
            }
        };
        $wrapper::$failure = $failure;
        stream_wrapper_register('failedcopy', $wrapper::class, \STREAM_IS_URL);

        try {
            $this->expectException(IOException::class);
            $this->expectExceptionMessage('Failed to copy');
            $this->filesystem->copy('failedcopy://host/export', $this->workspace.'/export');
        } finally {
            stream_wrapper_unregister('failedcopy');
        }
    }

    public function testCopyCreatesNewFile()
    {
        $sourceFilePath = $this->workspace.\DIRECTORY_SEPARATOR.'copy_source_file';
        $targetFilePath = $this->workspace.\DIRECTORY_SEPARATOR.'copy_target_file';

        file_put_contents($sourceFilePath, 'SOURCE FILE');

        $this->filesystem->copy($sourceFilePath, $targetFilePath);

        $this->assertFileExists($targetFilePath);
        $this->assertStringEqualsFile($targetFilePath, 'SOURCE FILE');
    }

    public function testCopyOntoItselfKeepsTheContent()
    {
        $filePath = $this->workspace.\DIRECTORY_SEPARATOR.'copy_same_file';

        file_put_contents($filePath, 'SOURCE FILE');

        $this->filesystem->copy($filePath, $filePath, true);

        $this->assertStringEqualsFile($filePath, 'SOURCE FILE');
    }

    public function testCopyOntoItselfThroughASymlinkKeepsTheContent()
    {
        $this->markAsSkippedIfSymlinkIsMissing();

        $filePath = $this->workspace.\DIRECTORY_SEPARATOR.'copy_same_file';
        $symlinkPath = $this->workspace.\DIRECTORY_SEPARATOR.'copy_same_file_symlink';

        file_put_contents($filePath, 'SOURCE FILE');
        $this->filesystem->symlink($filePath, $symlinkPath);

        $this->filesystem->copy($filePath, $symlinkPath, true);
        $this->filesystem->copy($symlinkPath, $filePath, true);

        $this->assertStringEqualsFile($filePath, 'SOURCE FILE');
    }

    public function testCopyOntoItselfThroughAHardlinkKeepsTheContent()
    {
        $this->markAsSkippedIfLinkIsMissing();

        $filePath = $this->workspace.\DIRECTORY_SEPARATOR.'copy_same_file';
        $hardlinkPath = $this->workspace.\DIRECTORY_SEPARATOR.'copy_same_file_hardlink';

        file_put_contents($filePath, 'SOURCE FILE');
        $this->filesystem->hardlink($filePath, $hardlinkPath);

        $this->filesystem->copy($filePath, $hardlinkPath, true);

        $this->assertStringEqualsFile($filePath, 'SOURCE FILE');
    }

    public function testMirrorOntoItselfKeepsTheContent()
    {
        $directory = $this->workspace.\DIRECTORY_SEPARATOR.'mirror_same_directory';
        mkdir($directory);
        file_put_contents($directory.\DIRECTORY_SEPARATOR.'file.txt', 'SOURCE FILE');

        $this->filesystem->mirror($directory, $directory, null, ['override' => true]);

        $this->assertStringEqualsFile($directory.\DIRECTORY_SEPARATOR.'file.txt', 'SOURCE FILE');
    }

    public function testCopyFails()
    {
        $this->expectException(IOException::class);
        $sourceFilePath = $this->workspace.\DIRECTORY_SEPARATOR.'copy_source_file';
        $targetFilePath = $this->workspace.\DIRECTORY_SEPARATOR.'copy_target_file';

        $this->filesystem->copy($sourceFilePath, $targetFilePath);
    }

    public function testCopyUnreadableFileFails()
    {
        $this->expectException(IOException::class);
        // skip test on Windows; PHP can't easily set file as unreadable on Windows
        if ('\\' === \DIRECTORY_SEPARATOR) {
            $this->markTestSkipped('This test cannot run on Windows.');
        }

        if (!getenv('USER') || 'root' === getenv('USER')) {
            $this->markTestSkipped('This test will fail if run under superuser');
        }

        $sourceFilePath = $this->workspace.\DIRECTORY_SEPARATOR.'copy_source_file';
        $targetFilePath = $this->workspace.\DIRECTORY_SEPARATOR.'copy_target_file';

        file_put_contents($sourceFilePath, 'SOURCE FILE');

        // make sure target cannot be read
        $this->filesystem->chmod($sourceFilePath, 0o222);

        $this->filesystem->copy($sourceFilePath, $targetFilePath);
    }

    public function testCopyOverridesExistingFileIfModified()
    {
        $sourceFilePath = $this->workspace.\DIRECTORY_SEPARATOR.'copy_source_file';
        $targetFilePath = $this->workspace.\DIRECTORY_SEPARATOR.'copy_target_file';

        file_put_contents($sourceFilePath, 'SOURCE FILE');
        file_put_contents($targetFilePath, 'TARGET FILE');
        touch($targetFilePath, time() - 1000);

        $this->filesystem->copy($sourceFilePath, $targetFilePath);

        $this->assertFileExists($targetFilePath);
        $this->assertStringEqualsFile($targetFilePath, 'SOURCE FILE');
    }

    #[RequiresPhpExtension('pcntl')]
    #[RequiresPhpExtension('posix')]
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testCopyRetriesAfterAPartialWrite()
    {
        $source = $this->workspace.'/source';
        $target = $this->workspace.'/target';
        file_put_contents($source, str_repeat('a', 131072));
        touch($source, time() - 100);

        pcntl_signal(\SIGXFSZ, \SIG_IGN);
        if (!posix_setrlimit(\POSIX_RLIMIT_FSIZE, 65536, \POSIX_RLIMIT_INFINITY)) {
            $this->markTestSkipped('Cannot limit the size of files.');
        }

        try {
            $this->filesystem->copy($source, $target);
            $this->fail('The incomplete copy should have failed.');
        } catch (IOException $e) {
            // since PHP 8.6, stream_copy_to_stream() doesn't tell why a write failed
            $this->assertStringContainsString(\PHP_VERSION_ID < 80600 ? 'bytes copied): stream_copy_to_stream(): Write of ' : 'bytes copied).', $e->getMessage());
            $this->assertLessThan(filesize($source), filesize($target));
        } finally {
            posix_setrlimit(\POSIX_RLIMIT_FSIZE, \POSIX_RLIMIT_INFINITY, \POSIX_RLIMIT_INFINITY);
        }

        $this->filesystem->copy($source, $target);

        $this->assertSame(filesize($source), filesize($target));
        $this->assertFileEquals($source, $target);
        $this->assertSame(filemtime($source), filemtime($target));
    }

    public function testCopyDoesNotOverrideExistingFileByDefault()
    {
        $sourceFilePath = $this->workspace.\DIRECTORY_SEPARATOR.'copy_source_file';
        $targetFilePath = $this->workspace.\DIRECTORY_SEPARATOR.'copy_target_file';

        file_put_contents($sourceFilePath, 'SOURCE FILE');
        file_put_contents($targetFilePath, 'TARGET FILE');

        // make sure both files have the same modification time
        $modificationTime = time() - 1000;
        touch($sourceFilePath, $modificationTime);
        touch($targetFilePath, $modificationTime);

        $this->filesystem->copy($sourceFilePath, $targetFilePath);

        $this->assertFileExists($targetFilePath);
        $this->assertStringEqualsFile($targetFilePath, 'TARGET FILE');
    }

    public function testCopyOverridesExistingFileIfForced()
    {
        $sourceFilePath = $this->workspace.\DIRECTORY_SEPARATOR.'copy_source_file';
        $targetFilePath = $this->workspace.\DIRECTORY_SEPARATOR.'copy_target_file';

        file_put_contents($sourceFilePath, 'SOURCE FILE');
        file_put_contents($targetFilePath, 'TARGET FILE');

        // make sure both files have the same modification time
        $modificationTime = time() - 1000;
        touch($sourceFilePath, $modificationTime);
        touch($targetFilePath, $modificationTime);

        $this->filesystem->copy($sourceFilePath, $targetFilePath, true);

        $this->assertFileExists($targetFilePath);
        $this->assertStringEqualsFile($targetFilePath, 'SOURCE FILE');
    }

    public function testCopyWithOverrideWithReadOnlyTargetFails()
    {
        $this->expectException(IOException::class);
        // skip test on Windows; PHP can't easily set file as unwritable on Windows
        if ('\\' === \DIRECTORY_SEPARATOR) {
            $this->markTestSkipped('This test cannot run on Windows.');
        }

        if (!getenv('USER') || 'root' === getenv('USER')) {
            $this->markTestSkipped('This test will fail if run under superuser');
        }

        $sourceFilePath = $this->workspace.\DIRECTORY_SEPARATOR.'copy_source_file';
        $targetFilePath = $this->workspace.\DIRECTORY_SEPARATOR.'copy_target_file';

        file_put_contents($sourceFilePath, 'SOURCE FILE');
        file_put_contents($targetFilePath, 'TARGET FILE');

        // make sure both files have the same modification time
        $modificationTime = time() - 1000;
        touch($sourceFilePath, $modificationTime);
        touch($targetFilePath, $modificationTime);

        // make sure target is read-only
        $this->filesystem->chmod($targetFilePath, 0o444);

        $this->filesystem->copy($sourceFilePath, $targetFilePath, true);
    }

    public function testCopyCreatesTargetDirectoryIfItDoesNotExist()
    {
        $sourceFilePath = $this->workspace.\DIRECTORY_SEPARATOR.'copy_source_file';
        $targetFileDirectory = $this->workspace.\DIRECTORY_SEPARATOR.'directory';
        $targetFilePath = $targetFileDirectory.\DIRECTORY_SEPARATOR.'copy_target_file';

        file_put_contents($sourceFilePath, 'SOURCE FILE');

        $this->filesystem->copy($sourceFilePath, $targetFilePath);

        $this->assertDirectoryExists($targetFileDirectory);
        $this->assertFileExists($targetFilePath);
        $this->assertStringEqualsFile($targetFilePath, 'SOURCE FILE');
    }

    public function testCopyForOriginUrlsAndExistingLocalFileDefaultsToCopy()
    {
        if (!\in_array('http', stream_get_wrappers(), true)) {
            $this->markTestSkipped('"http" stream wrapper is not enabled.');
        }

        $finder = new PhpExecutableFinder();
        $process = new Process(array_merge([$finder->find(false)], $finder->findArguments(), ['-dopcache.enable=0', '-dvariables_order=EGPCS', '-S', 'localhost:8857']));
        $process->setWorkingDirectory(__DIR__.'/Fixtures/web');

        $process->start();

        do {
            usleep(50000);
        } while (!@fopen('http://localhost:8857', 'r'));

        try {
            $sourceFilePath = 'http://localhost:8857/logo_symfony_header.png';
            $targetFilePath = $this->workspace.\DIRECTORY_SEPARATOR.'copy_target_file';
            file_put_contents($targetFilePath, 'TARGET FILE');
            $this->filesystem->copy($sourceFilePath, $targetFilePath, false);
            $this->assertFileExists($targetFilePath);
            $this->assertEquals(file_get_contents($sourceFilePath), file_get_contents($targetFilePath));
        } finally {
            $process->stop();
        }
    }

    public function testMkdirCreatesDirectoriesRecursively()
    {
        $directory = $this->workspace
            .\DIRECTORY_SEPARATOR.'directory'
            .\DIRECTORY_SEPARATOR.'sub_directory';

        $this->filesystem->mkdir($directory);

        $this->assertDirectoryExists($directory);
    }

    public function testMkdirCreatesDirectoriesFromArray()
    {
        $basePath = $this->workspace.\DIRECTORY_SEPARATOR;
        $directories = [
            $basePath.'1', $basePath.'2', $basePath.'3',
        ];

        $this->filesystem->mkdir($directories);

        $this->assertDirectoryExists($basePath.'1');
        $this->assertDirectoryExists($basePath.'2');
        $this->assertDirectoryExists($basePath.'3');
    }

    public function testMkdirCreatesDirectoriesFromTraversableObject()
    {
        $basePath = $this->workspace.\DIRECTORY_SEPARATOR;
        $directories = new \ArrayObject([
            $basePath.'1', $basePath.'2', $basePath.'3',
        ]);

        $this->filesystem->mkdir($directories);

        $this->assertDirectoryExists($basePath.'1');
        $this->assertDirectoryExists($basePath.'2');
        $this->assertDirectoryExists($basePath.'3');
    }

    public function testMkdirCreatesDirectoriesFails()
    {
        $this->expectException(IOException::class);
        $basePath = $this->workspace.\DIRECTORY_SEPARATOR;
        $dir = $basePath.'2';

        file_put_contents($dir, '');

        $this->filesystem->mkdir($dir);
    }

    public function testTouchCreatesEmptyFile()
    {
        $file = $this->workspace.\DIRECTORY_SEPARATOR.'1';

        $this->filesystem->touch($file);

        $this->assertFileExists($file);
    }

    public function testTouchWithZeroTimestamp()
    {
        $file = $this->workspace.\DIRECTORY_SEPARATOR.'1';

        $this->filesystem->touch($file, 0);

        $this->assertSame(0, filemtime($file));
    }

    public function testTouchFails()
    {
        $this->expectException(IOException::class);
        $file = $this->workspace.\DIRECTORY_SEPARATOR.'1'.\DIRECTORY_SEPARATOR.'2';

        $this->filesystem->touch($file);
    }

    public function testTouchCreatesEmptyFilesFromArray()
    {
        $basePath = $this->workspace.\DIRECTORY_SEPARATOR;
        $files = [
            $basePath.'1', $basePath.'2', $basePath.'3',
        ];

        $this->filesystem->touch($files);

        $this->assertFileExists($basePath.'1');
        $this->assertFileExists($basePath.'2');
        $this->assertFileExists($basePath.'3');
    }

    public function testTouchCreatesEmptyFilesFromTraversableObject()
    {
        $basePath = $this->workspace.\DIRECTORY_SEPARATOR;
        $files = new \ArrayObject([
            $basePath.'1', $basePath.'2', $basePath.'3',
        ]);

        $this->filesystem->touch($files);

        $this->assertFileExists($basePath.'1');
        $this->assertFileExists($basePath.'2');
        $this->assertFileExists($basePath.'3');
    }

    public function testRemoveCleansFilesAndDirectoriesIteratively()
    {
        $basePath = $this->workspace.\DIRECTORY_SEPARATOR.'directory'.\DIRECTORY_SEPARATOR;

        mkdir($basePath);
        mkdir($basePath.'dir');
        touch($basePath.'file');

        $this->filesystem->remove($basePath);

        $this->assertFileDoesNotExist($basePath);
    }

    public function testRemoveCleansArrayOfFilesAndDirectories()
    {
        $basePath = $this->workspace.\DIRECTORY_SEPARATOR;

        mkdir($basePath.'dir');
        touch($basePath.'file');

        $files = [
            $basePath.'dir', $basePath.'file',
        ];

        $this->filesystem->remove($files);

        $this->assertFileDoesNotExist($basePath.'dir');
        $this->assertFileDoesNotExist($basePath.'file');
    }

    public function testRemoveCleansTraversableObjectOfFilesAndDirectories()
    {
        $basePath = $this->workspace.\DIRECTORY_SEPARATOR;

        mkdir($basePath.'dir');
        touch($basePath.'file');

        $files = new \ArrayObject([
            $basePath.'dir', $basePath.'file',
        ]);

        $this->filesystem->remove($files);

        $this->assertFileDoesNotExist($basePath.'dir');
        $this->assertFileDoesNotExist($basePath.'file');
    }

    public function testRemoveDeletesJunctionsButNotTheirTarget()
    {
        if ('\\' !== \DIRECTORY_SEPARATOR) {
            $this->markTestSkipped('This test is specific to Windows.');
        }

        $basePath = $this->workspace.\DIRECTORY_SEPARATOR;

        mkdir($basePath.'target');
        touch($basePath.'target'.\DIRECTORY_SEPARATOR.'file');
        mkdir($basePath.'dir'.\DIRECTORY_SEPARATOR.'sub', 0o777, true);
        mkdir($basePath.'missing');

        foreach (['junction' => 'target', 'slash' => 'target', 'dir\sub\junction' => 'target', 'dir\dangling' => 'missing'] as $junction => $target) {
            exec(\sprintf('mklink /J "%s" "%s"', $basePath.$junction, $basePath.$target), $output, $exitCode);
            $this->assertSame(0, $exitCode);
        }

        rmdir($basePath.'missing');

        $this->filesystem->remove([$basePath.'junction', $basePath.'slash'.\DIRECTORY_SEPARATOR, $basePath.'dir']);

        clearstatcache();
        $this->assertSame(['.', '..', 'target'], scandir($this->workspace));
        $this->assertFileExists($basePath.'target'.\DIRECTORY_SEPARATOR.'file');
    }

    public function testRemoveIgnoresNonExistingFiles()
    {
        $basePath = $this->workspace.\DIRECTORY_SEPARATOR;

        mkdir($basePath.'dir');

        $files = [
            $basePath.'dir', $basePath.'file',
        ];

        $this->filesystem->remove($files);

        $this->assertFileDoesNotExist($basePath.'dir');
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testRemoveDoesNotDeleteExistingTemporaryDirectories()
    {
        require __DIR__.'/Fixtures/remove_collision.php';

        $directory = $this->workspace.'/directory';
        mkdir($directory);
        file_put_contents($directory.'/cache', 'cache');
        $temporaryDirectories = [$this->workspace.'/.AAA'];

        foreach ([2, 8] as $length) {
            $temporaryDirectories[] = $this->workspace.'/.!'.strrev(strtr(base64_encode(str_repeat("\0", $length)), '/=', '-!'));
        }

        foreach ($temporaryDirectories as $temporaryDirectory) {
            mkdir($temporaryDirectory);
            file_put_contents($temporaryDirectory.'/foreign', 'foreign');
        }

        $attempts = 0;
        $GLOBALS['filesystemRemoveCollision'] = static function (int $length) use (&$attempts): string {
            ++$attempts;

            return str_repeat("\0", $length);
        };

        try {
            $this->filesystem->remove($directory);
        } finally {
            unset($GLOBALS['filesystemRemoveCollision']);
        }

        $this->assertDirectoryDoesNotExist($directory);
        $this->assertSame(10, $attempts);

        foreach ($temporaryDirectories as $temporaryDirectory) {
            $this->assertStringEqualsFile($temporaryDirectory.'/foreign', 'foreign');
        }
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testRemoveRetriesTemporaryDirectoryCollisions()
    {
        require __DIR__.'/Fixtures/remove_collision.php';

        $directory = $this->workspace.'/directory';
        $temporaryDirectory = $this->workspace.'/.AAA';
        mkdir($directory);
        mkdir($temporaryDirectory);
        file_put_contents($directory.'/cache', 'cache');
        file_put_contents($temporaryDirectory.'/foreign', 'foreign');
        $attempts = 0;
        $removedDirectory = null;
        $GLOBALS['filesystemRemoveCollision'] = static function (int $length) use (&$attempts): string {
            return str_repeat(\chr($attempts++), $length);
        };
        $GLOBALS['filesystemRemoveIterator'] = static function (\FilesystemIterator $iterator, bool $preserveKeys) use (&$removedDirectory): array {
            $removedDirectory ??= $iterator->getPath();

            return iterator_to_array($iterator, $preserveKeys);
        };

        try {
            $this->filesystem->remove($directory);
        } finally {
            unset($GLOBALS['filesystemRemoveCollision'], $GLOBALS['filesystemRemoveIterator']);
        }

        $this->assertSame(2, $attempts);
        $this->assertSame($this->workspace.'/.AQE/d', $removedDirectory);
        $this->assertDirectoryDoesNotExist($directory);
        $this->assertDirectoryDoesNotExist($this->workspace.'/.AQE');
        $this->assertStringEqualsFile($temporaryDirectory.'/foreign', 'foreign');
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testRemoveDoesNotInterfereWithConcurrentRemoval()
    {
        require __DIR__.'/Fixtures/remove_collision.php';

        $first = $this->workspace.'/first';
        $second = $this->workspace.'/second';
        mkdir($first);
        mkdir($second);
        file_put_contents($first.'/first-cache', 'first');
        file_put_contents($second.'/second-cache', 'second');
        $phase = 0;
        $activeDirectory = null;
        $filesystem = $this->filesystem;
        $secondRemoval = new \Fiber(static fn () => $filesystem->remove($second));
        $GLOBALS['filesystemRemoveCollision'] = static fn (int $length): string => str_repeat("\0", $length);
        $GLOBALS['filesystemRemoveIterator'] = static function (\FilesystemIterator $iterator, bool $preserveKeys) use (&$phase, &$activeDirectory, $secondRemoval): array {
            if (0 === $phase) {
                $activeDirectory = $iterator->getPath();
                $snapshot = iterator_to_array($iterator, $preserveKeys);
                $phase = 1;
                $secondRemoval->start();

                return $snapshot;
            }

            if (1 === $phase && $iterator->getPath() === $activeDirectory && is_file($activeDirectory.'/second-cache')) {
                $phase = 2;
                \Fiber::suspend();
            }

            return iterator_to_array($iterator, $preserveKeys);
        };

        try {
            $filesystem->remove($first);
        } finally {
            unset($GLOBALS['filesystemRemoveCollision'], $GLOBALS['filesystemRemoveIterator']);

            if ($secondRemoval->isSuspended()) {
                $secondRemoval->resume();
            }
        }

        $this->assertTrue($secondRemoval->isTerminated());
        $this->assertDirectoryDoesNotExist($first);
        $this->assertDirectoryDoesNotExist($second);
        $this->assertCount(0, new \FilesystemIterator($this->workspace));
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testRemoveRestoresDirectoryWhenConcurrentWritePreventsRemoval()
    {
        require __DIR__.'/Fixtures/remove_collision.php';

        $directory = $this->workspace.'/directory';
        mkdir($directory);
        file_put_contents($directory.'/cache', 'cache');
        $written = false;
        $GLOBALS['filesystemRemoveIterator'] = static function (\FilesystemIterator $iterator, bool $preserveKeys) use (&$written): array {
            $snapshot = iterator_to_array($iterator, $preserveKeys);

            if (!$written) {
                $written = true;
                file_put_contents($iterator->getPath().'/concurrent', 'concurrent');
            }

            return $snapshot;
        };

        try {
            $this->filesystem->remove($directory);
            $this->fail('Expected removal to fail.');
        } catch (IOException $e) {
            $this->assertStringContainsString('Failed to remove directory "'.$directory.'": ', $e->getMessage());
            $this->assertStringEqualsFile($directory.'/concurrent', 'concurrent');
            $this->assertCount(1, new \FilesystemIterator($this->workspace));
        } finally {
            unset($GLOBALS['filesystemRemoveIterator']);
        }
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testRemoveIgnoresDirectoryRemovedConcurrently()
    {
        require __DIR__.'/Fixtures/remove_collision.php';

        $directory = $this->workspace.'/directory';
        mkdir($directory);
        $attempts = 0;
        $GLOBALS['filesystemRemoveRealpath'] = static function (string $path): string|false {
            if (is_dir($path)) {
                rmdir($path);
            }

            return realpath($path);
        };
        $GLOBALS['filesystemRemoveCollision'] = static function (int $length) use (&$attempts): string {
            ++$attempts;

            return random_bytes($length);
        };

        try {
            $this->filesystem->remove($directory);
        } finally {
            unset($GLOBALS['filesystemRemoveRealpath'], $GLOBALS['filesystemRemoveCollision']);
        }

        $this->assertSame(0, $attempts);
        $this->assertCount(0, new \FilesystemIterator($this->workspace));
    }

    public function testRemoveWithRestrictiveUmask()
    {
        $directory = $this->workspace.'/directory';
        mkdir($directory);
        file_put_contents($directory.'/cache', 'cache');
        $umask = umask(0o777);

        try {
            $this->filesystem->remove($directory);
        } finally {
            umask($umask);
        }

        $this->assertCount(0, new \FilesystemIterator($this->workspace));
    }

    public function testRemoveTreeWithPathsNearLengthLimit()
    {
        if ('\\' === \DIRECTORY_SEPARATOR) {
            $this->markTestSkipped('Windows path limits depend on long-path support.');
        }

        $directory = $this->workspace.'/d';
        mkdir($directory);
        $path = $directory;
        $maxLength = \PHP_MAXPATHLEN - 8;

        while (\strlen($path) < $maxLength - 1) {
            $path .= '/'.str_repeat('x', min(200, $maxLength - \strlen($path) - 1));
            mkdir($path);
        }

        file_put_contents($path.'/f', 'contents');
        $this->assertGreaterThanOrEqual(\PHP_MAXPATHLEN - 7, \strlen($path.'/f'));

        $this->filesystem->remove($directory);

        $this->assertDirectoryDoesNotExist($directory);
        $this->assertCount(0, new \FilesystemIterator($this->workspace));
    }

    public function testRemoveCleansReservationWhenRenameIsDisabled()
    {
        $directory = $this->workspace.'/directory';
        mkdir($directory);
        file_put_contents($directory.'/cache', 'cache');
        $finder = new PhpExecutableFinder();
        $process = new Process(array_merge([$finder->find(false)], $finder->findArguments(), ['-ddisable_functions=rename', __DIR__.'/Fixtures/remove_without_rename.php', $directory]));
        $process->run();

        $this->assertTrue($process->isSuccessful(), $process->getErrorOutput());
        $this->assertSame('Unable to perform filesystem operation because the "rename()" function has been disabled.'.\PHP_EOL, $process->getOutput());
        $this->assertStringEqualsFile($directory.'/cache', 'cache');
        $this->assertCount(1, new \FilesystemIterator($this->workspace));
    }

    #[Group('not-root')]
    public function testRemoveThrowsExceptionOnPermissionDenied()
    {
        $this->markAsSkippedIfChmodIsMissing();

        $basePath = $this->workspace.\DIRECTORY_SEPARATOR.'dir_permissions';
        mkdir($basePath);
        $file = $basePath.\DIRECTORY_SEPARATOR.'file';
        touch($file);
        chmod($basePath, 0o400);

        try {
            $this->filesystem->remove($file);
            $this->fail('Filesystem::remove() should throw an exception');
        } catch (IOException $e) {
            $this->assertStringContainsString('Failed to remove file "'.$file.'"', $e->getMessage());
            $this->assertStringContainsString('Permission denied', $e->getMessage());
        } finally {
            // Make sure we can clean up this file
            chmod($basePath, 0o777);
        }
    }

    #[Group('not-root')]
    public function testRemoveRestoresDirectoryWhenNestedRemovalFails()
    {
        $this->markAsSkippedIfChmodIsMissing();

        $directory = $this->workspace.'/directory';
        $file = $directory.'/sub/file';
        mkdir($directory.'/sub', 0o777, true);
        touch($file);
        chmod($directory.'/sub', 0o500);

        try {
            $this->filesystem->remove($directory);
            $this->fail('Filesystem::remove() should throw an exception');
        } catch (IOException $e) {
            $this->assertStringStartsWith('Failed to remove file "'.$file.'": unlink(', $e->getMessage());
            $this->assertStringEndsWith('): Permission denied', $e->getMessage());
            $this->assertFileExists($file);
            $this->assertCount(1, new \FilesystemIterator($this->workspace));
        } finally {
            chmod($directory.'/sub', 0o777);
        }
    }

    #[Group('not-root')]
    public function testRemoveThrowsExceptionOnUnreadableDirectory()
    {
        $this->markAsSkippedIfChmodIsMissing();

        $directory = $this->workspace.'/directory';
        mkdir($directory);
        touch($directory.'/file');
        chmod($directory, 0o300);

        try {
            $this->filesystem->remove($directory);
            $this->fail('Filesystem::remove() should throw an exception');
        } catch (IOException $e) {
            $this->assertStringStartsWith('Failed to remove directory "'.$directory.'": FilesystemIterator::__construct(', $e->getMessage());
            $this->assertStringEndsWith('): Failed to open directory: Permission denied', $e->getMessage());
            $this->assertFileExists($directory.'/file');
            $this->assertCount(1, new \FilesystemIterator($this->workspace));
        } finally {
            chmod($directory, 0o777);
        }
    }

    public function testRemoveSymlinkWithTrailingSlashPreservesTarget()
    {
        $this->markAsSkippedIfSymlinkIsMissing();
        mkdir($this->workspace.'/data');
        file_put_contents($this->workspace.'/data/file', 'keep');
        symlink($this->workspace.'/data', $this->workspace.'/link');

        $this->filesystem->remove($this->workspace.'/link/');

        $this->assertStringEqualsFile($this->workspace.'/data/file', 'keep');
        $this->assertFalse(is_link($this->workspace.'/link'));
    }

    public function testRemoveCleansInvalidLinks()
    {
        $this->markAsSkippedIfSymlinkIsMissing();

        $basePath = $this->workspace.\DIRECTORY_SEPARATOR.'directory'.\DIRECTORY_SEPARATOR;

        mkdir($basePath);
        mkdir($basePath.'dir');
        // create symlink to nonexistent file
        @symlink($basePath.'file', $basePath.'file-link');

        // create symlink to dir using trailing forward slash
        $this->filesystem->symlink($basePath.'dir/', $basePath.'dir-link');
        $this->assertDirectoryExists($basePath.'dir-link');

        // create symlink to nonexistent dir
        rmdir($basePath.'dir');
        $this->assertDirectoryDoesNotExist($basePath.'dir-link');

        $this->filesystem->remove($basePath);

        $this->assertFileDoesNotExist($basePath);
    }

    public function testFilesExists()
    {
        $basePath = $this->workspace.\DIRECTORY_SEPARATOR.'directory'.\DIRECTORY_SEPARATOR;

        mkdir($basePath);
        touch($basePath.'file1');
        mkdir($basePath.'folder');

        $this->assertTrue($this->filesystem->exists($basePath.'file1'));
        $this->assertTrue($this->filesystem->exists($basePath.'folder'));
    }

    public function testFilesExistsFails()
    {
        $this->expectException(IOException::class);
        if ('\\' !== \DIRECTORY_SEPARATOR) {
            $this->markTestSkipped('Long file names are an issue on Windows');
        }
        $basePath = $this->workspace.'\\directory\\';
        $maxPathLength = \PHP_MAXPATHLEN - 2;

        $oldPath = getcwd();
        mkdir($basePath);
        chdir($basePath);
        $file = str_repeat('T', $maxPathLength - \strlen($basePath) + 1);
        $path = $basePath.$file;
        exec('TYPE NUL >>'.$file); // equivalent of touch, we cannot use the php touch() here because it suffers from the same limitation
        $this->longPathNamesWindows[] = $path; // save this so we can clean up later
        chdir($oldPath);
        $this->filesystem->exists($path);
    }

    public function testFilesExistsTraversableObjectOfFilesAndDirectories()
    {
        $basePath = $this->workspace.\DIRECTORY_SEPARATOR;

        mkdir($basePath.'dir');
        touch($basePath.'file');

        $files = new \ArrayObject([
            $basePath.'dir', $basePath.'file',
        ]);

        $this->assertTrue($this->filesystem->exists($files));
    }

    public function testFilesNotExistsTraversableObjectOfFilesAndDirectories()
    {
        $basePath = $this->workspace.\DIRECTORY_SEPARATOR;

        mkdir($basePath.'dir');
        touch($basePath.'file');
        touch($basePath.'file2');

        $files = new \ArrayObject([
            $basePath.'dir', $basePath.'file', $basePath.'file2',
        ]);

        unlink($basePath.'file');

        $this->assertFalse($this->filesystem->exists($files));
    }

    public function testInvalidFileNotExists()
    {
        $basePath = $this->workspace.\DIRECTORY_SEPARATOR.'directory'.\DIRECTORY_SEPARATOR;

        $this->assertFalse($this->filesystem->exists($basePath.time()));
    }

    public function testChmodChangesFileMode()
    {
        $this->markAsSkippedIfChmodIsMissing();

        $dir = $this->workspace.\DIRECTORY_SEPARATOR.'dir';
        mkdir($dir);
        $file = $dir.\DIRECTORY_SEPARATOR.'file';
        touch($file);

        $this->filesystem->chmod($file, 0o400);
        $this->filesystem->chmod($dir, 0o753);

        $this->assertFilePermissions(753, $dir);
        $this->assertFilePermissions(400, $file);
    }

    public function testChmodRecursive()
    {
        $this->markAsSkippedIfChmodIsMissing();

        $dir = $this->workspace.\DIRECTORY_SEPARATOR.'dir';
        mkdir($dir);
        $file = $dir.\DIRECTORY_SEPARATOR.'file';
        touch($file);

        $this->filesystem->chmod($file, 0o400, 0o000, true);
        $this->filesystem->chmod($dir, 0o753, 0o000, true);

        $this->assertFilePermissions(753, $dir);
        $this->assertFilePermissions(753, $file);
    }

    public function testChmodAppliesUmask()
    {
        $this->markAsSkippedIfChmodIsMissing();

        $file = $this->workspace.\DIRECTORY_SEPARATOR.'file';
        touch($file);

        $this->filesystem->chmod($file, 0o770, 0o022);
        $this->assertFilePermissions(750, $file);
    }

    public function testChmodChangesModeOfArrayOfFiles()
    {
        $this->markAsSkippedIfChmodIsMissing();

        $directory = $this->workspace.\DIRECTORY_SEPARATOR.'directory';
        $file = $this->workspace.\DIRECTORY_SEPARATOR.'file';
        $files = [$directory, $file];

        mkdir($directory);
        touch($file);

        $this->filesystem->chmod($files, 0o753);

        $this->assertFilePermissions(753, $file);
        $this->assertFilePermissions(753, $directory);
    }

    public function testChmodChangesModeOfTraversableFileObject()
    {
        $this->markAsSkippedIfChmodIsMissing();

        $directory = $this->workspace.\DIRECTORY_SEPARATOR.'directory';
        $file = $this->workspace.\DIRECTORY_SEPARATOR.'file';
        $files = new \ArrayObject([$directory, $file]);

        mkdir($directory);
        touch($file);

        $this->filesystem->chmod($files, 0o753);

        $this->assertFilePermissions(753, $file);
        $this->assertFilePermissions(753, $directory);
    }

    public function testChmodChangesZeroModeOnSubdirectoriesOnRecursive()
    {
        $this->markAsSkippedIfChmodIsMissing();

        $directory = $this->workspace.\DIRECTORY_SEPARATOR.'directory';
        $subdirectory = $directory.\DIRECTORY_SEPARATOR.'subdirectory';

        mkdir($directory);
        mkdir($subdirectory);
        chmod($subdirectory, 0o000);

        $this->filesystem->chmod($directory, 0o753, 0o000, true);

        $this->assertFilePermissions(753, $subdirectory);
    }

    public function testChownByName()
    {
        $this->markAsSkippedIfPosixIsMissing();

        $dir = $this->workspace.\DIRECTORY_SEPARATOR.'dir';
        mkdir($dir);

        $owner = $this->getFileOwner($dir);
        $this->filesystem->chown($dir, $owner);

        $this->assertSame($owner, $this->getFileOwner($dir));
    }

    public function testChownById()
    {
        $this->markAsSkippedIfPosixIsMissing();

        $dir = $this->workspace.\DIRECTORY_SEPARATOR.'dir';
        mkdir($dir);

        $ownerId = $this->getFileOwnerId($dir);
        $this->filesystem->chown($dir, $ownerId);

        $this->assertSame($ownerId, $this->getFileOwnerId($dir));
    }

    public function testChownRecursiveByName()
    {
        $this->markAsSkippedIfPosixIsMissing();

        $dir = $this->workspace.\DIRECTORY_SEPARATOR.'dir';
        mkdir($dir);
        $file = $dir.\DIRECTORY_SEPARATOR.'file';
        touch($file);

        $owner = $this->getFileOwner($dir);
        $this->filesystem->chown($dir, $owner, true);

        $this->assertSame($owner, $this->getFileOwner($file));
    }

    public function testChownRecursiveById()
    {
        $this->markAsSkippedIfPosixIsMissing();

        $dir = $this->workspace.\DIRECTORY_SEPARATOR.'dir';
        mkdir($dir);
        $file = $dir.\DIRECTORY_SEPARATOR.'file';
        touch($file);

        $ownerId = $this->getFileOwnerId($dir);
        $this->filesystem->chown($dir, $ownerId, true);

        $this->assertSame($ownerId, $this->getFileOwnerId($file));
    }

    public function testChownSymlink()
    {
        $this->markAsSkippedIfSymlinkIsMissing();

        $file = $this->workspace.\DIRECTORY_SEPARATOR.'file';
        $link = $this->workspace.\DIRECTORY_SEPARATOR.'link';

        touch($file);

        $this->filesystem->symlink($file, $link);

        $owner = $this->getFileOwner($link);
        $this->filesystem->chown($link, $owner);

        $this->assertSame($owner, $this->getFileOwner($link));
    }

    public function testChownLink()
    {
        $this->markAsSkippedIfLinkIsMissing();

        $file = $this->workspace.\DIRECTORY_SEPARATOR.'file';
        $link = $this->workspace.\DIRECTORY_SEPARATOR.'link';

        touch($file);

        $this->filesystem->hardlink($file, $link);

        $owner = $this->getFileOwner($link);
        $this->filesystem->chown($link, $owner);

        $this->assertSame($owner, $this->getFileOwner($link));
    }

    public function testChownSymlinkFails()
    {
        $this->expectException(IOException::class);
        $this->markAsSkippedIfSymlinkIsMissing();

        $file = $this->workspace.\DIRECTORY_SEPARATOR.'file';
        $link = $this->workspace.\DIRECTORY_SEPARATOR.'link';

        touch($file);

        $this->filesystem->symlink($file, $link);

        $this->filesystem->chown($link, 'user'.time().random_int(1000, 9999));
    }

    public function testChownLinkFails()
    {
        $this->expectException(IOException::class);
        $this->markAsSkippedIfLinkIsMissing();

        $file = $this->workspace.\DIRECTORY_SEPARATOR.'file';
        $link = $this->workspace.\DIRECTORY_SEPARATOR.'link';

        touch($file);

        $this->filesystem->hardlink($file, $link);

        $this->filesystem->chown($link, 'user'.time().random_int(1000, 9999));
    }

    public function testChownFail()
    {
        $this->expectException(IOException::class);
        $this->markAsSkippedIfPosixIsMissing();

        $dir = $this->workspace.\DIRECTORY_SEPARATOR.'dir';
        mkdir($dir);

        $this->filesystem->chown($dir, 'user'.time().random_int(1000, 9999));
    }

    public function testChgrpByName()
    {
        $this->markAsSkippedIfPosixIsMissing();

        $dir = $this->workspace.\DIRECTORY_SEPARATOR.'dir';
        mkdir($dir);

        $group = $this->getFileGroup($dir);
        $this->filesystem->chgrp($dir, $group);

        $this->assertSame($group, $this->getFileGroup($dir));
    }

    public function testChgrpById()
    {
        $this->markAsSkippedIfPosixIsMissing();

        $dir = $this->workspace.\DIRECTORY_SEPARATOR.'dir';
        mkdir($dir);

        $groupId = $this->getFileGroupId($dir);
        $this->filesystem->chgrp($dir, $groupId);

        $this->assertSame($groupId, $this->getFileGroupId($dir));
    }

    public function testChgrpRecursive()
    {
        $this->markAsSkippedIfPosixIsMissing();

        $dir = $this->workspace.\DIRECTORY_SEPARATOR.'dir';
        mkdir($dir);
        $file = $dir.\DIRECTORY_SEPARATOR.'file';
        touch($file);

        $group = $this->getFileGroup($dir);
        $this->filesystem->chgrp($dir, $group, true);

        $this->assertSame($group, $this->getFileGroup($file));
    }

    public function testChgrpSymlinkByName()
    {
        $this->markAsSkippedIfSymlinkIsMissing();

        $file = $this->workspace.\DIRECTORY_SEPARATOR.'file';
        $link = $this->workspace.\DIRECTORY_SEPARATOR.'link';

        touch($file);

        $this->filesystem->symlink($file, $link);

        $group = $this->getFileGroup($link);
        $this->filesystem->chgrp($link, $group);

        $this->assertSame($group, $this->getFileGroup($link));
    }

    public function testChgrpSymlinkById()
    {
        $this->markAsSkippedIfSymlinkIsMissing();

        $file = $this->workspace.\DIRECTORY_SEPARATOR.'file';
        $link = $this->workspace.\DIRECTORY_SEPARATOR.'link';

        touch($file);

        $this->filesystem->symlink($file, $link);

        $groupId = $this->getFileGroupId($link);
        $this->filesystem->chgrp($link, $groupId);

        $this->assertSame($groupId, $this->getFileGroupId($link));
    }

    public function testChgrpLink()
    {
        $this->markAsSkippedIfLinkIsMissing();

        $file = $this->workspace.\DIRECTORY_SEPARATOR.'file';
        $link = $this->workspace.\DIRECTORY_SEPARATOR.'link';

        touch($file);

        $this->filesystem->hardlink($file, $link);

        $group = $this->getFileGroup($link);
        $this->filesystem->chgrp($link, $group);

        $this->assertSame($group, $this->getFileGroup($link));
    }

    public function testChgrpSymlinkFails()
    {
        $this->expectException(IOException::class);
        $this->markAsSkippedIfSymlinkIsMissing();

        $file = $this->workspace.\DIRECTORY_SEPARATOR.'file';
        $link = $this->workspace.\DIRECTORY_SEPARATOR.'link';

        touch($file);

        $this->filesystem->symlink($file, $link);

        $this->filesystem->chgrp($link, 'user'.time().random_int(1000, 9999));
    }

    public function testChgrpLinkFails()
    {
        $this->expectException(IOException::class);
        $this->markAsSkippedIfLinkIsMissing();

        $file = $this->workspace.\DIRECTORY_SEPARATOR.'file';
        $link = $this->workspace.\DIRECTORY_SEPARATOR.'link';

        touch($file);

        $this->filesystem->hardlink($file, $link);

        $this->filesystem->chgrp($link, 'user'.time().random_int(1000, 9999));
    }

    public function testChgrpFail()
    {
        $this->expectException(IOException::class);
        $this->markAsSkippedIfPosixIsMissing();

        $dir = $this->workspace.\DIRECTORY_SEPARATOR.'dir';
        mkdir($dir);

        $this->filesystem->chgrp($dir, 'user'.time().random_int(1000, 9999));
    }

    public function testRenameDoesNotMirrorThroughATargetSymlink()
    {
        $this->markAsSkippedIfSymlinkIsMissing();
        mkdir($this->workspace.'/source');
        mkdir($this->workspace.'/other');
        file_put_contents($this->workspace.'/other/data', 'keep');
        symlink($this->workspace.'/other', $this->workspace.'/target');

        try {
            $this->filesystem->rename($this->workspace.'/source', $this->workspace.'/target', true);
        } catch (IOException) {
        }

        $this->assertStringEqualsFile($this->workspace.'/other/data', 'keep');
    }

    public function testRenameMovesALinkToADirectoryIntoAMissingDirectory()
    {
        $this->markAsSkippedIfSymlinkIsMissing();
        mkdir($this->workspace.'/data');
        file_put_contents($this->workspace.'/data/file', 'keep');
        symlink($this->workspace.'/data', $this->workspace.'/link');

        $this->filesystem->rename($this->workspace.'/link', $this->workspace.'/missing/target');

        $this->assertFalse(is_link($this->workspace.'/link'));
        $this->assertStringEqualsFile($this->workspace.'/missing/target/file', 'keep');
        $this->assertStringEqualsFile($this->workspace.'/data/file', 'keep');
    }

    public function testRename()
    {
        $file = $this->workspace.\DIRECTORY_SEPARATOR.'file';
        $newPath = $this->workspace.\DIRECTORY_SEPARATOR.'new_file';
        touch($file);

        $this->filesystem->rename($file, $newPath);

        $this->assertFileDoesNotExist($file);
        $this->assertFileExists($newPath);
    }

    public function testRenameRefusesToMoveADirectoryIntoItself()
    {
        $source = $this->workspace.'/source';
        mkdir($source);
        file_put_contents($source.'/file', 'content');

        try {
            $this->filesystem->rename($source, $source.'/missing/target');
            $this->fail('Moving a directory inside itself should fail.');
        } catch (IOException) {
            $this->assertStringEqualsFile($source.'/file', 'content');
            $this->assertDirectoryDoesNotExist($source.'/missing');
        }
    }

    public function testRenameRefusesToOverwriteAParentDirectory()
    {
        $parent = $this->workspace.'/parent';
        $this->filesystem->mkdir($parent.'/source');
        file_put_contents($parent.'/source/file', 'content');
        file_put_contents($parent.'/other', 'other');

        try {
            $this->filesystem->rename($parent.'/source', $parent, true);
            $this->fail('Overwriting the parent directory should fail.');
        } catch (IOException) {
            $this->assertStringEqualsFile($parent.'/source/file', 'content');
            $this->assertStringEqualsFile($parent.'/other', 'other');
        }
    }

    public function testRenameThrowsExceptionIfTargetAlreadyExists()
    {
        $this->expectException(IOException::class);
        $file = $this->workspace.\DIRECTORY_SEPARATOR.'file';
        $newPath = $this->workspace.\DIRECTORY_SEPARATOR.'new_file';

        touch($file);
        touch($newPath);

        $this->filesystem->rename($file, $newPath);
    }

    public function testRenameRefusesUnreadableTarget()
    {
        $file = $this->workspace.'/file';
        $target = $this->workspace.'/target';
        touch($file);
        touch($target);
        chmod($target, 0o222);
        if (is_readable($target)) {
            $this->markTestSkipped('Cannot create an unreadable file on this system.');
        }

        $this->expectException(IOException::class);
        $this->expectExceptionMessage('already exists');
        $this->filesystem->rename($file, $target);
    }

    public function testRenameRefusesBrokenSymlink()
    {
        if ('\\' === \DIRECTORY_SEPARATOR) {
            $this->markTestSkipped('Windows does not support creating "broken" symlinks');
        }

        $file = $this->workspace.'/file';
        $target = $this->workspace.'/target';
        touch($file);
        $this->filesystem->symlink($this->workspace.'/missing', $target);

        $this->expectException(IOException::class);
        $this->expectExceptionMessage('already exists');
        $this->filesystem->rename($file, $target);
    }

    public function testRenameOverwritesTheTargetIfItAlreadyExists()
    {
        $file = $this->workspace.\DIRECTORY_SEPARATOR.'file';
        $newPath = $this->workspace.\DIRECTORY_SEPARATOR.'new_file';

        touch($file);
        touch($newPath);

        $this->filesystem->rename($file, $newPath, true);

        $this->assertFileDoesNotExist($file);
        $this->assertFileExists($newPath);
    }

    public function testRenameOverwritesADirectoryWhereAFileBecameADirectory()
    {
        mkdir($this->workspace.'/new/foo', 0o777, true);
        file_put_contents($this->workspace.'/new/foo/file', 'FOO');
        mkdir($this->workspace.'/current');
        file_put_contents($this->workspace.'/current/foo', 'OLD FOO');

        $this->filesystem->rename($this->workspace.'/new', $this->workspace.'/current', true);

        $this->assertStringEqualsFile($this->workspace.'/current/foo/file', 'FOO');
        $this->assertDirectoryDoesNotExist($this->workspace.'/new');
    }

    public function testRenameThrowsExceptionOnError()
    {
        $this->expectException(IOException::class);
        $file = $this->workspace.\DIRECTORY_SEPARATOR.'does-not-exist';
        $newPath = $this->workspace.\DIRECTORY_SEPARATOR.'new_file';

        $this->filesystem->rename($file, $newPath);
    }

    public function testSymlink()
    {
        if ('\\' === \DIRECTORY_SEPARATOR) {
            $this->markTestSkipped('Windows does not support creating "broken" symlinks');
        }

        $file = $this->workspace.\DIRECTORY_SEPARATOR.'file';
        $link = $this->workspace.\DIRECTORY_SEPARATOR.'link';

        // $file does not exist right now: creating "broken" links is a wanted feature
        $this->filesystem->symlink($file, $link);

        $this->assertTrue(is_link($link));

        // Create the linked file AFTER creating the link
        touch($file);

        $this->assertEquals($file, readlink($link));
    }

    #[Depends('testSymlink')]
    public function testRemoveSymlink()
    {
        $this->markAsSkippedIfSymlinkIsMissing();

        $link = $this->workspace.\DIRECTORY_SEPARATOR.'link';

        $this->filesystem->remove($link);

        $this->assertFalse(is_link($link));
        $this->assertFalse(is_file($link));
        $this->assertDirectoryDoesNotExist($link);
    }

    public function testSymlinkIsOverwrittenIfPointsToDifferentTarget()
    {
        $this->markAsSkippedIfSymlinkIsMissing();

        $file = $this->workspace.\DIRECTORY_SEPARATOR.'file';
        $link = $this->workspace.\DIRECTORY_SEPARATOR.'link';

        touch($file);
        symlink($this->workspace, $link);

        $this->filesystem->symlink($file, $link);

        $this->assertTrue(is_link($link));
        $this->assertEquals($file, readlink($link));
    }

    public function testSymlinkIsNotOverwrittenIfAlreadyCreated()
    {
        $this->markAsSkippedIfSymlinkIsMissing();

        $file = $this->workspace.\DIRECTORY_SEPARATOR.'file';
        $link = $this->workspace.\DIRECTORY_SEPARATOR.'link';

        touch($file);
        symlink($file, $link);

        $this->filesystem->symlink($file, $link);

        $this->assertTrue(is_link($link));
        $this->assertEquals($file, readlink($link));
    }

    public function testSymlinkCreatesTargetDirectoryIfItDoesNotExist()
    {
        $this->markAsSkippedIfSymlinkIsMissing();

        $file = $this->workspace.\DIRECTORY_SEPARATOR.'file';
        $link1 = $this->workspace.\DIRECTORY_SEPARATOR.'dir'.\DIRECTORY_SEPARATOR.'link';
        $link2 = $this->workspace.\DIRECTORY_SEPARATOR.'dir'.\DIRECTORY_SEPARATOR.'subdir'.\DIRECTORY_SEPARATOR.'link';

        touch($file);

        $this->filesystem->symlink($file, $link1);
        $this->filesystem->symlink($file, $link2);

        $this->assertTrue(is_link($link1));
        $this->assertEquals($file, readlink($link1));
        $this->assertTrue(is_link($link2));
        $this->assertEquals($file, readlink($link2));
    }

    public function testLink()
    {
        $this->markAsSkippedIfLinkIsMissing();

        $file = $this->workspace.\DIRECTORY_SEPARATOR.'file';
        $link = $this->workspace.\DIRECTORY_SEPARATOR.'link';

        touch($file);
        $this->filesystem->hardlink($file, $link);

        $this->assertTrue(is_file($link));
        $this->assertEquals(fileinode($file), fileinode($link));
    }

    #[Depends('testLink')]
    public function testRemoveLink()
    {
        $this->markAsSkippedIfLinkIsMissing();

        $link = $this->workspace.\DIRECTORY_SEPARATOR.'link';

        $this->filesystem->remove($link);

        $this->assertFalse(is_file($link));
    }

    public function testLinkIsOverwrittenIfPointsToDifferentTarget()
    {
        $this->markAsSkippedIfLinkIsMissing();

        $file = $this->workspace.\DIRECTORY_SEPARATOR.'file';
        $file2 = $this->workspace.\DIRECTORY_SEPARATOR.'file2';
        $link = $this->workspace.\DIRECTORY_SEPARATOR.'link';

        touch($file);
        touch($file2);
        link($file2, $link);

        $this->filesystem->hardlink($file, $link);

        $this->assertTrue(is_file($link));
        $this->assertEquals(fileinode($file), fileinode($link));
    }

    public function testLinkIsNotOverwrittenIfAlreadyCreated()
    {
        $this->markAsSkippedIfLinkIsMissing();

        $file = $this->workspace.\DIRECTORY_SEPARATOR.'file';
        $link = $this->workspace.\DIRECTORY_SEPARATOR.'link';

        touch($file);
        link($file, $link);

        $this->filesystem->hardlink($file, $link);

        $this->assertTrue(is_file($link));
        $this->assertEquals(fileinode($file), fileinode($link));
    }

    public function testLinkWithSeveralTargets()
    {
        $this->markAsSkippedIfLinkIsMissing();

        $file = $this->workspace.\DIRECTORY_SEPARATOR.'file';
        $link1 = $this->workspace.\DIRECTORY_SEPARATOR.'link';
        $link2 = $this->workspace.\DIRECTORY_SEPARATOR.'link2';

        touch($file);

        $this->filesystem->hardlink($file, [$link1, $link2]);

        $this->assertTrue(is_file($link1));
        $this->assertEquals(fileinode($file), fileinode($link1));
        $this->assertTrue(is_file($link2));
        $this->assertEquals(fileinode($file), fileinode($link2));
    }

    public function testLinkWithSameTarget()
    {
        $this->markAsSkippedIfLinkIsMissing();

        $file = $this->workspace.\DIRECTORY_SEPARATOR.'file';
        $link = $this->workspace.\DIRECTORY_SEPARATOR.'link';

        touch($file);

        // practically same as testLinkIsNotOverwrittenIfAlreadyCreated
        $this->filesystem->hardlink($file, [$link, $link]);

        $this->assertTrue(is_file($link));
        $this->assertEquals(fileinode($file), fileinode($link));
    }

    public function testReadRelativeLink()
    {
        $this->markAsSkippedIfSymlinkIsMissing();

        if ('\\' === \DIRECTORY_SEPARATOR) {
            $this->markTestSkipped('Relative symbolic links are not supported on Windows');
        }

        $file = $this->workspace.'/file';
        $link1 = $this->workspace.'/dir/link';
        $link2 = $this->workspace.'/dir/link2';
        touch($file);

        $this->filesystem->symlink('../file', $link1);
        $this->filesystem->symlink('link', $link2);

        $this->assertEquals($this->normalize('../file'), $this->filesystem->readlink($link1));
        $this->assertEquals('link', $this->filesystem->readlink($link2));
        $this->assertEquals($file, $this->filesystem->readlink($link1, true));
        $this->assertEquals($file, $this->filesystem->readlink($link2, true));
        $this->assertEquals($file, $this->filesystem->readlink($file, true));
    }

    public function testReadAbsoluteLink()
    {
        $this->markAsSkippedIfSymlinkIsMissing();

        $file = $this->normalize($this->workspace.'/file');
        $link1 = $this->normalize($this->workspace.'/dir/link');
        $link2 = $this->normalize($this->workspace.'/dir/link2');
        touch($file);

        $this->filesystem->symlink($file, $link1);
        $this->filesystem->symlink($link1, $link2);

        $this->assertEquals($file, $this->filesystem->readlink($link1));

        $this->assertEquals($link1, $this->filesystem->readlink($link2));
        $this->assertEquals($file, $this->filesystem->readlink($link1, true));
        $this->assertEquals($file, $this->filesystem->readlink($link2, true));
        $this->assertEquals($file, $this->filesystem->readlink($file, true));
    }

    public function testReadBrokenLink()
    {
        $this->markAsSkippedIfSymlinkIsMissing();

        $file = Path::join($this->workspace, 'file');
        $link = Path::join($this->workspace, 'link');

        touch($file);
        $this->filesystem->symlink($file, $link);
        $this->filesystem->remove($file);

        $this->assertEquals($file, Path::normalize($this->filesystem->readlink($link)));
        $this->assertNull($this->filesystem->readlink($link, true));

        touch($file);
        $this->assertEquals($file, Path::normalize($this->filesystem->readlink($link, true)));
    }

    public function testReadLinkDefaultPathDoesNotExist()
    {
        $this->assertNull($this->filesystem->readlink($this->normalize($this->workspace.'/invalid')));
    }

    public function testReadLinkDefaultPathNotLink()
    {
        $file = $this->normalize($this->workspace.'/file');
        touch($file);

        $this->assertNull($this->filesystem->readlink($file));
    }

    public function testReadLinkCanonicalizePath()
    {
        $this->markAsSkippedIfSymlinkIsMissing();

        $file = $this->normalize($this->workspace.'/file');
        mkdir($this->normalize($this->workspace.'/dir'));
        touch($file);

        $this->assertEquals($file, $this->filesystem->readlink($this->normalize($this->workspace.'/dir/../file'), true));
    }

    public function testReadLinkCanonicalizedPathDoesNotExist()
    {
        $this->assertNull($this->filesystem->readlink($this->normalize($this->workspace.'invalid'), true));
    }

    #[DataProvider('providePathsForMakePathRelative')]
    public function testMakePathRelative($endPath, $startPath, $expectedPath)
    {
        $path = $this->filesystem->makePathRelative($endPath, $startPath);

        $this->assertEquals($expectedPath, $path);
    }

    public static function providePathsForMakePathRelative()
    {
        $paths = [
            ['/var/lib/symfony/src/Symfony/', '/var/lib/symfony/src/Symfony/Component', '../'],
            ['/var/lib/symfony/src/Symfony/', '/var/lib/symfony/src/Symfony/Component/', '../'],
            ['/var/lib/symfony/src/Symfony', '/var/lib/symfony/src/Symfony/Component', '../'],
            ['/var/lib/symfony/src/Symfony', '/var/lib/symfony/src/Symfony/Component/', '../'],
            ['/usr/lib/symfony/', '/var/lib/symfony/src/Symfony/Component', '../../../../../../usr/lib/symfony/'],
            ['/var/lib/symfony/src/Symfony/', '/var/lib/symfony/', 'src/Symfony/'],
            ['/aa/bb', '/aa/bb', './'],
            ['/aa/bb', '/aa/bb/', './'],
            ['/aa/bb/', '/aa/bb', './'],
            ['/aa/bb/', '/aa/bb/', './'],
            ['/aa/bb/cc', '/aa/bb/cc/dd', '../'],
            ['/aa/bb/cc', '/aa/bb/cc/dd/', '../'],
            ['/aa/bb/cc/', '/aa/bb/cc/dd', '../'],
            ['/aa/bb/cc/', '/aa/bb/cc/dd/', '../'],
            ['/aa/bb/cc', '/aa', 'bb/cc/'],
            ['/aa/bb/cc', '/aa/', 'bb/cc/'],
            ['/aa/bb/cc/', '/aa', 'bb/cc/'],
            ['/aa/bb/cc/', '/aa/', 'bb/cc/'],
            ['/a/aab/bb', '/a/aa', '../aab/bb/'],
            ['/a/aab/bb', '/a/aa/', '../aab/bb/'],
            ['/a/aab/bb/', '/a/aa', '../aab/bb/'],
            ['/a/aab/bb/', '/a/aa/', '../aab/bb/'],
            ['/a/aab/bb/', '/', 'a/aab/bb/'],
            ['/a/aab/bb/', '/b/aab', '../../a/aab/bb/'],
            ['/aab/bb', '/aa', '../aab/bb/'],
            ['/aab', '/aa', '../aab/'],
            ['/aa/bb/cc', '/aa/dd/..', 'bb/cc/'],
            ['/aa/../bb/cc', '/aa/dd/..', '../bb/cc/'],
            ['/aa/bb/../../cc', '/aa/../dd/..', 'cc/'],
            ['/../aa/bb/cc', '/aa/dd/..', 'bb/cc/'],
            ['/../../aa/../bb/cc', '/aa/dd/..', '../bb/cc/'],
        ];

        if ('\\' === \DIRECTORY_SEPARATOR) {
            $paths[] = ['C:/aa/bb/cc', 'C:/aa/dd/..', 'bb/cc/'];
            $paths[] = ['C:/aa/bb/cc', 'c:/aa/dd/..', 'bb/cc/'];
            $paths[] = ['c:/aa/../bb/cc', 'c:/aa/dd/..', '../bb/cc/'];
            $paths[] = ['C:/aa/bb/../../cc', 'C:/aa/../dd/..', 'cc/'];
            $paths[] = ['C:/../aa/bb/cc', 'C:/aa/dd/..', 'bb/cc/'];
            $paths[] = ['C:/../../aa/../bb/cc', 'C:/aa/dd/..', '../bb/cc/'];
            $paths[] = ['D:/', 'C:/aa/../bb/cc', 'D:/'];
            $paths[] = ['D:/aa/bb', 'C:/aa', 'D:/aa/bb/'];
            $paths[] = ['D:/../../aa/../bb/cc', 'C:/aa/dd/..', 'D:/bb/cc/'];
            $paths[] = ['c:\var\lib/symfony/src/Symfony/', 'c:/var/lib/symfony/', 'src/Symfony/'];
        }

        return $paths;
    }

    public function testMakePathRelativeWithRelativeStartPath()
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The start path "var/lib/symfony/src/Symfony/Component" is not absolute.');
        $this->assertSame('../../../', $this->filesystem->makePathRelative('/var/lib/symfony/', 'var/lib/symfony/src/Symfony/Component'));
    }

    public function testMakePathRelativeWithRelativeEndPath()
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The end path "var/lib/symfony/" is not absolute.');
        $this->assertSame('../../../', $this->filesystem->makePathRelative('var/lib/symfony/', '/var/lib/symfony/src/Symfony/Component'));
    }

    public function testMakePathRelativeWithExistingFile()
    {
        $dir = $this->workspace.\DIRECTORY_SEPARATOR.'foo'.\DIRECTORY_SEPARATOR.'bar';
        mkdir($dir, 0o777, true);
        $file = $dir.\DIRECTORY_SEPARATOR.'test.txt';
        touch($file);

        // File path must not get a trailing slash
        $this->assertSame('foo/bar/test.txt', $this->filesystem->makePathRelative($file, $this->workspace));
        // Directory path must still get a trailing slash
        $this->assertSame('foo/bar/', $this->filesystem->makePathRelative($dir, $this->workspace));
    }

    public function testMirrorCopiesFilesAndDirectoriesRecursively()
    {
        $sourcePath = $this->workspace.\DIRECTORY_SEPARATOR.'source'.\DIRECTORY_SEPARATOR;
        $directory = $sourcePath.'directory'.\DIRECTORY_SEPARATOR;
        $file1 = $directory.'file1';
        $file2 = $sourcePath.'file2';

        mkdir($sourcePath);
        mkdir($directory);
        file_put_contents($file1, 'FILE1');
        file_put_contents($file2, 'FILE2');

        $targetPath = $this->workspace.\DIRECTORY_SEPARATOR.'target'.\DIRECTORY_SEPARATOR;

        $this->filesystem->mirror($sourcePath, $targetPath);

        $this->assertDirectoryExists($targetPath);
        $this->assertDirectoryExists($targetPath.'directory');
        $this->assertFileEquals($file1, $targetPath.'directory'.\DIRECTORY_SEPARATOR.'file1');
        $this->assertFileEquals($file2, $targetPath.'file2');

        $this->filesystem->remove($file1);

        $this->filesystem->mirror($sourcePath, $targetPath, null, ['delete' => false]);
        $this->assertTrue($this->filesystem->exists($targetPath.'directory'.\DIRECTORY_SEPARATOR.'file1'));

        $this->filesystem->mirror($sourcePath, $targetPath, null, ['delete' => true]);
        $this->assertFalse($this->filesystem->exists($targetPath.'directory'.\DIRECTORY_SEPARATOR.'file1'));

        file_put_contents($file1, 'FILE1');

        $this->filesystem->mirror($sourcePath, $targetPath, null, ['delete' => true]);
        $this->assertTrue($this->filesystem->exists($targetPath.'directory'.\DIRECTORY_SEPARATOR.'file1'));

        $this->filesystem->remove($directory);
        $this->filesystem->mirror($sourcePath, $targetPath, null, ['delete' => true]);
        $this->assertFalse($this->filesystem->exists($targetPath.'directory'));
        $this->assertFalse($this->filesystem->exists($targetPath.'directory'.\DIRECTORY_SEPARATOR.'file1'));
    }

    public function testMirrorWithCustomIteratorAndDeleteOption()
    {
        $sourcePath = $this->workspace.\DIRECTORY_SEPARATOR.'source-with-a-longer-name'.\DIRECTORY_SEPARATOR;
        $targetPath = $this->workspace.\DIRECTORY_SEPARATOR.'target'.\DIRECTORY_SEPARATOR;

        mkdir($sourcePath);
        file_put_contents($sourcePath.'file1', 'FILE1');

        mkdir($targetPath);
        file_put_contents($targetPath.'obsolete', 'OBSOLETE');

        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($sourcePath, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::SELF_FIRST);

        $this->filesystem->mirror($sourcePath, $targetPath, $iterator, ['delete' => true]);

        $this->assertStringEqualsFile($sourcePath.'file1', 'FILE1');
        $this->assertStringEqualsFile($targetPath.'file1', 'FILE1');
        $this->assertFileDoesNotExist($targetPath.'obsolete');
    }

    public function testMirrorWithDeleteOptionReplacesFilesWithDirectoriesAndDirectoriesWithFiles()
    {
        $sourcePath = $this->workspace.\DIRECTORY_SEPARATOR.'source'.\DIRECTORY_SEPARATOR;
        $targetPath = $this->workspace.\DIRECTORY_SEPARATOR.'target'.\DIRECTORY_SEPARATOR;

        mkdir($sourcePath.'foo', 0o777, true);
        file_put_contents($sourcePath.'foo'.\DIRECTORY_SEPARATOR.'file', 'FOO');
        file_put_contents($sourcePath.'bar', 'BAR');

        mkdir($targetPath.'bar', 0o777, true);
        file_put_contents($targetPath.'bar'.\DIRECTORY_SEPARATOR.'file', 'OLD BAR');
        file_put_contents($targetPath.'foo', 'OLD FOO');

        $this->filesystem->mirror($sourcePath, $targetPath, null, ['delete' => true]);

        $this->assertStringEqualsFile($targetPath.'foo'.\DIRECTORY_SEPARATOR.'file', 'FOO');
        $this->assertStringEqualsFile($targetPath.'bar', 'BAR');
    }

    public function testMirrorWithDeleteOptionKeepsLinksToDirectories()
    {
        $basePath = $this->workspace.\DIRECTORY_SEPARATOR;
        mkdir($basePath.'source'.\DIRECTORY_SEPARATOR.'uploads', 0o777, true);
        file_put_contents($basePath.'source'.\DIRECTORY_SEPARATOR.'uploads'.\DIRECTORY_SEPARATOR.'new', 'NEW');
        mkdir($basePath.'shared');
        file_put_contents($basePath.'shared'.\DIRECTORY_SEPARATOR.'old', 'OLD');
        mkdir($basePath.'target');
        $link = $basePath.'target'.\DIRECTORY_SEPARATOR.'uploads';

        if ('\\' === \DIRECTORY_SEPARATOR) {
            exec(\sprintf('mklink /J "%s" "%s"', $link, $basePath.'shared'), $output, $exitCode);
            $this->assertSame(0, $exitCode, implode("\n", $output));
        } else {
            symlink($basePath.'shared', $link);
        }

        $this->filesystem->mirror($basePath.'source', $basePath.'target', null, ['delete' => true]);

        $this->assertStringEqualsFile($basePath.'shared'.\DIRECTORY_SEPARATOR.'new', 'NEW');
        $this->assertStringEqualsFile($basePath.'shared'.\DIRECTORY_SEPARATOR.'old', 'OLD');
    }

    public function testMirrorRejectsAFileBeforeCleaningTheDestination()
    {
        file_put_contents($this->workspace.'/source', 'invalid');
        mkdir($this->workspace.'/target');
        file_put_contents($this->workspace.'/target/backup', 'data');

        try {
            $this->filesystem->mirror($this->workspace.'/source', $this->workspace.'/target', null, ['delete' => true]);
            $this->fail('Expected an invalid mirror source to be rejected.');
        } catch (IOException|\UnexpectedValueException) {
            $this->assertStringEqualsFile($this->workspace.'/target/backup', 'data');
        }
    }

    public function testMirrorDoesNotCopyPreviousBackupsIntoThemselves()
    {
        mkdir($this->workspace.'/backup');
        file_put_contents($this->workspace.'/backup/previous', 'previous');
        file_put_contents($this->workspace.'/current', 'current');

        $this->filesystem->mirror($this->workspace, $this->workspace.'/backup');

        $this->assertStringEqualsFile($this->workspace.'/backup/current', 'current');
        $this->assertFileDoesNotExist($this->workspace.'/backup/backup/previous');
    }

    public function testMirrorCreatesEmptyDirectory()
    {
        $sourcePath = $this->workspace.\DIRECTORY_SEPARATOR.'source'.\DIRECTORY_SEPARATOR;

        mkdir($sourcePath);

        $targetPath = $this->workspace.\DIRECTORY_SEPARATOR.'target'.\DIRECTORY_SEPARATOR;

        $this->filesystem->mirror($sourcePath, $targetPath);

        $this->assertDirectoryExists($targetPath);

        $this->filesystem->remove($sourcePath);
    }

    public function testMirrorCopiesLinks()
    {
        $this->markAsSkippedIfSymlinkIsMissing();

        $sourcePath = $this->workspace.\DIRECTORY_SEPARATOR.'source'.\DIRECTORY_SEPARATOR;

        mkdir($sourcePath);
        file_put_contents($sourcePath.'file1', 'FILE1');
        symlink($sourcePath.'file1', $sourcePath.'link1');

        $targetPath = $this->workspace.\DIRECTORY_SEPARATOR.'target'.\DIRECTORY_SEPARATOR;

        $this->filesystem->mirror($sourcePath, $targetPath);

        $this->assertDirectoryExists($targetPath);
        $this->assertFileEquals($sourcePath.'file1', $targetPath.'link1');
        $this->assertTrue(is_link($targetPath.\DIRECTORY_SEPARATOR.'link1'));
    }

    public function testMirrorCopiesLinksByFollowingSymlinks()
    {
        $this->markAsSkippedIfSymlinkIsMissing();

        $sourcePath = $this->workspace.\DIRECTORY_SEPARATOR.'source'.\DIRECTORY_SEPARATOR;

        mkdir($sourcePath);
        file_put_contents($sourcePath.'file1', 'FILE1');
        symlink($sourcePath.'file1', $sourcePath.'link1');

        $targetPath = $this->workspace.\DIRECTORY_SEPARATOR.'target'.\DIRECTORY_SEPARATOR;

        $this->filesystem->mirror($sourcePath, $targetPath, null, ['follow_symlinks' => true]);

        $this->assertDirectoryExists($targetPath);
        $this->assertFileEquals($sourcePath.'file1', $targetPath.'link1');
        $this->assertFalse(is_link($targetPath.\DIRECTORY_SEPARATOR.'link1'));
    }

    #[Group('legacy')]
    #[IgnoreDeprecations]
    public function testMirrorCopyOnWindowsOptionTriggersDeprecation()
    {
        $this->markAsSkippedIfSymlinkIsMissing();

        $this->expectUserDeprecationMessage('Since symfony/filesystem 8.1: Calling "Symfony\Component\Filesystem\Filesystem::mirror()" with option "copy_on_windows" is deprecated, use option "follow_symlinks" instead.');

        $sourcePath = $this->workspace.\DIRECTORY_SEPARATOR.'source'.\DIRECTORY_SEPARATOR;

        mkdir($sourcePath);
        file_put_contents($sourcePath.'file1', 'FILE1');
        symlink($sourcePath.'file1', $sourcePath.'link1');

        $targetPath = $this->workspace.\DIRECTORY_SEPARATOR.'target'.\DIRECTORY_SEPARATOR;

        $this->filesystem->mirror($sourcePath, $targetPath, null, ['copy_on_windows' => true]);

        $this->assertDirectoryExists($targetPath);
        $this->assertFileEquals($sourcePath.'file1', $targetPath.'link1');
        $this->assertFalse(is_link($targetPath.\DIRECTORY_SEPARATOR.'link1'));
    }

    #[Group('legacy')]
    #[IgnoreDeprecations]
    public function testMirrorFollowSymlinksOverridesCopyOnWindows()
    {
        $this->markAsSkippedIfSymlinkIsMissing();

        $sourcePath = $this->workspace.\DIRECTORY_SEPARATOR.'source'.\DIRECTORY_SEPARATOR;

        mkdir($sourcePath);
        file_put_contents($sourcePath.'file1', 'FILE1');
        symlink($sourcePath.'file1', $sourcePath.'link1');

        $targetPath = $this->workspace.\DIRECTORY_SEPARATOR.'target'.\DIRECTORY_SEPARATOR;

        $this->filesystem->mirror($sourcePath, $targetPath, null, ['follow_symlinks' => false, 'copy_on_windows' => true]);

        $this->assertDirectoryExists($targetPath);
        $this->assertFileEquals($sourcePath.'file1', $targetPath.'link1');
        $this->assertTrue(is_link($targetPath.\DIRECTORY_SEPARATOR.'link1'));
    }

    public function testMirrorCopiesLinkedDirectoryContents()
    {
        $this->markAsSkippedIfSymlinkIsMissing(true);

        $sourcePath = $this->workspace.\DIRECTORY_SEPARATOR.'source'.\DIRECTORY_SEPARATOR;

        mkdir($sourcePath.'nested/', 0o777, true);
        file_put_contents($sourcePath.'/nested/file1.txt', 'FILE1');
        // Note: We symlink directory, not file
        symlink($sourcePath.'nested', $sourcePath.'link1');

        $targetPath = $this->workspace.\DIRECTORY_SEPARATOR.'target'.\DIRECTORY_SEPARATOR;

        $this->filesystem->mirror($sourcePath, $targetPath);

        $this->assertDirectoryExists($targetPath);
        $this->assertFileEquals($sourcePath.'/nested/file1.txt', $targetPath.'link1/file1.txt');
        $this->assertTrue(is_link($targetPath.\DIRECTORY_SEPARATOR.'link1'));
    }

    public function testMirrorCopiesRelativeLinkedContents()
    {
        $this->markAsSkippedIfSymlinkIsMissing(true);

        $sourcePath = $this->workspace.\DIRECTORY_SEPARATOR.'source'.\DIRECTORY_SEPARATOR;
        $oldPath = getcwd();

        mkdir($sourcePath.'nested/', 0o777, true);
        file_put_contents($sourcePath.'/nested/file1.txt', 'FILE1');
        // Note: Create relative symlink
        chdir($sourcePath);
        symlink('nested', 'link1');

        chdir($oldPath);

        $targetPath = $this->workspace.\DIRECTORY_SEPARATOR.'target'.\DIRECTORY_SEPARATOR;

        $this->filesystem->mirror($sourcePath, $targetPath);

        $this->assertDirectoryExists($targetPath);
        $this->assertFileEquals($sourcePath.'/nested/file1.txt', $targetPath.'link1/file1.txt');
        $this->assertTrue(is_link($targetPath.\DIRECTORY_SEPARATOR.'link1'));
        $this->assertEquals('\\' === \DIRECTORY_SEPARATOR ? realpath($sourcePath.'\nested') : 'nested', readlink($targetPath.\DIRECTORY_SEPARATOR.'link1'));
    }

    public function testMirrorContentsWithSameNameAsSourceOrTargetWithoutDeleteOption()
    {
        $sourcePath = $this->workspace.\DIRECTORY_SEPARATOR.'source'.\DIRECTORY_SEPARATOR;

        mkdir($sourcePath);
        touch($sourcePath.'source');
        touch($sourcePath.'target');

        $targetPath = $this->workspace.\DIRECTORY_SEPARATOR.'target'.\DIRECTORY_SEPARATOR;

        $oldPath = getcwd();
        chdir($this->workspace);

        $this->filesystem->mirror('source', $targetPath);

        chdir($oldPath);

        $this->assertDirectoryExists($targetPath);
        $this->assertFileExists($targetPath.'source');
        $this->assertFileExists($targetPath.'target');
    }

    public function testMirrorContentsWithSameNameAsSourceOrTargetWithDeleteOption()
    {
        $sourcePath = $this->workspace.\DIRECTORY_SEPARATOR.'source'.\DIRECTORY_SEPARATOR;

        mkdir($sourcePath);
        touch($sourcePath.'source');

        $targetPath = $this->workspace.\DIRECTORY_SEPARATOR.'target'.\DIRECTORY_SEPARATOR;

        mkdir($targetPath);
        touch($targetPath.'source');
        touch($targetPath.'target');

        $oldPath = getcwd();
        chdir($this->workspace);

        $this->filesystem->mirror('source', 'target', null, ['delete' => true]);

        chdir($oldPath);

        $this->assertDirectoryExists($targetPath);
        $this->assertFileExists($targetPath.'source');
        $this->assertFileDoesNotExist($targetPath.'target');
    }

    public function testMirrorAvoidCopyingTargetDirectoryIfInSourceDirectory()
    {
        $sourcePath = $this->workspace.\DIRECTORY_SEPARATOR.'source'.\DIRECTORY_SEPARATOR;
        $directory = $sourcePath.'directory'.\DIRECTORY_SEPARATOR;
        $file1 = $directory.'file1';
        $file2 = $sourcePath.'file2';

        mkdir($sourcePath);
        mkdir($directory);
        file_put_contents($file1, 'FILE1');
        file_put_contents($file2, 'FILE2');

        $targetPath = $sourcePath.'target'.\DIRECTORY_SEPARATOR;

        if ('\\' !== \DIRECTORY_SEPARATOR) {
            $this->filesystem->symlink($targetPath, $sourcePath.'target_simlink');
        }

        $this->filesystem->mirror($sourcePath, $targetPath, null, ['delete' => true]);

        $this->assertTrue($this->filesystem->exists($targetPath));
        $this->assertTrue($this->filesystem->exists($targetPath.'directory'));

        $this->assertFileEquals($file1, $targetPath.'directory'.\DIRECTORY_SEPARATOR.'file1');
        $this->assertFileEquals($file2, $targetPath.'file2');

        $this->assertFalse($this->filesystem->exists($targetPath.'target_simlink'));
        $this->assertFalse($this->filesystem->exists($targetPath.'target'));
    }

    public function testMirrorRefusesToDeleteTheSourceThroughALinkToItsParent()
    {
        $this->markAsSkippedIfSymlinkIsMissing();

        $parent = $this->workspace.'/parent';
        $this->filesystem->mkdir($parent.'/source');
        file_put_contents($parent.'/source/file', 'content');
        $this->filesystem->symlink($parent, $this->workspace.'/link');

        try {
            $this->filesystem->mirror($parent.'/source', $this->workspace.'/link', null, ['delete' => true]);
            $this->fail('Mirroring should fail before removing the source.');
        } catch (IOException) {
            $this->assertStringEqualsFile($parent.'/source/file', 'content');
        }
    }

    public function testMirrorFromSubdirectoryInToParentDirectory()
    {
        $targetPath = $this->workspace.\DIRECTORY_SEPARATOR.'foo'.\DIRECTORY_SEPARATOR;
        $sourcePath = $targetPath.'bar'.\DIRECTORY_SEPARATOR;
        $file1 = $sourcePath.'file1';
        $file2 = $sourcePath.'file2';

        $this->filesystem->mkdir($sourcePath);
        file_put_contents($file1, 'FILE1');
        file_put_contents($file2, 'FILE2');

        $this->filesystem->mirror($sourcePath, $targetPath);

        $this->assertFileEquals($file1, $targetPath.'file1');
    }

    #[DataProvider('providePathsForIsAbsolutePath')]
    public function testIsAbsolutePath($path, $expectedResult)
    {
        $result = $this->filesystem->isAbsolutePath($path);

        $this->assertEquals($expectedResult, $result);
    }

    public static function providePathsForIsAbsolutePath()
    {
        $paths = [
            ['/var/lib', true],
            ['var/lib', false],
            ['../var/lib', false],
            ['', false],
        ];

        if ('\\' === \DIRECTORY_SEPARATOR) {
            $paths[] = ['c:\\\\var\\lib', true];
            $paths[] = ['\\var\\lib', true];
        }

        return $paths;
    }

    public function testTempnam()
    {
        $dirname = $this->workspace;

        $filename = $this->filesystem->tempnam($dirname, 'foo');

        $this->assertFileExists($filename);
    }

    public function testTempDir()
    {
        $dirname = $this->filesystem->tempDir($this->workspace, 'foo');

        $this->assertDirectoryExists($dirname);
        $this->assertStringStartsWith('foo', basename($dirname));
        $this->assertSame([], array_values(array_diff(scandir($dirname), ['.', '..'])));
    }

    public function testTempDirIsUnique()
    {
        $dirname = $this->filesystem->tempDir($this->workspace, 'foo');
        $otherDirname = $this->filesystem->tempDir($this->workspace, 'foo');

        $this->assertNotSame($dirname, $otherDirname);
    }

    public function testTempDirSkipsTakenNames()
    {
        stream_wrapper_register('taken', TakenNamesStream::class);
        TakenNamesStream::$takenNames = 2;
        TakenNamesStream::$names = [];

        try {
            $dirname = $this->filesystem->tempDir('taken://tmp', 'foo');
        } finally {
            stream_wrapper_unregister('taken');
        }

        $this->assertCount(3, TakenNamesStream::$names);
        $this->assertSame(TakenNamesStream::$names[2], $dirname);
    }

    public function testTempDirIsPrivate()
    {
        if ('\\' === \DIRECTORY_SEPARATOR) {
            $this->markTestSkipped('This test cannot run on Windows.');
        }

        $oldUmask = umask(0o000);
        try {
            $dirname = $this->filesystem->tempDir($this->workspace, 'foo');

            $this->assertSame(0o700, fileperms($dirname) & 0o777);
            $this->assertSame(0o000, umask());
        } finally {
            umask($oldUmask);
        }
    }

    public function testTempDirWithFileScheme()
    {
        $scheme = 'file://';

        $dirname = $this->filesystem->tempDir($scheme.$this->workspace, 'foo');

        $this->assertStringStartsWith($scheme, $dirname);
        $this->assertDirectoryExists($dirname);
        $this->assertDirectoryExists($this->workspace.'/'.basename($dirname));
    }

    public function testTempDirFailsIfTheParentDirectoryDoesNotExist()
    {
        $this->expectException(IOException::class);
        $this->expectExceptionMessageMatches('/^A temporary directory could not be created/');

        $this->filesystem->tempDir($this->workspace.'/does-not-exist', 'foo');
    }

    public function testTempnamWithSuffixIsPrivate()
    {
        if ('\\' === \DIRECTORY_SEPARATOR) {
            $this->markTestSkipped('This test cannot run on Windows.');
        }

        $oldUmask = umask(0o022);
        try {
            $filename = $this->filesystem->tempnam($this->workspace, 'foo', '.txt');

            $this->assertFileExists($filename);
            $this->assertSame(0o600, fileperms($filename) & 0o777);
            $this->assertSame(0o022, umask());
        } finally {
            umask($oldUmask);
        }
    }

    public function testTempnamTrimsTrailingWhitespaceFromTruncatedPrefix()
    {
        // PHP's tempnam() truncates the prefix to 63 characters; if that leaves a
        // trailing space, the file creation fails on Windows. See #64722.
        $prefix = str_repeat('a', 62).' suffix';

        $filename = $this->filesystem->tempnam($this->workspace, $prefix);

        $this->assertFileExists($filename);
        $this->assertStringNotContainsString(' ', basename($filename));
    }

    public function testTempnamWithFileScheme()
    {
        $scheme = 'file://';
        $dirname = $scheme.$this->workspace;

        $filename = $this->filesystem->tempnam($dirname, 'foo');

        $this->assertStringStartsWith($scheme, $filename);
        $this->assertFileExists($filename);
    }

    public function testTempnamWithMockScheme()
    {
        stream_wrapper_register('mock', 'Symfony\Component\Filesystem\Tests\Fixtures\MockStream\MockStream');

        $scheme = 'mock://';
        $dirname = $scheme.$this->workspace;

        $filename = $this->filesystem->tempnam($dirname, 'foo');

        $this->assertStringStartsWith($scheme, $filename);
        $this->assertFileExists($filename);
    }

    public function testTempnamWithZlibSchemeFails()
    {
        $this->expectException(IOException::class);
        $scheme = 'compress.zlib://';
        $dirname = $scheme.$this->workspace;

        // The compress.zlib:// stream does not support mode x: creates the file, errors "failed to open stream: operation failed" and returns false
        $this->filesystem->tempnam($dirname, 'bar');
    }

    public function testTempnamWithPHPTempSchemeFails()
    {
        $scheme = 'php://temp';
        $dirname = $scheme;

        $filename = $this->filesystem->tempnam($dirname, 'bar');

        $this->assertStringStartsWith($scheme, $filename);

        // The php://temp stream deletes the file after close
        $this->assertFileDoesNotExist($filename);
    }

    public function testTempnamWithPharSchemeFails()
    {
        $this->expectException(IOException::class);
        // Skip test if Phar disabled phar.readonly must be 0 in php.ini
        if (!\Phar::canWrite()) {
            $this->markTestSkipped('This test cannot run when phar.readonly is 1.');
        }

        $scheme = 'phar://';
        $dirname = $scheme.$this->workspace;
        $pharname = 'foo.phar';

        new \Phar($this->workspace.'/'.$pharname, 0, $pharname);
        // The phar:// stream does not support mode x: fails to create file, errors "failed to open stream: phar error: "$filename" is not a file in phar "$pharname"" and returns false
        $this->filesystem->tempnam($dirname, $pharname.'/bar');
    }

    public function testTempnamWithHTTPSchemeFails()
    {
        $this->expectException(IOException::class);
        $scheme = 'http://';
        $dirname = $scheme.$this->workspace;

        // The http:// scheme is read-only
        $this->filesystem->tempnam($dirname, 'bar');
    }

    public function testTempnamOnUnwritableFallsBackToSysTmp()
    {
        $scheme = 'file://';
        $dirname = $scheme.$this->workspace.\DIRECTORY_SEPARATOR.'does_not_exist';

        $filename = $this->filesystem->tempnam($dirname, 'bar');
        $realTempDir = realpath(sys_get_temp_dir());
        $this->assertStringStartsWith(rtrim($scheme.$realTempDir, \DIRECTORY_SEPARATOR), $filename);
        $this->assertFileExists($filename);

        // Tear down
        @unlink($filename);
    }

    public function testTempnamWithSuffix()
    {
        $dirname = $this->workspace;
        $filename = $this->filesystem->tempnam($dirname, 'foo', '.bar');
        $this->assertStringEndsWith('.bar', $filename);
        $this->assertFileExists($filename);
    }

    public function testTempnamWithSuffix0()
    {
        $dirname = $this->workspace;
        $filename = $this->filesystem->tempnam($dirname, 'foo', '0');
        $this->assertStringEndsWith('0', $filename);
        $this->assertFileExists($filename);
    }

    public function testDumpFileRejectsCircularSymlinks()
    {
        $this->markAsSkippedIfSymlinkIsMissing();
        if (!@symlink($this->workspace.'/second', $this->workspace.'/first') || !@symlink($this->workspace.'/first', $this->workspace.'/second')) {
            $this->markTestSkipped('Cannot create circular symlinks on this filesystem.');
        }

        $filesystem = new class extends \Symfony\Component\Filesystem\Filesystem {
            private int $calls = 0;

            public function readlink(string $path, bool $canonicalize = false): ?string
            {
                if (++$this->calls > 4) {
                    throw new \LogicException('Unbounded link resolution.');
                }

                return parent::readlink($path, $canonicalize);
            }
        };

        $this->expectException(IOException::class);
        $filesystem->dumpFile($this->workspace.'/first', 'data');
    }

    public function testDumpFileReplacesALinkThatCannotBeRead()
    {
        $this->markAsSkippedIfSymlinkIsMissing();
        file_put_contents($this->workspace.'/file', 'keep');
        symlink($this->workspace.'/file', $this->workspace.'/link');
        $filesystem = new class extends \Symfony\Component\Filesystem\Filesystem {
            public function readlink(string $path, bool $canonicalize = false): ?string
            {
                // what readlink() gives on failure, e.g. on Windows when the target of the link is missing
                return '';
            }
        };

        $filesystem->dumpFile($this->workspace.'/link', 'data');

        $this->assertFalse(is_link($this->workspace.'/link'));
        $this->assertStringEqualsFile($this->workspace.'/link', 'data');
        $this->assertStringEqualsFile($this->workspace.'/file', 'keep');
    }

    public function testDumpFile()
    {
        $filename = $this->workspace.\DIRECTORY_SEPARATOR.'foo'.\DIRECTORY_SEPARATOR.'baz.txt';

        // skip mode check on Windows
        if ('\\' !== \DIRECTORY_SEPARATOR) {
            $oldMask = umask(0o002);
        }

        $this->filesystem->dumpFile($filename, 'bar');
        $this->assertFileExists($filename);
        $this->assertStringEqualsFile($filename, 'bar');

        // skip mode check on Windows
        if ('\\' !== \DIRECTORY_SEPARATOR) {
            $this->assertFilePermissions(664, $filename);
            umask($oldMask);
        }
    }

    public function testDumpFilePreservesOriginalWhenInputStalls()
    {
        if (!\function_exists('stream_socket_pair')) {
            $this->markTestSkipped('Socket pairs are required.');
        }

        [$reader, $writer] = stream_socket_pair('\\' === \DIRECTORY_SEPARATOR ? \STREAM_PF_INET : \STREAM_PF_UNIX, \STREAM_SOCK_STREAM, \STREAM_IPPROTO_IP);
        stream_set_blocking($reader, false);
        fwrite($writer, 'partial');

        $file = $this->workspace.'/report.csv';
        file_put_contents($file, 'original');

        $this->expectException(IOException::class);
        try {
            $this->filesystem->dumpFile($file, $reader);
        } finally {
            $this->assertStringEqualsFile($file, 'original');
        }
    }

    public function testAppendReportsIncompleteInput()
    {
        if (!\function_exists('stream_socket_pair')) {
            $this->markTestSkipped('Socket pairs are required.');
        }

        [$reader, $writer] = stream_socket_pair('\\' === \DIRECTORY_SEPARATOR ? \STREAM_PF_INET : \STREAM_PF_UNIX, \STREAM_SOCK_STREAM, \STREAM_IPPROTO_IP);
        stream_set_blocking($reader, false);
        fwrite($writer, 'partial');

        $this->expectException(IOException::class);
        $this->filesystem->appendToFile($this->workspace.'/report.csv', $reader);
    }

    public function testDumpFileWithResource()
    {
        $filename = $this->workspace.\DIRECTORY_SEPARATOR.'foo'.\DIRECTORY_SEPARATOR.'baz.txt';

        $resource = fopen('php://memory', 'rw');
        fwrite($resource, 'bar');
        fseek($resource, 0);

        $this->filesystem->dumpFile($filename, $resource);

        fclose($resource);
        $this->assertFileExists($filename);
        $this->assertStringEqualsFile($filename, 'bar');
    }

    public function testDumpFileOverwritesAnExistingFile()
    {
        $filename = $this->workspace.\DIRECTORY_SEPARATOR.'foo.txt';
        file_put_contents($filename, 'FOO BAR');

        $this->filesystem->dumpFile($filename, 'bar');

        $this->assertFileExists($filename);
        $this->assertStringEqualsFile($filename, 'bar');
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testDumpFileReplacesAFileThatIsBeingRead()
    {
        require __DIR__.'/Fixtures/usleep.php';

        $filename = $this->workspace.'/foo.txt';
        file_put_contents($filename, 'FOO BAR');
        $reader = fopen($filename, 'r');
        $GLOBALS['filesystemUsleep'] = static fn () => \is_resource($reader) && fclose($reader);

        $this->filesystem->dumpFile($filename, 'bar');

        $this->assertStringEqualsFile($filename, 'bar');
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testRenameDoesNotWaitWhenTheTargetIsNotInUse()
    {
        require __DIR__.'/Fixtures/usleep.php';

        $waited = [];
        mkdir($this->workspace.'/dir');
        touch($this->workspace.'/file');
        touch($this->workspace.'/readonly');
        chmod($this->workspace.'/readonly', 0o444);

        foreach ([['missing', 'file'], ['file', 'dir'], ['file', 'readonly']] as [$origin, $target]) {
            $GLOBALS['filesystemUsleep'] = static function () use (&$waited, $origin, $target) { $waited[$origin.' to '.$target] = true; };

            try {
                $this->filesystem->rename($this->workspace.'/'.$origin, $this->workspace.'/'.$target, true);
            } catch (IOException) {
            }
        }

        chmod($this->workspace.'/readonly', 0o666);
        $this->assertSame([], $waited);
    }

    public function testDumpFileKeepsATemporaryFileThatAnotherProcessCreatedWithTheSameName()
    {
        $filesystem = new class extends \Symfony\Component\Filesystem\Filesystem {
            public string $tmpFile;

            public function rename(string $origin, string $target, bool $overwrite = false): void
            {
                parent::rename($origin, $target, $overwrite);

                file_put_contents($this->tmpFile = $origin, 'other');
            }
        };

        $filesystem->dumpFile($this->workspace.'/foo.txt', 'bar');

        $this->assertStringEqualsFile($filesystem->tmpFile, 'other');
    }

    public function testDumpFileFollowsRelativeSymlinkWithRelativePath()
    {
        $this->markAsSkippedIfSymlinkIsMissing(true);

        if ('\\' === \DIRECTORY_SEPARATOR) {
            $this->markTestSkipped('Relative symlink targets are resolved against the current directory on Windows.');
        }

        file_put_contents($this->workspace.\DIRECTORY_SEPARATOR.'foo.txt', 'FOO BAR');
        mkdir($this->workspace.\DIRECTORY_SEPARATOR.'sub');
        $this->filesystem->symlink('foo.txt', $this->workspace.\DIRECTORY_SEPARATOR.'bar.txt');
        $this->filesystem->symlink('../foo.txt', $this->workspace.\DIRECTORY_SEPARATOR.'sub'.\DIRECTORY_SEPARATOR.'baz.txt');

        $cwd = getcwd();
        chdir($this->workspace);

        try {
            $this->filesystem->dumpFile('bar.txt', 'bar');
            $this->assertStringEqualsFile($this->workspace.\DIRECTORY_SEPARATOR.'foo.txt', 'bar');

            $this->filesystem->dumpFile('sub'.\DIRECTORY_SEPARATOR.'baz.txt', 'baz');
            $this->assertStringEqualsFile($this->workspace.\DIRECTORY_SEPARATOR.'foo.txt', 'baz');
        } finally {
            chdir($cwd);
        }

        $this->assertTrue(is_link($this->workspace.\DIRECTORY_SEPARATOR.'bar.txt'));
        $this->assertTrue(is_link($this->workspace.\DIRECTORY_SEPARATOR.'sub'.\DIRECTORY_SEPARATOR.'baz.txt'));
    }

    public function testDumpFileFollowsSymlink()
    {
        $filename = $this->workspace.\DIRECTORY_SEPARATOR.'foo.txt';
        file_put_contents($filename, 'FOO BAR');
        $linknameA = $this->workspace.\DIRECTORY_SEPARATOR.'bar.txt';
        $linknameB = $this->workspace.\DIRECTORY_SEPARATOR.'baz.txt';
        $this->filesystem->symlink($filename, $linknameA);
        $this->filesystem->symlink($linknameA, $linknameB);

        $this->filesystem->dumpFile($linknameB, 'bar');

        $this->assertFileExists($filename);
        $this->assertFileExists($linknameA);
        $this->assertFileExists($linknameB);
        $this->assertStringEqualsFile($filename, 'bar');
        $this->assertStringEqualsFile($linknameA, 'bar');
        $this->assertStringEqualsFile($linknameB, 'bar');

        $this->filesystem->remove($filename);
        $this->filesystem->dumpFile($linknameB, 'baz');

        $this->assertFileExists($filename);
        $this->assertStringEqualsFile($filename, 'baz');
        $this->assertStringEqualsFile($linknameA, 'baz');
        $this->assertStringEqualsFile($linknameB, 'baz');
    }

    public function testDumpFileWithFileScheme()
    {
        $scheme = 'file://';
        $filename = $scheme.$this->workspace.\DIRECTORY_SEPARATOR.'foo'.\DIRECTORY_SEPARATOR.'baz.txt';

        $this->filesystem->dumpFile($filename, 'bar');

        $this->assertFileExists($filename);
        $this->assertStringEqualsFile($filename, 'bar');
    }

    public function testDumpFileWithZlibScheme()
    {
        $scheme = 'compress.zlib://';
        $filename = $this->workspace.\DIRECTORY_SEPARATOR.'foo'.\DIRECTORY_SEPARATOR.'baz.txt';

        $this->filesystem->dumpFile($filename, 'bar');

        // Zlib stat uses file:// wrapper so remove scheme
        $this->assertFileExists(str_replace($scheme, '', $filename));
        $this->assertStringEqualsFile($filename, 'bar');
    }

    public function testAppendToFile()
    {
        $filename = $this->workspace.\DIRECTORY_SEPARATOR.'foo'.\DIRECTORY_SEPARATOR.'bar.txt';

        // skip mode check on Windows
        if ('\\' !== \DIRECTORY_SEPARATOR) {
            $oldMask = umask(0o002);
        }

        $this->filesystem->dumpFile($filename, 'foo');

        $this->filesystem->appendToFile($filename, 'bar');

        $this->assertFileExists($filename);
        $this->assertStringEqualsFile($filename, 'foobar');

        // skip mode check on Windows
        if ('\\' !== \DIRECTORY_SEPARATOR) {
            $this->assertFilePermissions(664, $filename);
            umask($oldMask);
        }
    }

    public function testAppendToFileWithResource()
    {
        $filename = $this->workspace.\DIRECTORY_SEPARATOR.'foo'.\DIRECTORY_SEPARATOR.'bar.txt';

        // skip mode check on Windows
        if ('\\' !== \DIRECTORY_SEPARATOR) {
            $oldMask = umask(0o002);
        }

        $this->filesystem->dumpFile($filename, 'foo');

        $resource = fopen('php://memory', 'rw');
        fwrite($resource, 'bar');
        fseek($resource, 0);

        $this->filesystem->appendToFile($filename, $resource);

        $this->assertFileExists($filename);
        $this->assertStringEqualsFile($filename, 'foobar');

        // skip mode check on Windows
        if ('\\' !== \DIRECTORY_SEPARATOR) {
            $this->assertFilePermissions(664, $filename);
            umask($oldMask);
        }
    }

    public function testWritingTheWholeStreamOfAFile()
    {
        $this->filesystem->dumpFile($this->workspace.'/dump.txt', fopen(__FILE__, 'r'));
        $this->filesystem->appendToFile($this->workspace.'/append.txt', fopen(__FILE__, 'r'));

        $this->assertFileEquals(__FILE__, $this->workspace.'/dump.txt');
        $this->assertFileEquals(__FILE__, $this->workspace.'/append.txt');
    }

    public function testAppendToFileFollowsSymlink()
    {
        $filename = $this->workspace.\DIRECTORY_SEPARATOR.'foo.txt';
        file_put_contents($filename, 'foo');
        $linknameA = $this->workspace.\DIRECTORY_SEPARATOR.'bar.txt';
        $linknameB = $this->workspace.\DIRECTORY_SEPARATOR.'baz.txt';
        $this->filesystem->symlink($filename, $linknameA);
        $this->filesystem->symlink($linknameA, $linknameB);

        $this->filesystem->appendToFile($linknameA, 'bar');
        $this->filesystem->appendToFile($linknameB, 'baz');

        $this->assertFileExists($filename);
        $this->assertFileExists($linknameA);
        $this->assertFileExists($linknameB);
        $this->assertStringEqualsFile($filename, 'foobarbaz');
        $this->assertStringEqualsFile($linknameA, 'foobarbaz');
        $this->assertStringEqualsFile($linknameB, 'foobarbaz');

        $this->filesystem->remove($filename);
        $this->filesystem->appendToFile($linknameB, 'foo');
        $this->filesystem->appendToFile($linknameA, 'bar');

        $this->assertFileExists($filename);
        $this->assertStringEqualsFile($filename, 'foobar');
        $this->assertStringEqualsFile($linknameA, 'foobar');
        $this->assertStringEqualsFile($linknameB, 'foobar');
    }

    public function testAppendToFileWithScheme()
    {
        $scheme = 'file://';
        $filename = $scheme.$this->workspace.\DIRECTORY_SEPARATOR.'foo'.\DIRECTORY_SEPARATOR.'baz.txt';
        $this->filesystem->dumpFile($filename, 'foo');

        $this->filesystem->appendToFile($filename, 'bar');

        $this->assertFileExists($filename);
        $this->assertStringEqualsFile($filename, 'foobar');
    }

    public function testAppendToFileWithZlibScheme()
    {
        $scheme = 'compress.zlib://';
        $filename = $this->workspace.\DIRECTORY_SEPARATOR.'foo'.\DIRECTORY_SEPARATOR.'baz.txt';
        $this->filesystem->dumpFile($filename, 'foo');

        // Zlib stat uses file:// wrapper so remove it
        $this->assertStringEqualsFile(str_replace($scheme, '', $filename), 'foo');

        $this->filesystem->appendToFile($filename, 'bar');

        $this->assertFileExists($filename);
        $this->assertStringEqualsFile($filename, 'foobar');
    }

    public function testAppendToFileCreateTheFileIfNotExists()
    {
        $filename = $this->workspace.\DIRECTORY_SEPARATOR.'foo'.\DIRECTORY_SEPARATOR.'bar.txt';

        // skip mode check on Windows
        if ('\\' !== \DIRECTORY_SEPARATOR) {
            $oldMask = umask(0o002);
        }

        $this->filesystem->appendToFile($filename, 'bar');

        // skip mode check on Windows
        if ('\\' !== \DIRECTORY_SEPARATOR) {
            $this->assertFilePermissions(664, $filename);
            umask($oldMask);
        }

        $this->assertFileExists($filename);
        $this->assertStringEqualsFile($filename, 'bar');
    }

    public function testDumpRemovesTmpFilesOnFailure()
    {
        $dir = $this->workspace.\DIRECTORY_SEPARATOR.'dir';
        mkdir($dir);
        $expected = scandir($this->workspace, \SCANDIR_SORT_ASCENDING);

        try {
            $this->filesystem->dumpFile($dir, 'bar');
            $this->fail('IOException expected.');
        } catch (IOException $e) {
            $this->assertSame($expected, scandir($this->workspace, \SCANDIR_SORT_ASCENDING));
        }
    }

    public function testDumpKeepsExistingPermissionsWhenOverwritingAnExistingFile()
    {
        $this->markAsSkippedIfChmodIsMissing();

        $filename = $this->workspace.\DIRECTORY_SEPARATOR.'foo.txt';
        file_put_contents($filename, 'FOO BAR');
        chmod($filename, 0o745);

        $this->filesystem->dumpFile($filename, 'bar');

        $this->assertFilePermissions(745, $filename);
    }

    public function testDumpFileCleansUpAfterFailure()
    {
        $targetFile = $this->workspace.'/dump-file';
        $this->filesystem->touch($targetFile);
        $this->filesystem->chmod($targetFile, 0o444);

        try {
            $this->filesystem->dumpFile($targetFile, 'any content');
        } catch (IOException $e) {
        } finally {
            $this->filesystem->chmod($targetFile, 0o666);
        }

        $this->assertSame([$targetFile], glob($this->workspace.'/*'));
    }

    public function testReadFile()
    {
        $licenseFile = \dirname(__DIR__).'/LICENSE';

        $this->assertStringEqualsFile($licenseFile, $this->filesystem->readFile($licenseFile));
    }

    public function testReadNonExistentFile()
    {
        $this->expectException(IOException::class);
        $this->expectExceptionMessageMatches(\sprintf('#^Failed to read file ".+%1$sTests/invalid"\\: file_get_contents\\((.+%1$sTests/invalid)?\\)\\: Failed to open stream\\: No such file or directory$#', preg_quote(\DIRECTORY_SEPARATOR)));

        $this->filesystem->readFile(__DIR__.'/invalid');
    }

    public function testReadDirectory()
    {
        $this->expectException(IOException::class);
        $this->expectExceptionMessageMatches(\sprintf('#^Failed to read file ".+%sTests"\\: File is a directory\\.$#', preg_quote(\DIRECTORY_SEPARATOR)));

        $this->filesystem->readFile(__DIR__);
    }

    #[Group('not-root')]
    public function testReadUnreadableFile()
    {
        $this->markAsSkippedIfChmodIsMissing();

        $filename = $this->workspace.'/unreadable.txt';
        file_put_contents($filename, 'Hello World');
        chmod($filename, 0o000);

        $this->expectException(IOException::class);
        $this->expectExceptionMessageMatches('#^Failed to read file ".+/unreadable.txt"\\: file_get_contents\\((.+/unreadable.txt)?\\)\\: Failed to open stream\\: Permission denied$#');

        $this->filesystem->readFile($filename);
    }

    public function testCopyShouldKeepExecutionPermission()
    {
        $this->markAsSkippedIfChmodIsMissing();

        $sourceFilePath = $this->workspace.\DIRECTORY_SEPARATOR.'copy_source_file';
        $targetFilePath = $this->workspace.\DIRECTORY_SEPARATOR.'copy_target_file';

        file_put_contents($sourceFilePath, 'SOURCE FILE');
        chmod($sourceFilePath, 0o745);

        $this->filesystem->copy($sourceFilePath, $targetFilePath);

        $this->assertFilePermissions(745, $targetFilePath);
    }

    public function testCopyShouldKeepRestrictivePermissions()
    {
        $this->markAsSkippedIfChmodIsMissing();

        $sourceFilePath = $this->workspace.\DIRECTORY_SEPARATOR.'copy_source_file';
        $targetFilePath = $this->workspace.\DIRECTORY_SEPARATOR.'copy_target_file';

        file_put_contents($sourceFilePath, 'SOURCE FILE');
        chmod($sourceFilePath, 0o600);

        $this->filesystem->copy($sourceFilePath, $targetFilePath);

        $this->assertFilePermissions(600, $targetFilePath);
    }

    public function testDumpToProtectedDirectory()
    {
        if (\DIRECTORY_SEPARATOR !== '\\') {
            $this->markTestSkipped('This test is specific to Windows.');
        }

        if (false === ($userProfilePath = getenv('USERPROFILE')) || !is_dir($userProfilePath)) {
            throw new \RuntimeException('Failed to retrieve user profile path.');
        }

        $targetPath = implode(\DIRECTORY_SEPARATOR, [$userProfilePath, 'Downloads', '__test_file.ext']);

        try {
            $this->assertFileDoesNotExist($targetPath);
            $this->filesystem->dumpFile($targetPath, 'foobar');
            $this->assertFileExists($targetPath);
        } finally {
            $this->filesystem->remove($targetPath);
        }
    }

    /**
     * Normalize the given path (transform each forward slash into a real directory separator).
     */
    private function normalize(string $path): string
    {
        return str_replace('/', \DIRECTORY_SEPARATOR, $path);
    }
}
