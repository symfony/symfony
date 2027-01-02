<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\BrowserKit\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\BrowserKit\Cookie;
use Symfony\Component\BrowserKit\CookieJar;
use Symfony\Component\BrowserKit\Response;

class CookieJarTest extends TestCase
{
    public function testCookieStringKeepsTheHostOfHostOnlyCookies()
    {
        $cookie = Cookie::fromString('sid=value; Path=/', 'https://example.com/');
        $cookieJar = new CookieJar();
        $cookieJar->set(Cookie::fromString((string) $cookie));

        $this->assertSame(['sid' => 'value'], $cookieJar->allValues('https://example.com/'));
        $this->assertSame([], $cookieJar->allValues('https://example.org/'));
    }

    public function testCookiesMatchEquivalentIpv6Hosts()
    {
        foreach ([
            ['[0:0:0:0:0:0:0:1]', '[::1]'],
            ['[2001:0DB8:0:0:0:0:0:1]', '[2001:db8::1]'],
            ['[0:0:0:0:0:ffff:c000:280]', '[::ffff:192.0.2.128]'],
        ] as [$firstHost, $secondHost]) {
            $cookieJar = new CookieJar();
            $cookieJar->updateFromSetCookie(['sid=old'], 'https://'.$firstHost.'/');

            $this->assertSame(['sid' => 'old'], $cookieJar->allValues('https://'.$secondHost.'/'));
            $this->assertSame('old', $cookieJar->get('sid', '/', $secondHost)->getValue());

            $cookieJar->updateFromSetCookie(['sid=new'], 'https://'.$secondHost.'/');

            $this->assertCount(1, $cookieJar->all());
            $this->assertSame(['sid' => 'new'], $cookieJar->allValues('https://'.$firstHost.'/'));

            $cookieJar->expire('sid', '/', $firstHost);

            $this->assertSame([], $cookieJar->all());
        }
    }

    public function testCookiesWithLeadingDotIpv6Domains()
    {
        foreach (['.', '..'] as $prefix) {
            $cookieJar = new CookieJar();
            $cookieJar->set($cookie = new Cookie('sid', 'old', null, '/', $prefix.'[0:0:0:0:0:0:0:1]'));

            $this->assertSame($cookie, $cookieJar->get('sid', '/', '[0:0:0:0:0:0:0:1]'));
            $this->assertSame(['sid' => 'old'], $cookieJar->allValues('https://[0:0:0:0:0:0:0:1]/'));
            $this->assertSame(['sid' => 'old'], $cookieJar->allValues('https://[::1]/'));
            $this->assertSame($prefix.'[0:0:0:0:0:0:0:1]', $cookie->getDomain());

            $cookieJar->set(new Cookie('sid', 'new', null, '/', $prefix.'[::1]'));

            $this->assertCount(1, $cookieJar->all());
            $this->assertSame('new', $cookieJar->get('sid', '/', '[::1]')->getValue());

            $cookieJar->expire('sid', '/', $prefix.'[0:0:0:0:0:0:0:1]');

            $this->assertSame([], $cookieJar->all());
        }
    }

    public function testCookieIpv6DomainPrefixesStaySeparate()
    {
        $cookieJar = new CookieJar();
        foreach (['', '.', '..'] as $prefix) {
            $cookieJar->set(new Cookie('sid', 'value', null, '/', $prefix.'[0:0:0:0:0:0:0:1]'));
        }

        $this->assertCount(3, $cookieJar->all());

        $cookieJar->expire('sid', '/', '[::1]');
        $this->assertCount(2, $cookieJar->all());

        $cookieJar->expire('sid', '/', '.[::1]');
        $this->assertCount(1, $cookieJar->all());
        $this->assertSame('..[0:0:0:0:0:0:0:1]', $cookieJar->all()[0]->getDomain());
    }

    public function testManuallySetCookiesMatchEquivalentIpv6Domains()
    {
        $cookieJar = new CookieJar();
        $cookieJar->set($cookie = new Cookie('sid', 'old', null, '/', '0:0:0:0:0:0:0:1'));

        $this->assertSame($cookie, $cookieJar->get('sid', '/', '::1'));
        $this->assertSame('0:0:0:0:0:0:0:1', $cookie->getDomain());

        $cookieJar->set(new Cookie('sid', 'new', null, '/', '::1'));

        $this->assertCount(1, $cookieJar->all());
        $this->assertSame('new', $cookieJar->get('sid', '/', '0:0:0:0:0:0:0:1')->getValue());

        $cookieJar->expire('sid', '/', '0:0:0:0:0:0:0:1');

        $this->assertSame([], $cookieJar->all());
    }

