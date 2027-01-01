<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\AssetMapper\Tests\ImportMap\Resolver;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\AssetMapper\Exception\RuntimeException;
use Symfony\Component\AssetMapper\ImportMap\ImportMapEntry;
use Symfony\Component\AssetMapper\ImportMap\ImportMapType;
use Symfony\Component\AssetMapper\ImportMap\PackageRequireOptions;
use Symfony\Component\AssetMapper\ImportMap\Resolver\JsDelivrEsmResolver;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

class JsDelivrEsmResolverTest extends TestCase
{
    #[DataProvider('provideResolvePackagesTests')]
    public function testResolvePackages(array $packages, array $expectedRequests, array $expectedResolvedPackages)
    {
        $responses = [];
        foreach ($expectedRequests as $expectedRequest) {
            $responses[] = function ($method, $url) use ($expectedRequest) {
                $this->assertSame('GET', $method);
                $this->assertStringEndsWith($expectedRequest['url'], $url);

                $body = 'any body';
                if (isset($expectedRequest['response']['body'])) {
                    $body = \is_array($expectedRequest['response']['body']) ? json_encode($expectedRequest['response']['body']) : $expectedRequest['response']['body'];
                }

                return new MockResponse($body);
            };
        }

        $httpClient = new MockHttpClient($responses);

        $provider = new JsDelivrEsmResolver($httpClient);
        $actualResolvedPackages = $provider->resolvePackages($packages);
        $this->assertCount(\count($expectedResolvedPackages), $actualResolvedPackages);
        foreach ($actualResolvedPackages as $package) {
            $importName = $package->requireOptions->importName;
            $this->assertArrayHasKey($importName, $expectedResolvedPackages);
            $this->assertSame($expectedResolvedPackages[$importName]['version'], $package->version);
        }

        $this->assertSame(\count($expectedRequests), $httpClient->getRequestsCount());
    }

    public function testResolveRawPackageWithoutFilePath()
    {
        $resolver = new JsDelivrEsmResolver(new MockHttpClient());

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('The package "fullcalendar" must be required with the path to the file to download, e.g. "fullcalendar/dist/index.js", when the jsDelivr ESM build is not used.');

        $resolver->resolvePackages([new PackageRequireOptions('fullcalendar', useEsm: false)]);
    }

    public static function provideResolvePackagesTests(): iterable
    {
        yield 'require single lodash package' => [
            'packages' => [new PackageRequireOptions('lodash')],
            'expectedRequests' => [
                [
                    'url' => '/v1/packages/npm/lodash/resolved',
                    'response' => ['body' => ['version' => '1.2.3']],
                ],
                [
                    'url' => '/lodash@1.2.3/+esm',
                ],
                [
                    'url' => '/v1/packages/npm/lodash@1.2.3/entrypoints',
                    'response' => ['body' => ['entrypoints' => []]],
                ],
            ],
            'expectedResolvedPackages' => [
                'lodash' => [
                    'version' => '1.2.3',
                ],
            ],
        ];

        yield 'require non-scoped package with version' => [
            'packages' => [new PackageRequireOptions('lodash', '^2')],
            'expectedRequests' => [
                [
                    'url' => '/v1/packages/npm/lodash/resolved?specifier=%5E2',
                    'response' => ['body' => ['version' => '2.1.3']],
                ],
                [
                    'url' => '/lodash@2.1.3/+esm',
                ],
                [
                    'url' => '/v1/packages/npm/lodash@2.1.3/entrypoints',
                    'response' => ['body' => ['entrypoints' => []]],
                ],
            ],
            'expectedResolvedPackages' => [
                'lodash' => [
                    'version' => '2.1.3',
                ],
            ],
        ];

        yield 'require scoped package with version' => [
            'packages' => [new PackageRequireOptions('@hotwired/stimulus', '^3')],
            'expectedRequests' => [
                [
                    'url' => '/v1/packages/npm/@hotwired/stimulus/resolved?specifier=%5E3',
                    'response' => ['body' => ['version' => '3.1.3']],
                ],
                [
                    'url' => '/@hotwired/stimulus@3.1.3/+esm',
                ],
                [
                    'url' => '/v1/packages/npm/@hotwired/stimulus@3.1.3/entrypoints',
                    'response' => ['body' => ['entrypoints' => []]],
                ],
            ],
            'expectedResolvedPackages' => [
                '@hotwired/stimulus' => [
                    'version' => '3.1.3',
                ],
            ],
        ];

        yield 'require non-scoped package with path' => [
            'packages' => [new PackageRequireOptions('chart.js/auto', '^3')],
            'expectedRequests' => [
                [
                    'url' => '/v1/packages/npm/chart.js/resolved?specifier=%5E3',
                    'response' => ['body' => ['version' => '3.0.1']],
                ],
                [
                    'url' => '/chart.js@3.0.1/auto/+esm',
                ],
            ],
            'expectedResolvedPackages' => [
                'chart.js/auto' => [
                    'version' => '3.0.1',
                ],
            ],
        ];

        yield 'require scoped package with path' => [
            'packages' => [new PackageRequireOptions('@chart/chart.js/auto', '^3')],
            'expectedRequests' => [
                [
                    'url' => '/v1/packages/npm/@chart/chart.js/resolved?specifier=%5E3',
                    'response' => ['body' => ['version' => '3.0.1']],
                ],
                [
                    'url' => '/@chart/chart.js@3.0.1/auto/+esm',
                ],
            ],
            'expectedResolvedPackages' => [
                '@chart/chart.js/auto' => [
                    'version' => '3.0.1',
                ],
            ],
        ];

        yield 'require package that imports another' => [
            'packages' => [new PackageRequireOptions('@chart/chart.js/auto', '^3')],
            'expectedRequests' => [
                [
                    'url' => '/v1/packages/npm/@chart/chart.js/resolved?specifier=%5E3',
                    'response' => ['body' => ['version' => '3.0.1']],
                ],
                [
                    'url' => '/@chart/chart.js@3.0.1/auto/+esm',
                    'response' => ['body' => 'import{Color as t}from"/npm/@kurkle/color@0.3.2/+esm";function e(){}const i=(()='],
                ],
                [
                    'url' => '/v1/packages/npm/@kurkle/color/resolved?specifier=0.3.2',
                    'response' => ['body' => ['version' => '0.3.2']],
                ],
                [
                    'url' => '/@kurkle/color@0.3.2/+esm',
                ],
                [
                    'url' => '/v1/packages/npm/@kurkle/color@0.3.2/entrypoints',
                    'response' => ['body' => ['entrypoints' => []]],
                ],
            ],
            'expectedResolvedPackages' => [
                '@chart/chart.js/auto' => [
                    'version' => '3.0.1',
                ],
                '@kurkle/color' => [
                    'version' => '0.3.2',
                ],
            ],
        ];

        yield 'require package that imports another with an encoded version constraint' => [
            'packages' => [new PackageRequireOptions('prosemirror-model', '^1.25')],
            'expectedRequests' => [
                [
                    'url' => '/v1/packages/npm/prosemirror-model/resolved?specifier=%5E1.25',
                    'response' => ['body' => ['version' => '1.25.12']],
                ],
                [
                    'url' => '/prosemirror-model@1.25.12/+esm',
                    'response' => ['body' => 'import t from"/npm/orderedmap@%5E2.0.0/+esm";function e(){}'],
                ],
                [
                    'url' => '/v1/packages/npm/prosemirror-model@1.25.12/entrypoints',
                    'response' => ['body' => ['entrypoints' => []]],
                ],
                [
                    'url' => '/v1/packages/npm/orderedmap/resolved?specifier=%5E2.0.0',
                    'response' => ['body' => ['version' => '2.1.1']],
                ],
                [
                    'url' => '/orderedmap@2.1.1/+esm',
                ],
                [
                    'url' => '/v1/packages/npm/orderedmap@2.1.1/entrypoints',
                    'response' => ['body' => ['entrypoints' => []]],
                ],
            ],
            'expectedResolvedPackages' => [
                'prosemirror-model' => [
                    'version' => '1.25.12',
                ],
                'orderedmap' => [
                    'version' => '2.1.1',
                ],
            ],
        ];

        yield 'require single CSS package' => [
            'packages' => [new PackageRequireOptions('bootstrap/dist/css/bootstrap.min.css')],
            'expectedRequests' => [
                [
                    'url' => '/v1/packages/npm/bootstrap/resolved',
                    'response' => ['body' => ['version' => '3.3.0']],
                ],
                [
                    // CSS is detected: +esm is left off
                    'url' => '/bootstrap@3.3.0/dist/css/bootstrap.min.css',
                ],
            ],
            'expectedResolvedPackages' => [
                'bootstrap/dist/css/bootstrap.min.css' => [
                    'version' => '3.3.0',
                ],
            ],
        ];

        yield 'require package with style key grabs the CSS' => [
            'packages' => [new PackageRequireOptions('bootstrap', '^5')],
            'expectedRequests' => [
                [
                    'url' => '/v1/packages/npm/bootstrap/resolved?specifier=%5E5',
                    'response' => ['body' => ['version' => '5.2.0']],
                ],
                [
                    'url' => '/bootstrap@5.2.0/+esm',
                ],
                [
                    'url' => '/v1/packages/npm/bootstrap@5.2.0/entrypoints',
                    'response' => ['body' => ['entrypoints' => [
                        'css' => ['file' => '/dist/css/bootstrap.min.css', 'guessed' => false],
                    ]]],
                ],
                [
                    'url' => '/v1/packages/npm/bootstrap/resolved?specifier=5.2.0',
                    'response' => ['body' => ['version' => '5.2.0']],
                ],
                [
                    // grab the found CSS
                    'url' => '/bootstrap@5.2.0/dist/css/bootstrap.min.css',
                ],
            ],
            'expectedResolvedPackages' => [
                'bootstrap' => [
                    'version' => '5.2.0',
                ],
                'bootstrap/dist/css/bootstrap.min.css' => [
                    'version' => '5.2.0',
                ],
            ],
        ];

        yield 'require path in package skips grabbing the style key' => [
            'packages' => [new PackageRequireOptions('bootstrap/dist/modal.js', '^5')],
            'expectedRequests' => [
                [
                    'url' => '/v1/packages/npm/bootstrap/resolved?specifier=%5E5',
                    'response' => ['body' => ['version' => '5.2.0']],
                ],
                [
                    'url' => '/bootstrap@5.2.0/dist/modal.js/+esm',
                ],
            ],
            'expectedResolvedPackages' => [
                'bootstrap/dist/modal.js' => [
                    'version' => '5.2.0',
                ],
            ],
        ];

        yield 'require raw ESM package' => [
            'packages' => [new PackageRequireOptions('fullcalendar/index.js', '^7', 'fullcalendar', useEsm: false)],
            'expectedRequests' => [
                [
                    'url' => '/v1/packages/npm/fullcalendar/resolved?specifier=%5E7',
                    'response' => ['body' => ['version' => '7.0.0']],
                ],
                [
                    'url' => '/fullcalendar@7.0.0/index.js',
                ],
            ],
            'expectedResolvedPackages' => [
                'fullcalendar' => [
                    'version' => '7.0.0',
                ],
            ],
        ];
    }

