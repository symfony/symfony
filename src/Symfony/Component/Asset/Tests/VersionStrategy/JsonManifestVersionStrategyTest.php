<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Asset\Tests\VersionStrategy;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Asset\Exception\AssetNotFoundException;
use Symfony\Component\Asset\Exception\RuntimeException;
use Symfony\Component\Asset\VersionStrategy\JsonManifestVersionStrategy;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

class JsonManifestVersionStrategyTest extends TestCase
{
    #[DataProvider('provideValidStrategies')]
    public function testGetVersion(JsonManifestVersionStrategy $strategy)
    {
        $this->assertSame('main.123abc.js', $strategy->getVersion('main.js'));
    }

    #[DataProvider('provideValidStrategies')]
    public function testApplyVersion(JsonManifestVersionStrategy $strategy)
    {
        $this->assertSame('css/styles.555def.css', $strategy->applyVersion('css/styles.css'));
    }

    #[DataProvider('provideValidStrategies')]
    public function testApplyVersionKeepsTheFragment(JsonManifestVersionStrategy $strategy)
    {
        $this->assertSame('css/styles.555def.css#icon', $strategy->applyVersion('css/styles.css#icon'));
        $this->assertSame('css/other.css#icon', $strategy->applyVersion('css/other.css#icon'));
    }

    #[DataProvider('provideValidStrictStrategies')]
    public function testApplyVersionKeepsTheFragmentInStrictMode(JsonManifestVersionStrategy $strategy)
    {
        $this->assertSame('css/styles.555def.css#icon', $strategy->applyVersion('css/styles.css#icon'));
    }

    #[DataProvider('provideValidStrictStrategies')]
    public function testApplyVersionPrefersAManifestKeyContainingAHash(JsonManifestVersionStrategy $strategy)
    {
        $this->assertSame('sprites/a%231.abc.svg', $strategy->applyVersion('sprites/a#1.svg'));
    }

    #[DataProvider('provideValidStrategies')]
    public function testApplyVersionKeepsTheQueryString(JsonManifestVersionStrategy $strategy)
    {
        $this->assertSame('css/styles.555def.css?x=1', $strategy->applyVersion('css/styles.css?x=1'));
        $this->assertSame('css/styles.555def.css?x=1#icon', $strategy->applyVersion('css/styles.css?x=1#icon'));
        $this->assertSame('css/styles.555def.css#icon?x', $strategy->applyVersion('css/styles.css#icon?x'));
        $this->assertSame('app.js?id=123abc&debug=1', $strategy->applyVersion('app.js?debug=1'));
        $this->assertSame('css/other.css?x=1', $strategy->applyVersion('css/other.css?x=1'));
    }

    #[DataProvider('provideValidStrategies')]
    public function testApplyVersionWithFragmentInManifest(JsonManifestVersionStrategy $strategy)
    {
        $this->assertSame('icons.abc.svg?dark=1#home', $strategy->applyVersion('icons.svg?dark=1'));
        $this->assertSame('map.svg?v=3&lang=en#start', $strategy->applyVersion('map.svg?lang=en'));
        $this->assertSame('icons.abc.svg#other', $strategy->applyVersion('icons.svg#other'));
        $this->assertSame('map.svg?v=3&lang=en#other', $strategy->applyVersion('map.svg?lang=en#other'));
        $this->assertSame('sprites/a%231.abc.svg?x=1', $strategy->applyVersion('sprites/a#1.svg?x=1'));
        $this->assertSame('sprites/a%231.abc.svg?x=1#other', $strategy->applyVersion('sprites/a#1.svg?x=1#other'));
    }

    #[DataProvider('provideValidStrictStrategies')]
    public function testApplyVersionKeepsTheQueryStringInStrictMode(JsonManifestVersionStrategy $strategy)
    {
        $this->assertSame('css/styles.555def.css?x=1', $strategy->applyVersion('css/styles.css?x=1'));
    }