    public function testCookieIpv6DomainsStaySeparate()
    {
        $cookieJar = new CookieJar();
        $cookieJar->set(new Cookie('sid', 'bare', null, '/', '::1'));
        $cookieJar->set(new Cookie('sid', 'bracketed', null, '/', '[::1]'));
        $cookieJar->set(new Cookie('sid', 'other', null, '/', '[::2]'));
        $cookieJar->set(new Cookie('sid', 'invalid', null, '/', '[invalid:address]'));

        $this->assertCount(4, $cookieJar->all());
        $this->assertSame('bare', $cookieJar->get('sid', '/', '::1')->getValue());
        $this->assertSame(['sid' => 'bracketed'], $cookieJar->allValues('https://[::1]/'));
        $this->assertSame(['sid' => 'other'], $cookieJar->allValues('https://[::2]/'));
        $this->assertSame('invalid', $cookieJar->get('sid', '/', '[invalid:address]')->getValue());
    }

    public function testCookiesWithEquivalentIpv6DomainAttributes()
    {
        foreach ([['[0:0:0:0:0:0:0:1]', '[::1]'], ['[::1]', '[0:0:0:0:0:0:0:1]']] as [$origin, $domain]) {
            $cookieJar = new CookieJar();
            $cookieJar->updateFromSetCookie(['sid=value; Domain='.$domain], 'https://'.$origin.'/');

            $this->assertSame(['sid' => 'value'], $cookieJar->allValues('https://'.$origin.'/'));
        }
    }

    public function testSetGet()
    {
        $cookieJar = new CookieJar();
        $cookieJar->set($cookie = new Cookie('foo', 'bar'));

        $this->assertEquals($cookie, $cookieJar->get('foo'), '->set() sets a cookie');

        $this->assertNull($cookieJar->get('foobar'), '->get() returns null if the cookie does not exist');

        $cookieJar->set($cookie = new Cookie('foo', 'bar', time() - 86400));
        $this->assertNull($cookieJar->get('foo'), '->get() returns null if the cookie is expired');
    }

    public function testExpire()
    {
        $cookieJar = new CookieJar();
        $cookieJar->set($cookie = new Cookie('foo', 'bar'));
        $cookieJar->expire('foo');
        $this->assertNull($cookieJar->get('foo'), '->get() returns null if the cookie is expired');
    }

    public function testAll()
    {
        $cookieJar = new CookieJar();
        $cookieJar->set($cookie1 = new Cookie('foo', 'bar'));
        $cookieJar->set($cookie2 = new Cookie('bar', 'foo'));

        $this->assertEquals([$cookie1, $cookie2], $cookieJar->all(), '->all() returns all cookies in the jar');
    }

    public function testClear()
    {
        $cookieJar = new CookieJar();
        $cookieJar->set($cookie1 = new Cookie('foo', 'bar'));
        $cookieJar->set($cookie2 = new Cookie('bar', 'foo'));

        $cookieJar->clear();

        $this->assertEquals([], $cookieJar->all(), '->clear() expires all cookies');
    }

    public function testUpdateFromResponse()
    {
        $response = new Response('', 200, ['Set-Cookie' => 'foo=foo']);

        $cookieJar = new CookieJar();
        $cookieJar->updateFromResponse($response);

        $this->assertEquals('foo', $cookieJar->get('foo')->getValue(), '->updateFromResponse() updates cookies from a Response objects');
    }

    public function testUpdateFromSetCookie()
    {
        $setCookies = ['foo=foo'];

        $cookieJar = new CookieJar();
        $cookieJar->set(new Cookie('bar', 'bar'));
        $cookieJar->updateFromSetCookie($setCookies);

        $this->assertInstanceOf(Cookie::class, $cookieJar->get('foo'));
        $this->assertInstanceOf(Cookie::class, $cookieJar->get('bar'));
        $this->assertEquals('foo', $cookieJar->get('foo')->getValue(), '->updateFromSetCookie() updates cookies from a Set-Cookie header');
        $this->assertEquals('bar', $cookieJar->get('bar')->getValue(), '->updateFromSetCookie() keeps existing cookies');
    }