    #[DataProvider('provideDownloadPackagesTests')]
    public function testDownloadPackages(array $importMapEntries, array $expectedRequests, array $expectedReturn)
    {
        $responses = [];
        foreach ($expectedRequests as $expectedRequest) {
            $responses[] = function ($method, $url) use ($expectedRequest) {
                $this->assertSame('GET', $method);
                $this->assertStringEndsWith($expectedRequest['url'], $url);

                return new MockResponse($expectedRequest['body']);
            };
        }

        $httpClient = new MockHttpClient($responses);

        $provider = new JsDelivrEsmResolver($httpClient);
        $actualReturn = $provider->downloadPackages($importMapEntries);

        foreach ($actualReturn as $key => $data) {
            $actualReturn[$key]['content'] = trim($data['content']);
        }
        $this->assertCount(\count($expectedReturn), $actualReturn);

        $this->assertSame($expectedReturn, $actualReturn);
        $this->assertSame(\count($expectedRequests), $httpClient->getRequestsCount());
    }

    public function testLicenseFilesAreNotDownloadedByDefault()
    {
        $httpClient = new MockHttpClient([new MockResponse('package contents')]);
        $resolver = new JsDelivrEsmResolver($httpClient);

        $result = $resolver->downloadPackages(['package' => self::createRemoteEntry('package', '1.0.0')]);

        $this->assertSame(['content' => 'package contents', 'dependencies' => [], 'extraFiles' => []], $result['package']);
        $this->assertSame(1, $httpClient->getRequestsCount());
    }

    #[DataProvider('provideLicenseFiles')]
    public function testDownloadPackageLicenseFiles(string $filename)
    {
        $requests = [];
        $httpClient = new MockHttpClient(static function ($method, $url) use ($filename, &$requests) {
            $requests[] = $url;

            return match ($url) {
                'https://cdn.jsdelivr.net/npm/@vendor/package@1.2.3/dist/index.js' => new MockResponse('export default 42;'),
                'https://cdn.jsdelivr.net/npm/@vendor/package@1.2.3/other.js/+esm' => new MockResponse('export default 43;'),
                'https://data.jsdelivr.com/v1/packages/npm/@vendor/package@1.2.3' => new MockResponse(json_encode(['files' => [
                    ['type' => 'directory', 'name' => 'dist', 'files' => [['type' => 'file', 'name' => 'LICENSE']]],
                    ['type' => 'directory', 'name' => 'LICENSE'],
                    ['type' => 'file', 'name' => 'README.md'],
                    ['type' => 'file', 'name' => '../LICENSE'],
                    ['type' => 'file', 'name' => 'LICENSE-MIT'],
                    ['type' => 'file', 'name' => 'LICENSE.txt~'],
                    ['type' => 'file', 'name' => 'LICENSE.'],
                    ['type' => 'file', 'name' => $filename],
                ]])),
                'https://cdn.jsdelivr.net/npm/@vendor/package@1.2.3/'.$filename => new MockResponse('Package license'),
                default => throw new \LogicException('Unexpected URL: '.$url),
            };
        });
        $resolver = new JsDelivrEsmResolver($httpClient, true);

        $result = $resolver->downloadPackages([
            'first' => self::createRemoteEntry('@vendor/package/dist/index.js', '1.2.3', ImportMapType::JS, null, false),
            'second' => self::createRemoteEntry('@vendor/package/other.js', '1.2.3'),
        ]);

        $this->assertSame(['/'.$filename => 'Package license'], $result['first']['extraFiles']);
        $this->assertSame(['/'.$filename => 'Package license'], $result['second']['extraFiles']);
        $this->assertCount(4, $requests);
        $this->assertSame('export default 42;', $result['first']['content']);
    }

    public static function provideLicenseFiles(): iterable
    {
        foreach (['LICENSE', 'LICENCE', 'license.txt', 'License.md', 'LICENCE.markdown', 'LICENSE.MIT', 'COPYING', 'copying.lesser'] as $filename) {
            yield $filename => [$filename];
        }
    }

    public function testDownloadCssPackageWithMultipleLicenseFiles()
    {
        $httpClient = new MockHttpClient(static fn ($method, $url) => match ($url) {
            'https://cdn.jsdelivr.net/npm/package@1.0.0/dist/style.css' => new MockResponse('@font-face{src:url("font.woff2")}'),
            'https://cdn.jsdelivr.net/npm/package@1.0.0/dist/font.woff2' => new MockResponse('font contents'),
            'https://data.jsdelivr.com/v1/packages/npm/package@1.0.0' => new MockResponse('{"files":[{"type":"file","name":"LICENSE"},{"type":"file","name":"LICENCE.md"},{"type":"file","name":"LICENSE-MIT"}]}'),
            'https://cdn.jsdelivr.net/npm/package@1.0.0/LICENSE' => new MockResponse('First license'),
            'https://cdn.jsdelivr.net/npm/package@1.0.0/LICENCE.md' => new MockResponse('Second license'),
            default => throw new \LogicException('Unexpected URL: '.$url),
        });
        $resolver = new JsDelivrEsmResolver($httpClient, true);

        $result = $resolver->downloadPackages(['package/style' => self::createRemoteEntry('package/dist/style.css', '1.0.0', ImportMapType::CSS)]);

        $this->assertSame([
            '/dist/font.woff2' => 'font contents',
            '/LICENSE' => 'First license',
            '/LICENCE.md' => 'Second license',
        ], $result['package/style']['extraFiles']);
        $this->assertSame(5, $httpClient->getRequestsCount());
    }

