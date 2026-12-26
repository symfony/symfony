<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HttpClient\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\IgnoreDeprecations;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\Deadline;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\Exception\InvalidArgumentException;
use Symfony\Component\HttpClient\Exception\TimeoutException;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\HttpClient\HttpClientTrait;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\NativeHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpClient\Tests\Fixtures\QueryValueEnum;
use Symfony\Component\Process\PhpExecutableFinder;
use Symfony\Component\Process\Process;
use Symfony\Contracts\HttpClient\HttpClientInterface;

class HttpClientTraitTest extends TestCase
{
    use HttpClientTrait;
    use TestServerPortTrait;

    private const RFC3986_BASE = 'http://a/b/c/d;p?q';

    public function testDeadlineCapsEachRequestDuration()
    {
        $clock = new MockClock();
        $client = (new MockHttpClient())->withOptions(['deadline' => Deadline::after(15, $clock), 'max_duration' => 10]);

        self::assertSame(10.0, $client->request('GET', '/first')->getInfo('max_duration'));
        $clock->sleep(12);
        self::assertSame(3.0, $client->request('GET', '/second')->getInfo('max_duration'));
        self::assertSame(3.0, $client->request('GET', '/third', ['max_duration' => 0])->getInfo('max_duration'));
    }

    public function testExpiredDeadlinePreventsDispatch()
    {
        $client = new MockHttpClient();

        try {
            $client->request('GET', '/', ['deadline' => Deadline::after(0)]);
            self::fail('An expired deadline must prevent dispatch.');
        } catch (TimeoutException) {
            self::assertSame(0, $client->getRequestsCount());
        }
    }

    public function testSubMillisecondDeadlineDoesNotDisableTimeout()
    {
        $client = new NativeHttpClient(['deadline' => Deadline::after(0.000999, new MockClock())]);

        $this->expectException(TimeoutException::class);
        $client->request('GET', 'https://example.com');
    }

    #[DataProvider('providePrepareRequestUrl')]
    public function testPrepareRequestUrl(string $expected, string $url, array $query = [])
    {
        $defaults = [
            'base_uri' => 'http://example.com?c=c',
            'query' => ['a' => 1, 'b' => 'b'],
        ];
        [, $defaults] = self::prepareRequest(null, null, $defaults);

        [$url] = self::prepareRequest(null, $url, ['query' => $query], $defaults);
        $this->assertSame($expected, implode('', $url));
    }

    public static function providePrepareRequestUrl(): iterable
    {
        yield ['http://example.com/', 'http://example.com/'];
        yield ['http://example.com/?a=1&b=b', '.'];
        yield ['http://example.com/?a=2&b=b', '.?a=2'];
        yield ['http://example.com/?a=3&b=b', '.', ['a' => 3]];
        yield ['http://example.com/?a=3&b=b', '.?a=0', ['a' => 3]];
        yield ['http://example.com/', 'http://example.com/', ['a' => null]];
        yield ['http://example.com/?b=', 'http://example.com/', ['b' => '']];
        yield ['http://example.com/?b=', 'http://example.com/', ['a' => null, 'b' => '']];
        yield ['http://example.com/?a=3&a=4&b=b', '.', [['a' => 3], ['a' => 4]]];
        yield ['http://example.com/?c=3&c=4&a=1&b=b', '.?c=0', [['c' => 3], ['c' => 4]]];
        yield ['http://example.com/?b=b', 'http://example.com/?a=0&a=1&b=b', [['a' => null]]];
        yield ['http://example.com/?=new&x=1&a=1&b=b', '.?=old&x=1', [['' => 'new']]];
        yield 'encoded equals in keys, bare and empty values, and repeated pairs' => [
            'http://example.com/?a%3Db=new%3Dy&flag=on&bare&empty=&tag[]=three&tag[]=four&a=1&b=b',
            '.?a%3Db=old=x&flag&bare&empty=&tag%5B%5D=one&tag%5B%5D=two',
            [['a=b' => 'new=y'], ['flag' => 'on'], ['tag[]' => 'three'], ['tag[]' => 'four']],
        ];
    }

    public function testNormalizeHeadersKeepsRepeatedLines()
    {
        $this->assertSame(['x-foo' => ['X-Foo: a', 'x-foo: c'], 'x-bar' => ['X-Bar: b']], self::normalizeHeaders(['X-Foo: a', 'X-Bar' => 'b', 'x-foo: c']));
        $this->assertSame(['x-foo' => ['X-Foo: b']], self::normalizeHeaders(['X-Foo' => 'a', 'X-Foo: b']));
        $this->assertSame(['x-foo' => ['x-foo: c']], self::normalizeHeaders(['X-Foo: a', 'X-Foo: b', 'x-foo' => 'c']));
    }

    public function testPrepareRequestWithBodyIsArray()
    {
        $defaults = [
            'base_uri' => 'http://example.com?c=c',
            'query' => ['a' => 1, 'b' => 'b'],
            'body' => [],
        ];
        [, $defaults] = self::prepareRequest(null, null, $defaults);

        [,$options] = self::prepareRequest(null, 'http://example.com', [
            'body' => [1, 2],
            'headers' => [
                'Content-Type' => 'application/x-www-form-urlencoded; charset=utf-8',
            ],
        ], $defaults);

        $this->assertContains('Content-Type: application/x-www-form-urlencoded; charset=utf-8', $options['headers']);
    }

    public function testNormalizeBodyAllowsRepeatedObjects()
    {
        $item = (object) ['id' => 42];

        $this->assertSame('a%5Bid%5D=42&b%5Bid%5D=42', self::normalizeBody(['a' => $item, 'b' => $item]));
    }

    public function testNormalizeBodyRejectsCircularObjectReferences()
    {
        $order = new \stdClass();
        $order->line = (object) ['order' => $order];

        $this->expectException(InvalidArgumentException::class);
        self::normalizeBody(['order' => $order]);
    }

    public function testNormalizeBodyWithObjectWithoutPublicProperties()
    {
        $headers = [];
        $body = self::normalizeBody(['foo' => 'bar', 'baz' => json_decode('{}')], $headers);

        $this->assertSame('foo=bar', $body);
    }