    public function testUpdateFromSetCookieWithMaxAge()
    {
        $cookieJar = new CookieJar();
        $cookieJar->updateFromSetCookie(['foo=bar', 'baz=qux'], 'http://example.com/');
        $cookieJar->updateFromSetCookie(['foo=bar; Max-Age=0', 'baz=qux; Max-Age=60'], 'http://example.com/');

        $this->assertSame(['baz' => 'qux'], $cookieJar->allValues('http://example.com/'));
        $this->assertNull($cookieJar->get('foo'));
    }

    public function testUpdateFromSetCookieDeletesCookiesAtTheUnixEpoch()
    {
        $cookieJar = new CookieJar();
        $cookieJar->updateFromSetCookie(['foo=bar'], 'https://example.com/');
        $cookieJar->updateFromSetCookie(['foo=bar; Expires=Thu, 01 Jan 1970 00:00:00 GMT'], 'https://example.com/');

        $this->assertNull($cookieJar->get('foo'));
        $this->assertSame([], $cookieJar->allValues('https://example.com/'));
    }

    #[DataProvider('provideRejectedCookies')]
    public function testUpdateFromSetCookieRejectsInvalidSecurityAttributes(string $header, string $uri)
    {
        $cookieJar = new CookieJar();
        $cookieJar->updateFromSetCookie([$header], $uri);

        $this->assertSame([], $cookieJar->all());
    }

    public static function provideRejectedCookies(): iterable
    {
        yield ['sid=value; Secure', 'http://example.com/'];
        yield ['sid=value; SameSite=None', 'https://example.com/'];
        yield ['sid=value; SameSite=nOnE', 'https://example.com/'];
        yield ['sid=value; SameSite=unknown; SameSite=None', 'https://example.com/'];
        yield ['__Secure-sid=value', 'https://example.com/'];
        yield ['__sEcUrE-sid=value', 'https://example.com/'];
        yield ['__Host-sid=value; Secure', 'https://example.com/'];
        yield ['__Host-sid=value; Secure; Path=/login', 'https://example.com/'];
        yield ['__Host-sid=value; Secure; Path=//', 'https://example.com/'];
        yield ['__Host-sid=value; Secure; Domain=example.com; Path=/', 'https://example.com/'];
        yield ['__hOsT-sid=value; Path=/', 'https://example.com/'];
        yield ['__Http-sid=value; Secure', 'https://example.com/'];
        yield ['__hTtP-sid=value; HttpOnly', 'https://example.com/'];
        yield ['__Host-Http-sid=value; Secure; Path=/', 'https://example.com/'];
        yield ['__Host-Http-sid=value; Secure; HttpOnly', 'https://example.com/'];
        yield ['__Host-Http-sid=value; Secure; HttpOnly; Domain=example.com; Path=/', 'https://example.com/'];
        yield ['=__Secure-sid=value', 'https://example.com/'];
        yield ['=__hOsT-sid=value; Secure; Path=/', 'https://example.com/'];
        yield ['=__Http-sid=value; Secure; HttpOnly', 'https://example.com/'];
        yield ['=__Host-Http-sid=value; Secure; HttpOnly; Path=/', 'https://example.com/'];
    }

    public function testUpdateFromSetCookieAcceptsValidSecurityAttributes()
    {
        $cookieJar = new CookieJar();
        $cookieJar->updateFromSetCookie([
            'sid=value; Secure; SameSite=None',
            'default=value; SameSite=None; SameSite=unknown',
            '__Secure-sid=value; Secure',
            '__Host-sid=value; Secure; Path=/',
            '__Http-sid=value; Secure; HttpOnly',
            '__Host-Http-sid=value; Secure; HttpOnly; Path=/',
        ], 'https://example.com/');

        $this->assertCount(6, $cookieJar->all());
    }

    #[DataProvider('provideSecureCookieOverwrites')]
    public function testUpdateFromSetCookieProtectsSecureCookies(string $header, string $uri, bool $accepted)
    {
        $cookieJar = new CookieJar();
        $cookieJar->updateFromSetCookie(['sid=secure; Secure; Domain=example.com; Path=/login'], 'https://example.com/login');
        $cookieJar->updateFromSetCookie([$header], $uri);

        $this->assertSame($accepted ? 'replacement' : 'secure', $cookieJar->get('sid', '/login', 'example.com')->getValue());
    }

