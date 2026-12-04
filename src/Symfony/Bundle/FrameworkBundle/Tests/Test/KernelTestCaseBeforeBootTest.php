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
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Bundle\FrameworkBundle\Test\TestContainer;
use Symfony\Component\Config\Loader\LoaderInterface;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\HttpKernel\Bundle\Bundle;
use Symfony\Component\HttpKernel\Kernel;

class KernelTestCaseBeforeBootTest extends KernelTestCase
{
    #[RequiresMethod(Kernel::class, 'bootWithContainerConfigurator')]
    #[TestWith([false])]
    #[TestWith([true])]
    public function testCanReplaceAServiceBeforeBundleBoot(bool $warmCache)
    {
        $fake = new \stdClass();
        $calls = 0;

        $kernel = self::bootKernel(['configure_container_before_boot' => static function (Container $container) use ($fake, $warmCache, &$calls): void {
            ++$calls;
            $container->set('boot_service', $fake);
            if ($warmCache && 1 === $calls) {
                $container->set('cache_warmer', new \stdClass());
            }
        }]);

        $this->assertSame($fake, $kernel->getBundle('BeforeBootBundle')->bootService);
        $this->assertSame($fake, self::getContainer()->get('boot_service'));
        $this->assertSame($warmCache ? 2 : 1, $calls);
    }

    protected static function getKernelClass(): string
    {
        return BeforeBootKernel::class;
    }
}

class BeforeBootKernel extends Kernel
{
    public function registerBundles(): iterable
    {
        return [new BeforeBootBundle()];
    }

    public function registerContainerConfiguration(LoaderInterface $loader): void
    {
    }

    protected function initializeContainer(): void
    {
        $this->container = new BeforeBootContainer();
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
