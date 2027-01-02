<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Bundle\WebProfilerBundle\Tests\Resources;

use PHPUnit\Framework\TestCase;
use Symfony\Bundle\WebProfilerBundle\Profiler\CodeExtension;
use Symfony\Bundle\WebProfilerBundle\Twig\WebProfilerExtension;
use Symfony\Component\VarDumper\Cloner\VarCloner;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;
use Twig\TwigFunction;

class RequestPanelTest extends TestCase
{
    private const INHERITED_CONTROLLER = [
        'class' => 'App\Controller\ChildController',
        'method' => 'index',
        'file' => '/app/src/Controller/ParentController.php',
        'line' => 12,
        'method_class' => 'App\Controller\ParentController',
        'class_file' => '/app/src/Controller/ChildController.php',
        'class_line' => 5,
    ];

    public function testControllerClassAndMethodLinkToTheirOwnFilesWhenTheMethodIsInherited()
    {
        $this->assertSame(
            '<a href="ide:///app/src/Controller/ChildController.php:5" title="App\Controller\ChildController">ChildController</a> :: <a href="ide:///app/src/Controller/ParentController.php:12" title="App\Controller\ParentController::index">index</a>',
            $this->renderHandler('ide://%f:%l', self::INHERITED_CONTROLLER),
        );
    }

    public function testRouteOfAnInheritedControllerMethodLinksToTheMethod()
    {
        $this->assertSame(
            '<a href="ide:///app/src/Controller/ParentController.php:12" title="App\Controller\ChildController">@app_index</a>',
            $this->renderHandler('ide://%f:%l', self::INHERITED_CONTROLLER, 'app_index'),
        );
    }

    public function testInheritedControllerMethodIsNotLinkedWithoutFileLinkFormat()
    {
        $this->assertSame(
            '<span title="App\Controller\ChildController">ChildController :: index</span>',
            $this->renderHandler('', self::INHERITED_CONTROLLER),
        );
    }

    private function renderHandler(string $fileLinkFormat, array $controller, ?string $route = null): string
    {
        $loader = new FilesystemLoader();
        $loader->addPath(\dirname(__DIR__, 2).'/Resources/views', 'WebProfiler');

        $twig = new Environment($loader, ['strict_variables' => true]);
        $twig->addExtension(new WebProfilerExtension());
        $twig->addExtension(new CodeExtension($fileLinkFormat, '', 'UTF-8'));
        $twig->addFunction(new TwigFunction('path', static fn () => ''));

        $template = $twig->createTemplate('{% import "@WebProfiler/Collector/request.html.twig" as request %}{{ request.set_handler(controller, route) }}');

        return trim($template->render(['controller' => (new VarCloner())->cloneVar($controller), 'route' => $route]));
    }
}