    public static function provideSecureCookieOverwrites(): iterable
    {
        yield ['sid=replacement; Domain=example.com; Path=/login', 'http://example.com/login', false];
        yield ['sid=replacement; Domain=example.com; Path=/login; Max-Age=0', 'http://example.com/login', false];
        yield ['sid=replacement; Domain=example.com; Path=/login', 'https://example.com/login', true];
    }

    public function testUpdateFromSetCookieProtectsSecureCookiesAcrossDomainsAndPaths()
    {
        $cookieJar = new CookieJar();
        $cookieJar->updateFromSetCookie(['sid=secure; Secure; Domain=example.com; Path=/login'], 'https://www.example.com/');
        $cookieJar->updateFromSetCookie(['sid=replacement; Path=/login/en'], 'http://www.example.com/');

        $this->assertCount(1, $cookieJar->all());

        $cookieJar->updateFromSetCookie(['sid=root; Path=/'], 'http://www.example.com/');
        $cookieJar->updateFromSetCookie(['sid=other; Path=/other'], 'http://www.example.com/');

        $this->assertCount(3, $cookieJar->all());
    }

    public function testUpdateFromSetCookieProtectsSecureHostOnlyCookiesFromParentDomainCookies()
    {
        $cookieJar = new CookieJar();
        $cookieJar->updateFromSetCookie(['sid=secure; Secure'], 'https://www.example.com/');
        $cookieJar->updateFromSetCookie(['sid=replacement; Domain=example.com'], 'http://www.example.com/');

        $this->assertCount(1, $cookieJar->all());
        $this->assertSame([], $cookieJar->allValues('http://www.example.com/'));
    }

    public function testUpdateFromSetCookieCanReplaceExpiredSecureCookies()
    {
        $cookieJar = new CookieJar();
        $cookieJar->updateFromSetCookie(['sid=secure; Secure; Max-Age=0'], 'https://example.com/');
        $cookieJar->updateFromSetCookie(['sid=replacement'], 'http://example.com/');

        $this->assertSame('replacement', $cookieJar->get('sid')->getValue());
    }

    #[DataProvider('provideTrustworthyUris')]
    public function testSecureCookiesAreReceivedAndSentOnTrustworthyUris(string $uri)
    {
        $cookieJar = new CookieJar();
        $cookieJar->set(new Cookie('manual', 'value', null, '/', '', true));
        $cookieJar->updateFromSetCookie(['sid=value; Secure', '__Host-sid=value; Secure; Path=/'], $uri);

        $this->assertSame(['manual' => 'value', 'sid' => 'value', '__Host-sid' => 'value'], $cookieJar->allValues($uri));

        $cookieJar->updateFromSetCookie(['sid=replacement'], $uri);

        $this->assertSame('replacement', $cookieJar->allValues($uri)['sid']);
    }

    public static function provideTrustworthyUris(): iterable
    {
        yield ['HTTPS://example.com/'];
        yield ['http://localhost/'];
        yield ['http://localhost:8000/'];
        yield ['http://LocalHost./'];
        yield ['http://app.localhost/'];
        yield ['http://127.0.0.1/'];
        yield ['http://127.1.2.3/'];
        yield ['http://[::1]/'];
        yield ['http://[0:0:0:0:0:0:0:1]/'];
    }

    #[DataProvider('provideUntrustworthyUris')]
    public function testSecureCookiesAreNeitherReceivedNorSentOnUntrustworthyUris(string $uri)
    {
        $cookieJar = new CookieJar();
        $cookieJar->set(new Cookie('manual', 'value', null, '/', '', true));
        $cookieJar->updateFromSetCookie(['sid=value; Secure', '__Host-sid=value; Secure; Path=/'], $uri);

        $this->assertCount(1, $cookieJar->all());
        $this->assertSame([], $cookieJar->allValues($uri));
    }

    public static function provideUntrustworthyUris(): iterable
    {
        yield ['http://localhost.example.com/'];
        yield ['http://notlocalhost/'];
        yield ['http://127.0.0.1.example.com/'];
        yield ['http://128.0.0.1/'];
        yield ['http://[::2]/'];
        yield ['http://[::ffff:127.0.0.1]/'];
    }

