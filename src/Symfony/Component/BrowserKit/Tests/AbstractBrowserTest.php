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
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Symfony\Component\BrowserKit\CookieJar;
use Symfony\Component\BrowserKit\Exception\BadMethodCallException;
use Symfony\Component\BrowserKit\Exception\InvalidArgumentException;
use Symfony\Component\BrowserKit\Exception\LogicException;
use Symfony\Component\BrowserKit\History;
use Symfony\Component\BrowserKit\Request;
use Symfony\Component\BrowserKit\Response;

class AbstractBrowserTest extends TestCase
{
    public function getBrowser(array $server = [], ?History $history = null, ?CookieJar $cookieJar = null)
    {
        return new TestClient($server, $history, $cookieJar);
    }

    public function testGetHistory()
    {
        $client = $this->getBrowser([], $history = new History());
        $this->assertSame($history, $client->getHistory(), '->getHistory() returns the History');
    }

    public function testGetCookieJar()
    {
        $client = $this->getBrowser([], null, $cookieJar = new CookieJar());
        $this->assertSame($cookieJar, $client->getCookieJar(), '->getCookieJar() returns the CookieJar');
    }

    public function testGetRequest()
    {
        $client = $this->getBrowser();
        $client->request('GET', 'http://example.com/');

        $this->assertEquals('http://example.com/', $client->getRequest()->getUri(), '->getCrawler() returns the Request of the last request');
    }

    public function testGetRequestNull()
    {
        $client = $this->getBrowser();

        $this->expectException(BadMethodCallException::class);
        $this->expectExceptionMessage('The "request()" method must be called before "Symfony\\Component\\BrowserKit\\AbstractBrowser::getRequest()".');

        $client->getRequest();
    }

    public function testXmlHttpRequest()
    {
        $client = $this->getBrowser();
        $client->xmlHttpRequest('GET', 'http://example.com/', [], [], [], null, true);
        $this->assertSame('XMLHttpRequest', $client->getRequest()->getServer()['HTTP_X_REQUESTED_WITH']);
        $this->assertFalse($client->getServerParameter('HTTP_X_REQUESTED_WITH', false));
    }

    public function testJsonRequest()
    {
        $client = $this->getBrowser();
        $client->jsonRequest('GET', 'http://example.com/', ['param' => 1, 'float' => 10.0], [], true);
        $this->assertSame('application/json', $client->getRequest()->getServer()['CONTENT_TYPE']);
        $this->assertSame('application/json', $client->getRequest()->getServer()['HTTP_ACCEPT']);
        $this->assertFalse($client->getServerParameter('CONTENT_TYPE', false));
        $this->assertFalse($client->getServerParameter('HTTP_ACCEPT', false));
        $this->assertSame('{"param":1,"float":10.0}', $client->getRequest()->getContent());
    }

    public function testXmlHttpRequestKeepsTheServerParameters()
    {
        $client = $this->getBrowser(['HTTP_X_REQUESTED_WITH' => 'foo']);
        $client->xmlHttpRequest('GET', 'http://example.com/');
        $this->assertSame('XMLHttpRequest', $client->getRequest()->getServer()['HTTP_X_REQUESTED_WITH']);

        $client->request('GET', 'http://example.com/');
        $this->assertSame('foo', $client->getRequest()->getServer()['HTTP_X_REQUESTED_WITH']);
    }

    public function testJsonRequestKeepsTheServerParameters()
    {
        $client = $this->getBrowser(['CONTENT_TYPE' => 'application/ld+json', 'HTTP_ACCEPT' => 'application/ld+json']);
        $client->jsonRequest('POST', 'http://example.com/');
        $this->assertSame('application/json', $client->getRequest()->getServer()['CONTENT_TYPE']);
        $this->assertSame('application/json', $client->getRequest()->getServer()['HTTP_ACCEPT']);

        $client->request('POST', 'http://example.com/');
        $this->assertSame('application/ld+json', $client->getRequest()->getServer()['CONTENT_TYPE']);
        $this->assertSame('application/ld+json', $client->getRequest()->getServer()['HTTP_ACCEPT']);
    }

    public function testGetRequestWithIpAsHttpHost()
    {
        $client = $this->getBrowser();
        $client->request('GET', 'https://example.com/foo', [], [], ['HTTP_HOST' => '127.0.0.1']);

        $this->assertSame('https://example.com/foo', $client->getRequest()->getUri());
        $headers = $client->getRequest()->getServer();
        $this->assertSame('127.0.0.1', $headers['HTTP_HOST']);
    }

    public function testGetResponse()
    {
        $client = $this->getBrowser();
        $client->setNextResponse(new Response('foo'));
        $client->request('GET', 'http://example.com/');

        $this->assertSame('foo', $client->getResponse()->getContent(), '->getCrawler() returns the Response of the last request');
        $this->assertInstanceOf(Response::class, $client->getResponse(), '->getCrawler() returns the Response of the last request');
    }

    public function testGetResponseNull()
    {
        $client = $this->getBrowser();

        $this->expectException(BadMethodCallException::class);
        $this->expectExceptionMessage('The "request()" method must be called before "Symfony\\Component\\BrowserKit\\AbstractBrowser::getResponse()".');

        $client->getResponse();
    }

    public function testGetResponseWithWrappedContent()
    {
        $client = $this->getBrowser();
        $client->setNextResponse(new Response('<tr><td>Cell content</td></tr>'));
        $client->wrapContent('<table>%s</table>');
        $crawler = $client->request('GET', 'http://example.com/');

        $this->assertStringContainsString('<tr><td>Cell content</td></tr>', $crawler->html());
    }

    public function testGetInternalResponseNull()
    {
        $client = $this->getBrowser();

        $this->expectException(BadMethodCallException::class);
        $this->expectExceptionMessage('The "request()" method must be called before "Symfony\\Component\\BrowserKit\\AbstractBrowser::getInternalResponse()".');

        $client->getInternalResponse();
    }

    public function testGetContent()
    {
        $json = '{"jsonrpc":"2.0","method":"echo","id":7,"params":["Hello World"]}';

        $client = $this->getBrowser();
        $client->request('POST', 'http://example.com/jsonrpc', [], [], [], $json);
        $this->assertSame($json, $client->getRequest()->getContent());
    }

    public function testGetCrawler()
    {
        $client = $this->getBrowser();
        $client->setNextResponse(new Response('foo'));
        $crawler = $client->request('GET', 'http://example.com/');

        $this->assertSame($crawler, $client->getCrawler(), '->getCrawler() returns the Crawler of the last request');
    }

    public function testGetCrawlerNull()
    {
        $client = $this->getBrowser();

        $this->expectException(BadMethodCallException::class);
        $this->expectExceptionMessage('The "request()" method must be called before "Symfony\\Component\\BrowserKit\\AbstractBrowser::getCrawler()".');

        $client->getCrawler();
    }

    public function testRequestHttpHeaders()
    {
        $client = $this->getBrowser();
        $client->request('GET', '/');
        $headers = $client->getRequest()->getServer();
        $this->assertSame('localhost', $headers['HTTP_HOST'], '->request() sets the HTTP_HOST header');

        $client = $this->getBrowser();
        $client->request('GET', 'http://www.example.com');
        $headers = $client->getRequest()->getServer();
        $this->assertSame('www.example.com', $headers['HTTP_HOST'], '->request() sets the HTTP_HOST header');

        $client->request('GET', 'https://www.example.com');
        $headers = $client->getRequest()->getServer();
        $this->assertTrue($headers['HTTPS'], '->request() sets the HTTPS header');

        $client = $this->getBrowser();
        $client->request('GET', 'http://www.example.com:8080');
        $headers = $client->getRequest()->getServer();
        $this->assertSame('www.example.com:8080', $headers['HTTP_HOST'], '->request() sets the HTTP_HOST header with port');
    }