    public function testDownloadLicenseFilesForDifferentPackageVersions()
    {
        $httpClient = new MockHttpClient(static fn ($method, $url) => match ($url) {
            'https://data.jsdelivr.com/v1/packages/npm/package@1.0.0',
            'https://data.jsdelivr.com/v1/packages/npm/package@2.0.0' => new MockResponse('{"files":[{"type":"file","name":"LICENSE"}]}'),
            'https://cdn.jsdelivr.net/npm/package@1.0.0/LICENSE' => new MockResponse('First version license'),
            'https://cdn.jsdelivr.net/npm/package@2.0.0/LICENSE' => new MockResponse('Second version license'),
            default => new MockResponse('package contents'),
        });
        $resolver = new JsDelivrEsmResolver($httpClient, true);

        $result = $resolver->downloadPackages([
            'first' => self::createRemoteEntry('package/first.js', '1.0.0'),
            'second' => self::createRemoteEntry('package/second.js', '2.0.0'),
        ]);

        $this->assertSame(['/LICENSE' => 'First version license'], $result['first']['extraFiles']);
        $this->assertSame(['/LICENSE' => 'Second version license'], $result['second']['extraFiles']);
        $this->assertSame(6, $httpClient->getRequestsCount());
    }

    public function testDownloadPackageWithoutLicenseFiles()
    {
        $httpClient = new MockHttpClient(static fn ($method, $url) => new MockResponse(str_starts_with($url, 'https://data.jsdelivr.com/') ? '{"files":[]}' : 'package contents'));
        $resolver = new JsDelivrEsmResolver($httpClient, true);

        $result = $resolver->downloadPackages(['package' => self::createRemoteEntry('package', '1.0.0')]);

        $this->assertSame(['content' => 'package contents', 'dependencies' => [], 'extraFiles' => []], $result['package']);
    }

    public function testDownloadPackageLicenseListingError()
    {
        $httpClient = new MockHttpClient(static fn ($method, $url) => new MockResponse('response', ['http_code' => str_starts_with($url, 'https://data.jsdelivr.com/') ? 503 : 200]));
        $resolver = new JsDelivrEsmResolver($httpClient, true);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Error 503 checking for license files from jsDelivr for "package@1.0.0".');

        $resolver->downloadPackages(['package' => self::createRemoteEntry('package', '1.0.0')]);
    }

    public function testDownloadPackageLicenseFileError()
    {
        $httpClient = new MockHttpClient(static fn ($method, $url) => match ($url) {
            'https://data.jsdelivr.com/v1/packages/npm/package@1.0.0' => new MockResponse('{"files":[{"type":"file","name":"LICENSE"}]}'),
            'https://cdn.jsdelivr.net/npm/package@1.0.0/LICENSE' => new MockResponse('missing', ['http_code' => 404]),
            default => new MockResponse('package contents'),
        });
        $resolver = new JsDelivrEsmResolver($httpClient, true);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Error 404 downloading license files from jsDelivr for "package@1.0.0".');

        $resolver->downloadPackages(['package' => self::createRemoteEntry('package', '1.0.0')]);
    }

    public function testUnavailableWebAssemblyModuleIsSkipped()
    {
        $content = 'fetch(new URL("kernel.wasm",new URL("/npm/kernel@1.2.3/web.js",import.meta.url).href)),fetch(new URL("simd.wasm",new URL("/npm/kernel@1.2.3/web.js",import.meta.url).href))';
        $httpClient = new MockHttpClient(static fn (string $method, string $url) => match ($url) {
            'https://cdn.jsdelivr.net/npm/kernel@1.2.3/+esm' => new MockResponse($content),
            'https://cdn.jsdelivr.net/npm/kernel@1.2.3/kernel.wasm' => new MockResponse('File size exceeded the configured limit of 50 MB.', ['http_code' => 403]),
            'https://cdn.jsdelivr.net/npm/kernel@1.2.3/simd.wasm' => new MockResponse("\0asm"),
        });

        $contents = (new JsDelivrEsmResolver($httpClient))->downloadPackages(['kernel' => self::createRemoteEntry('kernel', '1.2.3')]);

        $this->assertSame('fetch(new URL("kernel.wasm",new URL("/npm/kernel@1.2.3/web.js",import.meta.url).href)),fetch(new URL(import.meta.resolve("./simd.wasm")))', $contents['kernel']['content']);
        $this->assertSame(['/simd.wasm' => "\0asm"], $contents['kernel']['extraFiles']);
    }