    public function testUpdateFromSetCookieIgnoresAnEmptyDomainAttribute()
    {
        $cookieJar = new CookieJar();
        $cookieJar->updateFromSetCookie(['foo=bar; Domain='], 'http://example.com/');

        $this->assertSame(['foo' => 'bar'], $cookieJar->allValues('http://example.com/'));
        $this->assertSame([], $cookieJar->allValues('http://other.example/'));
        $this->assertSame('example.com', $cookieJar->get('foo')->getDomain());
    }

    public function testDomainAttributeIsCaseInsensitive()
    {
        $cookieJar = new CookieJar();
        $cookieJar->updateFromSetCookie(['foo=bar; Domain=Example.COM'], 'http://example.com/');

        $this->assertSame(['foo' => 'bar'], $cookieJar->allValues('http://example.com/'));
        $this->assertSame(['foo' => 'bar'], $cookieJar->allValues('http://WWW.Example.com/'));
        $this->assertSame('bar', $cookieJar->get('foo', '/', 'EXAMPLE.com')?->getValue());

        $cookieJar->expire('foo', '/', 'example.COM');
        $this->assertSame([], $cookieJar->all());
    }

    public function testDomainFromTheUriIsCaseInsensitive()
    {
        $cookieJar = new CookieJar();
        $cookieJar->updateFromSetCookie(['foo=bar'], 'http://EXAMPLE.com/');

        $this->assertSame(['foo' => 'bar'], $cookieJar->allValues('http://example.com/'));
        $this->assertSame(['foo' => 'bar'], $cookieJar->allValues('http://Example.Com/'));
        $this->assertSame('bar', $cookieJar->get('foo', '/', 'example.com')?->getValue());
    }

    public function testCookiesWithDifferentlyCasedDomainsOverwriteEachOther()
    {
        $cookieJar = new CookieJar();
        $cookieJar->set(new Cookie('foo', 'first', null, '/', 'Example.com'));
        $cookieJar->set(new Cookie('foo', 'second', null, '/', 'example.COM'));

        $this->assertCount(1, $cookieJar->all());
        $this->assertSame(['foo' => 'second'], $cookieJar->allValues('http://example.com/'));
    }

    public function testUpdateFromEmptySetCookie()
    {
        $cookieJar = new CookieJar();
        $cookieJar->updateFromSetCookie(['']);
        $this->assertEquals([], $cookieJar->all());
    }

    public function testUpdateFromSetCookieWithMultipleCookies()
    {
        $timestamp = time() + 3600;
        $date = gmdate('D, d M Y H:i:s \G\M\T', $timestamp);
        $setCookies = [\sprintf('foo=foo; expires=%s; domain=.symfony.com; path=/, bar=bar; domain=.blog.symfony.com, PHPSESSID=id; expires=%1$s', $date)];

        $cookieJar = new CookieJar();
        $cookieJar->updateFromSetCookie($setCookies);

        $fooCookie = $cookieJar->get('foo', '/', '.symfony.com');
        $barCookie = $cookieJar->get('bar', '/', '.blog.symfony.com');
        $phpCookie = $cookieJar->get('PHPSESSID');

        $this->assertInstanceOf(Cookie::class, $fooCookie);
        $this->assertInstanceOf(Cookie::class, $barCookie);
        $this->assertInstanceOf(Cookie::class, $phpCookie);
        $this->assertEquals('foo', $fooCookie->getValue());
        $this->assertEquals('bar', $barCookie->getValue());
        $this->assertEquals('id', $phpCookie->getValue());
        $this->assertEquals($timestamp, $fooCookie->getExpiresTime());
        $this->assertNull($barCookie->getExpiresTime());
        $this->assertEquals($timestamp, $phpCookie->getExpiresTime());
    }

    #[DataProvider('provideAllValuesValues')]
    public function testAllValues($uri, $values)
    {
        $cookieJar = new CookieJar();
        $cookieJar->set($cookie1 = new Cookie('foo_nothing', 'foo'));
        $cookieJar->set($cookie2 = new Cookie('foo_expired', 'foo', time() - 86400));
        $cookieJar->set($cookie3 = new Cookie('foo_path', 'foo', null, '/foo'));
        $cookieJar->set($cookie4 = new Cookie('foo_domain', 'foo', null, '/', '.example.com'));
        $cookieJar->set($cookie4 = new Cookie('foo_strict_domain', 'foo', null, '/', '.www4.example.com'));
        $cookieJar->set($cookie5 = new Cookie('foo_secure', 'foo', null, '/', '', true));

        $this->assertEquals($values, array_keys($cookieJar->allValues($uri)), '->allValues() returns the cookie for a given URI');
    }

