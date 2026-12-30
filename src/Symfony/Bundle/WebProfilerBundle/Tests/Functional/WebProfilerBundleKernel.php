<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Bundle\WebProfilerBundle\Tests\Functional;

use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Bundle\TwigBundle\TwigBundle;
use Symfony\Bundle\WebProfilerBundle\WebProfilerBundle;
use Symfony\Component\Config\Loader\LoaderInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\DataCollector\DumpDataCollector;
use Symfony\Component\HttpKernel\Kernel;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;

class WebProfilerBundleKernel extends Kernel
{
    use MicroKernelTrait;

    public function __construct(
        private bool $interceptRedirects = false,
        bool $debug = false,
    ) {
        parent::__construct('test', $debug);
    }

    public function registerBundles(): iterable
    {
        return [
            new FrameworkBundle(),
            new TwigBundle(),
            new WebProfilerBundle(),
        ];
    }

    protected function configureRoutes(RoutingConfigurator $routes): void
    {
        $routes->import(__DIR__.'/../../Resources/config/routing/profiler.php')->prefix('/_profiler');
        $routes->import(__DIR__.'/../../Resources/config/routing/wdt.php')->prefix('/_wdt');
        $routes->add('_', '/')->controller('kernel::homepageController');
        $routes->add('redirect', '/redirect')->controller('kernel::redirectController');
        $routes->add('csp', '/csp')->controller('kernel::cspController');
    }

    protected function configureContainer(ContainerBuilder $container, LoaderInterface $loader): void
    {
        $config = [
            'secret' => 'foo-secret',
            'profiler' => ['only_exceptions' => false],
            'session' => ['handler_id' => null, 'storage_factory_id' => 'session.storage.factory.mock_file', 'cookie-secure' => 'auto', 'cookie-samesite' => 'lax'],
            'router' => ['utf8' => true],
        ];

        $container->loadFromExtension('framework', $config);

        $container->loadFromExtension('web_profiler', [
            'toolbar' => true,
            'intercept_redirects' => $this->interceptRedirects,
        ]);
    }

    public function getCacheDir(): string
    {
        return sys_get_temp_dir().'/sf_web-profiler-bundle_'.hash('xxh32', __FILE__).'/cache-'.spl_object_id($this).($this->interceptRedirects ? '-intercept' : '');
    }

    public function getLogDir(): string
    {
        return sys_get_temp_dir().'/sf_web-profiler-bundle_'.hash('xxh32', __FILE__).'/log-'.spl_object_id($this);
    }

    protected function build(ContainerBuilder $container): void
    {
        $container->register('data_collector.dump', DumpDataCollector::class);
        $container->register('logger', NullLogger::class);
        $container->register('app.billing', \ArrayObject::class)
            ->setShared(false)
            ->setAutowired(true)
            ->addArgument(['private-billing-value'])
            ->addTag('app.payment', ['name' => 'card'])
            ->addTag('app.payment', ['name' => 'cash']);
        $container->setAlias('app.checkout', 'app.billing')->setPublic(true);
    }

    public function homepageController(): Response
    {
        return new Response('<html><head></head><body>Homepage Controller.</body></html>');
    }

    public function redirectController(Request $request): Response
    {
        return new RedirectResponse($request->query->get('location'));
    }

    public function cspController(): Response
    {
        return new Response('<html><head></head><body>CSP Controller.</body></html>', 200, ['Content-Security-Policy' => "default-src 'self'"]);
    }
}
