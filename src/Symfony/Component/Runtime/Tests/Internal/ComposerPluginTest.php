<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Runtime\Tests\Internal;

use Composer\Composer;
use Composer\Config;
use Composer\IO\NullIO;
use Composer\Package\RootPackage;
use PHPUnit\Framework\Attributes\RequiresClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Runtime\Internal\ComposerPlugin;

#[RequiresClass(Composer::class)]
class ComposerPluginTest extends TestCase
{
    public function testAutoloadWriteFailureAbortsTheBuild()
    {
        $fs = new Filesystem();
        $dir = sys_get_temp_dir().'/sf_runtime_'.bin2hex(random_bytes(6));
        $fs->mkdir($dir.'/autoload_runtime.php');

        try {
            $fs->touch($dir.'/autoload.php');
            $config = new Config(false);
            $config->merge(['config' => ['vendor-dir' => $dir]]);
            $composer = new Composer();
            $composer->setConfig($config);
            $composer->setPackage(new RootPackage('test/app', '1.0.0.0', '1.0.0'));
            $plugin = new ComposerPlugin();
            $plugin->activate($composer, $io = new NullIO());

            $this->expectException(IOException::class);
            try {
                $plugin->updateAutoloadFile();
            } finally {
                $plugin->deactivate($composer, $io);
            }
        } finally {
            $fs->remove($dir);
        }
    }
}