    public static function provideAllValuesValues()
    {
        return [
            ['http://www.example.com', ['foo_nothing', 'foo_domain']],
            ['http://www.example.com/', ['foo_nothing', 'foo_domain']],
            ['http://foo.example.com/', ['foo_nothing', 'foo_domain']],
            ['http://foo.example1.com/', ['foo_nothing']],
            ['https://foo.example.com/', ['foo_nothing', 'foo_secure', 'foo_domain']],
            ['http://www.example.com/foo/bar', ['foo_nothing', 'foo_path', 'foo_domain']],
            ['http://www4.example.com/', ['foo_nothing', 'foo_domain', 'foo_strict_domain']],
        ];
    }

    public function testSecureCookiesWithAnUppercaseScheme()
    {
        $cookieJar = new CookieJar();
        $cookieJar->updateFromSetCookie(['foo=bar; Secure'], 'HTTPS://example.com/');

        $this->assertSame(['foo' => 'bar'], $cookieJar->allValues('https://example.com/'));
        $this->assertSame(['foo' => 'bar'], $cookieJar->allValues('HTTPS://example.com/'));
        $this->assertSame([], $cookieJar->allValues('http://example.com/'));
    }

    public function testEncodedValues()
    {
        $cookieJar = new CookieJar();
        $cookieJar->set($cookie = new Cookie('foo', 'bar%3Dbaz', null, '/', '', false, true, true));

        $this->assertEquals(['foo' => 'bar=baz'], $cookieJar->allValues('/'));
        $this->assertEquals(['foo' => 'bar%3Dbaz'], $cookieJar->allRawValues('/'));
    }

    public function testCookieExpireWithSameNameButDifferentPaths()
    {
        $cookieJar = new CookieJar();
        $cookieJar->set($cookie1 = new Cookie('foo', 'bar1', null, '/foo'));
        $cookieJar->set($cookie2 = new Cookie('foo', 'bar2', null, '/bar'));
        $cookieJar->expire('foo', '/foo');

        $this->assertNull($cookieJar->get('foo'), '->get() returns null if the cookie is expired');
        $this->assertEquals([], array_keys($cookieJar->allValues('http://example.com/')));
        $this->assertEquals([], $cookieJar->allValues('http://example.com/foo'));
        $this->assertEquals(['foo' => 'bar2'], $cookieJar->allValues('http://example.com/bar'));
    }

    public function testCookieExpireWithNullPaths()
    {
        $cookieJar = new CookieJar();
        $cookieJar->set($cookie1 = new Cookie('foo', 'bar1', null, '/'));
        $cookieJar->expire('foo', null);

        $this->assertNull($cookieJar->get('foo'), '->get() returns null if the cookie is expired');
        $this->assertEquals([], array_keys($cookieJar->allValues('http://example.com/')));
    }

    public function testCookieExpireWithDomain()
    {
        $cookieJar = new CookieJar();
        $cookieJar->set($cookie1 = new Cookie('foo', 'bar1', null, '/foo', 'http://example2.com/'));
        $cookieJar->expire('foo', '/foo', 'http://example2.com/');

        $this->assertNull($cookieJar->get('foo'), '->get() returns null if the cookie is expired');
        $this->assertEquals([], array_keys($cookieJar->allValues('http://example2.com/')));
    }

    public function testCookieWithSameNameButDifferentPaths()
    {
        $cookieJar = new CookieJar();
        $cookieJar->set($cookie1 = new Cookie('foo', 'bar1', null, '/foo'));
        $cookieJar->set($cookie2 = new Cookie('foo', 'bar2', null, '/bar'));

        $this->assertEquals([], array_keys($cookieJar->allValues('http://example.com/')));
        $this->assertEquals(['foo' => 'bar1'], $cookieJar->allValues('http://example.com/foo'));
        $this->assertEquals(['foo' => 'bar2'], $cookieJar->allValues('http://example.com/bar'));
    }

    public function testCookieWithSameNameButDifferentDomains()
    {
        $cookieJar = new CookieJar();
        $cookieJar->set($cookie1 = new Cookie('foo', 'bar1', null, '/', 'foo.example.com'));
        $cookieJar->set($cookie2 = new Cookie('foo', 'bar2', null, '/', 'bar.example.com'));

        $this->assertEquals([], array_keys($cookieJar->allValues('http://example.com/')));
        $this->assertEquals(['foo' => 'bar1'], $cookieJar->allValues('http://foo.example.com/'));
        $this->assertEquals(['foo' => 'bar2'], $cookieJar->allValues('http://bar.example.com/'));
    }