    #[DataProvider('provideRelativeUris')]
    public function testRequestURIConversionResolvesRelativeUris(string $uri, string $expected)
    {
        $client = $this->getBrowser();
        $client->request('GET', 'http://www.example.com/foo/bar/baz?a=1#b');
        $client->request('GET', $uri);

        $this->assertSame($expected, $client->getRequest()->getUri());
    }

    #[DataProvider('provideRelativeUris')]
    public function testFollowRedirectResolvesRelativeUris(string $uri, string $expected)
    {
        $client = $this->getBrowser();
        $client->followRedirects(true);
        $client->setNextResponse(new Response('', 302, ['Location' => $uri]));
        $client->request('GET', 'http://www.example.com/foo/bar/baz?a=1#b');

        $this->assertSame($expected, $client->getRequest()->getUri());
    }

    public static function provideRelativeUris(): iterable
    {
        yield ['file:name', 'http://www.example.com/foo/bar/file:name'];
        yield ['../qux', 'http://www.example.com/foo/qux'];
        yield ['../../qux?c=2#d', 'http://www.example.com/qux?c=2#d'];
        yield ['../../../../qux', 'http://www.example.com/qux'];
        yield ['./qux', 'http://www.example.com/foo/bar/qux'];
        yield ['qux/../quux', 'http://www.example.com/foo/bar/quux'];
        yield ['.', 'http://www.example.com/foo/bar/'];
        yield ['..', 'http://www.example.com/foo/'];
        yield ['../', 'http://www.example.com/foo/'];
        yield ['qux/..?c=2', 'http://www.example.com/foo/bar/?c=2'];
        yield ['qux.', 'http://www.example.com/foo/bar/qux.'];
        yield ['qux?c=/../d#/./e', 'http://www.example.com/foo/bar/qux?c=/../d#/./e'];
        yield ['0', 'http://www.example.com/foo/bar/0'];
        yield ['#c', 'http://www.example.com/foo/bar/baz?a=1#c'];
        yield ['/qux/../quux', 'http://www.example.com/quux'];
        yield ['/../qux/./', 'http://www.example.com/qux/'];
        yield ['//', 'http://www.example.com//'];
        yield ['/foo/bar:123/baz', 'http://www.example.com/foo/bar:123/baz'];
        yield ['/foo:65536/x', 'http://www.example.com/foo:65536/x'];
        yield ['qux/quux:65536/corge', 'http://www.example.com/foo/bar/qux/quux:65536/corge'];
        yield ['qux%3Aquux:corge', 'http://www.example.com/foo/bar/qux%3Aquux:corge'];
    }

    public function testRequestURIConversion()
    {
        $client = $this->getBrowser();
        $client->request('GET', '/foo');
        $this->assertSame('http://localhost/foo', $client->getRequest()->getUri(), '->request() converts the URI to an absolute one');

        $client = $this->getBrowser();
        $client->request('GET', 'http://www.example.com');
        $this->assertSame('http://www.example.com', $client->getRequest()->getUri(), '->request() does not change absolute URIs');

        $client = $this->getBrowser();
        $client->request('GET', 'http://www.example.com/');
        $client->request('GET', '/foo');
        $this->assertSame('http://www.example.com/foo', $client->getRequest()->getUri(), '->request() uses the previous request for relative URLs');

        $client = $this->getBrowser();
        $client->request('GET', 'http://www.example.com/foo');
        $client->request('GET', '#');
        $this->assertSame('http://www.example.com/foo#', $client->getRequest()->getUri(), '->request() uses the previous request for #');
        $client->request('GET', '#');
        $this->assertSame('http://www.example.com/foo#', $client->getRequest()->getUri(), '->request() uses the previous request for #');
        $client->request('GET', '#foo');
        $this->assertSame('http://www.example.com/foo#foo', $client->getRequest()->getUri(), '->request() uses the previous request for #');

        $client = $this->getBrowser();
        $client->request('GET', 'http://www.example.com/foo?bar=baz#qux');
        $client->request('GET', '');
        $this->assertSame('http://www.example.com/foo?bar=baz', $client->getRequest()->getUri(), '->request() uses the previous request without its fragment for an empty URI');

        $client = $this->getBrowser();
        $client->request('GET', 'http://www.example.com/foo/');
        $client->request('GET', 'bar');
        $this->assertSame('http://www.example.com/foo/bar', $client->getRequest()->getUri(), '->request() uses the previous request for relative URLs');

        $client = $this->getBrowser();
        $client->request('GET', 'http://www.example.com/foo/foobar');
        $client->request('GET', 'bar');
        $this->assertSame('http://www.example.com/foo/bar', $client->getRequest()->getUri(), '->request() uses the previous request for relative URLs');

        $client = $this->getBrowser();
        $client->request('GET', 'http://www.example.com/foo/bar:123/baz');
        $client->request('GET', 'qux');
        $this->assertSame('http://www.example.com/foo/bar:123/qux', $client->getRequest()->getUri(), '->request() uses the previous request for relative URLs');

        $client = $this->getBrowser();
        $client->request('GET', 'http://www.example.com/foo/');
        $client->request('GET', 'http');
        $this->assertSame('http://www.example.com/foo/http', $client->getRequest()->getUri(), '->request() uses the previous request for relative URLs');

        $client = $this->getBrowser();
        $client->request('GET', 'http://www.example.com/foo');
        $client->request('GET', 'http/bar');
        $this->assertSame('http://www.example.com/http/bar', $client->getRequest()->getUri(), '->request() uses the previous request for relative URLs');

        $client = $this->getBrowser();
        $client->request('GET', 'http://www.example.com/');
        $client->request('GET', 'http');
        $this->assertSame('http://www.example.com/http', $client->getRequest()->getUri(), '->request() uses the previous request for relative URLs');

        $client = $this->getBrowser();
        $client->request('GET', 'http://www.example.com/foo');
        $client->request('GET', '?');
        $this->assertSame('http://www.example.com/foo?', $client->getRequest()->getUri(), '->request() uses the previous request for ?');
        $client->request('GET', '?');
        $this->assertSame('http://www.example.com/foo?', $client->getRequest()->getUri(), '->request() uses the previous request for ?');
        $client->request('GET', '?foo=bar');
        $this->assertSame('http://www.example.com/foo?foo=bar', $client->getRequest()->getUri(), '->request() uses the previous request for ?');

        $client = $this->getBrowser();
        $client->request('GET', 'http://www.example.com');
        $client->request('GET', 'bar');
        $this->assertSame('http://www.example.com/bar', $client->getRequest()->getUri(), '->request() uses the previous request without path for relative URLs');

        $client = $this->getBrowser();
        $client->request('GET', 'http://www.example.com:8080?foo=bar');
        $client->request('GET', 'bar');
        $this->assertSame('http://www.example.com:8080/bar', $client->getRequest()->getUri(), '->request() uses the previous request without path for relative URLs');

        $client = $this->getBrowser();
        $client->request('GET', 'http://www.example.com#foo');
        $client->request('GET', '/bar');
        $this->assertSame('http://www.example.com/bar', $client->getRequest()->getUri(), '->request() uses the previous request without path for absolute paths');

        $client = $this->getBrowser();
        $client->request('GET', 'http://www.example.com/foo/');
        $client->request('GET', 'HTTPS://www.example.org/bar');
        $this->assertSame('https://www.example.org/bar', $client->getRequest()->getUri(), '->request() lowercases the scheme of absolute URIs');
    }

