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

use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\DependencyInjection\Exception\ServiceNotFoundException;

/**
 * WebTestCase is the base class for functional tests.
 *
 * @author Fabien Potencier <fabien@symfony.com>
 */
abstract class WebTestCase extends KernelTestCase
{
    use WebTestAssertionsTrait;

    private static bool $runtimeModeSet = false;

    protected function tearDown(): void
    {
        try {
            parent::tearDown();
        } finally {
            self::getClient(null);

            if (self::$runtimeModeSet) {
                unset($_SERVER['APP_RUNTIME_MODE']);
                self::$runtimeModeSet = false;
            }
        }
    }

    /**
     * Creates a KernelBrowser.
     *
     * The "configure_container" option accepts a closure that receives the container
     * returned by KernelBrowser::getContainer(). It is applied after every kernel boot,
     * so that services replaced by the closure survive the reboots that happen between
     * requests. All other options are passed to the createKernel method.
     *
     * @param array $options An array of options to pass to the createKernel method
     * @param array $server  An array of server parameters
     */
    protected static function createClient(array $options = [], array $server = []): KernelBrowser
    {
        if (static::$booted) {
            throw new \LogicException(\sprintf('Booting the kernel before calling "%s()" is not supported, the kernel should only be booted once. To set up services before the requests, use the "configure_container" option instead.', __METHOD__));
        }

        $containerConfigurator = $options['configure_container'] ?? null;
        unset($options['configure_container']);

        if (null !== $containerConfigurator && !$containerConfigurator instanceof \Closure) {
            throw new \InvalidArgumentException(\sprintf('The "configure_container" option must be a closure, "%s" given.', get_debug_type($containerConfigurator)));
        }

        if (!isset($_SERVER['APP_RUNTIME_MODE'])) {
            $_SERVER['APP_RUNTIME_MODE'] = 'web=1';
            self::$runtimeModeSet = true;
        }

        $kernel = static::bootKernel($options);

        try {
            $client = $kernel->getContainer()->get('test.client');
        } catch (ServiceNotFoundException) {
            if (class_exists(KernelBrowser::class)) {
                throw new \LogicException('You cannot create the client used in functional tests if the "framework.test" config is not set to true.');
            }
            throw new \LogicException('You cannot create the client used in functional tests if the BrowserKit component is not available. Try running "composer require symfony/browser-kit".');
        }

        $client->setServerParameters($server);

        if ($containerConfigurator) {
            $client->setContainerConfigurator($containerConfigurator);
        }

        return self::getClient($client);
    }
}