    public function testUnavailableExtraFile()
    {
        $httpClient = new MockHttpClient([
            new MockResponse('fetch(new URL("kernel.wasm",new URL("/npm/kernel@1.2.3/web.js",import.meta.url).href))'),
            new MockResponse('Not found', ['http_code' => 404]),
        ]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Error 404 downloading extra imported files from jsDelivr for "kernel".');

        (new JsDelivrEsmResolver($httpClient))->downloadPackages(['kernel' => self::createRemoteEntry('kernel', '1.2.3', ImportMapType::JS, null, true, ['kernel.wasm'])]);
    }

    public static function provideDownloadPackagesTests()
    {
        yield 'single package' => [
            ['lodash' => self::createRemoteEntry('lodash', version: '1.2.3')],
            [
                [
                    'url' => '/lodash@1.2.3/+esm',
                    'body' => 'lodash contents',
                ],
            ],
            [
                'lodash' => ['content' => 'lodash contents', 'dependencies' => [], 'extraFiles' => []],
            ],
        ];

        yield 'importName differs from package specifier' => [
            ['lodash' => self::createRemoteEntry('some_alias', version: '1.2.3', packageSpecifier: 'lodash')],
            [
                [
                    'url' => '/lodash@1.2.3/+esm',
                    'body' => 'lodash contents',
                ],
            ],
            [
                'lodash' => ['content' => 'lodash contents', 'dependencies' => [], 'extraFiles' => []],
            ],
        ];

        yield 'package with path' => [
            ['lodash' => self::createRemoteEntry('chart.js/auto', version: '4.5.6')],
            [
                [
                    'url' => '/chart.js@4.5.6/auto/+esm',
                    'body' => 'chart.js contents',
                ],
            ],
            [
                'lodash' => ['content' => 'chart.js contents', 'dependencies' => [], 'extraFiles' => []],
            ],
        ];

        yield 'css file' => [
            ['lodash' => self::createRemoteEntry('bootstrap/dist/bootstrap.css', version: '5.0.6', type: ImportMapType::CSS)],
            [
                [
                    'url' => '/bootstrap@5.0.6/dist/bootstrap.css',
                    'body' => 'bootstrap.css contents',
                ],
            ],
            [
                'lodash' => ['content' => 'bootstrap.css contents', 'dependencies' => [], 'extraFiles' => []],
            ],
        ];

        yield 'files referenced by every extra css file are downloaded' => [
            ['jquery-ui/themes/base/all.css' => self::createRemoteEntry('jquery-ui/themes/base/all.css', '1.14.1', ImportMapType::CSS)],
            [
                [
                    'url' => '/jquery-ui@1.14.1/themes/base/all.css',
                    'body' => '@import "base.css"; @import "theme.css";',
                ],
                [
                    'url' => '/jquery-ui@1.14.1/themes/base/base.css',
                    'body' => '@import url("core.css");',
                ],
                [
                    'url' => '/jquery-ui@1.14.1/themes/base/theme.css',
                    'body' => '.ui-icon{background-image:url("images/ui-icons.png")}',
                ],
                [
                    'url' => '/jquery-ui@1.14.1/themes/base/core.css',
                    'body' => '.ui-helper-hidden{display:none}',
                ],
                [
                    'url' => '/jquery-ui@1.14.1/themes/base/images/ui-icons.png',
                    'body' => 'png contents',
                ],
            ],
            [
                'jquery-ui/themes/base/all.css' => [
                    'content' => '@import "base.css"; @import "theme.css";',
                    'dependencies' => [],
                    'extraFiles' => [
                        '/themes/base/base.css' => '@import url("core.css");',
                        '/themes/base/theme.css' => '.ui-icon{background-image:url("images/ui-icons.png")}',
                        '/themes/base/core.css' => '.ui-helper-hidden{display:none}',
                        '/themes/base/images/ui-icons.png' => 'png contents',
                    ],
                ],
            ],
        ];

        yield 'files whose path starts with data or http are downloaded' => [
            ['some-css-package/dist/main.css' => self::createRemoteEntry('some-css-package/dist/main.css', '1.0.0', ImportMapType::CSS)],
            [
                [
                    'url' => '/some-css-package@1.0.0/dist/main.css',
                    'body' => '.a{background:url(data/a.png)} .b{background:url("http/b.png")} .c{background:url(data:image/png;base64,iVBORw0KG)} .d{background:url(http://example.com/d.png)} .e{background:url(https://example.com/e.png)}',
                ],
                [
                    'url' => '/some-css-package@1.0.0/dist/data/a.png',
                    'body' => 'a contents',
                ],
                [
                    'url' => '/some-css-package@1.0.0/dist/http/b.png',
                    'body' => 'b contents',
                ],
            ],
            [
                'some-css-package/dist/main.css' => [
                    'content' => '.a{background:url(data/a.png)} .b{background:url("http/b.png")} .c{background:url(data:image/png;base64,iVBORw0KG)} .d{background:url(http://example.com/d.png)} .e{background:url(https://example.com/e.png)}',
                    'dependencies' => [],
                    'extraFiles' => [
                        '/dist/data/a.png' => 'a contents',
                        '/dist/http/b.png' => 'b contents',
                    ],
                ],
            ],
        ];

        $jqueryUiCss = <<<'CSS'
            /*! jQuery UI
            * To view and modify this theme, visit https://jqueryui.com/themeroller/?iconsHeader=url(%22images%2Fui-icons.png%22) */
            .ui-icon{background-image:url("images/ui-icons.png")}
            input[accept="image/*"]{background-image:url(images/file.png)} /* url(images/old.png) */
            CSS;

        yield 'files referenced in css comments are not downloaded' => [
            ['jquery-ui-dist/jquery-ui.css' => self::createRemoteEntry('jquery-ui-dist/jquery-ui.css', '1.13.3', ImportMapType::CSS)],
            [
                [
                    'url' => '/jquery-ui-dist@1.13.3/jquery-ui.css',
                    'body' => $jqueryUiCss,
                ],
                [
                    'url' => '/jquery-ui-dist@1.13.3/images/ui-icons.png',
                    'body' => 'ui-icons.png contents',
                ],
                [
                    'url' => '/jquery-ui-dist@1.13.3/images/file.png',
                    'body' => 'file.png contents',
                ],
            ],
            [
                'jquery-ui-dist/jquery-ui.css' => [
                    'content' => $jqueryUiCss,
                    'dependencies' => [],
                    'extraFiles' => [
                        '/images/ui-icons.png' => 'ui-icons.png contents',
                        '/images/file.png' => 'file.png contents',
                    ],
                ],
            ],
        ];

        yield 'css files referenced several times are downloaded once' => [
            ['some-css-package/dist/main.css' => self::createRemoteEntry('some-css-package/dist/main.css', '1.0.0', ImportMapType::CSS)],
            [
                [
                    'url' => '/some-css-package@1.0.0/dist/main.css',
                    'body' => '@import "a.css"; @import "b.css"; .x{background:url("icon.svg")} .y{background:url("icon.svg")}',
                ],
                [
                    'url' => '/some-css-package@1.0.0/dist/a.css',
                    'body' => '@import "b.css"; @import "main.css";',
                ],
                [
                    'url' => '/some-css-package@1.0.0/dist/b.css',
                    'body' => '@import "a.css";',
                ],
                [
                    'url' => '/some-css-package@1.0.0/dist/icon.svg',
                    'body' => '<svg></svg>',
                ],
            ],
            [
                'some-css-package/dist/main.css' => [
                    'content' => '@import "a.css"; @import "b.css"; .x{background:url("icon.svg")} .y{background:url("icon.svg")}',
                    'dependencies' => [],
                    'extraFiles' => [
                        '/dist/a.css' => '@import "b.css"; @import "main.css";',
                        '/dist/b.css' => '@import "a.css";',
                        '/dist/icon.svg' => '<svg></svg>',
                    ],
                ],
            ],
        ];

        yield 'multiple files' => [
            [
                'lodash' => self::createRemoteEntry('lodash', version: '1.2.3'),
                'chart.js/auto' => self::createRemoteEntry('chart.js/auto', version: '4.5.6'),
                'bootstrap/dist/bootstrap.css' => self::createRemoteEntry('bootstrap/dist/bootstrap.css', version: '5.0.6', type: ImportMapType::CSS),
            ],
            [
                [
                    'url' => '/lodash@1.2.3/+esm',
                    'body' => 'lodash contents',
                ],
                [
                    'url' => '/chart.js@4.5.6/auto/+esm',
                    'body' => 'chart.js contents',
                ],
                [
                    'url' => '/bootstrap@5.0.6/dist/bootstrap.css',
                    'body' => 'bootstrap.css contents',
                ],
            ],
            [
                'lodash' => ['content' => 'lodash contents', 'dependencies' => [], 'extraFiles' => []],
                'chart.js/auto' => ['content' => 'chart.js contents', 'dependencies' => [], 'extraFiles' => []],
                'bootstrap/dist/bootstrap.css' => ['content' => 'bootstrap.css contents', 'dependencies' => [], 'extraFiles' => []],
            ],
        ];

        yield 'make imports relative' => [
            [
                '@chart.js/auto' => self::createRemoteEntry('chart.js/auto', version: '1.2.3'),
            ],
            [
                [
                    'url' => '/chart.js@1.2.3/auto/+esm',
                    'body' => 'import{Color as t}from"/npm/@kurkle/color@0.3.2/+esm";function e(){}const i=(()=',
                ],
            ],
            [
                '@chart.js/auto' => [
                    'content' => 'import{Color as t}from"@kurkle/color";function e(){}const i=(()=',
                    'dependencies' => ['@kurkle/color'],
                    'extraFiles' => [],
                ],
            ],
        ];

        yield 'raw ESM package downloads relative imports' => [
            ['fullcalendar' => self::createRemoteEntry('fullcalendar', version: '7.0.0', packageSpecifier: 'fullcalendar/index.js', useEsm: false)],
            [
                [
                    'url' => '/fullcalendar@7.0.0/index.js',
                    'body' => 'import { Calendar } from "./chunk/calendar.js"; export { Calendar };',
                ],
                [
                    'url' => '/fullcalendar@7.0.0/chunk/calendar.js',
                    'body' => 'export class Calendar {}',
                ],
            ],
            [
                'fullcalendar' => [
                    'content' => 'import { Calendar } from "./chunk/calendar.js"; export { Calendar };',
                    'dependencies' => [],
                    'extraFiles' => [
                        '/chunk/calendar.js' => 'export class Calendar {}',
                    ],
                ],
            ],
        ];

        yield 'raw ESM package that is not minified' => [
            ['quill' => self::createRemoteEntry('quill', '2.0.3', ImportMapType::JS, 'quill/themes/snow.js', false)],
            [
                [
                    'url' => '/quill@2.0.3/themes/snow.js',
                    'body' => $quill = <<<'EOF'
                        import BaseTheme, { BaseTooltip } from './base.js';
                        import icons, * as ui from '../ui/icons.js';
                        export * as formats from '../formats/index.js';
                        /**
                         * import { SnowTheme } from './snow/example';
                         */
                        console.warn("import './warning.js'");
                        const syntax = () => import('../modules/syntax.js').then(m => m.default);
                        EOF,
                ],
                ['url' => '/quill@2.0.3/themes/base.js', 'body' => 'base'],
                ['url' => '/quill@2.0.3/ui/icons.js', 'body' => 'icons'],
                ['url' => '/quill@2.0.3/formats/index.js', 'body' => 'formats'],
                ['url' => '/quill@2.0.3/modules/syntax.js', 'body' => 'syntax'],
            ],
            [
                'quill' => [
                    'content' => $quill,
                    'dependencies' => [],
                    'extraFiles' => [
                        '/themes/base.js' => 'base',
                        '/ui/icons.js' => 'icons',
                        '/formats/index.js' => 'formats',
                        '/modules/syntax.js' => 'syntax',
                    ],
                ],
            ],
        ];

        yield 'relative imports of every extra file are downloaded' => [
            ['fullcalendar' => self::createRemoteEntry('fullcalendar', '7.0.0', ImportMapType::JS, 'fullcalendar/index.js', false)],
            [
                [
                    'url' => '/fullcalendar@7.0.0/index.js',
                    'body' => 'import { A } from "./chunks/a.js"; import { B } from "./chunks/b.js";',
                ],
                [
                    'url' => '/fullcalendar@7.0.0/chunks/a.js',
                    'body' => 'import { C } from "./c.js"; export const A = C;',
                ],
                [
                    'url' => '/fullcalendar@7.0.0/chunks/b.js',
                    'body' => 'import { D } from "./d.js"; export const B = D;',
                ],
                [
                    'url' => '/fullcalendar@7.0.0/chunks/c.js',
                    'body' => 'export const C = 1;',
                ],
                [
                    'url' => '/fullcalendar@7.0.0/chunks/d.js',
                    'body' => 'export const D = 2;',
                ],
            ],
            [
                'fullcalendar' => [
                    'content' => 'import { A } from "./chunks/a.js"; import { B } from "./chunks/b.js";',
                    'dependencies' => [],
                    'extraFiles' => [
                        '/chunks/a.js' => 'import { C } from "./c.js"; export const A = C;',
                        '/chunks/b.js' => 'import { D } from "./d.js"; export const B = D;',
                        '/chunks/c.js' => 'export const C = 1;',
                        '/chunks/d.js' => 'export const D = 2;',
                    ],
                ],
            ],
        ];

        yield 'extra files that import each other are downloaded once' => [
            ['fullcalendar' => self::createRemoteEntry('fullcalendar', '7.0.0', ImportMapType::JS, 'fullcalendar/index.js', false)],
            [
                [
                    'url' => '/fullcalendar@7.0.0/index.js',
                    'body' => 'import { A } from "./chunks/a.js"; import { B } from "./chunks/b.js";',
                ],
                [
                    'url' => '/fullcalendar@7.0.0/chunks/a.js',
                    'body' => 'import { B } from "./b.js"; import { Calendar } from "../index.js"; export const A = 1;',
                ],
                [
                    'url' => '/fullcalendar@7.0.0/chunks/b.js',
                    'body' => 'import { A } from "./a.js"; export const B = 2;',
                ],
            ],
            [
                'fullcalendar' => [
                    'content' => 'import { A } from "./chunks/a.js"; import { B } from "./chunks/b.js";',
                    'dependencies' => [],
                    'extraFiles' => [
                        '/chunks/a.js' => 'import { B } from "./b.js"; import { Calendar } from "../index.js"; export const A = 1;',
                        '/chunks/b.js' => 'import { A } from "./a.js"; export const B = 2;',
                    ],
                ],
            ],
        ];

        yield 'extra file that is neither JS nor CSS is downloaded untouched' => [
            ['bootstrap/dist/bootstrap.css' => self::createRemoteEntry('bootstrap/dist/bootstrap.css', version: '5.3.3', type: ImportMapType::CSS)],
            [
                [
                    'url' => '/bootstrap@5.3.3/dist/bootstrap.css',
                    'body' => '@font-face { src: url("./icons.svg"); }',
                ],
                [
                    'url' => '/bootstrap@5.3.3/dist/icons.svg',
                    'body' => "<svg></svg>\n//# sourceMappingURL=icons.svg.map\n",
                ],
            ],
            [
                'bootstrap/dist/bootstrap.css' => [
                    'content' => '@font-face { src: url("./icons.svg"); }',
                    'dependencies' => [],
                    'extraFiles' => [
                        '/dist/icons.svg' => "<svg></svg>\n//# sourceMappingURL=icons.svg.map\n",
                    ],
                ],
            ],
        ];

        yield 'extra files of the importmap entry are downloaded' => [
            ['kernel' => self::createRemoteEntry('kernel', version: '1.2.3', extraFiles: ['dist/kernel.wasm', '/dist/worker.js'])],
            [
                [
                    'url' => '/kernel@1.2.3/+esm',
                    'body' => 'console.log()',
                ],
                [
                    'url' => '/kernel@1.2.3/dist/kernel.wasm',
                    'body' => "\0asm\x01\0\0\0",
                ],
                [
                    'url' => '/kernel@1.2.3/dist/worker.js',
                    'body' => 'import "./tasks.js";',
                ],
                [
                    'url' => '/kernel@1.2.3/dist/tasks.js',
                    'body' => 'console.log()',
                ],
            ],
            [
                'kernel' => [
                    'content' => 'console.log()',
                    'dependencies' => [],
                    'extraFiles' => [
                        '/dist/kernel.wasm' => "\0asm\x01\0\0\0",
                        '/dist/worker.js' => 'import "./tasks.js";',
                        '/dist/tasks.js' => 'console.log()',
                    ],
                ],
            ],
        ];

        yield 'WebAssembly modules loaded with import.meta.url are downloaded' => [
            ['@kernel/web' => self::createRemoteEntry('@kernel/web', version: '1.2.3', extraFiles: ['dist/esm/kernel.wasm'])],
            [
                [
                    'url' => '/@kernel/web@1.2.3/+esm',
                    'body' => 'const a=new URL("/npm/@kernel/web@1.2.3/dist/esm/kernel.js",import.meta.url).href,b=new URL("kernel.wasm",new URL("/npm/@kernel/web@1.2.3/dist/esm/kernel.js",import.meta.url).href).href,c=new URL("../simd.wasm",new URL("/npm/@kernel/web@1.2.3/dist/esm/kernel.js",import.meta.url).href)',
                ],
                [
                    'url' => '/@kernel/web@1.2.3/dist/esm/kernel.wasm',
                    'body' => "\0asm\x01\0\0\0",
                ],
                [
                    'url' => '/@kernel/web@1.2.3/dist/simd.wasm',
                    'body' => "\0asm\x01\0\0\0",
                ],
            ],
            [
                '@kernel/web' => [
                    'content' => 'const a=new URL("/npm/@kernel/web@1.2.3/dist/esm/kernel.js",import.meta.url).href,b=new URL(import.meta.resolve("./dist/esm/kernel.wasm")).href,c=new URL(import.meta.resolve("./dist/simd.wasm"))',
                    'dependencies' => [],
                    'extraFiles' => [
                        '/dist/esm/kernel.wasm' => "\0asm\x01\0\0\0",
                        '/dist/simd.wasm' => "\0asm\x01\0\0\0",
                    ],
                ],
            ],
        ];

        yield 'WebAssembly modules are relative to the path of the importmap entry' => [
            ['kernel/dist/web' => self::createRemoteEntry('kernel/dist/web', version: '1.2.3')],
            [
                [
                    'url' => '/kernel@1.2.3/dist/web/+esm',
                    'body' => 'fetch(new URL("kernel.wasm",new URL("/npm/kernel@1.2.3/lib/web.js",import.meta.url).href))',
                ],
                [
                    'url' => '/kernel@1.2.3/lib/kernel.wasm',
                    'body' => "\0asm\x01\0\0\0",
                ],
            ],
            [
                'kernel/dist/web' => [
                    'content' => 'fetch(new URL(import.meta.resolve("../lib/kernel.wasm")))',
                    'dependencies' => [],
                    'extraFiles' => [
                        '/lib/kernel.wasm' => "\0asm\x01\0\0\0",
                    ],
                ],
            ],
        ];

        yield 'URLs that are not WebAssembly modules of the package are kept' => [
            ['kernel' => self::createRemoteEntry('kernel', version: '1.2.3')],
            [
                [
                    'url' => '/kernel@1.2.3/+esm',
                    'body' => $content = 'new Worker(new URL("worker.js",new URL("/npm/kernel@1.2.3/web.js",import.meta.url).href)),fetch(new URL("https://example.com/kernel.wasm",new URL("/npm/kernel@1.2.3/web.js",import.meta.url).href)),fetch(new URL("other.wasm",new URL("/npm/other@1.2.3/web.js",import.meta.url).href))',
                ],
            ],
            [
                'kernel' => [
                    'content' => $content,
                    'dependencies' => [],
                    'extraFiles' => [],
                ],
            ],
        ];

        yield 'make imports point to file and relative' => [
            [
                'twig' => self::createRemoteEntry('twig', version: '1.16.0'),
            ],
            [
                [
                    'url' => '/twig@1.16.0/+esm',
                    'body' => 'import e from"/npm/locutus@2.0.16/php/strings/sprintf/+esm";console.log()',
                ],
            ],
            [
                'twig' => [
                    'content' => 'import e from"locutus/php/strings/sprintf";console.log()',
                    'dependencies' => ['locutus/php/strings/sprintf'],
                    'extraFiles' => [],
                ],
            ],
        ];

        yield 'lazy imports are made bare' => [
            [
                'jspdf' => self::createRemoteEntry('jspdf', version: '4.2.1'),
            ],
            [
                [
                    'url' => '/jspdf@4.2.1/+esm',
                    'body' => 'import{deflate as t}from"/npm/fflate@0.8.2/+esm";const e=()=>import("/npm/html2canvas/+esm").catch(t)',
                ],
            ],
            [
                'jspdf' => [
                    'content' => 'import{deflate as t}from"fflate";const e=()=>import("html2canvas").catch(t)',
                    'dependencies' => ['fflate', 'html2canvas'],
                    'extraFiles' => [],
                ],
            ],
        ];

        yield 'js sourcemap is removed' => [
            [
                '@chart.js/auto' => self::createRemoteEntry('chart.js/auto', version: '1.2.3'),
            ],
            [
                [
                    'url' => '/chart.js@1.2.3/auto/+esm',
                    'body' => 'as Ticks,ta as TimeScale,ia as TimeSeriesScale,oo as Title,wo as Tooltip,Ci as _adapters,us as _detectPlatform,Ye as animator,Si as controllers,tn as default,St as defaults,Pn as elements,qi as layouts,ko as plugins,na as registerables,Ps as registry,sa as scales};
                    //# sourceMappingURL=/sm/bc823a081dbde2b3a5424732858022f831d3f2978d59498cd938e0c2c8cf9ec0.map',
                ],
            ],
            [
                '@chart.js/auto' => [
                    'content' => 'as Ticks,ta as TimeScale,ia as TimeSeriesScale,oo as Title,wo as Tooltip,Ci as _adapters,us as _detectPlatform,Ye as animator,Si as controllers,tn as default,St as defaults,Pn as elements,qi as layouts,ko as plugins,na as registerables,Ps as registry,sa as scales};',
                    'dependencies' => [],
                    'extraFiles' => [],
                ],
            ],
        ];

        yield 'js sourcemap is correctly removed when sourceMapping appears in the JS' => [
            [
                'es-module-shims' => self::createRemoteEntry('es-module-shims', version: '1.8.2'),
            ],
            [
                [
                    'url' => '/es-module-shims@1.8.2',
                    'body' => <<<'EOF'
                        const je="\n//# sourceURL=",Ue="\n//# sourceMappingURL=",Me=/^(text|application)\/(x-)?javascript(;|$)/,_e=/^(application)\/wasm(;|$)/,Ie=/^(text|application)\/json(;|$)/,Re=/^(text|application)\/css(;|$)/,Te=/url\(\s*(?:(["'])((?:\\.|[^\n\\"'])+)\1|((?:\\.|[^\s,"'()\\])+))\s*\)/g;
                        //# sourceMappingURL=/sm/ef3916de598f421a779ba0e69af94655b2043095cde2410cc01893452d893338.map
                        EOF,
                ],
            ],
            [
                'es-module-shims' => [
                    'content' => <<<'EOF'
                        const je="\n//# sourceURL=",Ue="\n//# sourceMappingURL=",Me=/^(text|application)\/(x-)?javascript(;|$)/,_e=/^(application)\/wasm(;|$)/,Ie=/^(text|application)\/json(;|$)/,Re=/^(text|application)\/css(;|$)/,Te=/url\(\s*(?:(["'])((?:\\.|[^\n\\"'])+)\1|((?:\\.|[^\s,"'()\\])+))\s*\)/g;
                        EOF,
                    'dependencies' => [],
                    'extraFiles' => [],
                ],
            ],
        ];