    public function testRequestReferer()
    {
        $client = $this->getBrowser();
        $client->request('GET', 'http://www.example.com/foo/foobar');
        $client->request('GET', 'bar');
        $server = $client->getRequest()->getServer();
        $this->assertSame('http://www.example.com/foo/foobar', $server['HTTP_REFERER'], '->request() sets the referer');
    }

    public function testRequestRefererCanBeOverridden()
    {
        $client = new TestClient();
        $client->request('GET', 'http://www.example.com/foo/foobar');
        $client->request('GET', 'bar', [], [], ['HTTP_REFERER' => 'xyz']);
        $server = $client->getRequest()->getServer();
        $this->assertSame('xyz', $server['HTTP_REFERER'], '->request() allows referer to be overridden');
    }

    #[DataProvider('provideRefererUris')]
    public function testRequestRefererHasNoUserinfoOrFragment(string $uri, string $referer)
    {
        $client = $this->getBrowser();
        $client->request('GET', $uri);
        $client->request('GET', 'http://www.example.org/');

        $this->assertSame($referer, $client->getRequest()->getServer()['HTTP_REFERER']);
    }

    public static function provideRefererUris(): iterable
    {
        yield 'user and password' => ['http://user:pass@www.example.com/foo', 'http://www.example.com/foo'];
        yield 'user' => ['http://user@www.example.com/foo', 'http://www.example.com/foo'];
        yield '@ in the password' => ['http://user:p@ss@www.example.com/foo', 'http://www.example.com/foo'];
        yield 'fragment' => ['http://www.example.com/foo?bar#baz', 'http://www.example.com/foo?bar'];
        yield '@ in the path and the query' => ['http://www.example.com/@foo?bar@baz', 'http://www.example.com/@foo?bar@baz'];
    }

    public function testFollowRedirectRefererHasNoUserinfo()
    {
        $client = $this->getBrowser();
        $client->setNextResponse(new Response('', 302, ['Location' => 'http://www.example.com/bar']));
        $client->request('GET', 'http://user:pass@www.example.com/foo');

        $this->assertSame('http://www.example.com/foo', $client->getRequest()->getServer()['HTTP_REFERER']);
    }

    public function testHistoryRefererHasNoUserinfo()
    {
        $client = $this->getBrowser();
        $client->request('GET', 'http://user:pass@www.example.com/foo');
        $client->request('GET', 'http://www.example.org/');
        $client->request('GET', 'http://www.example.org/bar');
        $client->back();

        $this->assertSame('http://www.example.com/foo', $client->getRequest()->getServer()['HTTP_REFERER']);

        $client->reload();

        $this->assertSame('http://www.example.com/foo', $client->getRequest()->getServer()['HTTP_REFERER']);
    }

    public function testRequestHistory()
    {
        $client = $this->getBrowser();
        $client->request('GET', 'http://www.example.com/foo/foobar');
        $client->request('GET', 'bar');

        $this->assertSame('http://www.example.com/foo/bar', $client->getHistory()->current()->getUri(), '->request() updates the History');
        $this->assertSame('http://www.example.com/foo/foobar', $client->getHistory()->back()->getUri(), '->request() updates the History');
    }

    public function testRequestCookies()
    {
        $client = $this->getBrowser();
        $client->setNextResponse(new Response('<html><a href="/foo">foo</a></html>', 200, ['Set-Cookie' => 'foo=bar']));
        $client->request('GET', 'http://www.example.com/foo/foobar');
        $this->assertSame(['foo' => 'bar'], $client->getCookieJar()->allValues('http://www.example.com/foo/foobar'), '->request() updates the CookieJar');

        $client->request('GET', 'bar');
        $this->assertSame(['foo' => 'bar'], $client->getCookieJar()->allValues('http://www.example.com/foo/foobar'), '->request() updates the CookieJar');
    }

    public function testRequestSecureCookies()
    {
        $client = $this->getBrowser();
        $client->setNextResponse(new Response('<html><a href="/foo">foo</a></html>', 200, ['Set-Cookie' => 'foo=bar; path=/; secure']));
        $client->request('GET', 'https://www.example.com/foo/foobar');

        $this->assertTrue($client->getCookieJar()->get('foo', '/', 'www.example.com')->isSecure());
    }

    public function testClick()
    {
        $client = $this->getBrowser();
        $client->setNextResponse(new Response('<html><a href="/foo">foo</a></html>'));
        $crawler = $client->request('GET', 'http://www.example.com/foo/foobar');

        $client->click($crawler->filter('a')->link());

        $this->assertSame('http://www.example.com/foo', $client->getRequest()->getUri(), '->click() clicks on links');
    }

    public function testClickPreserveHeaders()
    {
        $client = $this->getBrowser();
        $client->setNextResponse(new Response('<html><a href="/foo">foo</a></html>'));
        $crawler = $client->request('GET', 'http://www.example.com/foo/foobar');

        $client->click($crawler->filter('a')->link(), ['X-Special-Header' => 'Special Header Value']);

        $server = $client->getRequest()->getServer();
        $this->assertArrayHasKey('X-Special-Header', $server);
        $this->assertSame('Special Header Value', $server['X-Special-Header']);
    }

    public function testClickLink()
    {
        $client = $this->getBrowser();
        $client->setNextResponse(new Response('<html><a href="/foo">foo</a></html>'));
        $client->request('GET', 'http://www.example.com/foo/foobar');
        $client->clickLink('foo');

        $this->assertSame('http://www.example.com/foo', $client->getRequest()->getUri(), '->click() clicks on links');
    }

    public function testClickLinkNotFound()
    {
        $client = $this->getBrowser();
        $client->setNextResponse(new Response('<html><a href="/foo">foobar</a></html>'));
        $client->request('GET', 'http://www.example.com/foo/foobar');

        $this->expectException(\InvalidArgumentException::class);
        $client->clickLink('foo');
    }

    public function testClickLinkPreserveHeaders()
    {
        $client = $this->getBrowser();
        $client->setNextResponse(new Response('<html><a href="/foo">foo</a></html>'));
        $client->request('GET', 'http://www.example.com/foo/foobar');
        $client->clickLink('foo', ['X-Special-Header' => 'Special Header Value']);

        $server = $client->getRequest()->getServer();
        $this->assertArrayHasKey('X-Special-Header', $server);
        $this->assertSame('Special Header Value', $server['X-Special-Header']);
    }

    public function testClickForm()
    {
        $client = $this->getBrowser();
        $client->setNextResponse(new Response('<html><form action="/foo"><input type="submit" /></form></html>'));
        $crawler = $client->request('GET', 'http://www.example.com/foo/foobar');

        $client->click($crawler->filter('input')->form());

        $this->assertSame('http://www.example.com/foo', $client->getRequest()->getUri(), '->click() Form submit forms');
    }

    public function testClickFormPreserveHeaders()
    {
        $client = $this->getBrowser();
        $client->setNextResponse(new Response('<html><form action="/foo"><input type="submit" /></form></html>'));
        $crawler = $client->request('GET', 'http://www.example.com/foo/foobar');

        $client->click($crawler->filter('input')->form(), ['X-Special-Header' => 'Special Header Value']);

        $server = $client->getRequest()->getServer();
        $this->assertArrayHasKey('X-Special-Header', $server);
        $this->assertSame('Special Header Value', $server['X-Special-Header']);
    }

