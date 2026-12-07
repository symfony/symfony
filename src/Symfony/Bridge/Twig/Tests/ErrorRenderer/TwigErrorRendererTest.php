<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Bridge\Twig\Tests\ErrorRenderer;

use PHPUnit\Framework\TestCase;
use Symfony\Bridge\Twig\ErrorRenderer\TwigErrorRenderer;
use Symfony\Component\ErrorHandler\ErrorRenderer\HtmlErrorRenderer;
use Symfony\Component\ErrorHandler\Exception\FlattenException;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Security\Http\Exception\InvalidCsrfTokenException;
use Twig\Environment;
use Twig\Loader\ArrayLoader;

class TwigErrorRendererTest extends TestCase
{
    public function testFallbackToNativeRendererIfDebugOn()
    {
        $exception = new \Exception();

        $nativeRenderer = $this->createMock(HtmlErrorRenderer::class);
        $nativeRenderer
            ->expects($this->once())
            ->method('render')
            ->with($exception)
        ;

        (new TwigErrorRenderer(new Environment(new ArrayLoader()), $nativeRenderer, true))->render(new \Exception());
    }

    public function testFallbackToNativeRendererIfCustomTemplateNotFound()
    {
        $exception = new NotFoundHttpException();

        $twig = new Environment(new ArrayLoader([]));

        $nativeRenderer = $this->createMock(HtmlErrorRenderer::class);
        $nativeRenderer
            ->expects($this->once())
            ->method('render')
            ->with($exception)
            ->willReturn(FlattenException::createFromThrowable($exception))
        ;

        (new TwigErrorRenderer($twig, $nativeRenderer, false))->render($exception);
    }

    public function testRenderCustomErrorTemplate()
    {
        $twig = new Environment(new ArrayLoader([
            '@Twig/Exception/error404.html.twig' => '<h1>Page Not Found</h1>',
        ]));
        $exception = (new TwigErrorRenderer($twig))->render(new NotFoundHttpException());

        $this->assertSame('<h1>Page Not Found</h1>', $exception->getAsString());
    }

    public function testRenderInvalidCsrfTokenTemplate()
    {
        $twig = new Environment(new ArrayLoader([
            '@Twig/Exception/error403_csrf.html.twig' => '<h1>{{ status_code }} Reload the page</h1>',
            '@Twig/Exception/error403.html.twig' => '<h1>Access Denied</h1>',
            '@Twig/Exception/error.html.twig' => '<h1>Error</h1>',
        ]));
        $renderer = new TwigErrorRenderer($twig);

        $this->assertSame('<h1>403 Reload the page</h1>', $renderer->render(new InvalidCsrfTokenException())->getAsString());
        $this->assertSame('<h1>403 Reload the page</h1>', $renderer->render(new class extends InvalidCsrfTokenException {})->getAsString());
        $this->assertSame('<h1>Access Denied</h1>', $renderer->render(new AccessDeniedHttpException())->getAsString());
    }

    public function testInvalidCsrfTokenFallsBackToStatusCodeTemplate()
    {
        $twig = new Environment(new ArrayLoader([
            '@Twig/Exception/error403.html.twig' => '<h1>Access Denied</h1>',
            '@Twig/Exception/error.html.twig' => '<h1>Error</h1>',
        ]));

        $this->assertSame('<h1>Access Denied</h1>', (new TwigErrorRenderer($twig))->render(new InvalidCsrfTokenException())->getAsString());
    }
}
