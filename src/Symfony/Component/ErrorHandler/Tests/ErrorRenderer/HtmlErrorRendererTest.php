<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\ErrorHandler\Tests\ErrorRenderer;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\ErrorHandler\ErrorRenderer\HtmlErrorRenderer;

class HtmlErrorRendererTest extends TestCase
{
    #[DataProvider('getRenderData')]
    public function testRender(\Throwable $exception, HtmlErrorRenderer $errorRenderer, string $expected)
    {
        $this->assertStringMatchesFormat($expected, $errorRenderer->render($exception)->getAsString());
    }

    public static function getRenderData(): iterable
    {
        $expectedDebug = <<<HTML
            <!-- Foo (500 Internal Server Error) -->
            <!DOCTYPE html>
            <html lang="en">
            %A<title>Foo (500 Internal Server Error)</title>
            %A<div class="trace trace-as-html" id="trace-box-1">%A
            <!-- Foo (500 Internal Server Error) -->
            HTML;

        $expectedNonDebug = <<<HTML
            <!DOCTYPE html>
            <html lang="en">
            %A<title>An Error Occurred: Internal Server Error</title>
            %A<meta name="viewport" content="width=device-width,initial-scale=1" />
            %A<h2>The server returned a "500 Internal Server Error".</h2>%A
            HTML;

        yield '->render() returns the HTML content WITH stack traces in debug mode' => [
            new \RuntimeException('Foo'),
            new HtmlErrorRenderer(true),
            $expectedDebug,
        ];

        yield '->render() returns the HTML content WITHOUT stack traces in non-debug mode' => [
            new \RuntimeException('Foo'),
            new HtmlErrorRenderer(false),
            $expectedNonDebug,
        ];
    }

    #[DataProvider('provideFileLinkFormats')]
    public function testFileLinkFormat(\ErrorException $exception, string $fileLinkFormat, bool $withSymfonyIde, string $expected)
    {
        if ($withSymfonyIde) {
            $_ENV['SYMFONY_IDE'] = $fileLinkFormat;
        }
        $errorRenderer = new HtmlErrorRenderer(true, null, $withSymfonyIde ? null : $fileLinkFormat);

        $this->assertStringContainsString($expected, $errorRenderer->render($exception)->getAsString());
    }

    public static function provideFileLinkFormats(): iterable
    {
        $exception = new \ErrorException('Notice', 0, \E_USER_NOTICE);

        yield 'file link format set as known IDE with SYMFONY_IDE' => [
            $exception,
            'vscode',
            true,
            'href="vscode://file/'.__DIR__,
        ];
        yield 'file link format set as a raw format with SYMFONY_IDE' => [
            $exception,
            'phpstorm://open?file=%f&line=%l',
            true,
            'href="phpstorm://open?file='.__DIR__,
        ];
        yield 'file link format set as known IDE without SYMFONY_IDE' => [
            $exception,
            'vscode',
            false,
            'href="vscode://file/'.__DIR__,
        ];
        yield 'file link format set as a raw format without SYMFONY_IDE' => [
            $exception,
            'phpstorm://open?file=%f&line=%l',
            false,
            'href="phpstorm://open?file='.__DIR__,
        ];
    }

    public function testRendersStackWithoutBinaryStrings()
    {
        // make sure method arguments are available in stack traces (see https://php.net/ini.core)
        ini_set('zend.exception_ignore_args', false);

        $binaryData = file_get_contents(__DIR__.'/../Fixtures/pixel.png');
        $exception = $this->getRuntimeException($binaryData);

        $rendered = (new HtmlErrorRenderer(true))->render($exception)->getAsString();

        $this->assertStringContainsString(
            "buildRuntimeException('FooException')",
            $rendered,
            '->render() contains the method call with "FooException"'
        );

        $this->assertStringContainsString(
            'getRuntimeException(binary string)',
            $rendered,
            '->render() contains the method call with "binary string" replacement'
        );

        $this->assertStringContainsString(
            '<em>binary string</em>',
            $rendered,
            '->render() returns the HTML content with "binary string" replacement'
        );
    }

    public function testRendersTheFullPathOfFilesOutsideOfTheProjectDir()
    {
        $exception = new \RuntimeException('Foo');
        $line = __LINE__ - 1;

        $html = (new HtmlErrorRenderer(true, null, null, \dirname(__DIR__).\DIRECTORY_SEPARATOR.'Error'))->render($exception)->getAsString();
        $this->assertStringContainsString('data-clipboard-text="'.__FILE__.':'.$line.'"', $html);
    }

    public function testRendersOnlyTheEdgesOfLongTraces()
    {
        $exception = $this->getRecursiveException(1000);
        $omitted = \count($exception->getTrace()) + 1 - 200;

        $rendered = (new HtmlErrorRenderer(true))->render($exception)->getAsString();

        $this->assertStringContainsString('>'.$omitted.' frames omitted</div>', $rendered);
        $this->assertStringContainsString('... '.$omitted.' frames omitted ...', $rendered);
        $this->assertSame(200, substr_count($rendered, 'class="trace-code sf-toggle-content'));
    }

    public function testRendersThePathOfFilesInTheProjectDir()
    {
        $projectDir = str_replace('\\', '/', __DIR__);
        $exception = new \RuntimeException(\sprintf('Foo in "%s" at line 5.', __FILE__));
        $line = __LINE__ - 1;

        $html = (new HtmlErrorRenderer(true, null, null, $projectDir))->render($exception)->getAsString();

        $this->assertStringContainsString('data-clipboard-text="HtmlErrorRendererTest.php:'.$line.'"', $html);
        $this->assertStringContainsString('<abbr title="'.$projectDir.'/HtmlErrorRendererTest.php">HtmlErrorRendererTest.php</abbr> at line 5', $html);
    }

    public function testRendersShortTracesInFull()
    {
        $this->assertStringNotContainsString(' frames omitted</div>', (new HtmlErrorRenderer(true))->render($this->getRecursiveException(500))->getAsString());
    }

    private function getRecursiveException(int $depth): \RuntimeException
    {
        return $depth ? $this->getRecursiveException($depth - 1) : new \RuntimeException('Foo');
    }

    private function getRuntimeException(string $unusedArgument): \RuntimeException
    {
        return $this->buildRuntimeException('FooException');
    }

    private function buildRuntimeException(string $message): \RuntimeException
    {
        return new \RuntimeException($message);
    }
}