    public function testSubmit()
    {
        $client = $this->getBrowser();
        $client->setNextResponse(new Response(<<<'HTML'
            <form action="/profile" method="post" enctype="multipart/form-data">
                <input name="profile[name]" value="Alice">
                <input type="file" name="profile[avatar]">
                <button>Save</button>
            </form>
            HTML));
        $crawler = $client->request('GET', 'http://www.example.com/profile/edit');

        $client->submit($crawler->selectButton('Save')->form(), [
            'profile[name]' => 'Bob',
            'profile[avatar]' => __FILE__,
        ], ['Accept-Language' => 'de']);

        $request = $client->getRequest();
        $this->assertSame('http://www.example.com/profile', $request->getUri());
        $this->assertSame(['profile' => ['name' => 'Bob']], $request->getParameters());
        $this->assertSame(basename(__FILE__), $request->getFiles()['profile']['avatar']['name'] ?? null);
        $this->assertSame('de', $request->getServer()['Accept-Language']);
    }

    public function testSubmitFormUsesSelectedButton()
    {
        $client = $this->getBrowser();
        $client->setNextResponse(new Response(<<<'HTML'
            <form action="/search"><button>Search</button></form>
            <form action="/draft">
                <button name="action" value="save">Save</button>
                <button name="action" value="publish" formaction="/publish">Publish</button>
            </form>
            HTML));
        $client->request('GET', 'http://www.example.com/edit');

        $client->submitForm('Publish');

        $request = $client->getRequest();
        $this->assertSame('POST', $request->getMethod());
        $this->assertSame('http://www.example.com/publish', $request->getUri());
        $this->assertSame(['action' => 'publish'], $request->getParameters());
    }

    public function testSubmitFormBeforeRequest()
    {
        $client = $this->getBrowser();

        $this->expectException(BadMethodCallException::class);

        $client->submitForm('Register');
    }

    public function testSubmitForm()
    {
        $client = $this->getBrowser();
        $client->setNextResponse(new Response('<html><form name="signup" action="/foo"><input type="text" name="username" value="the username" /><input type="password" name="password" value="the password" /><input type="submit" value="Register" /></form></html>'));
        $client->request('GET', 'http://www.example.com/foo/foobar');

        $client->submitForm('Register', [
            'username' => 'new username',
            'password' => 'new password',
        ], 'PUT', [
            'HTTP_USER_AGENT' => 'Symfony User Agent',
        ]);

        $this->assertSame('http://www.example.com/foo', $client->getRequest()->getUri(), '->submitForm() submit forms');
        $this->assertSame('PUT', $client->getRequest()->getMethod(), '->submitForm() allows to change the method');
        $this->assertSame('new username', $client->getRequest()->getParameters()['username'], '->submitForm() allows to override the form values');
        $this->assertSame('new password', $client->getRequest()->getParameters()['password'], '->submitForm() allows to override the form values');
        $this->assertSame('Symfony User Agent', $client->getRequest()->getServer()['HTTP_USER_AGENT'], '->submitForm() allows to change the $_SERVER parameters');
    }

    public function testSubmitFormNotFound()
    {
        $client = $this->getBrowser();
        $client->setNextResponse(new Response('<html><form action="/foo"><input type="submit" /></form></html>'));
        $client->request('GET', 'http://www.example.com/foo/foobar');

        $this->expectExceptionObject(
            new InvalidArgumentException('There is no button with "Register" as its content, id, value or name.')
        );

        $client->submitForm('Register', [
            'username' => 'username',
            'password' => 'password',
        ], 'POST');
    }

    public function testSubmitPreserveAuth()
    {
        $client = $this->getBrowser(['PHP_AUTH_USER' => 'foo', 'PHP_AUTH_PW' => 'bar']);
        $client->setNextResponse(new Response('<html><form action="/foo"><input type="submit" /></form></html>'));
        $crawler = $client->request('GET', 'http://www.example.com/foo/foobar');

        $server = $client->getRequest()->getServer();
        $this->assertArrayHasKey('PHP_AUTH_USER', $server);
        $this->assertSame('foo', $server['PHP_AUTH_USER']);
        $this->assertArrayHasKey('PHP_AUTH_PW', $server);
        $this->assertSame('bar', $server['PHP_AUTH_PW']);

        $client->submit($crawler->filter('input')->form());

        $this->assertSame('http://www.example.com/foo', $client->getRequest()->getUri(), '->submit() submit forms');

        $server = $client->getRequest()->getServer();
        $this->assertArrayHasKey('PHP_AUTH_USER', $server);
        $this->assertSame('foo', $server['PHP_AUTH_USER']);
        $this->assertArrayHasKey('PHP_AUTH_PW', $server);
        $this->assertSame('bar', $server['PHP_AUTH_PW']);
    }

    public function testFollowRedirect()
    {
        $client = $this->getBrowser();
        $client->followRedirects(false);
        $client->request('GET', 'http://www.example.com/foo/foobar');

        try {
            $client->followRedirect();
            $this->fail('->followRedirect() throws a \LogicException if the request was not redirected');
        } catch (\Exception $e) {
            $this->assertInstanceOf(\LogicException::class, $e, '->followRedirect() throws a \LogicException if the request was not redirected');
        }

        $client->setNextResponse(new Response('', 302, ['Location' => 'http://www.example.com/redirected']));
        $client->request('GET', 'http://www.example.com/foo/foobar');
        $client->followRedirect();

        $this->assertSame('http://www.example.com/redirected', $client->getRequest()->getUri(), '->followRedirect() follows a redirect if any');

        $client = $this->getBrowser();
        $client->setNextResponse(new Response('', 302, ['Location' => 'http://www.example.com/redirected']));
        $client->request('GET', 'http://www.example.com/foo/foobar');

        $this->assertSame('http://www.example.com/redirected', $client->getRequest()->getUri(), '->followRedirect() automatically follows redirects if followRedirects is true');

        $client = $this->getBrowser();
        $client->setNextResponse(new Response('', 201, ['Location' => 'http://www.example.com/redirected']));
        $client->request('GET', 'http://www.example.com/foo/foobar');

        $this->assertSame('http://www.example.com/foo/foobar', $client->getRequest()->getUri(), '->followRedirect() does not follow redirect if HTTP Code is not 30x');

        $client = $this->getBrowser();
        $client->setNextResponse(new Response('', 201, ['Location' => 'http://www.example.com/redirected']));
        $client->followRedirects(false);
        $client->request('GET', 'http://www.example.com/foo/foobar');

        try {
            $client->followRedirect();
            $this->fail('->followRedirect() throws a \LogicException if the request did not respond with 30x HTTP Code');
        } catch (\Exception $e) {
            $this->assertInstanceOf(\LogicException::class, $e, '->followRedirect() throws a \LogicException if the request did not respond with 30x HTTP Code');
        }
    }

    public function testFollowRelativeRedirect()
    {
        $client = $this->getBrowser();
        $client->setNextResponse(new Response('', 302, ['Location' => '/redirected']));
        $client->request('GET', 'http://www.example.com/foo/foobar');
        $this->assertSame('http://www.example.com/redirected', $client->getRequest()->getUri(), '->followRedirect() follows a redirect if any');

        $client = $this->getBrowser();
        $client->setNextResponse(new Response('', 302, ['Location' => '/redirected:1234']));
        $client->request('GET', 'http://www.example.com/foo/foobar');
        $this->assertSame('http://www.example.com/redirected:1234', $client->getRequest()->getUri(), '->followRedirect() follows relative urls');
    }

