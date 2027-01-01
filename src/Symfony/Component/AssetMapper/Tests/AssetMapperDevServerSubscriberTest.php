<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\AssetMapper\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\AssetMapper\AssetMapperDevServerSubscriber;
use Symfony\Component\AssetMapper\AssetMapperInterface;
use Symfony\Component\AssetMapper\MappedAsset;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

class AssetMapperDevServerSubscriberTest extends TestCase
{
    public function testAllTheAssetsAreNotLoadedForEachRequest()
    {
        $assets = [
            'a.js' => new MappedAsset('a.js', publicPath: '/assets/a-0000001.js', content: 'a', digest: '1'),
            'b.js' => new MappedAsset('b.js', publicPath: '/assets/b-0000002.js', content: 'b', digest: '2'),
        ];

        $assetMapper = $this->createMock(AssetMapperInterface::class);
        $assetMapper->expects($this->once())->method('allAssets')->willReturn($assets);
        $assetMapper->method('getAsset')->willReturnCallback(static fn (string $logicalPath) => $assets[$logicalPath]);

        $subscriber = new AssetMapperDevServerSubscriber($assetMapper, cacheMapCache: new ArrayAdapter());
        $contents = [];

        foreach (['/assets/b-0000002.js', '/assets/a-0000001.js', '/assets/b-0000002.js'] as $path) {
            $event = new RequestEvent($this->createStub(HttpKernelInterface::class), Request::create($path), HttpKernelInterface::MAIN_REQUEST);
            $subscriber->onKernelRequest($event);
            $contents[] = $event->getResponse()->getContent();
        }

        $this->assertSame(['b', 'a', 'b'], $contents);
    }
}
