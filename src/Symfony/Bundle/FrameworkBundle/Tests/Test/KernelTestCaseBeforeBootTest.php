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

use PHPUnit\Framework\Attributes\RequiresMethod;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\TestContainer;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Config\Loader\LoaderInterface;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Bundle\Bundle;
use Symfony\Component\HttpKernel\Kernel;

class KernelTestCaseBeforeBootTest extends WebTestCase
{
    #[RequiresMethod(Kernel::class, 'bootWithContainerConfigurator')]
    #[TestWith([false])]
    #[TestWith([true])]
    public function testCanReplaceAServiceBeforeBundleBoot(bool $warmCache)
    {
        BeforeBootKernel::$warmCache = $warmCache;
        $fake = new \stdClass();
        $calls = 0;

        $kernel = self::bootKernel(['configure_container' => static function (Container $container) use ($fake, &$calls): void {
            ++$calls;
            $container->set('boot_service', $fake);
        }]);

        $this->assertSame($fake, $kernel->getBundle('BeforeBootBundle')->bootService);
        $this->assertSame($fake, self::getContainer()->get('boot_service'));
        $this->assertSame(1, $calls);
    }

    #[RequiresMethod(Kernel::class, 'bootWithContainerConfigurator')]
    public function testTheClientConfiguresTheContainerBeforeBundlesBootOnEveryRequest()
    {
        $calls = 0;
        $client = self::createClient(['configure_container' => static function (Container $container) use (&$calls): void {
            $container->set('boot_service', (object) ['value' => (string) ++$calls]);
        }]);

        $client->request('GET', '/');
        $this->assertSame('1', $client->getResponse()->getContent());

        $client->request('GET', '/');
        $this->assertSame('2', $client->getResponse()->getContent());
    }

    protected static function getKernelClass(): string
    {
        return BeforeBootKernel::class;
    }
}

class BeforeBootKernel extends Kernel
{
    public static bool $warmCache = false;

    public function registerBundles(): iterable
    {
        return [new BeforeBootBundle()];
    }

    public function registerContainerConfiguration(LoaderInterface $loader): void
    {
    }

    public function handle(Request $request, int $type = self::MAIN_REQUEST, bool $catch = true): Response
    {
        $this->boot();

        return new Response($this->getBundle('BeforeBootBundle')->bootService->value);
    }

    public function terminate(Request $request, Response $response): void
    {
    }

    protected function initializeContainer(): void
    {
        $this->container = new BeforeBootContainer();
        if (self::$warmCache) {
            self::$warmCache = false;
            $this->container->set('cache_warmer', new \stdClass());
            $this->container->get('boot_service');
        }
        $this->container->set('test.client', new KernelBrowser($this));
        $this->container->set('test.private_services_locator', new ServiceLocator([]));
        $this->container->set('test.service_container', new TestContainer($this, 'test.private_services_locator'));
    }
}

class BeforeBootBundle extends Bundle
{
    public object $bootService;

    public function boot(): void
    {
        $this->bootService = $this->container->get('boot_service');
    }
}

class BeforeBootContainer extends Container
{
    protected array $methodMap = ['boot_service' => 'getBootService'];

    protected function getBootService(): object
    {
        return $this->services['boot_service'] = new \stdClass();
    }
}