    public function testFollowRedirectWithMixedCaseScheme()
    {
        $client = $this->getBrowser();
        $client->setNextResponse(new Response('', 301, ['Location' => 'Https://www.example.org/']));
        $client->request('GET', 'http://www.example.com/');

        $this->assertSame('https://www.example.org/', $client->getRequest()->getUri());
        $this->assertTrue($client->getRequest()->getServer()['HTTPS']);
    }

    public function testFollowRedirectWithMaxRedirects()
    {
        $client = $this->getBrowser();
        $client->setMaxRedirects(1);
        $client->setNextResponse(new Response('', 302, ['Location' => 'http://www.example.com/redirected']));
        $client->request('GET', 'http://www.example.com/foo/foobar');
        $this->assertSame('http://www.example.com/redirected', $client->getRequest()->getUri(), '->followRedirect() follows a redirect if any');

        $client->setNextResponse(new Response('', 302, ['Location' => 'http://www.example.com/redirected2']));
        try {
            $client->followRedirect();
            $this->fail('->followRedirect() throws a \LogicException if the request was redirected and limit of redirections was reached');
        } catch (\Exception $e) {
            $this->assertInstanceOf(\LogicException::class, $e, '->followRedirect() throws a \LogicException if the request was redirected and limit of redirections was reached');
        }

        $client->setNextResponse(new Response('', 302, ['Location' => 'http://www.example.com/redirected']));
        $client->request('GET', 'http://www.example.com/foo/foobar');
        $this->assertSame('http://www.example.com/redirected', $client->getRequest()->getUri(), '->followRedirect() follows a redirect if any');

        $client->setNextResponse(new Response('', 302, ['Location' => '/redirected']));
        $client->request('GET', 'http://www.example.com/foo/foobar');

        $this->assertSame('http://www.example.com/redirected', $client->getRequest()->getUri(), '->followRedirect() follows relative URLs');

        $client = $this->getBrowser();
        $client->setNextResponse(new Response('', 302, ['Location' => '//www.example.org/']));
        $client->request('GET', 'https://www.example.com/');

        $this->assertSame('https://www.example.org/', $client->getRequest()->getUri(), '->followRedirect() follows protocol-relative URLs');

        $client = $this->getBrowser();
        $client->setNextResponse(new Response('', 302, ['Location' => 'http://www.example.com/redirected']));
        $client->request('POST', 'http://www.example.com/foo/foobar', ['name' => 'bar']);

        $this->assertSame('GET', $client->getRequest()->getMethod(), '->followRedirect() uses a GET for 302');
        $this->assertSame([], $client->getRequest()->getParameters(), '->followRedirect() does not submit parameters when changing the method');
    }

    public function testFollowRedirectWithCookies()
    {
        $client = $this->getBrowser();
        $client->followRedirects(false);
        $client->setNextResponse(new Response('', 302, [
            'Location' => 'http://www.example.com/redirected',
            'Set-Cookie' => 'foo=bar',
        ]));
        $client->request('GET', 'http://www.example.com/');
        $this->assertSame([], $client->getRequest()->getCookies());
        $client->followRedirect();
        $this->assertSame(['foo' => 'bar'], $client->getRequest()->getCookies());
    }

    public function testRedirectToGetDropsRequestBodyHeaders()
    {
        $client = $this->getBrowser(['CONTENT_TYPE' => 'application/json']);
        $client->followRedirects(false);
        $client->setNextResponse(new Response('', 303, ['Location' => '/target']));
        $client->jsonRequest('POST', '/start', ['id' => 1], ['CONTENT_LENGTH' => '8', 'HTTP_CONTENT_ENCODING' => 'identity']);

        $client->setNextResponse(new Response('', 302, ['Location' => '/end']));
        $client->followRedirect();
        $server = $client->getRequest()->getServer();
        $this->assertArrayNotHasKey('CONTENT_TYPE', $server);
        $this->assertArrayNotHasKey('CONTENT_LENGTH', $server);
        $this->assertArrayNotHasKey('HTTP_CONTENT_ENCODING', $server);
        $this->assertSame('application/json', $server['HTTP_ACCEPT']);

        $client->followRedirect();
        $this->assertArrayNotHasKey('CONTENT_TYPE', $client->getRequest()->getServer());
    }

    public function testFollowRedirectWithHeaders()
    {
        $headers = [
            'HTTP_HOST' => 'www.example.com',
            'HTTP_USER_AGENT' => 'Symfony BrowserKit',
            'CONTENT_TYPE' => 'application/vnd.custom+xml',
            'HTTPS' => false,
        ];

        $client = $this->getBrowser();
        $client->followRedirects(false);
        $client->setNextResponse(new Response('', 302, [
            'Location' => 'http://www.example.com/redirected',
        ]));
        $client->request('GET', 'http://www.example.com/', [], [], [
            'CONTENT_TYPE' => 'application/vnd.custom+xml',
        ]);

        $this->assertEquals($headers, $client->getRequest()->getServer());

        $client->followRedirect();

        $headers['HTTP_REFERER'] = 'http://www.example.com/';

        $this->assertEquals($headers, $client->getRequest()->getServer());
    }

    public function testFollowRedirectWithPort()
    {
        $headers = [
            'HTTP_HOST' => 'www.example.com:8080',
            'HTTP_USER_AGENT' => 'Symfony BrowserKit',
            'HTTPS' => false,
            'HTTP_REFERER' => 'http://www.example.com:8080/',
        ];

        $client = $this->getBrowser();
        $client->setNextResponse(new Response('', 302, [
            'Location' => 'http://www.example.com:8080/redirected',
        ]));
        $client->request('GET', 'http://www.example.com:8080/');

        $this->assertEquals($headers, $client->getRequest()->getServer());
    }

    #[DataProvider('provideRedirectsAndCredentials')]
    public function testFollowRedirectDropsCredentialsWhenTheOriginChanges(string $location, bool $keepsCredentials)
    {
        $credentials = ['HTTP_Authorization' => 'Bearer foo', 'HTTP_COOKIE' => 'foo=bar'];

        $client = $this->getBrowser();
        $client->setNextResponse(new Response('', 302, ['Location' => $location]));
        $client->request('GET', 'http://www.example.com/foo/', [], [], $credentials);

        $this->assertSame($keepsCredentials ? $credentials : [], array_intersect_key($client->getRequest()->getServer(), $credentials));
    }

    public static function provideRedirectsAndCredentials(): iterable
    {
        yield 'same origin' => ['http://www.example.com/redirected', true];
        yield 'relative path' => ['redirected', true];
        yield 'absolute path' => ['/redirected', true];
        yield 'other host' => ['http://www.example.org/redirected', false];
        yield 'other scheme' => ['https://www.example.com/redirected', false];
        yield 'other port' => ['http://www.example.com:8080/redirected', false];
        yield 'protocol-relative' => ['//www.example.org/redirected', false];
    }

    #[DataProvider('provideRedirectsAndReferers')]
    public function testFollowRedirectTrimsTheRefererWhenTheOriginChanges(string $location, ?string $referer)
    {
        $client = $this->getBrowser();
        $client->request('GET', 'https://www.example.com/foo?token=bar');
        $client->setNextResponse(new Response('', 302, ['Location' => $location]));
        $client->request('GET', 'https://www.example.com/foo/');

        $this->assertSame($referer, $client->getRequest()->getServer()['HTTP_REFERER'] ?? null);
    }

