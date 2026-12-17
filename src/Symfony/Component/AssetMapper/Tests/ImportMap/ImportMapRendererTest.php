<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\AssetMapper\Tests\ImportMap;

use PHPUnit\Framework\Attributes\BackupGlobals;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Asset\Packages;
use Symfony\Component\AssetMapper\ImportMap\ImportMapGenerator;
use Symfony\Component\AssetMapper\ImportMap\ImportMapRenderer;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\WebLink\GenericLinkProvider;

class ImportMapRendererTest extends TestCase
{
    public function testBasicRender()
    {
        $importMapGenerator = $this->createMock(ImportMapGenerator::class);
        $importMapGenerator->expects($this->once())
            ->method('getImportMapData')
            ->with(['app'])
            ->willReturn([
                'app_js_preload' => [
                    'path' => '/assets/app-preload-d1g35t.js',
                    'type' => 'js',
                    'preload' => true,
                    'integrity' => 'sha384-preload',
                ],
                'app_js_no_preload' => [
                    'path' => '/assets/app-nopreload-d1g35t.js',
                    'type' => 'js',
                    'integrity' => 'sha384-nopreload',
                ],
                'app_css_preload' => [
                    'path' => '/assets/styles/app-preload-d1g35t.css',
                    'type' => 'css',
                    'preload' => true,
                ],
                'app_css_no_preload' => [
                    'path' => '/assets/styles/app-nopreload-d1g35t.css',
                    'type' => 'css',
                ],
                'remote_js' => [
                    'path' => 'https://cdn.example.com/assets/remote-d1g35t.js',
                    'type' => 'js',
                ],
                'es-module-shim' => [
                    'path' => 'https://ga.jspm.io/npm:es-module-shims',
                    'type' => 'js',
                ],
                '/assets/implicitly-added' => [
                    'path' => '/assets/implicitly-added-d1g35t.js',
                    'type' => 'js',
                ],
            ]);

        $assetPackages = $this->createStub(Packages::class);
        $assetPackages
            ->method('getUrl')
            ->willReturnCallback(static function ($path) {
                // try to imitate the behavior of the real service
                if (str_starts_with($path, 'http') || str_starts_with($path, '/')) {
                    return $path;
                }

                return '/subdirectory/'.$path;
            });

        $renderer = new ImportMapRenderer($importMapGenerator, $assetPackages, polyfillImportName: 'es-module-shim');
        $html = $renderer->render(['app']);

        $this->assertStringContainsString('<script type="importmap">', $html);
        // polyfill is rendered as a normal script tag
        $this->assertStringContainsString("script.src = 'https://ga.jspm.io/npm:es-module-shims';", $html);
        // and is hidden from the import map
        $this->assertStringNotContainsString('"es-module-shim"', $html);
        $this->assertStringContainsString('import \'app\';', $html);

        // preloaded js file
        $this->assertStringContainsString('"app_js_preload": "/subdirectory/assets/app-preload-d1g35t.js",', $html);
        $this->assertStringContainsString('"/subdirectory/assets/app-preload-d1g35t.js": "sha384-preload"', $html);
        $this->assertStringContainsString('<link rel="modulepreload" href="/subdirectory/assets/app-preload-d1g35t.js" integrity="sha384-preload">', $html);
        // non-preloaded js file
        $this->assertStringContainsString('"app_js_no_preload": "/subdirectory/assets/app-nopreload-d1g35t.js",', $html);
        $this->assertStringContainsString('"/subdirectory/assets/app-nopreload-d1g35t.js": "sha384-nopreload"', $html);
        $this->assertStringNotContainsString('<link rel="modulepreload" href="/assets/subdirectory/app-nopreload-d1g35t.js">', $html);
        // preloaded css file
        $this->assertStringContainsString('"app_css_preload": "data:application/javascript,', $html);
        $this->assertStringContainsString('<link rel="stylesheet" href="/subdirectory/assets/styles/app-preload-d1g35t.css">', $html);
        // non-preloaded CSS file
        $this->assertStringContainsString('"app_css_no_preload": "data:application/javascript,document.head.appendChild(Object.assign(document.createElement(`link`),{rel:`stylesheet`,href:`/subdirectory/assets/styles/app-nopreload-d1g35t.css`}))', $html);
        $this->assertStringNotContainsString('<link rel="stylesheet" href="/subdirectory/assets/styles/app-nopreload-d1g35t.css">', $html);
        // remote js
        $this->assertStringContainsString('"remote_js": "https://cdn.example.com/assets/remote-d1g35t.js"', $html);
        // both the key and value are prefixed with the subdirectory
        $this->assertStringContainsString('"/subdirectory/assets/implicitly-added": "/subdirectory/assets/implicitly-added-d1g35t.js"', $html);
    }

