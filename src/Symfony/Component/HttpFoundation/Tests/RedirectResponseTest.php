<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HttpFoundation\Tests;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\RedirectResponse;

class RedirectResponseTest extends TestCase
{
    public function testGenerateMetaRedirect()
    {
        $response = new RedirectResponse('foo.bar');

        $this->assertMatchesRegularExpression('#<meta http-equiv="refresh" content="\d+;url=\'foo\.bar\'" />#', preg_replace('/\s+/', ' ', $response->getContent()));
    }

    public function testRedirectResponseConstructorEmptyUrl()
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Cannot redirect to an empty URL.');
        new RedirectResponse('');
    }

    public function testRedirectResponseConstructorWrongStatusCode()
    {
        $this->expectException(\InvalidArgumentException::class);
        new RedirectResponse('foo.bar', 404);
    }

    public function testGenerateLocationHeader()
    {
        $response = new RedirectResponse('foo.bar');

        $this->assertTrue($response->headers->has('Location'));
        $this->assertEquals('foo.bar', $response->headers->get('Location'));
    }

    public function testGenerateContentTypeHeader()
    {
        $response = new RedirectResponse('foo.bar');

        $this->assertSame('text/html; charset=utf-8', $response->headers->get('Content-Type'));
    }

    public function testGetTargetUrl()
    {
        $response = new RedirectResponse('foo.bar');

        $this->assertEquals('foo.bar', $response->getTargetUrl());
    }

    public function testSetTargetUrl()
    {
        $response = new RedirectResponse('foo.bar');
        $response->setTargetUrl('baz.beep');

        $this->assertEquals('baz.beep', $response->getTargetUrl());
    }

    #[TestWith([301])]
    #[TestWith([308])]
    public function testPermanentRedirectCacheControl(int $status)
    {
        $response = new RedirectResponse('foo.bar', $status);
        $this->assertFalse($response->headers->has('Cache-Control'));

        foreach (['Cache-Control', 'cache-control'] as $header) {
            $response = new RedirectResponse('foo.bar', $status, [$header => 'max-age=86400']);
            $this->assertFalse($response->headers->hasCacheControlDirective('no-cache'));
            $this->assertSame('86400', $response->headers->getCacheControlDirective('max-age'));
        }
    }

    #[TestWith([302])]
    #[TestWith([303])]
    #[TestWith([307])]
    public function testTemporaryRedirectSetsNoCache(int $status)
    {
        $response = new RedirectResponse('foo.bar', $status);
        $this->assertTrue($response->headers->hasCacheControlDirective('no-cache'));
    }
}
