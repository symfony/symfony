<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Bundle\FrameworkBundle\Test;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Resource\SelfCheckingResourceChecker;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Exception\ServiceNotFoundException;
use Symfony\Component\HttpKernel\Kernel;
use Symfony\Component\HttpKernel\KernelInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * KernelTestCase is the base class for tests needing a Kernel.
 *
 * @author Fabien Potencier <fabien@symfony.com>
 */
abstract class KernelTestCase extends TestCase
{
    use ConsoleCommandAssertionsTrait;
    use MailerAssertionsTrait;
    use MessengerAssertionsTrait;
    use NotificationAssertionsTrait;
    use WebhookAssertionsTrait;

    protected static ?string $class = null;
    protected static ?KernelInterface $kernel = null;
    protected static bool $booted = false;

    private static bool $kernelHasBeenRebooted = false;

    protected function tearDown(): void
    {
        try {
            static::ensureKernelShutdown();
        } finally {
            static::$class = null;
            static::$kernel = null;
            static::$booted = false;
        }
    }

    public static function tearDownAfterClass(): void
    {
        try {
            static::ensureKernelShutdown();
        } finally {
            static::$class = null;
            static::$kernel = null;
            static::$booted = false;
        }
    }

    /**
     * @throws \RuntimeException
     * @throws \LogicException
     */
    protected static function getKernelClass(): string
    {
        if (!isset($_SERVER['KERNEL_CLASS']) && !isset($_ENV['KERNEL_CLASS'])) {
            throw new \LogicException(\sprintf('You must set the KERNEL_CLASS environment variable to the fully-qualified class name of your Kernel in phpunit.xml / phpunit.xml.dist or override the "%1$s::createKernel()" or "%1$s::getKernelClass()" method.', static::class));
        }

        if (!class_exists($class = $_SERVER['KERNEL_CLASS'] ?? $_ENV['KERNEL_CLASS'])) {
            throw new \RuntimeException(\sprintf('Class "%s" doesn\'t exist or cannot be autoloaded. Check that the KERNEL_CLASS value in phpunit.xml matches the fully-qualified class name of your Kernel or override the "%s::createKernel()" method.', $class, static::class));
        }

        return $class;
    }

    /**
     * Boots the Kernel for this test.
     *
     * The "configure_container" option accepts a closure that receives the test container after its initialization and before bundles boot.
     * When the first boot warms up the cache, the closure is called only for the fresh kernel that is booted next.
     */
    protected static function bootKernel(array $options = []): KernelInterface
    {
        $configureContainer = $options['configure_container'] ?? null;
        unset($options['configure_container']);

        if (null !== $configureContainer && !$configureContainer instanceof \Closure) {
            throw new \InvalidArgumentException(\sprintf('The "configure_container" option must be a closure, "%s" given.', get_debug_type($configureContainer)));
        }

        static::ensureKernelShutdown();
        $kernel = self::createAndBootKernel($options, $configureContainer, true);

        // If the cache warmer is registered, it means that the cache has been
        // warmed up, so the current container is not fresh anymore. Let's
        // reboot a fresh one.
        if ($kernel->getContainer()->initialized('cache_warmer')) {
            static::ensureKernelShutdown();
            self::$kernelHasBeenRebooted = true;

            $kernel = self::createAndBootKernel($options, $configureContainer);
        }

        return $kernel;
    }

    /**
     * Provides a dedicated test container with access to both public and private
     * services. The container will not include private services that have been
     * inlined or removed. Private services will be removed when they are not
     * used by other services.
     *
     * Using this method is the best way to get a container from your test code.
     */
    protected static function getContainer(): Container
    {
        if (!static::$booted) {
            static::bootKernel();
        }

        return self::getTestContainer(self::$kernel->getContainer());
    }

    /**
     * Creates a Kernel.
     *
     * Available options:
     *
     *  * environment
     *  * debug
     */
    protected static function createKernel(array $options = []): KernelInterface
    {
        static::$class ??= static::getKernelClass();

        $env = $options['environment'] ?? $_SERVER['APP_ENV'] ?? $_ENV['APP_ENV'] ?? 'test';
        $debug = $options['debug'] ?? $_SERVER['APP_DEBUG'] ?? $_ENV['APP_DEBUG'] ?? true;

        return new static::$class($env, $debug);
    }

    /**
     * Shuts the kernel down if it was used in the test - called by the tearDown method by default.
     */
    protected static function ensureKernelShutdown()
    {
        if (null !== static::$kernel) {
            static::$kernel->boot();
            $container = static::$kernel->getContainer();

            if ($container->has('test.service_container')) {
                // resetting the container removes the kernel, but the state that services keep outside of the container still has to be reset
                if (!$container->initialized('kernel')) {
                    $container->set('kernel', static::$kernel);
                }

                $container->get('test.service_container')->resetState();
            }

            if ($container->has('services_resetter')) {
                // Instantiate the service because Container::reset() only resets services that have been used
                $container->get('services_resetter');
            }

            static::$kernel->shutdown();
            static::$booted = false;

            if (self::$kernelHasBeenRebooted) {
                self::$kernelHasBeenRebooted = false;
                try {
                    (new \ReflectionProperty(Kernel::class, 'freshCache'))->setValue(null, []);
                } catch (\ReflectionException) {
                    // ignore if the property doesn't exist
                }
                try {
                    (new \ReflectionProperty(SelfCheckingResourceChecker::class, 'cache'))->setValue(null, []);
                } catch (\ReflectionException) {
                    // ignore if the property doesn't exist
                }
            }

            if ($container instanceof ResetInterface) {
                $container->reset();
            }

            if (($gc = gc_status())['roots'] >= $gc['threshold'] / 2) {
                // Collect cycles between tests, before PHP does it in the middle of one
                gc_collect_cycles();
            }
        }
    }

    private static function createAndBootKernel(array $options, ?\Closure $configureContainer, bool $skipWarmedContainer = false): KernelInterface
    {
        $kernel = static::createKernel($options);
        if (null === $configureContainer) {
            $kernel->boot();
        } else {
            $configure = static function (ContainerInterface $container) use ($configureContainer, $skipWarmedContainer): void {
                if (!$skipWarmedContainer || !$container->initialized('cache_warmer')) {
                    $configureContainer(self::getTestContainer($container));
                }
            };

            if (method_exists($kernel, 'bootWithContainerConfigurator') && $kernel instanceof Kernel) {
                $kernel->bootWithContainerConfigurator($configure);
            } else {
                $kernel->boot();
                $configure($kernel->getContainer());
            }
        }

        static::$kernel = $kernel;
        static::$booted = true;

        return $kernel;
    }

    private static function getTestContainer(ContainerInterface $container): Container
    {
        try {
            return $container->get('test.service_container');
        } catch (ServiceNotFoundException $e) {
            throw new \LogicException('Could not find service "test.service_container". Try updating the "framework.test" config to "true".', 0, $e);
        }
    }
}