    public function testNoPolyfill()
    {
        $renderer = new ImportMapRenderer($this->createBasicImportMapGenerator(), null, 'UTF-8', false);
        $this->assertStringNotContainsString('https://ga.jspm.io/npm:es-module-shims', $renderer->render([]));
    }

    public function testDefaultPolyfillUsedIfNotInImportmap()
    {
        $importMapGenerator = $this->createMock(ImportMapGenerator::class);
        $importMapGenerator->expects($this->once())
            ->method('getImportMapData')
            ->with(['app'])
            ->willReturn([]);

        $renderer = new ImportMapRenderer(
            $importMapGenerator,
            $this->createStub(Packages::class),
            polyfillImportName: 'es-module-shims',
        );
        $html = $renderer->render(['app']);
        $this->assertStringContainsString("script.src = 'https://ga.jspm.io/npm:es-module-shims@", $html);
        $this->assertStringContainsString("script.setAttribute('crossorigin', 'anonymous');\n    script.setAttribute('integrity', 'sha384-", $html);
    }

    public function testCustomScriptAttributes()
    {
        $renderer = new ImportMapRenderer($this->createBasicImportMapGenerator(), null, 'UTF-8', 'es-module-shims', [
            'something' => true,
            'data-turbo-track' => 'reload',
        ]);
        $html = $renderer->render([]);
        $this->assertStringContainsString('<script type="importmap" something data-turbo-track="reload">', $html);
        $this->assertStringContainsString('<script something data-turbo-track="reload">', $html);
        $this->assertStringContainsString("script.src = 'https://polyfillUrl.example';", $html);
        $this->assertStringContainsString("script.setAttribute('something', 'something');", $html);
        $this->assertStringContainsString("script.setAttribute('data-turbo-track', 'reload');", $html);
    }

    public function testPolyfillBodyIsStableAcrossRequestsWithDifferentNonces()
    {
        // Two renders with distinct CSP nonces must produce byte-identical HTML except for the
        // literal `nonce="..."` attribute on the wrapper <script> tags. Anything else differing
        // means the per-request value leaked into the rendered body and would break Turbo's
        // <head> element signature check plus any body-keyed HTTP cache.
        $renderer1 = new ImportMapRenderer($this->createBasicImportMapGenerator(), null, 'UTF-8', 'es-module-shims');
        $renderer2 = new ImportMapRenderer($this->createBasicImportMapGenerator(), null, 'UTF-8', 'es-module-shims');

        $html1 = $renderer1->render([], ['nonce' => 'aaaaaaaa']);
        $html2 = $renderer2->render([], ['nonce' => 'bbbbbbbb']);

        $stripWrapperNonce = static fn (string $html): string => preg_replace('/ nonce="[^"]*"/', '', $html);
        $this->assertSame($stripWrapperNonce($html1), $stripWrapperNonce($html2));

        // Sanity-check that the runtime propagation hook is in the rendered body, otherwise CSP
        // would block the dynamically-created polyfill <script> on strict policies without
        // 'strict-dynamic'.
        $this->assertStringContainsString('document.currentScript?.nonce', $html1);
    }

    public function testWithEntrypoint()
    {
        $renderer = new ImportMapRenderer($this->createBasicImportMapGenerator());
        $this->assertStringContainsString("<script type=\"module\">import 'application';</script>", $renderer->render('application'));

        $renderer = new ImportMapRenderer($this->createBasicImportMapGenerator());
        $this->assertStringContainsString("<script type=\"module\">import 'application\'s';</script>", $renderer->render("application's"));

        $renderer = new ImportMapRenderer($this->createBasicImportMapGenerator());
        $html = $renderer->render(['foo', 'bar']);
        $this->assertStringContainsString("import 'foo';", $html);
        $this->assertStringContainsString("import 'bar';", $html);
    }

    public function testThePolyfillNameIsHandedOverToTheGenerator()
    {
        $importMapGenerator = $this->createMock(ImportMapGenerator::class);
        $importMapGenerator->expects($this->once())
            ->method('getImportMapData')
            ->with(['app'], 'es-module-shims')
            ->willReturn([]);

        (new ImportMapRenderer($importMapGenerator, polyfillImportName: 'es-module-shims'))->render(['app']);
    }