    public static function provideRedirectsAndReferers(): iterable
    {
        yield 'same origin' => ['/redirected', 'https://www.example.com/foo?token=bar'];
        yield 'other host' => ['https://www.example.org/redirected', 'https://www.example.com/'];
        yield 'other port' => ['https://www.example.com:8443/redirected', 'https://www.example.com/'];
        yield 'https to http' => ['http://www.example.com/redirected', null];
    }

    public function testFollowRedirectTrimsTheRefererOfTheRedirectingUrl()
    {
        $client = $this->getBrowser();
        $client->setNextResponse(new Response('', 302, ['Location' => 'https://www.example.org/redirected']));
        $client->request('GET', 'https://www.example.com/foo?token=bar');

        $this->assertSame('https://www.example.com/', $client->getRequest()->getServer()['HTTP_REFERER']);
    }

    public function testFollowRedirectKeepsTheRefererSetByTheUser()
    {
        $client = $this->getBrowser();
        $client->setNextResponse(new Response('', 302, ['Location' => 'http://www.example.org/redirected']));
        $client->request('GET', 'https://www.example.com/foo/', [], [], ['HTTP_REFERER' => 'https://www.example.com/foo?token=bar']);

        $this->assertSame('https://www.example.com/foo?token=bar', $client->getRequest()->getServer()['HTTP_REFERER']);
    }

    public function testIsFollowingRedirects()
    {
        $client = $this->getBrowser();
        $this->assertTrue($client->isFollowingRedirects(), '->getFollowRedirects() returns default value');
        $client->followRedirects(false);
        $this->assertFalse($client->isFollowingRedirects(), '->getFollowRedirects() returns assigned value');
    }

    public function testGetMaxRedirects()
    {
        $client = $this->getBrowser();
        $this->assertSame(-1, $client->getMaxRedirects(), '->getMaxRedirects() returns default value');
        $client->setMaxRedirects(3);
        $this->assertSame(3, $client->getMaxRedirects(), '->getMaxRedirects() returns assigned value');
    }

    public function testFollowRedirectPreservesHead()
    {
        $client = $this->getBrowser();
        foreach ([301, 302, 303] as $code) {
            $client->setNextResponse(new Response('', $code, ['Location' => '/target']));
            $client->request('HEAD', '/start');

            $this->assertSame('HEAD', $client->getRequest()->getMethod());
        }
    }

    public function testFollowRedirectWithPutMethod()
    {
        $client = $this->getBrowser();
        foreach ([301, 302, 303] as $code) {
            $client->setNextResponse(new Response('', $code, ['Location' => '/target']));
            $client->request('PUT', '/start', [], [], [], 'payload');

            $this->assertSame(303 === $code ? 'GET' : 'PUT', $client->getRequest()->getMethod());
            $this->assertSame(303 === $code ? null : 'payload', $client->getRequest()->getContent());
        }
    }

    public function testFollowRedirectWithPostMethod()
    {
        $parameters = ['foo' => 'bar'];
        $files = ['myfile.foo' => 'baz'];
        $server = ['X_TEST_FOO' => 'bazbar'];
        $content = 'foobarbaz';

        $client = $this->getBrowser();

        $client->setNextResponse(new Response('', 307, ['Location' => 'http://www.example.com/redirected']));
        $client->request('POST', 'http://www.example.com/foo/foobar', $parameters, $files, $server, $content);

        $this->assertSame('http://www.example.com/redirected', $client->getRequest()->getUri(), '->followRedirect() follows a redirect with POST method');
        $this->assertArrayHasKey('foo', $client->getRequest()->getParameters(), '->followRedirect() keeps parameters with POST method');
        $this->assertArrayHasKey('myfile.foo', $client->getRequest()->getFiles(), '->followRedirect() keeps files with POST method');
        $this->assertArrayHasKey('X_TEST_FOO', $client->getRequest()->getServer(), '->followRedirect() keeps $_SERVER with POST method');
        $this->assertSame($content, $client->getRequest()->getContent(), '->followRedirect() keeps content with POST method');
        $this->assertSame('POST', $client->getRequest()->getMethod(), '->followRedirect() keeps request method');
    }

    public function testFollowRedirectDropPostMethod()
    {
        $parameters = ['foo' => 'bar'];
        $files = ['myfile.foo' => 'baz'];
        $server = ['X_TEST_FOO' => 'bazbar'];
        $content = 'foobarbaz';

        $client = $this->getBrowser();

        foreach ([301, 302, 303] as $code) {
            $client->setNextResponse(new Response('', $code, ['Location' => 'http://www.example.com/redirected']));
            $client->request('POST', 'http://www.example.com/foo/foobar', $parameters, $files, $server, $content);

            $this->assertSame('http://www.example.com/redirected', $client->getRequest()->getUri(), '->followRedirect() follows a redirect with POST method on response code: '.$code.'.');
            $this->assertSame([], $client->getRequest()->getParameters(), '->followRedirect() drops parameters with POST method on response code: '.$code.'.');
            $this->assertSame([], $client->getRequest()->getFiles(), '->followRedirect() drops files with POST method on response code: '.$code.'.');
            $this->assertArrayHasKey('X_TEST_FOO', $client->getRequest()->getServer(), '->followRedirect() keeps $_SERVER with POST method on response code: '.$code.'.');
            $this->assertNull($client->getRequest()->getContent(), '->followRedirect() drops content with POST method on response code: '.$code.'.');
            $this->assertSame('GET', $client->getRequest()->getMethod(), '->followRedirect() drops request method to GET on response code: '.$code.'.');
        }
    }

    #[DataProvider('getTestsForMetaRefresh')]
    public function testFollowMetaRefresh(string $content, string $expectedEndingUrl, bool $followMetaRefresh = true)
    {
        $client = $this->getBrowser();
        $client->followMetaRefresh($followMetaRefresh);
        $client->setNextResponse(new Response($content));
        $client->request('GET', 'http://www.example.com/foo/foobar');
        $this->assertSame($expectedEndingUrl, $client->getRequest()->getUri());
    }