        yield 'css file removes sourcemap' => [
            ['lodash' => self::createRemoteEntry('bootstrap/dist/bootstrap.css', version: '5.0.6', type: ImportMapType::CSS)],
            [
                [
                    'url' => '/bootstrap@5.0.6/dist/bootstrap.css',
                    'body' => 'print-table-row{display:table-row!important}.d-print-table-cell{display:table-cell!important}.d-print-flex{display:flex!important}.d-print-inline-flex{display:inline-flex!important}.d-print-none{display:none!important}}
                    /*# sourceMappingURL=bootstrap.min.css.map */',
                ],
            ],
            [
                'lodash' => [
                    'content' => 'print-table-row{display:table-row!important}.d-print-table-cell{display:table-cell!important}.d-print-flex{display:flex!important}.d-print-inline-flex{display:inline-flex!important}.d-print-none{display:none!important}}',
                    'dependencies' => [],
                    'extraFiles' => [],
                ],
            ],
        ];
    }

    public function testDownloadRawPackageSkipsTheLazyFilesThatAreMissing()
    {
        $httpClient = new MockHttpClient(static fn ($method, $url) => match (true) {
            str_ends_with($url, '/editor@1.0.0/index.js') => new MockResponse('import "./core.js"; const css = () => import("./css.js"), node = () => import("./node.js");'),
            str_ends_with($url, '/editor@1.0.0/core.js') => new MockResponse('core'),
            str_ends_with($url, '/editor@1.0.0/css.js') => new MockResponse('css'),
            default => new MockResponse('Couldn\'t find the requested file.', ['http_code' => 404]),
        });

        $packages = (new JsDelivrEsmResolver($httpClient))->downloadPackages([
            'editor' => self::createRemoteEntry('editor', '1.0.0', ImportMapType::JS, 'editor/index.js', false),
        ]);

        $this->assertSame(['/core.js' => 'core', '/css.js' => 'css'], $packages['editor']['extraFiles']);
    }

    public function testDownloadRawPackageFailsWhenALazyFileCannotBeDownloaded()
    {
        $httpClient = new MockHttpClient(static fn ($method, $url) => str_ends_with($url, '/editor@1.0.0/index.js')
            ? new MockResponse('const css = () => import("./css.js");')
            : new MockResponse('Service unavailable', ['http_code' => 503])
        );

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Error 503 downloading extra imported files from jsDelivr for "editor".');

        (new JsDelivrEsmResolver($httpClient))->downloadPackages([
            'editor' => self::createRemoteEntry('editor', '1.0.0', ImportMapType::JS, 'editor/index.js', false),
        ]);
    }

    public function testDownloadRawPackageFailsWhenAnImportedFileIsMissing()
    {
        $httpClient = new MockHttpClient(static fn ($method, $url) => str_ends_with($url, '/editor@1.0.0/index.js')
            ? new MockResponse('const lazy = () => import("./core.js"); import "./core.js";')
            : new MockResponse('Couldn\'t find the requested file.', ['http_code' => 404])
        );

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Error 404 downloading extra imported files from jsDelivr for "editor".');

        (new JsDelivrEsmResolver($httpClient))->downloadPackages([
            'editor' => self::createRemoteEntry('editor', '1.0.0', ImportMapType::JS, 'editor/index.js', false),
        ]);
    }

    public function testDownloadCssFileWithUrlReferences()
    {
        $expectedRequests = [
            [
                'url' => '/npm/bootstrap-icons@1.1.1/font/bootstrap-icons.min.css',
                'body' => <<<EOF
                    @font-face{font-display:block;font-family:bootstrap-icons;src:
                        url("fonts/bootstrap-icons.woff2?2820a3852bdb9a5832199cc61cec4e65") format("woff2"),
                        url("fonts/bootstrap-icons.woff?2820a3852bdb9a5832199cc61cec4e65") format("woff")},
                        url("./fonts/bootstrap-icons.woff-fake-dot-slash") format("woff-fake-dot-slash"),
                        url("../fonts/bootstrap-icons.woff-fake-dot-dot-slash") format("woff-fake-dot-dot-slash"),
                        url("data:will-be-ignored") format("woff-fake-data-format"),
                        url("data:https://example.com/will-be-ignored") format("woff-fake-absolute-url"),
                        .bi::before,[class*=" bi-"]::before,[class^=bi-]::before{display:inline-block;font-family:bootstrap-icons!important;font-style:normal;font-weight:400!important;font-variant:normal;text-transform:none;
                    EOF,
            ],
            [
                'url' => '/npm/bootstrap-icons@1.1.1/font/fonts/bootstrap-icons.woff2',
                'body' => 'woff2 font contents',
            ],
            [
                'url' => '/npm/bootstrap-icons@1.1.1/font/fonts/bootstrap-icons.woff',
                'body' => 'woff font contents',
            ],
            [
                'url' => '/npm/bootstrap-icons@1.1.1/font/fonts/bootstrap-icons.woff-fake-dot-slash',
                'body' => 'woff font fake dot slash contents',
            ],
            [
                'url' => '/npm/bootstrap-icons@1.1.1/fonts/bootstrap-icons.woff-fake-dot-dot-slash',
                'body' => 'woff font fake dot dot slash contents',
            ],
        ];
        $responses = [];
        foreach ($expectedRequests as $expectedRequest) {
            $responses[] = function ($method, $url) use ($expectedRequest) {
                $this->assertSame('GET', $method);
                $this->assertStringEndsWith($expectedRequest['url'], $url);

                return new MockResponse($expectedRequest['body']);
            };
        }

        $httpClient = new MockHttpClient($responses);

        $provider = new JsDelivrEsmResolver($httpClient);
        $actualReturn = $provider->downloadPackages([
            'bootstrap-icons/font/bootstrap-icons.min.css' => self::createRemoteEntry('bootstrap-icons/font/bootstrap-icons.min.css', version: '1.1.1', type: ImportMapType::CSS),
        ]);
        $this->assertSame(\count($responses), $httpClient->getRequestsCount());

        $packageData = $actualReturn['bootstrap-icons/font/bootstrap-icons.min.css'];
        $extraFiles = $packageData['extraFiles'];
        $this->assertCount(4, $extraFiles);

        $this->assertSame($extraFiles, [
            '/font/fonts/bootstrap-icons.woff2' => 'woff2 font contents',
            '/font/fonts/bootstrap-icons.woff' => 'woff font contents',
            '/font/fonts/bootstrap-icons.woff-fake-dot-slash' => 'woff font fake dot slash contents',
            '/fonts/bootstrap-icons.woff-fake-dot-dot-slash' => 'woff font fake dot dot slash contents',
        ]);
    }

    public function testDownloadCssFileAtPackageRootWithUrlReferences()
    {
        $expectedRequests = [
            [
                'url' => '/npm/some-css-package@1.0.0',
                'body' => '@font-face{src:url("fonts/a.woff2") format("woff2"),url("../b.woff2") format("woff2")}',
            ],
            [
                'url' => '/npm/some-css-package@1.0.0/fonts/a.woff2',
                'body' => 'a font contents',
            ],
            [
                'url' => '/npm/some-css-package@1.0.0/b.woff2',
                'body' => 'b font contents',
            ],
        ];
        $responses = [];
        foreach ($expectedRequests as $expectedRequest) {
            $responses[] = function ($method, $url) use ($expectedRequest) {
                $this->assertSame('GET', $method);
                $this->assertStringEndsWith($expectedRequest['url'], $url);

                return new MockResponse($expectedRequest['body']);
            };
        }

        $httpClient = new MockHttpClient($responses);

        $provider = new JsDelivrEsmResolver($httpClient);
        $actualReturn = $provider->downloadPackages([
            'some-css-package' => self::createRemoteEntry('some-css-package', version: '1.0.0', type: ImportMapType::CSS),
        ]);
        $this->assertSame(\count($responses), $httpClient->getRequestsCount());

        $this->assertSame([
            '/fonts/a.woff2' => 'a font contents',
            '/b.woff2' => 'b font contents',
        ], $actualReturn['some-css-package']['extraFiles']);
    }

    public function testResolvePackagesSkipsTheLazyImportsThatFail()
    {
        $httpClient = new MockHttpClient(static fn ($method, $url) => match (true) {
            str_contains($url, '/unknown/resolved') => new MockResponse('Not found', ['http_code' => 404]),
            str_contains($url, '/resolved') => new MockResponse(json_encode(['version' => '1.0.0'])),
            str_contains($url, '/entrypoints') => new MockResponse(json_encode(['entrypoints' => []])),
            str_ends_with($url, '/editor@1.0.0/+esm') => new MockResponse('const l=[()=>import("/npm/editor@1.0.0/css.js/+esm"),()=>import("/npm/editor@1.0.0/php.js/+esm"),()=>import("/npm/unknown/+esm"),()=>import("/npm/huge@1.0.0/+esm"),()=>import("/npm/sharp@1.0.0/+esm")]'),
            str_ends_with($url, '/huge@1.0.0/+esm') => new MockResponse('Package size exceeded the configured limit of 150 MB.', ['http_code' => 403]),
            str_ends_with($url, '/sharp@1.0.0/+esm') => new MockResponse('Failed to bundle sharp@1.0.0 as ESM.', ['http_code' => 500]),
            str_ends_with($url, '/editor@1.0.0/css.js/+esm') => new MockResponse('import"/npm/css-parser@1.0.0/+esm"'),
            default => new MockResponse('Couldn\'t find the requested file.', ['http_code' => 404]),
        });

        $provider = new JsDelivrEsmResolver($httpClient);
        $packages = $provider->resolvePackages([new PackageRequireOptions('editor')]);

        $this->assertSame(['editor', 'editor/css.js'], \array_map(static fn ($package) => $package->requireOptions->packageModuleSpecifier, $packages));
    }

    #[DataProvider('provideFailingUrls')]
    public function testResolvePackagesFailsWhenALazyImportFailsWithAnotherError(string $failingUrl, string $expectedMessage)
    {
        $httpClient = new MockHttpClient(static fn ($method, $url) => match (true) {
            str_contains($url, $failingUrl) => new MockResponse('Service unavailable', ['http_code' => 503]),
            str_contains($url, '/resolved') => new MockResponse(json_encode(['version' => '1.0.0'])),
            str_contains($url, '/entrypoints') => new MockResponse(json_encode(['entrypoints' => []])),
            default => new MockResponse('const l=()=>import("/npm/highlighter/+esm")'),
        });

        $provider = new JsDelivrEsmResolver($httpClient);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage($expectedMessage);

        $provider->resolvePackages([new PackageRequireOptions('editor')]);
    }

    public static function provideFailingUrls(): iterable
    {
        yield ['/highlighter/resolved', 'Error 503 finding version from jsDelivr for the following packages: "highlighter".'];
        yield ['/highlighter@1.0.0/+esm', 'Error 503 requiring packages from jsDelivr for "highlighter".'];
    }

    public function testResolvePackagesRequestsAModuleImportedSeveralTimesOnce()
    {
        $urls = [];
        $httpClient = new MockHttpClient(static function ($method, $url) use (&$urls) {
            $urls[] = $url;

            return match (true) {
                str_contains($url, '/resolved') => new MockResponse(json_encode(['version' => '1.0.0'])),
                str_contains($url, '/entrypoints') => new MockResponse(json_encode(['entrypoints' => []])),
                str_ends_with($url, '/charts@1.0.0/+esm') => new MockResponse('import"/npm/colors@1.0.0/+esm";const l=[()=>import("/npm/bar@1.0.0/+esm"),()=>import("/npm/pie@1.0.0/+esm")]'),
                str_ends_with($url, '/shapes@1.0.0/+esm') => new MockResponse('shapes'),
                default => new MockResponse('import"/npm/shapes@1.0.0/+esm"'),
            };
        });

        $provider = new JsDelivrEsmResolver($httpClient);
        $packages = $provider->resolvePackages([new PackageRequireOptions('charts')]);

        $this->assertSame(['charts', 'colors', 'bar', 'pie', 'shapes'], \array_map(static fn ($package) => $package->requireOptions->packageModuleSpecifier, $packages));
        $this->assertSame(array_unique($urls), $urls);
    }

    #[TestWith(['import"/npm/css-parser@1.0.0/+esm";const l=()=>import("/npm/css-parser@1.0.0/+esm")'])]
    #[TestWith(['const l=()=>import("/npm/css-parser@1.0.0/+esm");import"/npm/css-parser@1.0.0/+esm"'])]
    public function testResolvePackagesFailsWhenAnImportThatIsNotLazyFails(string $content)
    {
        $httpClient = new MockHttpClient(static fn ($method, $url) => match (true) {
            str_contains($url, '/resolved') => new MockResponse(json_encode(['version' => '1.0.0'])),
            str_contains($url, '/entrypoints') => new MockResponse(json_encode(['entrypoints' => []])),
            str_ends_with($url, '/editor@1.0.0/+esm') => new MockResponse($content),
            default => new MockResponse('Couldn\'t find the requested file.', ['http_code' => 404]),
        });

        $provider = new JsDelivrEsmResolver($httpClient);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Error 404 requiring packages from jsDelivr for "css-parser".');

        $provider->resolvePackages([new PackageRequireOptions('editor')]);
    }

    public function testResolvePackagesRejectsDotSegmentsInImports()
    {
        $httpClient = new MockHttpClient(static fn ($method, $url) => match (true) {
            str_contains($url, '/resolved') => new MockResponse(json_encode(['version' => '1.0.0'])),
            str_contains($url, '/entrypoints') => new MockResponse(json_encode(['entrypoints' => []])),
            default => new MockResponse('import "/npm/foo@1.0.0/../../bar@1.0.0/bar.js/+esm";'),
        });

        $provider = new JsDelivrEsmResolver($httpClient);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Invalid import "foo/../../bar@1.0.0/bar.js": "." and ".." path segments are not allowed.');

        $provider->resolvePackages([new PackageRequireOptions('foo')]);
    }

    public function testDownloadPackagesRejectsDotSegmentsInImports()
    {
        $httpClient = new MockHttpClient([
            new MockResponse('import "/npm/foo@1.0.0/../../bar@1.0.0/bar.js/+esm";'),
        ]);

        $provider = new JsDelivrEsmResolver($httpClient);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Invalid import "foo/../../bar@1.0.0/bar.js": "." and ".." path segments are not allowed.');

        $provider->downloadPackages([
            'foo' => self::createRemoteEntry('foo', version: '1.0.0'),
        ]);
    }

    public function testDownloadCssRecursivelyDownloadsUrlCss()
    {
        $expectedRequests = [
            [
                'url' => '/npm/bootstrap-icons@1.1.1/font/bootstrap-icons.min.css',
                'body' => '@import url("../other.css");',
            ],
            [
                'url' => '/npm/bootstrap-icons@1.1.1/other.css',
                'body' => '@font-face{font-display:block;font-family:bootstrap-icons;src:url("fonts/bootstrap-icons.woff2?2820a3852bdb9a5832199cc61cec4e65") format("woff2"),',
            ],
            [
                'url' => '/npm/bootstrap-icons@1.1.1/fonts/bootstrap-icons.woff2',
                'body' => 'woff2 font contents',
            ],
        ];
        $responses = [];
        foreach ($expectedRequests as $expectedRequest) {
            $responses[] = function ($method, $url) use ($expectedRequest) {
                $this->assertSame('GET', $method);
                $this->assertStringEndsWith($expectedRequest['url'], $url);

                return new MockResponse($expectedRequest['body']);
            };
        }

        $httpClient = new MockHttpClient($responses);

        $provider = new JsDelivrEsmResolver($httpClient);
        $actualReturn = $provider->downloadPackages([
            'bootstrap-icons/font/bootstrap-icons.min.css' => self::createRemoteEntry('bootstrap-icons/font/bootstrap-icons.min.css', version: '1.1.1', type: ImportMapType::CSS),
        ]);
        $this->assertSame(\count($responses), $httpClient->getRequestsCount());

        $packageData = $actualReturn['bootstrap-icons/font/bootstrap-icons.min.css'];
        $extraFiles = $packageData['extraFiles'];
        $this->assertCount(2, $extraFiles);

        $this->assertSame($extraFiles, [
            '/other.css' => '@font-face{font-display:block;font-family:bootstrap-icons;src:url("fonts/bootstrap-icons.woff2?2820a3852bdb9a5832199cc61cec4e65") format("woff2"),',
            '/fonts/bootstrap-icons.woff2' => 'woff2 font contents',
        ]);
    }

    #[DataProvider('provideImportRegex')]
    public function testImportRegex(string $subject, array $expectedPackages)
    {
        preg_match_all(JsDelivrEsmResolver::IMPORT_REGEX, $subject, $matches);

        $this->assertCount(\count($expectedPackages), $matches[0]);
        $expectedNames = [];
        $expectedVersions = [];
        foreach ($expectedPackages as $packageData) {
            $expectedNames[] = $packageData[0];
            $expectedVersions[] = $packageData[1];
        }
        $actualNames = [];
        foreach ($matches[2] as $i => $name) {
            $actualNames[] = $name.$matches[4][$i];
        }

        $this->assertSame($expectedNames, $actualNames);
        $this->assertSame($expectedVersions, $matches[3]);
    }

    public static function provideImportRegex(): iterable
    {
        yield 'standard import format' => [
            'import{Color as t}from"/npm/@kurkle/color@0.3.2/+esm";import t from"/npm/jquery@3.7.0/+esm";import e from"/npm/popper.js@1.16.1/+esm";console.log("yo");import i,{Headers as a}from"/npm/@supabase/node-fetch@2.6.14/+esm";',
            [
                ['@kurkle/color', '0.3.2'],
                ['jquery', '3.7.0'],
                ['popper.js', '1.16.1'],
                ['@supabase/node-fetch', '2.6.14'],
            ],
        ];

        yield 'export and import format' => [
            'export*from"/npm/@vue/runtime-dom@3.3.4/+esm";const e=()=>{};export{e as compile};export default null;',
            [
                ['@vue/runtime-dom', '3.3.4'],
            ],
        ];

        yield 'multiple export format & import' => [
            'import{defineComponent as e,nextTick as t,createVNode as n,getCurrentInstance as r,watchPostEffect as s,onMounted as o,onUnmounted as i,h as a,BaseTransition as l,BaseTransitionPropsValidators as c,Fragment as u,Static as p,useTransitionState as f,onUpdated as d,toRaw as m,getTransitionRawChildren as h,setTransitionHooks as v,resolveTransitionHooks as g,createRenderer as _,createHydrationRenderer as b,camelize as y,callWithAsyncErrorHandling as C}from"/npm/@vue/runtime-core@3.3.4/+esm";export*from"/npm/@vue/runtime-core@3.3.4/+esm";import{isArray as S,camelize as E,toNumber as A,hyphenate as w,extend as T,EMPTY_OBJ as x,isObject as P,looseToNumber as k,looseIndexOf as L,isSet as N,looseEqual as $,isFunction as R,isString as M,invokeArrayFns as V,isOn as B,isModelListener as D,capitalize as I,isSpecialBooleanAttr as O,includeBooleanAttr as F}from"/npm/@vue/shared@3.3.4/+esm";const U="undefined"!=typeof document?',
            [
                ['@vue/runtime-core', '3.3.4'],
                ['@vue/runtime-core', '3.3.4'],
                ['@vue/shared', '3.3.4'],
            ],
        ];

        yield 'adjacent import and export statements' => [
            'import e from"/npm/datatables.net@2.1.1/+esm";export{default}from"/npm/datatables.net@2.1.1/+esm";',
            [
                ['datatables.net', '2.1.1'],
                ['datatables.net', '2.1.1'], // for the export syntax
            ],
        ];

        yield 'import statements with paths' => [
            'import e from"/npm/locutus@2.0.16/php/strings/sprintf/+esm";import t from"/npm/locutus@2.0.16/php/strings/vsprintf/+esm"',
            [
                ['locutus/php/strings/sprintf', '2.0.16'],
                ['locutus/php/strings/vsprintf', '2.0.16'],
            ],
        ];

        yield 'import statements without a version' => [
            'import{ReplaceAroundStep as c,canSplit as d,StepMap as p,liftTarget as f}from"/npm/prosemirror-transform/+esm";import{PluginKey as h,EditorState as m,TextSelection as v,Plugin as g,AllSelection as y,Selection as b,NodeSelection as w,SelectionRange as k}from"/npm/prosemirror-state@1.4.3/+esm";',
            [
                ['prosemirror-transform', ''],
                ['prosemirror-state', '1.4.3'],
            ],
        ];

        yield 'import statements without a version and with paths' => [
            'import{ReplaceAroundStep as c,canSplit as d,StepMap as p,liftTarget as f}from"/npm/prosemirror-transform/php/strings/vsprintf/+esm";import{PluginKey as h,EditorState as m,TextSelection as v,Plugin as g,AllSelection as y,Selection as b,NodeSelection as w,SelectionRange as k}from"/npm/prosemirror-state@1.4.3/php/strings/sprintf/+esm";',
            [
                ['prosemirror-transform/php/strings/vsprintf', ''],
                ['prosemirror-state/php/strings/sprintf', '1.4.3'],
            ],
        ];

        yield 'import without importing a value' => [
            'import "/npm/jquery@3.7.1/+esm";',
            [
                ['jquery', '3.7.1'],
            ],
        ];

        yield 'multiple imports and exports with and without values' => [
            'import"/npm/jquery@3.7.1/+esm";import e from"/npm/datatables.net-bs5@1.13.7/+esm";export{default}from"/npm/datatables.net-bs5@1.13.7/+esm";import"/npm/datatables.net-select@1.7.0/+esm";
            /*! Bootstrap 5 styling wrapper for Select
             * © SpryMedia Ltd - datatables.net/license
             */',
            [
                ['jquery', '3.7.1'],
                ['datatables.net-bs5', '1.13.7'],
                ['datatables.net-bs5', '1.13.7'],
                ['datatables.net-select', '1.7.0'],
            ],
        ];

        yield 'import with name containing a dollar sign' => [
            'import jQuery$1 from "/npm/jquery@3.7.0/+esm";',
            [
                ['jquery', '3.7.0'],
            ],
        ];

        yield 'dynamic import with path' => [
            'return(await import("/npm/@datadog/browser-rum@6.3.0/esm/boot/startRecording.js/+esm")).startRecording',
            [
                ['@datadog/browser-rum/esm/boot/startRecording.js', '6.3.0'],
            ],
        ];

        yield 'dynamic imports without await' => [
            'return(e.canvg?Promise.resolve(e.canvg):import("/npm/canvg/+esm")).catch(t);const a=[{id:"flowchart",load:()=>import("/npm/@mermaid-js/diagram-flowchart@13.0.0/+esm").then((t=>t.default))},{id:"abap",import:(()=>import("/npm/@shikijs/langs@4.8.2/abap/+esm"))}];',
            [
                ['canvg', ''],
                ['@mermaid-js/diagram-flowchart', '13.0.0'],
                ['@shikijs/langs/abap', '4.8.2'],
            ],
        ];
    }

    private static function createRemoteEntry(string $importName, string $version, ImportMapType $type = ImportMapType::JS, ?string $packageSpecifier = null, bool $useEsm = true, array $extraFiles = []): ImportMapEntry
    {
        $packageSpecifier ??= $importName;

        return ImportMapEntry::createRemote($importName, $type, 'does not matter', $version, $packageSpecifier, false, $useEsm, $extraFiles);
    }
}