    #[BackupGlobals(true)]
    #[TestWith([true])]
    #[TestWith([false])]
    public function testMissingPolyfillSuggestsCurrentLauncher(bool $symfonyCli)
    {
        $_SERVER['PHP_SELF'] = 'tools/render-importmap.php';
        $_SERVER['SCRIPT_FILENAME'] = __FILE__;
        if ($symfonyCli) {
            $_SERVER['SYMFONY_CLI_CONSOLE_COMMAND'] = '["symfony","console"]';
            $_SERVER['SYMFONY_CLI_CONSOLE_SCRIPT'] = __FILE__;
        } else {
            unset($_SERVER['SYMFONY_CLI_CONSOLE_COMMAND'], $_SERVER['SYMFONY_CLI_CONSOLE_SCRIPT']);
        }

        $importMapGenerator = $this->createStub(ImportMapGenerator::class);
        $importMapGenerator->method('getImportMapData')->willReturn([]);
        $renderer = new ImportMapRenderer($importMapGenerator, null, 'UTF-8', 'custom-polyfill');

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage($symfonyCli ? 'The JavaScript module polyfill was not found in your import map. Either disable the polyfill or run "symfony console importmap:require "custom-polyfill"" to install it.' : ' bin/console importmap:require "custom-polyfill"" to install it.');

        $renderer->render([]);
    }

    public function testIntegrityIsRenderedForCssAndPolyfill()
    {
        $importMapGenerator = $this->createMock(ImportMapGenerator::class);
        $importMapGenerator->expects($this->once())
            ->method('getImportMapData')
            ->willReturn([
                'app_css_preload' => [
                    'path' => '/assets/preloaded-d1g35t.css',
                    'type' => 'css',
                    'preload' => true,
                    'integrity' => 'sha384-css-preload',
                ],
                'app_css' => [
                    'path' => '/assets/loaded-d1g35t.css',
                    'type' => 'css',
                    'integrity' => 'sha384-css-loaded',
                ],
                'es-module-shims' => [
                    'path' => '/assets/es-module-shims-d1g35t.js',
                    'type' => 'js',
                    'integrity' => 'sha384-polyfill',
                ],
            ]);

        $html = (new ImportMapRenderer($importMapGenerator, polyfillImportName: 'es-module-shims'))->render(['app']);

        // a preloaded stylesheet is rendered as a link tag
        $this->assertStringContainsString('<link rel="stylesheet" href="/assets/preloaded-d1g35t.css" integrity="sha384-css-preload" crossorigin="anonymous">', $html);
        // a non preloaded one is injected by the loader
        $this->assertStringContainsString('integrity:`sha384-css-loaded`,crossOrigin:`anonymous`', $html);
        // and a self hosted polyfill carries its own
        $this->assertStringContainsString("script.setAttribute('crossorigin', 'anonymous');\n    script.setAttribute('integrity', 'sha384-polyfill');", $html);
    }

    public function testPolyfillWithIntegrityKeepsTheConfiguredCrossOrigin()
    {
        $importMapGenerator = $this->createStub(ImportMapGenerator::class);
        $importMapGenerator->method('getImportMapData')->willReturn([
            'es-module-shims' => [
                'path' => '/assets/es-module-shims-d1g35t.js',
                'type' => 'js',
                'integrity' => 'sha384-polyfill',
            ],
        ]);

        $html = (new ImportMapRenderer($importMapGenerator, null, 'UTF-8', 'es-module-shims', ['crossorigin' => 'use-credentials']))->render(['app']);

        $this->assertStringContainsString("script.setAttribute('crossorigin', 'use-credentials');\n    script.setAttribute('integrity', 'sha384-polyfill');", $html);
        $this->assertStringNotContainsString('anonymous', $html);
    }

    public function testCssLoaderEscapesTheIntegrity()
    {
        $importMapGenerator = $this->createStub(ImportMapGenerator::class);
        $importMapGenerator->method('getImportMapData')->willReturn([
            'app_css' => [
                'path' => '/assets/loaded-d1g35t.css',
                'type' => 'css',
                'integrity' => 'sha384-`${x}',
            ],
        ]);

        $html = (new ImportMapRenderer($importMapGenerator))->render(['app']);

        $this->assertStringContainsString('integrity:`sha384-%5C`%5C${x}`', $html);
    }

    public function testIntegrityIsOmittedWhenNotComputed()
    {
        $importMapGenerator = $this->createMock(ImportMapGenerator::class);
        $importMapGenerator->expects($this->once())
            ->method('getImportMapData')
            ->willReturn([
                'app_css_preload' => ['path' => '/assets/preloaded-d1g35t.css', 'type' => 'css', 'preload' => true],
                'app_css' => ['path' => '/assets/loaded-d1g35t.css', 'type' => 'css'],
                'es-module-shims' => ['path' => '/assets/es-module-shims-d1g35t.js', 'type' => 'js'],
            ]);

        $html = (new ImportMapRenderer($importMapGenerator, polyfillImportName: 'es-module-shims'))->render(['app']);

        $this->assertStringContainsString('<link rel="stylesheet" href="/assets/preloaded-d1g35t.css">', $html);
        $this->assertStringNotContainsString('integrity', $html);
        $this->assertStringNotContainsString('crossorigin', $html);
        $this->assertStringNotContainsString('crossOrigin', $html);
    }