    public function testCookieGetPrefersTheMostSpecificDomain()
    {
        $cookieJar = new CookieJar();
        $cookieJar->set($parent = new Cookie('foo', 'bar1', null, '/', 'example.com'));
        $cookieJar->set($child = new Cookie('foo', 'bar2', null, '/', 'admin.example.com'));

        $this->assertEquals($child, $cookieJar->get('foo', '/', 'admin.example.com'));
        $this->assertEquals($parent, $cookieJar->get('foo', '/', 'www.example.com'));

        $cookieJar = new CookieJar();
        $cookieJar->set($child = new Cookie('foo', 'bar2', null, '/', 'admin.example.com'));
        $cookieJar->set($parent = new Cookie('foo', 'bar1', null, '/', 'example.com'));

        $this->assertEquals($child, $cookieJar->get('foo', '/', 'admin.example.com'));
        $this->assertEquals($parent, $cookieJar->get('foo', '/', 'www.example.com'));
    }

    public function testCookieGetPrefersTheLongestPath()
    {
        $cookieJar = new CookieJar();
        $cookieJar->set($root = new Cookie('foo', 'bar1', null, '/'));
        $cookieJar->set($admin = new Cookie('foo', 'bar2', null, '/admin'));

        $this->assertEquals($admin, $cookieJar->get('foo', '/admin'));
        $this->assertEquals($root, $cookieJar->get('foo', '/'));
    }

    public function testAllValuesPrefersTheMostSpecificCookie()
    {
        $cookieJar = new CookieJar();
        $cookieJar->set(new Cookie('foo', 'bar2', null, '/', 'admin.example.com'));
        $cookieJar->set(new Cookie('foo', 'bar1', null, '/', 'example.com'));

        $this->assertEquals(['foo' => 'bar2'], $cookieJar->allValues('http://admin.example.com/'));
        $this->assertEquals(['foo' => 'bar1'], $cookieJar->allValues('http://www.example.com/'));

        $cookieJar = new CookieJar();
        $cookieJar->set(new Cookie('foo', 'bar2', null, '/admin'));
        $cookieJar->set(new Cookie('foo', 'bar1', null, '/'));

        $this->assertEquals(['foo' => 'bar2'], $cookieJar->allValues('http://example.com/admin'));
        $this->assertEquals(['foo' => 'bar1'], $cookieJar->allValues('http://example.com/'));
    }

    public function testCookieGetWithSubdomain()
    {
        $cookieJar = new CookieJar();
        $cookieJar->set($cookie1 = new Cookie('foo', 'bar', null, '/', '.example.com'));
        $cookieJar->set($cookie2 = new Cookie('foo1', 'bar', null, '/', 'test.example.com'));

        $this->assertEquals($cookie1, $cookieJar->get('foo', '/', 'foo.example.com'));
        $this->assertEquals($cookie1, $cookieJar->get('foo', '/', 'example.com'));
        $this->assertEquals($cookie2, $cookieJar->get('foo1', '/', 'test.example.com'));
    }

    public function testCookieGetWithWrongSubdomain()
    {
        $cookieJar = new CookieJar();
        $cookieJar->set($cookie1 = new Cookie('foo1', 'bar', null, '/', 'test.example.com'));

        $this->assertNull($cookieJar->get('foo1', '/', 'foo.example.com'));
    }

    public function testCookieGetWithSubdirectory()
    {
        $cookieJar = new CookieJar();
        $cookieJar->set($cookie1 = new Cookie('foo', 'bar', null, '/test', '.example.com'));
        $cookieJar->set($cookie2 = new Cookie('foo1', 'bar1', null, '/', '.example.com'));

        $this->assertNull($cookieJar->get('foo', '/', '.example.com'));
        $this->assertNull($cookieJar->get('foo', '/bar', '.example.com'));
        $this->assertEquals($cookie1, $cookieJar->get('foo', '/test', 'example.com'));
        $this->assertEquals($cookie2, $cookieJar->get('foo1', '/', 'example.com'));
        $this->assertEquals($cookie2, $cookieJar->get('foo1', '/bar', 'example.com'));

        $this->assertEquals($cookie2, $cookieJar->get('foo1', '/bar'));
    }

