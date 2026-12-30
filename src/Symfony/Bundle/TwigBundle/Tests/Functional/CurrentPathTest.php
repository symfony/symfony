<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Bundle\TwigBundle\Tests\Functional;

use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\Before;
use Symfony\Bridge\Twig\Extension\RoutingExtension;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\TwigBundle\Tests\TestCase;
use Symfony\Bundle\TwigBundle\TwigBundle;
use Symfony\Component\Config\Loader\LoaderInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Kernel;

class CurrentPathTest extends TestCase
{
    public function testCurrentPathKeepsTheRouteAndQueryParameters()
    {
        if (!method_exists(RoutingExtension::class, 'getCurrentPath')) {
            $this->markTestSkipped('symfony/twig-bridge 8.3 or higher is required.');
        }

        $response = (new CurrentPathKernel('current_path', false))->handle(Request::create('/shop/shoes?sort=price&page=2'));

        $this->assertSame("<a href=\"/shop/shoes?sort=price&amp;page=3\">Next</a>\n", $response->getContent());
    }

    #[Before, After]
    protected function deleteTempDir()
    {
        if (file_exists($dir = sys_get_temp_dir().'/'.Kernel::VERSION.'/CurrentPath')) {
            (new Filesystem())->remove($dir);
        }
    }
}

class CurrentPathKernel extends Kernel
{
    public function registerBundles(): iterable
    {
        return [new FrameworkBundle(), new TwigBundle()];
    }

    public function registerContainerConfiguration(LoaderInterface $loader): void
    {
        $loader->load(static function (ContainerBuilder $container) {
            $container
                ->loadFromExtension('framework', [
                    'secret' => '$ecret',
                    'form' => ['enabled' => false],
                    'router' => ['resource' => __DIR__.'/Resources/config/current_path_routing.yml'],
                ])
                ->loadFromExtension('twig', [
                    'default_path' => __DIR__.'/templates',
                ])
            ;
        });
    }

    public function getProjectDir(): string
    {
        return sys_get_temp_dir().'/'.Kernel::VERSION.'/CurrentPath';
    }
}