    private function createBasicImportMapGenerator(): ImportMapGenerator
    {
        $importMapGenerator = $this->createMock(ImportMapGenerator::class);
        $importMapGenerator->expects($this->once())
            ->method('getImportMapData')
            ->willReturn([
                'app' => [
                    'path' => 'app.js',
                    'type' => 'js',
                ],
                'es-module-shims' => [
                    'path' => 'https://polyfillUrl.example',
                    'type' => 'js',
                ],
            ])
        ;

        return $importMapGenerator;
    }

    public function testItAddsPreloadLinks()
    {
        $importMapGenerator = $this->createMock(ImportMapGenerator::class);
        $importMapGenerator->expects($this->once())
            ->method('getImportMapData')
            ->willReturn([
                'app_js_preload' => [
                    'path' => '/assets/app-preload-d1g35t.js',
                    'type' => 'js',
                    'preload' => true,
                ],
                'app_css_preload' => [
                    'path' => '/assets/styles/app-preload-d1g35t.css',
                    'type' => 'css',
                    'preload' => true,
                ],
                'app_css_no_preload' => [
                    'path' => '/assets/styles/app-nopreload-d1g35t.css',
                    'type' => 'css',
                ],
            ]);

        $request = Request::create('/foo');
        $requestStack = new RequestStack();
        $requestStack->push($request);

        $renderer = new ImportMapRenderer($importMapGenerator, requestStack: $requestStack);
        $renderer->render(['app']);

        $linkProvider = $request->attributes->get('_links');
        $this->assertInstanceOf(GenericLinkProvider::class, $linkProvider);
        $this->assertCount(1, $linkProvider->getLinks());
        $this->assertSame(['preload'], $linkProvider->getLinks()[0]->getRels());
        $this->assertSame(['as' => 'style'], $linkProvider->getLinks()[0]->getAttributes());
        $this->assertSame('/assets/styles/app-preload-d1g35t.css', $linkProvider->getLinks()[0]->getHref());
    }

    public function testStylePreloadLinkMatchesTheStylesheetWhenIntegrityIsSet()
    {
        $importMapGenerator = $this->createStub(ImportMapGenerator::class);
        $importMapGenerator->method('getImportMapData')->willReturn([
            'app_css_preload' => ['path' => '/assets/styles/app-preload-d1g35t.css', 'type' => 'css', 'preload' => true, 'integrity' => 'sha384-css'],
        ]);

        $requestStack = new RequestStack();
        $renderer = new ImportMapRenderer($importMapGenerator, null, 'UTF-8', false, [], $requestStack);

        foreach ([Request::create('/foo'), Request::create('/bar')] as $request) {
            $requestStack->push($request);
            $renderer->render(['app']);

            $links = $request->attributes->get('_links')->getLinks();
            $this->assertCount(1, $links);
            $this->assertSame(['as' => 'style', 'crossorigin' => 'anonymous', 'integrity' => 'sha384-css'], $links[0]->getAttributes());
        }
    }

    public function testItAddsPreloadLinksOnEachRender()
    {
        $importMapGenerator = $this->createStub(ImportMapGenerator::class);
        $importMapGenerator->method('getImportMapData')->willReturn([
            'app_css_preload' => ['path' => '/assets/styles/app-preload-d1g35t.css', 'type' => 'css', 'preload' => true],
        ]);
        $requestStack = new RequestStack();
        $renderer = new ImportMapRenderer($importMapGenerator, null, 'UTF-8', false, [], $requestStack);

        foreach ([Request::create('/foo'), Request::create('/bar')] as $request) {
            $requestStack->push($request);
            $renderer->render(['app']);

            $links = $request->attributes->get('_links')->getLinks();
            $this->assertCount(1, $links);
            $this->assertSame('/assets/styles/app-preload-d1g35t.css', $links[0]->getHref());
        }
    }

