<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\DependencyInjection\Tests\Dumper;

use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\Dumper\Preloader;
use Symfony\Component\DependencyInjection\Tests\Fixtures\Preload\A;
use Symfony\Component\DependencyInjection\Tests\Fixtures\Preload\B;
use Symfony\Component\DependencyInjection\Tests\Fixtures\Preload\C;
use Symfony\Component\DependencyInjection\Tests\Fixtures\Preload\D;
use Symfony\Component\DependencyInjection\Tests\Fixtures\Preload\Dummy;
use Symfony\Component\DependencyInjection\Tests\Fixtures\Preload\DummyWithInterface;
use Symfony\Component\DependencyInjection\Tests\Fixtures\Preload\E;
use Symfony\Component\DependencyInjection\Tests\Fixtures\Preload\F;
use Symfony\Component\DependencyInjection\Tests\Fixtures\Preload\G;
use Symfony\Component\DependencyInjection\Tests\Fixtures\Preload\Ignored\SomeClass;
use Symfony\Component\DependencyInjection\Tests\Fixtures\Preload\IntersectionDummy;
use Symfony\Component\DependencyInjection\Tests\Fixtures\Preload\UnionDummy;

class PreloaderTest extends TestCase
{
    #[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
    #[\PHPUnit\Framework\Attributes\PreserveGlobalState(false)]
    #[\PHPUnit\Framework\Attributes\RequiresPhpExtension('pcntl')]
    #[\PHPUnit\Framework\Attributes\RequiresPhpExtension('posix')]
    public function testAppendReportsShortWrites()
    {
        $file = tempnam(sys_get_temp_dir(), 'sf_preload_');

        try {
            file_put_contents($file, "<?php\n");
            pcntl_signal(\SIGXFSZ, \SIG_IGN);
            if (!posix_setrlimit(\POSIX_RLIMIT_FSIZE, 262144, 262144)) {
                $this->markTestSkipped('Cannot limit the size of files.');
            }

            $this->expectException(\RuntimeException::class);
            Preloader::append($file, array_fill(0, 10000, Dummy::class));
        } finally {
            unlink($file);
        }
    }

    public function testPreload()
    {
        $r = new \ReflectionMethod(Preloader::class, 'doPreload');

        $preloaded = [];

        $r->invokeArgs(null, ['Symfony\Component\DependencyInjection\Tests\Fixtures\Preload\Dummy', &$preloaded]);

        self::assertTrue(class_exists(Dummy::class, false));
        self::assertTrue(class_exists(A::class, false));
        self::assertTrue(class_exists(B::class, false));
        self::assertTrue(class_exists(C::class, false));
    }

    public function testPreloadSkipsNonExistingInterface()
    {
        $r = new \ReflectionMethod(Preloader::class, 'doPreload');

        $preloaded = [];

        $r->invokeArgs(null, ['Symfony\Component\DependencyInjection\Tests\Fixtures\Preload\DummyWithInterface', &$preloaded]);
        self::assertFalse(class_exists(DummyWithInterface::class, false));
    }

    public function testPreloadUnion()
    {
        $r = new \ReflectionMethod(Preloader::class, 'doPreload');

        $preloaded = [];

        $r->invokeArgs(null, ['Symfony\Component\DependencyInjection\Tests\Fixtures\Preload\UnionDummy', &$preloaded]);

        self::assertTrue(class_exists(UnionDummy::class, false));
        self::assertTrue(class_exists(D::class, false));
        self::assertTrue(class_exists(E::class, false));
    }

    public function testPreloadIntersection()
    {
        $r = new \ReflectionMethod(Preloader::class, 'doPreload');

        $preloaded = [];

        $r->invokeArgs(null, ['Symfony\Component\DependencyInjection\Tests\Fixtures\Preload\IntersectionDummy', &$preloaded]);

        self::assertTrue(class_exists(IntersectionDummy::class, false));
        self::assertTrue(class_exists(F::class, false));
        self::assertTrue(class_exists(G::class, false));
    }

    public function testPreloadIgnoresExactClass()
    {
        $r = new \ReflectionMethod(Preloader::class, 'doPreload');

        $preloaded = [];
        $ignoredClass = 'Vendor\\Package\\SomeClass';
        $prefixedClass = $ignoredClass.'WithSuffix';
        $autoloaded = [];
        $loader = static function (string $class) use (&$autoloaded) {
            $autoloaded[] = $class;
        };

        spl_autoload_register($loader, true, true);

        try {
            Preloader::ignore($ignoredClass);
            $r->invokeArgs(null, [$ignoredClass, &$preloaded]);
            $r->invokeArgs(null, [$prefixedClass, &$preloaded]);
        } finally {
            spl_autoload_unregister($loader);
            (new \ReflectionProperty(Preloader::class, 'ignoredClasses'))->setValue(null, []);
        }

        self::assertSame([$prefixedClass], $autoloaded);
    }

    public function testPreloadIgnoresNamespacePrefix()
    {
        $r = new \ReflectionMethod(Preloader::class, 'doPreload');

        $preloaded = [];
        $ignoredClass = SomeClass::class;
        self::assertFalse(class_exists($ignoredClass, false));

        $autoloaded = false;
        $loader = static function (string $class) use ($ignoredClass, &$autoloaded) {
            if ($ignoredClass === $class) {
                $autoloaded = true;
            }
        };

        spl_autoload_register($loader, true, true);

        try {
            Preloader::ignore('\\Symfony\\Component\\DependencyInjection\\Tests\\Fixtures\\Preload\\Ignored\\');
            $r->invokeArgs(null, [PreloaderTestWithIgnoredType::class, &$preloaded]);
        } finally {
            spl_autoload_unregister($loader);
            (new \ReflectionProperty(Preloader::class, 'ignoredClasses'))->setValue(null, []);
        }

        self::assertFalse($autoloaded);
        self::assertFalse(class_exists($ignoredClass, false));
        self::assertSame([
            PreloaderTestWithIgnoredType::class => true,
            $ignoredClass => true,
        ], $preloaded);
    }
}

class PreloaderTestWithIgnoredType
{
    public SomeClass $ignored;
}