    public static function getTestsForMetaRefresh(): array
    {
        return [
            ['<html><head><meta http-equiv="Refresh" content="4" /><meta http-equiv="refresh" content="0; URL=http://www.example.com/redirected"/></head></html>', 'http://www.example.com/redirected'],
            ['<html><head><meta http-equiv="refresh" content="0;URL=http://www.example.com/redirected"/></head></html>', 'http://www.example.com/redirected'],
            ['<html><head><meta http-equiv="refresh" content="0;URL=\'http://www.example.com/redirected\'"/></head></html>', 'http://www.example.com/redirected'],
            ['<html><head><meta http-equiv="refresh" content=\'0;URL="http://www.example.com/redirected"\'/></head></html>', 'http://www.example.com/redirected'],
            ['<html><head><meta http-equiv="refresh" content="0; URL = http://www.example.com/redirected"/></head></html>', 'http://www.example.com/redirected'],
            ['<html><head><meta http-equiv="refresh" content="0;URL= http://www.example.com/redirected  "/></head></html>', 'http://www.example.com/redirected'],
            ['<html><head><meta http-equiv="refresh" content="0;url=http://www.example.com/redirected  "/></head></html>', 'http://www.example.com/redirected'],
            ['<html><head><noscript><meta http-equiv="refresh" content="0;URL=http://www.example.com/redirected"/></noscript></head></head></html>', 'http://www.example.com/redirected'],
            // The URL parser removes tabs and newlines, and trims C0 controls and spaces.
            ["<html><head><meta http-equiv=\"refresh\" content=\"0;URL=http://www.example.com/redi\trected\"/></head></html>", 'http://www.example.com/redirected'],
            ["<html><head><meta http-equiv=\"refresh\" content=\"0;URL=http://www.example.com/redi\nrected\"/></head></html>", 'http://www.example.com/redirected'],
            ["<html><head><meta http-equiv=\"refresh\" content=\"0;URL='http://www.example.com/redi\nrected'\"/></head></html>", 'http://www.example.com/redirected'],
            ["<html><head><meta http-equiv=\"refresh\" content=\"0;URL='http://www.example.com/\r\n\tredirected'\"/></head></html>", 'http://www.example.com/redirected'],
            ["<html><head><meta http-equiv=\"refresh\" content=\"0;URL=' http://www.example.com/redirected'\"/></head></html>", 'http://www.example.com/redirected'],
            ["<html><head><meta http-equiv=\"refresh\" content=\"0;URL=http://www.example.com/redirected\f\"/></head></html>", 'http://www.example.com/redirected'],
            ['<html><head><meta http-equiv="refresh" content="0,URL=http://www.example.com/redirected"/></head></html>', 'http://www.example.com/redirected'],
            ['<html><head><meta http-equiv="refresh" content="0 URL=http://www.example.com/redirected"/></head></html>', 'http://www.example.com/redirected'],
            ['<html><head><meta http-equiv="refresh" content="0;http://www.example.com/redirected"/></head></html>', 'http://www.example.com/redirected'],
            ['<html><head><meta http-equiv="refresh" content="0;\'http://www.example.com/redirected\'"/></head></html>', 'http://www.example.com/redirected'],
            ['<html><head><meta http-equiv="refresh" content="00;URL=http://www.example.com/redirected"/></head></html>', 'http://www.example.com/redirected'],
            ['<html><head><meta http-equiv="refresh" content="0.5;URL=http://www.example.com/redirected"/></head></html>', 'http://www.example.com/redirected'],
            ['<html><head><meta http-equiv="refresh" content=".5;URL=http://www.example.com/redirected"/></head></html>', 'http://www.example.com/redirected'],
            // A javascript: URL is never followed.
            ['<html><head><meta http-equiv="refresh" content="0;URL=JavaScript:alert(1)"/></head></html>', 'http://www.example.com/foo/foobar'],
            ['<html><head><meta http-equiv="refresh" content="0;URL=javascript:alert(1)"/><meta http-equiv="refresh" content="0;URL=http://www.example.com/redirected"/></head></html>', 'http://www.example.com/redirected'],
            // Vertical tabs are not ASCII whitespace.
            ["<html><head><meta http-equiv=\"refresh\" content=\"\v0;URL=http://www.example.com/redirected\"/></head></html>", 'http://www.example.com/foo/foobar'],
            // A refresh without URL reloads the page, which is not followed.
            ['<html><head><meta http-equiv="refresh" content="0"/></head></html>', 'http://www.example.com/foo/foobar'],
            ['<html><head><meta http-equiv="refresh" content="0; URL="/></head></html>', 'http://www.example.com/foo/foobar'],
            // Non-zero timeout should not result in a redirect.
            ['<html><head><meta http-equiv="refresh" content="4; URL=http://www.example.com/redirected"/></head></html>', 'http://www.example.com/foo/foobar'],
            ['<html><head><meta http-equiv="refresh" content="4; URL=http://www.example.com/foo"/><meta http-equiv="refresh" content="0; URL=http://www.example.com/redirected"/></head></html>', 'http://www.example.com/foo/foobar'],
            ['<html><body></body></html>', 'http://www.example.com/foo/foobar'],
            // Invalid meta tag placement should not result in a redirect.
            ['<html><body><meta http-equiv="refresh" content="0;url=http://www.example.com/redirected"/></body></html>', 'http://www.example.com/foo/foobar'],
            // Valid meta refresh should not be followed if disabled.
            ['<html><head><meta http-equiv="refresh" content="0;URL=http://www.example.com/redirected"/></head></html>', 'http://www.example.com/foo/foobar', false],
        ];
    }

    #[DataProvider('provideStatusCodesForMetaRefresh')]
    public function testFollowMetaRefreshDropsPostMethod(int $statusCode)
    {
        $client = $this->getBrowser();
        $client->followMetaRefresh();
        $client->setNextResponse(new Response('<html><head><meta http-equiv="refresh" content="0;URL=http://www.example.org/redirected"/></head></html>', $statusCode));
        $client->request('POST', 'http://www.example.com/foo/foobar', ['foo' => 'bar'], ['myfile.foo' => 'baz'], [], 'foobarbaz');

        $this->assertSame('http://www.example.org/redirected', $client->getRequest()->getUri());
        $this->assertSame('GET', $client->getRequest()->getMethod());
        $this->assertEmpty($client->getRequest()->getParameters());
        $this->assertEmpty($client->getRequest()->getFiles());
        $this->assertEmpty($client->getRequest()->getContent());
    }

    public static function provideStatusCodesForMetaRefresh(): iterable
    {
        yield [200];
        yield [307];
    }

    public function testFollowMetaRefreshTrimsTheRefererWhenTheOriginChanges()
    {
        $client = $this->getBrowser();
        $client->followMetaRefresh();
        $client->request('GET', 'https://www.example.com/foo?token=bar');
        $client->setNextResponse(new Response('<html><head><meta http-equiv="refresh" content="0;URL=https://www.example.org/redirected"/></head></html>'));
        $client->request('GET', 'https://www.example.com/foo/');

        $this->assertSame('https://www.example.org/redirected', $client->getRequest()->getUri());
        $this->assertSame('https://www.example.com/', $client->getRequest()->getServer()['HTTP_REFERER']);
    }

    public function testBack()
    {
        $client = $this->getBrowser();

        $parameters = ['foo' => 'bar'];
        $files = ['myfile.foo' => 'baz'];
        $server = ['X_TEST_FOO' => 'bazbar'];
        $content = 'foobarbaz';

        $client->request('GET', 'http://www.example.com/foo/foobar', $parameters, $files, $server, $content);
        $client->request('GET', 'http://www.example.com/foo');
        $client->back();

        $this->assertSame('http://www.example.com/foo/foobar', $client->getRequest()->getUri(), '->back() goes back in the history');
        $this->assertArrayHasKey('foo', $client->getRequest()->getParameters(), '->back() keeps parameters');
        $this->assertArrayHasKey('myfile.foo', $client->getRequest()->getFiles(), '->back() keeps files');
        $this->assertArrayHasKey('X_TEST_FOO', $client->getRequest()->getServer(), '->back() keeps $_SERVER');
        $this->assertSame($content, $client->getRequest()->getContent(), '->back() keeps content');
        $this->assertTrue($client->getHistory()->isFirstPage());
        $this->assertFalse($client->getHistory()->isLastPage());
    }

    public function testForward()
    {
        $client = $this->getBrowser();

        $parameters = ['foo' => 'bar'];
        $files = ['myfile.foo' => 'baz'];
        $server = ['X_TEST_FOO' => 'bazbar'];
        $content = 'foobarbaz';

        $client->request('GET', 'http://www.example.com/foo/foobar');
        $client->request('GET', 'http://www.example.com/foo', $parameters, $files, $server, $content);
        $client->back();
        $client->forward();

        $this->assertSame('http://www.example.com/foo', $client->getRequest()->getUri(), '->forward() goes forward in the history');
        $this->assertArrayHasKey('foo', $client->getRequest()->getParameters(), '->forward() keeps parameters');
        $this->assertArrayHasKey('myfile.foo', $client->getRequest()->getFiles(), '->forward() keeps files');
        $this->assertArrayHasKey('X_TEST_FOO', $client->getRequest()->getServer(), '->forward() keeps $_SERVER');
        $this->assertSame($content, $client->getRequest()->getContent(), '->forward() keeps content');
    }

