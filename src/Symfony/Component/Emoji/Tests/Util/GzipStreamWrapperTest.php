<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Emoji\Tests\Util;

use PHPUnit\Framework\Attributes\RequiresFunction;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Emoji\Util\GzipStreamWrapper;
use Symfony\Component\Filesystem\Filesystem;

#[RequiresPhpExtension('zlib')]
class GzipStreamWrapperTest extends TestCase
{
    private string $directory;
    private Filesystem $filesystem;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().'/GzipStreamWrapperTest/'.random_int(1000, 9999);
        $this->filesystem = new Filesystem();
    }

    protected function tearDown(): void
    {
        $this->filesystem->remove($this->directory);
    }

    #[RequiresFunction('opcache_is_script_cached')]
    public function testRequireRestoresTheFileWrapperWhenOpcacheServesACachedFile()
    {
        $this->filesystem->dumpFile($this->directory.'/en.php.gz', gzencode("<?php return ['Foo' => 'Bar'];\n"));
        $this->filesystem->dumpFile($this->directory.'/require.php', <<<'PHP'
            <?php

            require $argv[1];

            Symfony\Component\Emoji\Util\GzipStreamWrapper::require($argv[2]);
            Symfony\Component\Emoji\Util\GzipStreamWrapper::require($argv[2]);

            var_export(is_file(__FILE__));
            PHP);

        exec(implode(' ', \array_map(escapeshellarg(...), [
            \PHP_BINARY,
            '-d', 'opcache.enable=1',
            '-d', 'opcache.enable_cli=1',
            '-d', 'opcache.file_update_protection=0',
            '-d', 'opcache.validate_timestamps=0',
            '-d', 'opcache.restrict_api=/nonexistent/',
            $this->directory.'/require.php',
            (new \ReflectionClass(GzipStreamWrapper::class))->getFileName(),
            $this->directory.'/en.php.gz',
        ])).' 2>&1', $output);

        $this->assertSame(['true'], $output);
    }
}