    public function testNormalizeBodyMultipart()
    {
        $file = fopen('php://memory', 'r+');
        stream_context_set_option($file, 'http', 'filename', 'test.txt');
        stream_context_set_option($file, 'http', 'content_type', 'text/plain');
        fwrite($file, 'foobarbaz');
        rewind($file);

        $headers = [
            'content-type' => ['Content-Type: multipart/form-data; boundary=ABCDEF'],
        ];
        $body = [
            'foo[]' => 'bar',
            'bar' => [
                $file,
            ],
        ];

        $body = self::normalizeBody($body, $headers);

        $result = '';
        while ('' !== $data = $body(self::$CHUNK_SIZE)) {
            $result .= $data;
        }

        $expected = <<<'EOF'
            --ABCDEF
            Content-Disposition: form-data; name="foo[]"

            bar
            --ABCDEF
            Content-Disposition: form-data; name="bar[0]"; filename="test.txt"
            Content-Type: text/plain

            foobarbaz
            --ABCDEF--

            EOF;
        $expected = str_replace("\n", "\r\n", $expected);

        $this->assertSame($expected, $result);
    }

    public function testNormalizeBodyWithPairs()
    {
        $headers = [];
        $body = self::normalizeBody([['a' => 'b c'], ['a' => QueryValueEnum::Destination], ['d' => null], ['e[]' => 1]], $headers);

        $this->assertSame('a=b+c&a=des+tination&e%5B%5D=1', $body);
        $this->assertSame(['Content-Type: application/x-www-form-urlencoded'], $headers['content-type']);
    }

    public function testNormalizeBodyMultipartWithPairs()
    {
        $file = fopen('php://memory', 'r+');
        stream_context_set_option($file, 'http', 'filename', 'test.txt');
        fwrite($file, 'foobarbaz');
        rewind($file);

        $headers = [
            'content-type' => ['Content-Type: multipart/form-data; boundary=ABCDEF'],
        ];

        $body = self::normalizeBody([['foo' => 'bar'], ['foo' => $file]], $headers);

        $result = '';
        while ('' !== $data = $body(self::$CHUNK_SIZE)) {
            $result .= $data;
        }

        $expected = <<<'EOF'
            --ABCDEF
            Content-Disposition: form-data; name="foo"

            bar
            --ABCDEF
            Content-Disposition: form-data; name="foo"; filename="test.txt"
            Content-Type: application/octet-stream

            foobarbaz
            --ABCDEF--

            EOF;
        $expected = str_replace("\n", "\r\n", $expected);

        $this->assertSame($expected, $result);
    }

    public function testNormalizeBodyWithInvalidPairs()
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid value for option "body": item #1 of the list must be an array with a single name => value entry where value is a scalar, a Stringable, a BackedEnum, a stream or null.');

