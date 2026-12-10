<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Bundle\FrameworkBundle\Tests\Test;

use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Config\Loader\LoaderInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\Kernel;
use Symfony\Component\HttpKernel\KernelInterface;

class WebTestCaseTearDownTest extends WebTestCase
{
    private static string $baseDir;

    public static function setUpBeforeClass(): void
    {
        self::$baseDir = sys_get_temp_dir().'/sf_framework-bundle_'.hash('xxh32', __FILE__);
        (new Filesystem())->remove(self::$baseDir);
    }

    public static function tearDownAfterClass(): void
    {
        parent::tearDownAfterClass();

        (new Filesystem())->remove(self::$baseDir);
    }

    protected static function createKernel(array $options = []): KernelInterface
    {
        return new FailingServicesResetKernel(self::$baseDir);
    }

    public function testTearDownLeavesACleanStateWhenTheKernelShutdownFails()
    {
        static::createClient()->request('GET', '/');

        $e = null;
        try {
            $this->tearDown();
        } catch (\RuntimeException $e) {
        }

        $this->assertSame('Resetting the services failed.', $e?->getMessage());
        $this->assertArrayNotHasKey('APP_RUNTIME_MODE', $_SERVER);
        $this->assertInstanceOf(KernelBrowser::class, static::createClient());
    }

    public function testTearDownAfterClassLeavesACleanStateWhenTheKernelShutdownFails()
    {
        static::createClient()->request('GET', '/');

        $e = null;
        try {
            parent::tearDownAfterClass();
        } catch (\RuntimeException $e) {
        }

        $this->assertSame('Resetting the services failed.', $e?->getMessage());
        $this->assertInstanceOf(KernelBrowser::class, static::createClient());
    }
}

class FailingServicesResetKernel extends Kernel
{
    public function __construct(
        private readonly string $baseDir,
    ) {
        parent::__construct('test', true);
    }

    public function registerBundles(): iterable
    {
        return [];
    }

    public function registerContainerConfiguration(LoaderInterface $loader): void
    {
        $loader->load(static function (ContainerBuilder $container): void {
            $container->register('kernel', KernelInterface::class)->setSynthetic(true)->setPublic(true);
            $container->register('http_kernel', OkHttpKernel::class)->setPublic(true);
            $container->register('services_resetter', FailingServicesResetter::class)->setPublic(true);
            $container->register('test.client', KernelBrowser::class)->setPublic(true)->setArguments([new Reference('kernel')]);
        });
    }

    public function getProjectDir(): string
    {
        return $this->baseDir;
    }

    public function getCacheDir(): string
    {
        return $this->baseDir.'/cache';
    }

    public function getLogDir(): string
    {
        return $this->baseDir.'/log';
    }
}

class OkHttpKernel implements HttpKernelInterface
{
    public function handle(Request $request, int $type = self::MAIN_REQUEST, bool $catch = true): Response
    {
        return new Response('OK');
    }
}

class FailingServicesResetter
{
    public function reset(): void
    {
        throw new \RuntimeException('Resetting the services failed.');
    }
}