    public function testCookieWithWildcardDomain()
    {
        $cookieJar = new CookieJar();
        $cookieJar->set(new Cookie('foo', 'bar', null, '/', '.example.com'));

        $this->assertEquals(['foo' => 'bar'], $cookieJar->allValues('http://www.example.com'));
        $this->assertSame([], $cookieJar->allValues('http://wwwexample.com'));
    }

    public function testCookiePathMatchesAtSegmentBoundaries()
    {
        $cookieJar = new CookieJar();
        $cookieJar->updateFromSetCookie(['foo=bar; Path=/foo', 'baz=qux; Path=/baz/'], 'http://example.com/');

        $this->assertSame(['foo' => 'bar'], $cookieJar->allValues('http://example.com/foo'));
        $this->assertSame(['foo' => 'bar'], $cookieJar->allValues('http://example.com/foo/bar'));
        $this->assertSame([], $cookieJar->allValues('http://example.com/foobar'));
        $this->assertSame(['baz' => 'qux'], $cookieJar->allValues('http://example.com/baz/qux'));
        $this->assertSame([], $cookieJar->allValues('http://example.com/baz'));

        $this->assertSame('bar', $cookieJar->get('foo', '/foo/bar')->getValue());
        $this->assertNull($cookieJar->get('foo', '/foobar'));
    }

    public function testUpdateFromSetCookieIgnoresCookiesForAnotherDomain()
    {
        $cookieJar = new CookieJar();
        $cookieJar->updateFromSetCookie([
            'foreign=value; Domain=bank.example',
            'sibling=value; Domain=other.example.com',
            'suffix=value; Domain=ample.com',
            'parent=value; Domain=.Example.com',
            'self=value; Domain=www.example.com',
        ], 'http://www.example.com/');
        $cookieJar->updateFromSetCookie(['ip=value; Domain=127.0.0.1', 'ipsuffix=value; Domain=0.0.1'], 'http://127.0.0.1/');
        $cookieJar->updateFromSetCookie(['mappedsuffix=value; Domain=0.1]'], 'http://[::ffff:127.0.0.1]/');

        $this->assertSame(['parent', 'self', 'ip'], array_map(static fn (Cookie $cookie) => $cookie->getName(), $cookieJar->all()));
        $this->assertSame([], $cookieJar->allValues('http://bank.example/'));
    }

    public function testUpdateFromSetCookieIgnoresCookiesForTopLevelDomain()
    {
        $cookieJar = new CookieJar();
        $cookieJar->updateFromSetCookie([
            'tld=value; Domain=com',
            'dotted=value; Domain=.COM',
            'site=value; Domain=evil.com',
        ], 'https://evil.com/');
        $cookieJar->updateFromSetCookie(['rooted=value; Domain=com.', 'root=value; Domain=.'], 'https://evil.com./');
        $cookieJar->updateFromSetCookie(['parent=value; Domain=localhost'], 'http://app.localhost/');
        $cookieJar->updateFromSetCookie(['self=value; Domain=localhost'], 'http://localhost/');

        $this->assertSame(['site', 'self'], array_map(static fn (Cookie $cookie) => $cookie->getName(), $cookieJar->all()));
        $this->assertSame([], $cookieJar->allValues('https://bank.com/'));
        $this->assertSame([], $cookieJar->allValues('https://bank.com./'));
        $this->assertTrue($cookieJar->get('self', '/', 'localhost')->isHostOnly());
        $this->assertSame(['self' => 'value'], $cookieJar->allValues('http://localhost/'));
        $this->assertSame([], $cookieJar->allValues('http://app.localhost/'));
    }

    public function testHostOnlyCookiesAreNotSentToSubdomains()
    {
        $cookieJar = new CookieJar();
        $cookieJar->updateFromSetCookie(['host=value', 'domain=value; Domain=example.com'], 'http://example.com/');

        $this->assertSame(['host' => 'value', 'domain' => 'value'], $cookieJar->allValues('http://example.com/'));
        $this->assertSame(['domain' => 'value'], $cookieJar->allValues('http://sub.example.com/'));
        $this->assertSame('value', $cookieJar->get('host', '/', 'example.com')->getValue());
        $this->assertNull($cookieJar->get('host', '/', 'sub.example.com'));
    }
}