    #[DataProvider('provideValidStrictStrategies')]
    public function testApplyVersionPrefersAManifestKeyContainingAQueryString(JsonManifestVersionStrategy $strategy)
    {
        $this->assertSame('img.1.abc.php', $strategy->applyVersion('img.php?id=1'));
        $this->assertSame('img.1.abc.php#icon', $strategy->applyVersion('img.php?id=1#icon'));
    }

    #[DataProvider('provideValidStrategies')]
    public function testApplyVersionWhenKeyDoesNotExistInManifest(JsonManifestVersionStrategy $strategy)
    {
        $this->assertSame('css/other.css', $strategy->applyVersion('css/other.css'));
    }

    #[DataProvider('provideStrictStrategies')]
    public function testStrictExceptionWhenKeyDoesNotExistInManifest(JsonManifestVersionStrategy $strategy, $path, $message)
    {
        $this->expectException(AssetNotFoundException::class);
        $this->expectExceptionMessageMatches($message);

        $strategy->getVersion($path);
    }

    #[DataProvider('provideMissingStrictStrategies')]
    public function testMissingManifestFileThrowsException(JsonManifestVersionStrategy $strategy)
    {
        $this->expectException(RuntimeException::class);
        $strategy->getVersion('main.js');
    }

    #[DataProvider('provideMissingStrategies')]
    public function testMissingManifestFileReturnsOriginalPathInNonStrictMode(JsonManifestVersionStrategy $strategy)
    {
        $this->assertSame('main.js', $strategy->applyVersion('main.js'));
    }

    #[DataProvider('provideInvalidStrategies')]
    public function testManifestFileWithBadJSONThrowsException(JsonManifestVersionStrategy $strategy)
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Error parsing JSON');
        $strategy->getVersion('main.js');
    }

    public function testRemoteManifestFileWithoutHttpClient()
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage(\sprintf('The "%s" class needs an HTTP client to use a remote manifest. Try running "composer require symfony/http-client".', JsonManifestVersionStrategy::class));

        new JsonManifestVersionStrategy('https://cdn.example.com/manifest.json');
    }

    public static function provideValidStrategies(): \Generator
    {
        yield from static::provideStrategies('manifest-valid.json');
    }

    public static function provideValidStrictStrategies(): \Generator
    {
        yield from static::provideStrategies('manifest-valid.json', true);
    }

    public static function provideInvalidStrategies(): \Generator
    {
        yield from static::provideStrategies('manifest-invalid.json');
    }

    public static function provideMissingStrategies(): \Generator
    {
        yield from static::provideStrategies('non-existent-file.json');
    }

    public static function provideMissingStrictStrategies(): \Generator
    {
        yield from static::provideStrategies('non-existent-file.json', true);
    }

    public static function provideStrategies(string $manifestPath, bool $strictMode = false): \Generator
    {
        $httpClient = new MockHttpClient(static function ($method, $url, $options) {
            $filename = __DIR__.'/../Fixtures/'.basename($url);

            if (file_exists($filename)) {
                return new MockResponse(file_get_contents($filename), ['http_headers' => ['content-type' => 'application/json']]);
            }

            return new MockResponse('{}', ['http_code' => 404]);
        });

        yield [new JsonManifestVersionStrategy('https://cdn.example.com/'.$manifestPath, $httpClient, $strictMode)];

        yield [new JsonManifestVersionStrategy(__DIR__.'/../Fixtures/'.$manifestPath, null, $strictMode)];
    }

    public static function provideStrictStrategies(): \Generator
    {
        $strategy = new JsonManifestVersionStrategy(__DIR__.'/../Fixtures/manifest-valid.json', null, true);

        yield [
            $strategy,
            'css/styles.555def.css',
            '~Asset "css/styles.555def.css" not found in manifest "(.*)/manifest-valid.json"\. Did you mean one of these\? "css/styles.css", "css/style.css".~',
        ];

        yield [
            $strategy,
            'img/avatar.png',
            '~Asset "img/avatar.png" not found in manifest "(.*)/manifest-valid.json"\.~',
        ];
    }
}