    public function testRenderingAgainGivesTheSameHtmlAsANewRenderer()
    {
        $base = [
            'app' => ['path' => '/assets/app-d1g35t.js', 'type' => 'js', 'preload' => true],
            '/assets/lazy.js' => ['path' => '/assets/lazy-d1g35t.js', 'type' => 'js'],
            '/assets/app.css' => ['path' => '/assets/app-d1g35t.css', 'type' => 'css', 'preload' => true],
            'es-module-shims' => ['path' => '/assets/es-module-shims-d1g35t.js', 'type' => 'js'],
        ];
        $importMapData = $base;
        $importMapGenerator = $this->createStub(ImportMapGenerator::class);
        $importMapGenerator->method('getImportMapData')->willReturnCallback(static function () use (&$importMapData) {
            return $importMapData;
        });
        $urls = [];
        $assetPackages = $this->createStub(Packages::class);
        $assetPackages->method('getUrl')->willReturnCallback(static function (string $path) use (&$urls) {
            return $urls[$path] ?? '/'.$path;
        });
        $renderer = new ImportMapRenderer($importMapGenerator, $assetPackages, 'UTF-8', 'es-module-shims');

        $changes = [
            static function () use (&$urls): void { $urls['assets/app-d1g35t.js'] = '/cdn/app-d1g35t.js'; },
            static function () use (&$urls): void { $urls['assets/lazy.js'] = '/cdn/lazy.js'; },
            static function () use (&$urls): void { $urls['assets/app-d1g35t.css'] = '/cdn/app-d1g35t.css'; },
            static function () use (&$urls): void { $urls['assets/es-module-shims-d1g35t.js'] = '/cdn/es-module-shims-d1g35t.js'; },
            static function () use (&$importMapData): void { $importMapData['/assets/lazy.js']['preload'] = true; },
            static function () use (&$importMapData): void { $importMapData['app']['integrity'] = 'sha384-app'; },
            static function () use (&$importMapData): void { $importMapData['/assets/lazy.js']['integrity'] = 'sha384-lazy'; },
            static function () use (&$importMapData): void { $importMapData['/assets/app.css']['integrity'] = 'sha384-css'; },
            static function () use (&$importMapData): void { $importMapData['es-module-shims']['integrity'] = 'sha384-polyfill'; },
        ];
        $assertSameHtml = function (string $entryPoint = 'app', array $attributes = []) use ($renderer, $importMapGenerator, $assetPackages): void {
            $expected = (new ImportMapRenderer($importMapGenerator, $assetPackages, 'UTF-8', 'es-module-shims'))->render($entryPoint, $attributes);

            $this->assertSame($expected, $renderer->render($entryPoint, $attributes));
        };

        $assertSameHtml();
        foreach ($changes as $change) {
            $change();
            $assertSameHtml();

            $urls = [];
            $importMapData = $base;
            $assertSameHtml();
        }
        $assertSameHtml('app', ['defer' => true]);
        $assertSameHtml();
        $assertSameHtml('other');
        $assertSameHtml();
    }

    public function testLoadersCanBeInlinedInSingleQuotedJavaScriptStrings()
    {
        $importMapGenerator = $this->createMock(ImportMapGenerator::class);
        $importMapGenerator->expects($this->once())
            ->method('getImportMapData')
            ->willReturn([
                'app.css' => [
                    'path' => '/assets/app.css',
                    'type' => 'css',
                ],
                'app.json' => [
                    'path' => '/assets/app.json',
                    'type' => 'json',
                ],
                'odd.css' => [
                    'path' => '/assets/it\'s `100%` #1 \ ${x}.css',
                    'type' => 'css',
                ],
            ]);

        $renderer = new ImportMapRenderer($importMapGenerator);
        preg_match('{<script type="importmap">(.*?)</script>}s', $renderer->render([]), $m);
        $imports = json_decode($m[1], true)['imports'];

        $this->assertSame('data:application/javascript,document.head.appendChild(Object.assign(document.createElement(`link`),{rel:`stylesheet`,href:`/assets/app.css`}))', $imports['app.css']);
        $this->assertSame('data:application/javascript,export default (async()=>await(await fetch(`/assets/app.json`)).json())()', $imports['app.json']);
        $this->assertSame('data:application/javascript,document.head.appendChild(Object.assign(document.createElement(`link`),{rel:`stylesheet`,href:`/assets/it%27s %5C`100%25%5C` %231 %5C%5C %5C${x}.css`}))', $imports['odd.css']);
    }

    public function testEmptyImportMapRendersAsJsonObject()
    {
        $importMapGenerator = $this->createMock(ImportMapGenerator::class);
        $importMapGenerator->expects($this->once())
            ->method('getImportMapData')
            ->with([])
            ->willReturn([]);

        $renderer = new ImportMapRenderer($importMapGenerator);
        $html = $renderer->render([]);

        $this->assertStringContainsString('"imports": {}', $html);
        $this->assertStringNotContainsString('"imports": []', $html);
    }
}