    public function testBackAndFrowardWithRedirects()
    {
        $client = $this->getBrowser();

        $client->request('GET', 'http://www.example.com/foo');
        $client->setNextResponse(new Response('', 301, ['Location' => 'http://www.example.com/redirected']));
        $client->request('GET', 'http://www.example.com/bar');

        $this->assertSame('http://www.example.com/redirected', $client->getRequest()->getUri(), 'client followed redirect');

        $client->back();

        $this->assertSame('http://www.example.com/foo', $client->getRequest()->getUri(), '->back() goes back in the history skipping redirects');

        $client->forward();

        $this->assertSame('http://www.example.com/redirected', $client->getRequest()->getUri(), '->forward() goes forward in the history skipping redirects');
        $this->assertTrue($client->getHistory()->isLastPage());
        $this->assertFalse($client->getHistory()->isFirstPage());
    }

    public function testReload()
    {
        $client = $this->getBrowser();

        $parameters = ['foo' => 'bar'];
        $files = ['myfile.foo' => 'baz'];
        $server = ['X_TEST_FOO' => 'bazbar'];
        $content = 'foobarbaz';

        $client->request('GET', 'http://www.example.com/foo/foobar', $parameters, $files, $server, $content);
        $client->reload();

        $this->assertSame('http://www.example.com/foo/foobar', $client->getRequest()->getUri(), '->reload() reloads the current page');
        $this->assertArrayHasKey('foo', $client->getRequest()->getParameters(), '->reload() keeps parameters');
        $this->assertArrayHasKey('myfile.foo', $client->getRequest()->getFiles(), '->reload() keeps files');
        $this->assertArrayHasKey('X_TEST_FOO', $client->getRequest()->getServer(), '->reload() keeps $_SERVER');
        $this->assertSame($content, $client->getRequest()->getContent(), '->reload() keeps content');
    }

    public function testRestart()
    {
        $client = $this->getBrowser();
        $client->request('GET', 'http://www.example.com/foo/foobar');
        $client->restart();

        $this->assertTrue($client->getHistory()->isEmpty(), '->restart() clears the history');
        $this->assertSame([], $client->getCookieJar()->all(), '->restart() clears the cookies');
    }

    #[RunInSeparateProcess]
    public function testInsulatedRequests()
    {
        $client = $this->getBrowser();
        $client->insulate();
        $client->setNextScript("new Symfony\Component\BrowserKit\Response('foobar')");
        $client->request('GET', 'http://www.example.com/foo/foobar');

        $this->assertSame('foobar', $client->getResponse()->getContent(), '->insulate() process the request in a forked process');

        $client->setNextScript("new Symfony\Component\BrowserKit\Response('foobar)");

        try {
            $client->request('GET', 'http://www.example.com/foo/foobar');
            $this->fail('->request() throws a \RuntimeException if the script has an error');
        } catch (\Exception $e) {
            $this->assertInstanceOf(\RuntimeException::class, $e, '->request() throws a \RuntimeException if the script has an error');
        }
    }

    public function testGetServerParameter()
    {
        $client = $this->getBrowser();
        $this->assertSame('', $client->getServerParameter('HTTP_HOST'));
        $this->assertSame('Symfony BrowserKit', $client->getServerParameter('HTTP_USER_AGENT'));
        $this->assertSame('testvalue', $client->getServerParameter('testkey', 'testvalue'));
    }

    public function testSetServerParameter()
    {
        $client = $this->getBrowser();

        $this->assertSame('', $client->getServerParameter('HTTP_HOST'));
        $this->assertSame('Symfony BrowserKit', $client->getServerParameter('HTTP_USER_AGENT'));

        $client->setServerParameter('HTTP_HOST', 'testhost');
        $this->assertSame('testhost', $client->getServerParameter('HTTP_HOST'));

        $client->setServerParameter('HTTP_USER_AGENT', 'testua');
        $this->assertSame('testua', $client->getServerParameter('HTTP_USER_AGENT'));
    }

    public function testSetServerParameterInRequest()
    {
        $client = $this->getBrowser();

        $this->assertSame('', $client->getServerParameter('HTTP_HOST'));
        $this->assertSame('Symfony BrowserKit', $client->getServerParameter('HTTP_USER_AGENT'));

        $client->request('GET', 'https://www.example.com/https/www.example.com', [], [], [
            'HTTP_HOST' => 'testhost',
            'HTTP_USER_AGENT' => 'testua',
            'HTTPS' => false,
            'NEW_SERVER_KEY' => 'new-server-key-value',
        ]);

        $this->assertSame('', $client->getServerParameter('HTTP_HOST'));
        $this->assertSame('Symfony BrowserKit', $client->getServerParameter('HTTP_USER_AGENT'));

        $this->assertSame('https://www.example.com/https/www.example.com', $client->getRequest()->getUri());

        $server = $client->getRequest()->getServer();

        $this->assertArrayHasKey('HTTP_USER_AGENT', $server);
        $this->assertSame('testua', $server['HTTP_USER_AGENT']);

        $this->assertArrayHasKey('HTTP_HOST', $server);
        $this->assertSame('testhost', $server['HTTP_HOST']);

        $this->assertArrayHasKey('NEW_SERVER_KEY', $server);
        $this->assertSame('new-server-key-value', $server['NEW_SERVER_KEY']);

        $this->assertArrayHasKey('HTTPS', $server);
        $this->assertTrue($server['HTTPS']);
    }

    public function testRequestWithRelativeUri()
    {
        $client = $this->getBrowser();

        $client->request('GET', '/', [], [], [
            'HTTP_HOST' => 'testhost',
            'HTTPS' => true,
        ]);
        $this->assertSame('https://testhost/', $client->getRequest()->getUri());

        $client->request('GET', 'https://www.example.com/', [], [], [
            'HTTP_HOST' => 'testhost',
            'HTTPS' => false,
        ]);
        $this->assertSame('https://www.example.com/', $client->getRequest()->getUri());
    }

    public function testInternalRequest()
    {
        $client = $this->getBrowser();

        $client->request('GET', 'https://www.example.com/https/www.example.com', [], [], [
            'HTTP_HOST' => 'testhost',
            'HTTP_USER_AGENT' => 'testua',
            'HTTPS' => false,
            'NEW_SERVER_KEY' => 'new-server-key-value',
        ]);

        $this->assertInstanceOf(Request::class, $client->getInternalRequest());
    }

    public function testInternalRequestNull()
    {
        $client = $this->getBrowser();

        $this->expectException(BadMethodCallException::class);
        $this->expectExceptionMessage('The "request()" method must be called before "Symfony\\Component\\BrowserKit\\AbstractBrowser::getInternalRequest()".');

        $client->getInternalRequest();
    }

    public function testHistoryWithParametersAndNoSlash()
    {
        $client = $this->getBrowser();
        $client->request('GET', 'https://www.example.com?the=value');
        $client->request('GET', '/path/?parameter=value');

        $this->assertSame('https://www.example.com/path/?parameter=value', $client->getRequest()->getUri(), '->request() history provides proper base.');
    }

    public function testFollowRedirectWithoutRequest()
    {
        $browser = $this->getBrowser();

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('The request was not redirected.');

        $browser->followRedirect();
    }
}