        $headers = [];
        self::normalizeBody([['a' => 'b'], ['c' => ['d']]], $headers);
    }

    public function testNormalizeBodyMultipartBoundaryIsNotDerivedFromThePreviousOne()
    {
        $boundaries = [];

        for ($i = 0; $i < 2; ++$i) {
            $headers = [];
            self::normalizeBody(['foo' => fopen('php://memory', 'r')], $headers);
            $this->assertSame(1, preg_match('/; boundary=(.++)$/', $headers['content-type'][0], $m));
            $boundaries[] = $m[1];
        }

        $derived = substr(strtr(base64_encode(hash('xxh128', base64_decode(strtr($boundaries[0], '-_', '+/').'=='), true)), '+/', '-_'), 0, -2);

        $this->assertNotSame($derived, $boundaries[1]);
    }

    public function testNormalizeBodyMultipartBoundaryChangesWithEachBody()
    {
        $boundaries = [];

        for ($i = 0; $i < 2; ++$i) {
            $headers = ['content-type' => ['Content-Type: multipart/form-data']];
            self::normalizeBody(['foo' => 'bar'], $headers);
            $this->assertSame(1, preg_match('/; boundary=(.++)$/', $headers['content-type'][0], $m));
            $boundaries[] = $m[1];
        }

        $this->assertNotSame($boundaries[0], $boundaries[1]);
    }

    #[RequiresPhpExtension('openssl')]
    #[DataProvider('provideNormalizeBodyMultipartForwardStream')]
    #[Group('network')]
    public function testNormalizeBodyMultipartForwardStream($stream)
    {
        $body = [
            'logo' => $stream(),
        ];

        $headers = [];
        $body = self::normalizeBody($body, $headers);

        $result = '';
        while ('' !== $data = $body(self::$CHUNK_SIZE)) {
            $result .= $data;
        }

        $this->assertSame(1, preg_match('/^Content-Type: multipart\/form-data; boundary=(?<boundary>.+)$/', $headers['content-type'][0], $matches));
        $this->assertSame('Content-Length: 3086', $headers['content-length'][0]);
        $this->assertSame(3086, \strlen($result));

        $expected = <<<EOF
            --{$matches['boundary']}
            Content-Disposition: form-data; name="logo"; filename="1f44d.png"
            Content-Type: image/png

            %A
            --{$matches['boundary']}--

            EOF;
        $expected = str_replace("\n", "\r\n", $expected);

        $this->assertStringMatchesFormat($expected, $result);
    }

    public static function provideNormalizeBodyMultipartForwardStream()
    {
        yield 'native' => [static fn () => fopen('https://github.githubassets.com/images/icons/emoji/unicode/1f44d.png', 'r')];
        yield 'symfony' => [static fn () => HttpClient::create()->request('GET', 'https://github.githubassets.com/images/icons/emoji/unicode/1f44d.png')->toStream()];
    }

    #[DataProvider('provideNormalizeBodyMultipartForwardStreamContentLength')]
    public function testNormalizeBodyMultipartForwardStreamContentLength(array $responseHeaders, bool $hasContentLength)
    {
        $client = new MockHttpClient(new MockResponse('foobarbaz', ['response_headers' => $responseHeaders]));

        $headers = [];
        $body = self::normalizeBody(['file' => $client->request('GET', 'http://example.com/file')->toStream()], $headers);

        $result = '';
        while ('' !== $data = $body(self::$CHUNK_SIZE)) {
            $result .= $data;
        }

        $this->assertStringContainsString("\r\n\r\nfoobarbaz\r\n", $result);
        $this->assertSame($hasContentLength ? ['Content-Length: '.\strlen($result)] : null, $headers['content-length'] ?? null);
    }

    public static function provideNormalizeBodyMultipartForwardStreamContentLength(): iterable
    {
        yield [['Content-Length: 9'], true];
        yield [['HTTP/1.1 302 Found', 'Content-Length: 0', 'HTTP/1.1 200 OK', 'Content-Length: 9'], true];
        yield [['Content-Length: 9', 'Transfer-Encoding: chunked'], false];
        yield [['Content-Length: 9, 9'], false];
    }

    public function testMultipartLengthAccountsForTheStreamOffset()
    {
        $file = fopen('php://memory', 'r+');
        fwrite($file, 'skipped payload');
        fseek($file, 8);

        $headers = [];
        $body = self::normalizeBody(['file' => $file], $headers);
        $result = '';
        while ('' !== $data = $body(self::$CHUNK_SIZE)) {
            $result .= $data;
        }

        $this->assertStringContainsString("\r\n\r\npayload\r\n", $result);
        $this->assertSame(['Content-Length: '.\strlen($result)], $headers['content-length']);
    }

    public function testMultipartStreamThatWasNotRewound()
    {
        $file = fopen('php://memory', 'r+');
        fwrite($file, 'payload');

        $this->expectException(TransportException::class);
        $this->expectExceptionMessage('Uploaded stream ended for body part "file".');

        self::normalizeBody(['file' => $file]);
    }

    #[DataProvider('provideNormalizeBodyMultipartStreamNotMatchingItsLength')]
    public function testNormalizeBodyMultipartStreamNotMatchingItsLength(string $content, string $expectedMessage)
    {
        $file = fopen('php://memory', 'r+');
        fwrite($file, 'foobar');
        rewind($file);

        $headers = [];
        $body = self::normalizeBody(['file' => $file], $headers);

        ftruncate($file, 0);
        fwrite($file, $content);
        rewind($file);

        $this->expectException(TransportException::class);
        $this->expectExceptionMessage($expectedMessage);

        while ('' !== $body(self::$CHUNK_SIZE)) {
        }
    }

    public static function provideNormalizeBodyMultipartStreamNotMatchingItsLength(): iterable
    {
        yield ['foobarbaz', 'Uploaded stream is longer than expected for body part "file".'];
        yield ['foo', 'Uploaded stream is shorter than expected for body part "file".'];
    }

    #[DataProvider('provideResolveUrl')]
    public function testResolveUrl(string $base, string $url, string $expected)
    {
        $this->assertSame($expected, implode('', self::resolveUrl(self::parseUrl($url), self::parseUrl($base))));
    }

    /**
     * From https://github.com/guzzle/psr7/blob/master/tests/UriResoverTest.php.
     */
    public static function provideResolveUrl(): array
    {
        return [
            [self::RFC3986_BASE, 'g',             'http://a/b/c/g'],
            [self::RFC3986_BASE, './g',           'http://a/b/c/g'],
            [self::RFC3986_BASE, 'g/',            'http://a/b/c/g/'],
            [self::RFC3986_BASE, '/g',            'http://a/g'],
            [self::RFC3986_BASE, '//g',           'http://g/'],
            [self::RFC3986_BASE, '?y',            'http://a/b/c/d;p?y'],
            [self::RFC3986_BASE, '?y={"f":1}',    'http://a/b/c/d;p?y={%22f%22:1}'],
            [self::RFC3986_BASE, 'g{oof}y',       'http://a/b/c/g{oof}y'],
            [self::RFC3986_BASE, 'g?y',           'http://a/b/c/g?y'],
            [self::RFC3986_BASE, '#s',            'http://a/b/c/d;p?q#s'],
            [self::RFC3986_BASE, 'g#s',           'http://a/b/c/g#s'],
            [self::RFC3986_BASE, 'g?y#s',         'http://a/b/c/g?y#s'],
            [self::RFC3986_BASE, ';x',            'http://a/b/c/;x'],
            [self::RFC3986_BASE, 'g;x',           'http://a/b/c/g;x'],
            [self::RFC3986_BASE, 'g;x?y#s',       'http://a/b/c/g;x?y#s'],
            [self::RFC3986_BASE, '',              self::RFC3986_BASE],
            [self::RFC3986_BASE, '.',             'http://a/b/c/'],
            [self::RFC3986_BASE, './',            'http://a/b/c/'],
            [self::RFC3986_BASE, '..',            'http://a/b/'],
            [self::RFC3986_BASE, '../',           'http://a/b/'],
            [self::RFC3986_BASE, '../g',          'http://a/b/g'],
            [self::RFC3986_BASE, '../..',         'http://a/'],
            [self::RFC3986_BASE, '../../',        'http://a/'],
            [self::RFC3986_BASE, '../../g',       'http://a/g'],
            [self::RFC3986_BASE, '../../../g',    'http://a/g'],
            [self::RFC3986_BASE, '../../../../g', 'http://a/g'],
            [self::RFC3986_BASE, '/./g',          'http://a/g'],
            [self::RFC3986_BASE, '/../g',         'http://a/g'],
            [self::RFC3986_BASE, 'g.',            'http://a/b/c/g.'],
            [self::RFC3986_BASE, '.g',            'http://a/b/c/.g'],
            [self::RFC3986_BASE, 'g..',           'http://a/b/c/g..'],
            [self::RFC3986_BASE, '..g',           'http://a/b/c/..g'],
            [self::RFC3986_BASE, './../g',        'http://a/b/g'],
            [self::RFC3986_BASE, 'foo////g',      'http://a/b/c/foo////g'],
            [self::RFC3986_BASE, './g/.',         'http://a/b/c/g/'],
            [self::RFC3986_BASE, 'g/./h',         'http://a/b/c/g/h'],
            [self::RFC3986_BASE, 'g/../h',        'http://a/b/c/h'],
            [self::RFC3986_BASE, 'g;x=1/./y',     'http://a/b/c/g;x=1/y'],
            [self::RFC3986_BASE, 'g;x=1/../y',    'http://a/b/c/y'],
            [self::RFC3986_BASE, 'g/h:123/i',     'http://a/b/c/g/h:123/i'],
            // dot-segments in the query or fragment
            [self::RFC3986_BASE, 'g?y/./x',       'http://a/b/c/g?y/./x'],
            [self::RFC3986_BASE, 'g?y/../x',      'http://a/b/c/g?y/../x'],
            [self::RFC3986_BASE, 'g#s/./x',       'http://a/b/c/g#s/./x'],
            [self::RFC3986_BASE, 'g#s/../x',      'http://a/b/c/g#s/../x'],
            [self::RFC3986_BASE, 'g#s/../x',      'http://a/b/c/g#s/../x'],
            [self::RFC3986_BASE, '?y#s',          'http://a/b/c/d;p?y#s'],
            // base with fragment
            ['http://a/b/c?q#s', '?y',            'http://a/b/c?y'],
            // base with user info
            ['http://u@a/b/c/d;p?q', '.',         'http://u@a/b/c/'],
            ['http://u:p@a/b/c/d;p?q', '.',       'http://u:p@a/b/c/'],
            // path ending with slash or no slash at all
            ['http://a/b/c/d/',  'e',             'http://a/b/c/d/e'],
            // falsey relative parts
            [self::RFC3986_BASE, '//0',           'http://0/'],
            [self::RFC3986_BASE, '0',             'http://a/b/c/0'],
            [self::RFC3986_BASE, '?0',            'http://a/b/c/d;p?0'],
            [self::RFC3986_BASE, '#0',            'http://a/b/c/d;p?q#0'],
        ];
    }

    public function testResolveUrlWithoutScheme()
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Unsupported scheme in "localhost:8080": "http" or "https" expected.');
        self::resolveUrl(self::parseUrl('localhost:8080'), null);
    }

    public function testResolveBaseUrlWithoutScheme()
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Unsupported scheme in "localhost:8081": "http" or "https" expected.');
        self::resolveUrl(self::parseUrl('/foo'), self::parseUrl('localhost:8081'));
    }

    #[TestWith(['http://foo.com\bar'])]
    #[TestWith(['\\\foo.com/bar'])]
    #[TestWith(['a
