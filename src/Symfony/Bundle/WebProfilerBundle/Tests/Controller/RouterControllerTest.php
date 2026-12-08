<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Bundle\WebProfilerBundle\Tests\Controller;

use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Bundle\WebProfilerBundle\Tests\Functional\WebProfilerBundleKernel;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Routing\DependencyInjection\Router;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\Route;

class RouterControllerTest extends WebTestCase
{
    public function testFalseNegativeTrace()
    {
        $path = '/foo/bar:123/baz';

        $kernel = new WebProfilerBundleKernel();
        $client = new KernelBrowser($kernel);
        $client->disableReboot();
        $client->getKernel()->boot();

        /** @var Router $router */
        $router = $client->getContainer()->get('router');
        $router->getRouteCollection()->add('route1', new Route($path));

        $client->request('GET', $path);

        $crawler = $client->request('GET', '/_profiler/latest?panel=router&type=request');

        $matchedRouteCell = $crawler
            ->filter('#router-logs .status-success td')
            ->reduce(static fn (Crawler $td): bool => $td->text() === $path);

        $this->assertSame(1, $matchedRouteCell->count());
    }

    public function testTraceChecksQueryRequirementsAgainstTheProfiledRequest()
    {
        if (!method_exists(RequestContext::class, 'getQueryParameters')) {
            $this->markTestSkipped('Query requirements need symfony/routing 8.3.');
        }

        $kernel = new WebProfilerBundleKernel();
        $client = new KernelBrowser($kernel);
        $client->disableReboot();
        $client->getKernel()->boot();

        /** @var Router $router */
        $router = $client->getContainer()->get('router');
        $router->getRouteCollection()->add('legacy_products', new Route('/index.php', [], ['_query' => ['page' => 'products']]));

        $client->request('GET', '/index.php?page=products');

        $crawler = $client->request('GET', '/_profiler/latest?panel=router&type=request');

        $matchedRouteCell = $crawler
            ->filter('#router-logs .status-success td')
            ->reduce(static fn (Crawler $td): bool => 'legacy_products' === $td->text());

        $this->assertSame(1, $matchedRouteCell->count());
    }
}