b'])]
    #[TestWith(['a
b'])]
    #[TestWith(['a	b'])]
    #[TestWith([' foo'])]
    #[TestWith(['foo '])]
    #[TestWith([' foo'])]
    #[TestWith(['foo '])]
    #[TestWith(['//'])]
    #[TestWith(['http://%6cocalhost/'])]
    #[TestWith(['http://local%68ost/'])]
    #[TestWith(['http://foo%2ecom/'])]
    #[TestWith(['http://ü_x.example.com/'])]
    public function testParseMalformedUrl(string $url)
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Malformed URL');
        self::parseUrl($url);
    }

    public static function provideInvalidUrlsWithUserInfo()
    {
        yield ["https://user:secret\n@example.com/", [], 'Malformed URL: CR/LF/TAB characters are not allowed.'];
        yield ['https://user:sec\ret@example.com/', [], 'Malformed URL: backslashes are not allowed.'];
        yield ['https://user:secret@example.com/ ', [], 'Malformed URL: leading/trailing ASCII control characters or spaces are not allowed.'];
        yield ['https://user:secret@/', [], 'Malformed URL.'];
        yield ['ftp://user:secret@example.com/', [], 'Unsupported scheme: "http" or "https" expected.'];
        yield ['//user:secret@example.com/', [], 'Invalid URL: scheme is missing. Did you forget to add "http(s)://"?'];
        yield ['/foo', ['base_uri' => "https://user:secret\n@example.com/"], 'Malformed URL: CR/LF/TAB characters are not allowed.'];
        yield ['/foo', ['base_uri' => '//user:secret@example.com/'], 'Invalid URL: scheme is missing. Did you forget to add "http(s)://"?'];
        yield ['https:user:secret@example.com/', [], 'Invalid URL: host is missing.'];
        yield ['/foo', ['base_uri' => 'user@example.com/'], 'Invalid "base_uri" option: host or scheme is missing.'];
    }

    #[DataProvider('provideInvalidUrlsWithUserInfo')]
    public function testInvalidUrlWithUserInfo(string $url, array $options, string $expectedMessage)
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($expectedMessage);
        self::prepareRequest('GET', $url, $options, HttpClientInterface::OPTIONS_DEFAULTS);
    }

    public function testParseUrlKeepsIpv6ZoneIdentifier()
    {
        $this->assertSame('//[fe80::1%25eth0]:8080', self::parseUrl('http://[FE80::1%25eth0]:8080/')['authority']);
    }

    public static function provideInvalidUrlsWithSensitiveQueryParameters()
    {
        yield ['ftp://example.com/?token=secret', [], 'Unsupported scheme in "ftp://example.com/?token=REDACTED": "http" or "https" expected.'];
        yield ['//example.com/?token=secret', [], 'Invalid URL: scheme is missing in "//example.com/?token=REDACTED". Did you forget to add "http(s)://"?'];
        yield ['/foo', ['base_uri' => 'https://example.com/?token=secret '], 'Malformed URL "https://example.com/?token=REDACTED": leading/trailing ASCII control characters or spaces are not allowed.'];
    }

    #[DataProvider('provideInvalidUrlsWithSensitiveQueryParameters')]
    public function testInvalidUrlWithSensitiveQueryParameters(string $url, array $options, string $expectedMessage)
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($expectedMessage);
        self::prepareRequest('GET', $url, $options, HttpClientInterface::OPTIONS_DEFAULTS);
    }

    #[DataProvider('provideParseUrl')]
    public function testParseUrl(array $expected, string $url, array $query = [])
    {
        $expected = array_combine(['scheme', 'authority', 'path', 'query', 'fragment'], $expected);

        $this->assertSame($expected, self::parseUrl($url, $query));
    }

    public static function provideParseUrl(): iterable
    {
        yield [['http:', '//example.com', null, null, null], 'http://Example.coM:80'];
        yield [['https:', '//xn--dj-kia8a.example.com:8000', '/', null, null], 'https://DÉjà.Example.com:8000/'];
        yield [[null, null, '/f%20o.o', '?a=b', '#c'], '/f o%2Eo?a=b#c'];
        yield [[null, null, '/custom%7C2010-01-01%2000:00:00%7C2023-06-15%2005:50:35', '?a=b', '#c'], '/custom|2010-01-01 00:00:00|2023-06-15 05:50:35?a=b#c'];
        yield [[null, '//a:b@foo', '/bar', null, null], '//a:b@foo/bar'];
        yield [[null, '//a:b@foo', '/b{}', null, null], '//a:b@foo/b{}'];
        yield [['http:', null, null, null, null], 'http:'];
        yield [['http:', null, 'bar', null, null], 'http:bar'];
        yield [[null, null, 'bar', '?a=1&c=c', null], 'bar?a=a&b=b', ['b' => null, 'c' => 'c', 'a' => 1]];
        yield [[null, null, 'bar', '?a=b+c&b=b-._~!$%26/%27()[]*%2B%2C;%3D:@%25%5C%5E%60%7B%7C%7D', null], 'bar?a=b+c', ['b' => 'b-._~!$&/\'()[]*+,;=:@%\\^`{|}']];
        yield [[null, null, 'bar', '?a=b%2B%20c', null], 'bar?a=b+c', ['a' => 'b+ c']];
        yield [[null, null, 'bar', '?a[b]=c', null], 'bar', ['a' => ['b' => 'c']]];
        yield [[null, null, 'bar', '?a[b[c]=d', null], 'bar?a[b[c]=d', []];
        yield [[null, null, 'bar', '?a[b][c]=dd', null], 'bar?a[b][c]=d&e[f]=g', ['a' => ['b' => ['c' => 'dd']], 'e[f]' => null]];
        yield [[null, null, 'bar', '?a=b&a[b%20c]=d&e%3Df=%E2%9C%93', null], 'bar?a=b', ['a' => ['b c' => 'd'], 'e=f' => '✓']];
        yield [[null, null, 'bar', '?a[b]=2', null], 'bar', ['a[b]' => 1, 'a' => ['b' => 2]]];
        yield [[null, null, 'bar', '?a=b&a=c&d=1&e[]=f&e[]=g', null], 'bar', [['a' => 'b'], ['a' => 'c'], ['d' => true], ['e[]' => 'f'], ['e[]' => 'g']]];
        yield [[null, null, 'bar', '?a=c&a=d&b=b&e=f', null], 'bar?a=a&a=b&b=b&c=c', [['a' => 'c'], ['c' => null], ['a' => 'd'], ['e' => 'f']]];
        yield [[null, null, 'bar', '?a=1&a=3&b=2', null], 'bar', [['a' => 1], ['b' => 2], ['a' => 3]]];
        yield [[null, null, 'bar', '?1=a&1=b', null], 'bar?1=c', [['1' => 'a'], [1 => 'b']]];
        yield [[null, null, 'bar', '?a=b%20c&a=%E2%9C%93&d%3De=f%26g', null], 'bar', [['a' => 'b c'], ['a' => '✓'], ['d=e' => 'f&g']]];
        // IDNA 2008 compliance
        yield [['https:', '//xn--fuball-cta.test', null, null, null], 'https://fußball.test'];
        // a "%" that doesn't start a percent-encoded triplet is a literal one, decoding must not make it start one
        yield [[null, null, '/100%', '?a=%&b=%z', '#%'], '/100%?a=%&b=%z#%'];
        yield [[null, '//a%:b%c@foo', '/', null, null], '//a%:b%c@foo/'];
        yield [[null, null, '/%%32e%%32e/%2%45/%%32E/%%32E', null, null], '/%%32%65%%32%65/%2%45/%%32E/%%32%45'];
        yield [[null, null, '/%25.%2F%25%2f', null, null], '/%25%2E%2F%25%2f'];
    }

    #[TestWith(['http://example.com/a/%%32%65%%32%65/b?%%32%65=%%34%31#%%32%65'])]
    #[TestWith(['http://u%%34%31:p%%34%31@example.com/%2%45%2%65/%%%32%32%65'])]
    #[TestWith(['/%%%%32%35%32%65/%25%32%65/%2525%2e/% %32%65'])]
    public function testParseUrlIsIdempotent(string $url)
    {
        $parsed = self::parseUrl($url);

        $this->assertSame($parsed, self::parseUrl(implode('', $parsed)));
    }

    public function testParseUrlWithStringableQueryPair()
    {
        $value = new class {
            public function __toString(): string
            {
                return 'b c';
            }
        };

        $this->assertSame('?a=b%20c&a=d', self::parseUrl('http://example.com', [['a' => $value], ['a' => 'd']])['query']);
    }

    public function testParseUrlWithBackedEnumQueryPair()
    {
        $this->assertSame('?a=des%20tination&a=d', self::parseUrl('http://example.com', [['a' => QueryValueEnum::Destination], ['a' => 'd']])['query']);
        $this->assertSame('?a=des%20tination', self::parseUrl('http://example.com', ['a' => QueryValueEnum::Destination])['query']);
    }

    #[DataProvider('provideInvalidQueryPairs')]
    public function testParseUrlWithInvalidQueryPairs(array $query)
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid value for option "query": item #1 of the list must be an array with a single name => value entry');

        self::parseUrl('http://example.com', $query);
    }

    public static function provideInvalidQueryPairs(): iterable
    {
        yield [[['a' => 'b'], 'c']];
        yield [[['a' => 'b'], []]];
        yield [[['a' => 'b'], ['c' => 'd', 'e' => 'f']]];
        yield [[['a' => 'b'], ['c', 'd']]];
        yield [[['a' => 'b'], ['c' => ['d']]]];
        yield [[['a' => 'b'], ['c' => new \stdClass()]]];
    }

    #[DataProvider('provideRemoveDotSegments')]
    public function testRemoveDotSegments($expected, $url)
    {
        $this->assertSame($expected, self::removeDotSegments($url));
    }

    public static function provideRemoveDotSegments()
    {
        yield ['', ''];
        yield ['', '.'];
        yield ['', '..'];
        yield ['a', './a'];
        yield ['a', '../a'];
        yield ['/a/b', '/a/./b'];
        yield ['/b/', '/a/../b/.'];
        yield ['/a//b/', '/a///../b/.'];
        yield ['/a/', '/a/b/..'];
        yield ['/a///b', '/a///b'];
        yield ['/', '/.'];
        yield ['/', '/..'];
        yield ['/', 'a/..'];
        yield ['a/c', 'a/b/../c'];
        yield ['/c', '/a/b/../../../c'];
        yield ['/a/.../.b/c./', '/a/.../.b/c./.'];
    }

    public function testRemoveDotSegmentsOfLongPaths()
    {
        $start = microtime(true);

        $this->assertSame($path = '/a'.str_repeat('/', 200000), self::removeDotSegments($path));
        $this->assertSame('/a/', self::removeDotSegments('/a'.str_repeat('/.', 100000)));
        $this->assertSame('/', self::removeDotSegments(str_repeat('/a', 100000).str_repeat('/..', 100000)));
        $this->assertSame('a', self::removeDotSegments(str_repeat('../', 100000).'a'));

        $this->assertLessThan(4, microtime(true) - $start);
    }

    public function testAuthBearerOption()
    {
        [, $options] = self::prepareRequest('POST', 'http://example.com', ['auth_bearer' => 'foobar'], HttpClientInterface::OPTIONS_DEFAULTS);
        $this->assertSame(['Accept: */*', 'Authorization: Bearer foobar'], $options['headers']);
        $this->assertSame(['Authorization: Bearer foobar'], $options['normalized_headers']['authorization']);
    }

    public function testInvalidAuthBearerOption()
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Option "auth_bearer" must be a string, "stdClass" given.');
        self::prepareRequest('POST', 'http://example.com', ['auth_bearer' => new \stdClass()], HttpClientInterface::OPTIONS_DEFAULTS);
    }

    public function testInvalidAuthBearerValue()
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid character found in option "auth_bearer".');
        self::prepareRequest('POST', 'http://example.com', ['auth_bearer' => "a\nb"], HttpClientInterface::OPTIONS_DEFAULTS);
    }

    public static function provideInvalidHeaderValues()
    {
        yield [['Authorization' => "Bearer secret\n"]];
        yield [['Authorization' => ["Bearer secret\r"]]];
        yield [["Authorization: Bearer secret\0"]];
    }

    #[DataProvider('provideInvalidHeaderValues')]
    public function testInvalidHeaderValue(array $headers)
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid value for header "Authorization": CR/LF/NUL found.');
        self::prepareRequest('GET', 'http://example.com', ['headers' => $headers], HttpClientInterface::OPTIONS_DEFAULTS);
    }

    public function testInvalidHeaderName()
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid header name: CR/LF/NUL found.');
        self::prepareRequest('GET', 'http://example.com', ['headers' => ["X-Foo\nsecret" => 'bar']], HttpClientInterface::OPTIONS_DEFAULTS);
    }

    public function testSetAuthBasicAndBearerOptions()
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Define either the "auth_basic" or the "auth_bearer" option, setting both is not supported.');
        self::prepareRequest('POST', 'http://example.com', ['auth_bearer' => 'foo', 'auth_basic' => 'foo:bar'], HttpClientInterface::OPTIONS_DEFAULTS);
    }

    public function testNullAuthNtlmOptionWithoutNtlmSupport()
    {
        [, $options] = self::prepareRequest('GET', 'http://example.com', ['auth_ntlm' => null], HttpClientInterface::OPTIONS_DEFAULTS);
        $this->assertNull($options['auth_ntlm']);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Option "auth_ntlm" is not supported by');
        self::prepareRequest('GET', 'http://example.com', ['auth_ntlm' => 'foo:bar'], HttpClientInterface::OPTIONS_DEFAULTS);
    }

    public function testSetJSONAndBodyOptions()
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Define either the "json" or the "body" option, setting both is not supported');
        self::prepareRequest('POST', 'http://example.com', ['json' => ['foo' => 'bar'], 'body' => '<html/>'], HttpClientInterface::OPTIONS_DEFAULTS);
    }

    public static function providePrepareAuthBasic()
    {
        yield ['foo:bar', 'Zm9vOmJhcg=='];
        yield [['foo', 'bar'], 'Zm9vOmJhcg=='];
        yield ['foo', 'Zm9v'];
        yield [['foo'], 'Zm9v'];
    }

    #[DataProvider('providePrepareAuthBasic')]
    public function testPrepareAuthBasic($arg, $result)
    {
        [, $options] = $this->prepareRequest('POST', 'http://example.com', ['auth_basic' => $arg], HttpClientInterface::OPTIONS_DEFAULTS);
        $this->assertSame('Authorization: Basic '.$result, $options['normalized_headers']['authorization'][0]);
    }

    public function testPrepareRequestMovesUserinfoToAuthBasic()
    {
        [$url, $options] = self::prepareRequest('GET', 'http://foo:bar%3Dbar@example.com/', ['proxy' => 'http://user:pass@proxy.example:3128'], HttpClientInterface::OPTIONS_DEFAULTS);
        $this->assertSame('http://example.com/', implode('', $url));
        $this->assertSame(['Authorization: Basic '.base64_encode('foo:bar=bar')], $options['normalized_headers']['authorization']);
        $this->assertContains('Authorization: Basic '.base64_encode('foo:bar=bar'), $options['headers']);
        $this->assertSame('http://user:pass@proxy.example:3128', $options['proxy']);

        [$url, $options] = self::prepareRequest('GET', 'http://foo@example.com/', [], HttpClientInterface::OPTIONS_DEFAULTS);
        $this->assertSame('http://example.com/', implode('', $url));
        $this->assertSame(['Authorization: Basic '.base64_encode('foo:')], $options['normalized_headers']['authorization']);

        [, $defaults] = self::prepareRequest(null, null, ['base_uri' => 'http://foo:bar@example.com/api/'], HttpClientInterface::OPTIONS_DEFAULTS);
        [$url, $options] = self::prepareRequest('GET', 'users', [], $defaults);
        $this->assertSame('http://example.com/api/users', implode('', $url));
        $this->assertSame(['Authorization: Basic '.base64_encode('foo:bar')], $options['normalized_headers']['authorization']);

        [$url, $options] = self::prepareRequest('GET', 'http://foo:bar@example.com/', ['auth_basic' => 'baz:qux'], HttpClientInterface::OPTIONS_DEFAULTS);
        $this->assertSame('http://example.com/', implode('', $url));
        $this->assertSame(['Authorization: Basic '.base64_encode('baz:qux')], $options['normalized_headers']['authorization']);

        [$url, $options] = self::prepareRequest('GET', 'http://foo:bar@example.com/', ['auth_bearer' => 'baz'], HttpClientInterface::OPTIONS_DEFAULTS);
        $this->assertSame('http://example.com/', implode('', $url));
        $this->assertSame(['Authorization: Bearer baz'], $options['normalized_headers']['authorization']);

        [$url, $options] = self::prepareRequest('GET', 'http://foo:bar@example.com/', ['headers' => ['Authorization' => 'Custom baz']], HttpClientInterface::OPTIONS_DEFAULTS);
        $this->assertSame('http://example.com/', implode('', $url));
        $this->assertSame(['Authorization: Custom baz'], $options['normalized_headers']['authorization']);

        [$url, $options] = self::prepareRequest('GET', 'http://foo:bar@example.com/', ['auth_ntlm' => 'baz:qux'], HttpClientInterface::OPTIONS_DEFAULTS, true);
        $this->assertSame('http://example.com/', implode('', $url));
        $this->assertArrayNotHasKey('authorization', $options['normalized_headers']);
    }

    #[IgnoreDeprecations]
    #[Group('legacy')]
    #[DataProvider('provideDefaultCredentials')]
    public function testDefaultCredentialsSentToAnotherOrigin(array $credentials, string $names)
    {
        [, $defaults] = self::prepareRequest(null, null, $credentials + ['base_uri' => 'https://example.com/api/'], HttpClientInterface::OPTIONS_DEFAULTS + ['auth_ntlm' => null]);

        $this->expectUserDeprecationMessage(\sprintf('Since symfony/http-client 8.3: Sending credentials from the default options (%s) to "https://other.example.com" is deprecated, as it\'s not the origin of the default "base_uri" option ("https://example.com"). They won\'t be sent in 9.0: set "base_uri" to the origin they belong to (absolute URLs keep working), pass them as options of the request, or use "Symfony\Component\HttpClient\ScopingHttpClient::forBaseUris()".', $names));

        self::prepareRequest('GET', 'https://other.example.com/api/', [], $defaults);
    }

    #[IgnoreDeprecations]
    #[Group('legacy')]
    #[DataProvider('provideDefaultCredentials')]
    public function testDefaultCredentialsSentWithoutBaseUri(array $credentials, string $names)
    {
        [, $defaults] = self::prepareRequest(null, null, $credentials, HttpClientInterface::OPTIONS_DEFAULTS + ['auth_ntlm' => null]);

        $this->expectUserDeprecationMessage(\sprintf('Since symfony/http-client 8.3: Sending credentials from the default options (%s) to "https://example.com" without a default "base_uri" option is deprecated. They won\'t be sent in 9.0: set "base_uri" to the origin they belong to (absolute URLs keep working), pass them as options of the request, or use "Symfony\Component\HttpClient\ScopingHttpClient::forBaseUris()".', $names));

        self::prepareRequest('GET', 'https://example.com/', [], $defaults);
    }

    public static function provideDefaultCredentials(): iterable
    {
        yield [['auth_basic' => ['foo', 'bar']], '"auth_basic"'];
        yield [['auth_bearer' => 'foo'], '"auth_bearer"'];
        yield [['auth_ntlm' => 'foo:bar'], '"auth_ntlm"'];
        yield [['headers' => ['Authorization' => 'Custom foo']], '"Authorization" header'];
        yield [['headers' => ['Cookie' => 'foo=bar']], '"Cookie" header'];
        yield [['auth_bearer' => 'foo', 'headers' => ['cookie: foo=bar']], '"Cookie" header, "auth_bearer"'];
        yield [['auth_bearer' => 'foo', 'headers' => ['Authorization' => 'Custom foo']], '"Authorization" header'];
    }

    #[IgnoreDeprecations]
    #[Group('legacy')]
    public function testPerRequestBaseUriDoesNotBindDefaultCredentials()
    {
        [, $defaults] = self::prepareRequest(null, null, ['base_uri' => 'https://example.com/', 'auth_bearer' => 'foo'], HttpClientInterface::OPTIONS_DEFAULTS);

        $this->expectUserDeprecationMessage('Since symfony/http-client 8.3: Sending credentials from the default options ("auth_bearer") to "https://other.example.com" is deprecated, as it\'s not the origin of the default "base_uri" option ("https://example.com"). They won\'t be sent in 9.0: set "base_uri" to the origin they belong to (absolute URLs keep working), pass them as options of the request, or use "Symfony\Component\HttpClient\ScopingHttpClient::forBaseUris()".');

        self::prepareRequest('GET', 'foo', ['base_uri' => 'https://other.example.com/'], $defaults);
    }

    #[DataProvider('provideUrlsOnTheOriginOfTheBaseUri')]
    public function testDefaultCredentialsSentToTheOriginOfTheBaseUri(string $baseUri, string $url, string $expectedUrl)
    {
        [, $defaults] = self::prepareRequest(null, null, ['base_uri' => $baseUri, 'auth_bearer' => 'foo', 'headers' => ['Cookie' => 'foo=bar']], HttpClientInterface::OPTIONS_DEFAULTS);

        [$url, $options] = self::prepareRequest('GET', $url, [], $defaults);

        $this->assertSame($expectedUrl, implode('', $url));
        $this->assertSame(['Authorization: Bearer foo'], $options['normalized_headers']['authorization']);
        $this->assertSame(['Cookie: foo=bar'], $options['normalized_headers']['cookie']);
    }

    public static function provideUrlsOnTheOriginOfTheBaseUri(): iterable
    {
        yield ['https://example.com/api/', 'users', 'https://example.com/api/users'];
        yield ['https://example.com/api/', '/users', 'https://example.com/users'];
        yield ['https://example.com/api/', '//example.com/users', 'https://example.com/users'];
        yield ['https://example.com/api/', 'https://example.com/users', 'https://example.com/users'];
        yield ['https://example.com/api/', 'https://EXAMPLE.com:443/users', 'https://example.com/users'];
        yield ['https://Example.com:443/api/', 'https://example.com/users', 'https://example.com/users'];
        yield ['https://user:pass@example.com/api/', 'https://example.com/users', 'https://example.com/users'];
        yield ['http://example.com:8080/api/', 'http://example.com:8080/users', 'http://example.com:8080/users'];
    }

    public function testCredentialsGivenPerRequest()
    {
        [, $options] = self::prepareRequest('GET', 'https://example.com/', ['auth_bearer' => 'foo', 'headers' => ['Cookie' => 'foo=bar']], HttpClientInterface::OPTIONS_DEFAULTS);
        $this->assertSame(['Authorization: Bearer foo'], $options['normalized_headers']['authorization']);

        [, $defaults] = self::prepareRequest(null, null, ['auth_basic' => 'foo:bar', 'auth_ntlm' => 'foo:bar', 'headers' => ['Cookie' => 'foo=bar']], HttpClientInterface::OPTIONS_DEFAULTS + ['auth_ntlm' => null]);

        [, $options] = self::prepareRequest('GET', 'https://example.com/', ['auth_basic' => 'bar:baz', 'auth_ntlm' => 'bar:baz', 'headers' => ['Cookie' => 'bar=baz']], $defaults);
        $this->assertSame(['Authorization: Basic '.base64_encode('bar:baz')], $options['normalized_headers']['authorization']);
        $this->assertSame(['Cookie: bar=baz'], $options['normalized_headers']['cookie']);
        $this->assertSame('bar:baz', $options['auth_ntlm']);

        [, $options] = self::prepareRequest('GET', 'https://example.com/', ['headers' => ['Authorization' => 'Bearer bar', 'Cookie' => []], 'auth_ntlm' => null], $defaults);
        $this->assertSame(['Authorization: Bearer bar'], $options['normalized_headers']['authorization']);
        $this->assertSame([], $options['normalized_headers']['cookie']);
        $this->assertNull($options['auth_ntlm']);

        [, $options] = self::prepareRequest('GET', 'https://example.com/', ['extra' => ['skip_default_credentials' => true]], $defaults);
        $this->assertSame([], $options['normalized_headers']['authorization']);
        $this->assertSame([], $options['normalized_headers']['cookie']);
        $this->assertNull($options['auth_ntlm']);
    }

    public static function provideFingerprints()
    {
        foreach (['md5', 'sha1', 'sha256'] as $algo) {
            $hash = hash($algo, $algo);
            yield [$hash, [$algo => $hash]];
        }

        yield ['AAAA:BBBB:CCCC:DDDD:EEEE:FFFF:GGGG:HHHH:IIII:JJJJ:KKKK', ['pin-sha256' => ['AAAABBBBCCCCDDDDEEEEFFFFGGGGHHHHIIIIJJJJKKKK']]];
    }

    #[DataProvider('provideFingerprints')]
    public function testNormalizePeerFingerprint($fingerprint, $expected)
    {
        self::assertSame($expected, $this->normalizePeerFingerprint($fingerprint));
    }

    public function testNormalizePeerFingerprintException()
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Cannot auto-detect fingerprint algorithm for "foo".');
        $this->normalizePeerFingerprint('foo');
    }

    public function testNormalizePeerFingerprintTypeException()
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Option "peer_fingerprint" must be string or array, "stdClass" given.');
        $fingerprint = new \stdClass();

        $this->normalizePeerFingerprint($fingerprint);
    }

    #[DataProvider('provideProxyUrlFromEnvironment')]
    public function testProxyUrlFromEnvironment(?string $expected, string $scheme, array $server, array $env, array $getenv = [])
    {
        $backup = [];

        foreach (['http_proxy', 'HTTP_PROXY', 'https_proxy', 'HTTPS_PROXY', 'all_proxy', 'ALL_PROXY'] as $name) {
            $backup[$name] = [$_SERVER[$name] ?? null, $_ENV[$name] ?? null, getenv($name, true)];
            unset($_SERVER[$name], $_ENV[$name]);
            putenv($name);
        }

        try {
            foreach ($server as $name => $value) {
                $_SERVER[$name] = $value;
            }
            foreach ($env as $name => $value) {
                $_ENV[$name] = $value;
            }
            foreach ($getenv as $name => $value) {
                putenv($name.'='.$value);
            }

            $this->assertSame($expected, self::getProxyUrl(null, ['scheme' => $scheme]));
        } finally {
            foreach ($backup as $name => [$serverValue, $envValue, $getenvValue]) {
                unset($_SERVER[$name], $_ENV[$name]);

                if (null !== $serverValue) {
                    $_SERVER[$name] = $serverValue;
                }
                if (null !== $envValue) {
                    $_ENV[$name] = $envValue;
                }

                false === $getenvValue ? putenv($name) : putenv($name.'='.$getenvValue);
            }
        }
    }

    public static function provideProxyUrlFromEnvironment(): iterable
    {
        yield 'HTTP_PROXY only in $_SERVER' => [null, 'http:', ['HTTP_PROXY' => 'http://header.example:3128'], []];
        yield 'HTTP_PROXY only in $_SERVER, https' => [null, 'https:', ['HTTP_PROXY' => 'http://header.example:3128'], []];
        yield 'HTTP_PROXY from getenv()' => ['http://env.example:3128', 'http:', [], [], ['HTTP_PROXY' => 'http://env.example:3128']];
        yield 'HTTP_PROXY from getenv(), https' => ['http://env.example:3128', 'https:', [], [], ['HTTP_PROXY' => 'http://env.example:3128']];
        yield 'HTTP_PROXY from $_ENV' => ['http://env.example:3128', 'http:', [], ['HTTP_PROXY' => 'http://env.example:3128']];
        yield 'HTTP_PROXY from getenv() over $_SERVER' => ['http://env.example:3128', 'http:', ['HTTP_PROXY' => 'http://header.example:3128'], [], ['HTTP_PROXY' => 'http://env.example:3128']];
        yield 'http_proxy' => ['http://lower.example:3128', 'http:', ['http_proxy' => 'http://lower.example:3128'], []];
        yield 'http_proxy over HTTP_PROXY' => ['http://lower.example:3128', 'http:', ['http_proxy' => 'http://lower.example:3128'], [], ['HTTP_PROXY' => 'http://env.example:3128']];
        yield 'https_proxy' => ['http://secure.example:3128', 'https:', ['https_proxy' => 'http://secure.example:3128'], []];
        yield 'HTTPS_PROXY' => ['http://secure.example:3128', 'https:', ['HTTPS_PROXY' => 'http://secure.example:3128'], []];
        yield 'https_proxy is not used for http' => [null, 'http:', ['https_proxy' => 'http://secure.example:3128'], []];
        yield 'all_proxy' => ['http://all.example:3128', 'http:', ['all_proxy' => 'http://all.example:3128'], []];
        yield 'ALL_PROXY' => ['http://all.example:3128', 'https:', ['ALL_PROXY' => 'http://all.example:3128'], []];
        yield 'all_proxy when HTTP_PROXY is only in $_SERVER' => ['http://all.example:3128', 'http:', ['all_proxy' => 'http://all.example:3128', 'HTTP_PROXY' => 'http://header.example:3128'], []];
    }

    public function testHttpProxyIsIgnoredOnOtherSapis()
    {
        $finder = new PhpExecutableFinder();
        $env = ['HTTP_PROXY' => 'http://env.example:3128', 'http_proxy' => false, 'https_proxy' => false, 'HTTPS_PROXY' => false, 'all_proxy' => false, 'ALL_PROXY' => false];
        $process = new Process(array_merge([$finder->find(false)], $finder->findArguments(), ['-dopcache.enable=0', '-dvariables_order=EGPCS', '-S', '127.0.0.1:'.self::port(8098)]), __DIR__.'/Fixtures/proxy-url', $env);
        $process->start();

        try {
            do {
                usleep(50000);
            } while ($process->isRunning() && !@fopen('http://127.0.0.1:'.self::port(8098), 'r'));

            $context = stream_context_create(['http' => ['header' => 'Proxy: http://header.example:3128']]);

            $this->assertSame('{"sapi":"cli-server","http":null,"https":null}', file_get_contents('http://127.0.0.1:'.self::port(8098).'/', false, $context));
        } finally {
            $process->stop();
        }
    }
}
