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

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\IgnoreDeprecations;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpFoundation\Exception\ExpiredSignedUriException;
use Symfony\Component\HttpFoundation\Exception\LogicException;
use Symfony\Component\HttpFoundation\Exception\UnsignedUriException;
use Symfony\Component\HttpFoundation\Exception\UnverifiedSignedUriException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\UriSigner;

#[Group('time-sensitive')]
class UriSignerTest extends TestCase
{
    public function testSign()
    {
        $signer = new UriSigner('foobar');

        $this->assertStringContainsString('?_expiration=', $signer->sign('http://example.com/foo', 1));
        $this->assertStringContainsString('&_hash=', $signer->sign('http://example.com/foo', 1));
        $this->assertStringContainsString('?_expiration=', $signer->sign('http://example.com/foo?foo=bar', 1));
        $this->assertStringContainsString('&_hash=', $signer->sign('http://example.com/foo?foo=bar', 1));
        $this->assertStringContainsString('&foo=', $signer->sign('http://example.com/foo?foo=bar', 1));
    }

    #[Group('legacy')]
    #[IgnoreDeprecations]
    public function testSignWithoutExpiration()
    {
        $signer = new UriSigner('foobar');

        $this->assertStringContainsString('?_hash=', $signer->sign('http://example.com/foo'));
        $this->assertStringContainsString('?_hash=', $signer->sign('http://example.com/foo?foo=bar'));
        $this->assertStringContainsString('&foo=', $signer->sign('http://example.com/foo?foo=bar'));
    }

    public function testCheckWithExpirationAtTheUnixEpoch()
    {
        $signer = new UriSigner('foobar');

        // "0" is a real expiration date, not the absence of one
        $this->assertFalse($signer->check($signer->sign('http://example.com/foo', 0)));
        $this->assertFalse($signer->check($signer->sign('http://example.com/foo', \DateTimeImmutable::createFromTimestamp(0))));
    }

    public function testSignPreservesNetworkPath()
    {
        $signer = new UriSigner('foobar');
        $signed = $signer->sign('//example.com/foo?foo=bar', new \DateTimeImmutable('2099-01-01 00:00:00'));

        $this->assertStringStartsWith('//example.com/foo?', $signed);
        $this->assertTrue($signer->check($signed));
    }

    public function testCheck()
    {
        $signer = new UriSigner('foobar');

        $this->assertFalse($signer->check('http://example.com/foo'));
        $this->assertFalse($signer->check('http://example.com/foo?_hash=foo'));
        $this->assertFalse($signer->check('http://example.com/foo?foo=bar&_hash=foo'));
        $this->assertFalse($signer->check('http://example.com/foo?foo=bar&_hash=foo&bar=foo'));

        $this->assertFalse($signer->check('http://example.com/foo?_expiration=4070908800'));
        $this->assertFalse($signer->check('http://example.com/foo?_expiration=4070908800?_hash=foo'));
        $this->assertFalse($signer->check('http://example.com/foo?_expiration=4070908800&foo=bar&_hash=foo'));
        $this->assertFalse($signer->check('http://example.com/foo?_expiration=4070908800&foo=bar&_hash=foo&bar=foo'));

        $this->assertTrue($signer->check($signer->sign('http://example.com/foo', new \DateTimeImmutable('2099-01-01 00:00:00'))));
        $this->assertTrue($signer->check($signer->sign('http://example.com/foo?foo=bar', new \DateTimeImmutable('2099-01-01 00:00:00'))));
        $this->assertTrue($signer->check($signer->sign('http://example.com/foo?foo=bar&0=integer', new \DateTimeImmutable('2099-01-01 00:00:00'))));

        $this->assertSame($signer->sign('http://example.com/foo?foo=bar&bar=foo', 1), $signer->sign('http://example.com/foo?bar=foo&foo=bar', 1));
    }

    #[Group('legacy')]
    #[IgnoreDeprecations]
    public function testCheckWithoutExpiration()
    {
        $signer = new UriSigner('foobar');

        $this->assertTrue($signer->check($signer->sign('http://example.com/foo')));
        $this->assertTrue($signer->check($signer->sign('http://example.com/foo?foo=bar')));
        $this->assertTrue($signer->check($signer->sign('http://example.com/foo?foo=bar&0=integer')));

        $this->assertSame($signer->sign('http://example.com/foo?foo=bar&bar=foo'), $signer->sign('http://example.com/foo?bar=foo&foo=bar'));
    }

    public function testCheckDoesNotWarnAboutKeysNestedBeyondMaxInputNestingLevel()
    {
        $signer = new UriSigner('foobar');
        $uri = 'http://example.com/foo?a'.str_repeat('[b]', (int) \ini_get('max_input_nesting_level') + 1).'=1&x=2';

        // parse_str() only warns when display_errors is off, which is the case in production
        $displayErrors = ini_set('display_errors', '0');
        // PHPUnit 10+ leaves E_WARNING out of error_reporting() while a test runs
        $errorReporting = error_reporting(-1);
        $warnings = [];
        set_error_handler(static function (int $type, string $message) use (&$warnings): bool {
            if (!(error_reporting() & $type)) {
                return false;
            }

            $warnings[] = $message;

            return true;
        });

        try {
            $result = $signer->check($uri);
        } finally {
            restore_error_handler();
            error_reporting($errorReporting);
            ini_set('display_errors', $displayErrors);
        }

        $this->assertSame([], $warnings);
        $this->assertFalse($result);
    }

    #[DataProvider('provideUrisWithZeroComponents')]
    public function testSignKeepsZeroComponents(string $uri, string $expectedFormat)
    {
        $signer = new UriSigner('foobar');
        $signed = $signer->sign($uri, new \DateTimeImmutable('2099-01-01 00:00:00'));

        $this->assertStringMatchesFormat($expectedFormat, $signed);
        $this->assertTrue($signer->check($signed));
    }

    public static function provideUrisWithZeroComponents(): iterable
    {
        yield 'user' => ['http://0@example.com/', 'http://0@example.com/?_expiration=%d&_hash=%s'];
        yield 'user and pass' => ['http://0:0@example.com/', 'http://0:0@example.com/?_expiration=%d&_hash=%s'];
        yield 'pass' => ['http://:0@example.com/', 'http://:0@example.com/?_expiration=%d&_hash=%s'];
        yield 'host' => ['http://0/', 'http://0/?_expiration=%d&_hash=%s'];
        yield 'port' => ['http://example.com:0/', 'http://example.com:0/?_expiration=%d&_hash=%s'];
        yield 'path' => ['http://example.com/0', 'http://example.com/0?_expiration=%d&_hash=%s'];
        yield 'query' => ['http://example.com/?0', 'http://example.com/?0=&_expiration=%d&_hash=%s'];
        yield 'fragment' => ['http://example.com/#0', 'http://example.com/?_expiration=%d&_hash=%s#0'];
    }

    public function testCheckWithNonStringHash()
    {
        $signer = new UriSigner('foobar');

        $this->assertFalse($signer->check('http://example.com/foo?_hash[]=y'));
        $this->assertFalse($signer->check('http://example.com/foo?_hash[k]=y'));
        $this->assertFalse($signer->check('http://example.com/foo?foo=bar&_hash[]='));
    }

    public function testCheckRequestWithNonStringHash()
    {
        $signer = new UriSigner('foobar');

        $this->assertFalse($signer->checkRequest(Request::create('http://example.com/foo?_path=x&_hash[]=y')));
        $this->assertFalse($signer->checkRequest(Request::create('http://example.com/foo?_hash[k]=y')));
    }

    #[DataProvider('provideControlCharacters')]
    public function testCheckRejectsAControlCharacterInAParameterName(string $byte)
    {
        $signer = new UriSigner('foobar');
        $signed = $signer->sign('http://example.com/foo?user_id=1', new \DateTimeImmutable('2099-01-01 00:00:00'));

        $queryString = 'user_id=2&'.str_replace('user_id=1', 'user'.$byte.'id=1', parse_url($signed, \PHP_URL_QUERY));
        parse_str($queryString, $query);
        $request = new Request($query, [], [], [], [], ['HTTP_HOST' => 'example.com', 'SERVER_PORT' => 80, 'REQUEST_URI' => '/foo?'.$queryString, 'QUERY_STRING' => $queryString]);

        $this->assertSame('2', $request->query->get('user_id'));
        $this->assertFalse($signer->check('http://example.com/foo?'.$queryString));
        $this->assertFalse($signer->checkRequest($request));
    }

    public static function provideControlCharacters(): iterable
    {
        yield ["\x01"];
        yield ["\x09"];
        yield ["\x1F"];
        yield ["\x7F"];
    }

    public function testCheckRejectsAControlCharacterInThePath()
    {
        $signer = new UriSigner('foobar');
        $signed = $signer->sign('http://example.com/files/a_b', new \DateTimeImmutable('2099-01-01 00:00:00'));

        $this->assertTrue($signer->check($signed));
        $this->assertFalse($signer->check(str_replace('a_b', "a\x01b", $signed)));
    }

    public function testCheckRejectsAByteRewrittenByParseUrlAfterCOnlyLocaleChange()
    {
        if (!class_exists(\FFI::class)) {
            $this->markTestSkipped('FFI is required to change the C locale without updating PCRE.');
        }

        try {
            $libc = \FFI::cdef('char *setlocale(int, const char*);', 'libc.so.6');
        } catch (\Throwable $e) {
            $this->markTestSkipped('The C locale cannot be changed through FFI.');
        }

        $previousLocale = setlocale(\LC_CTYPE, 0);
        setlocale(\LC_CTYPE, 'C');
        $signer = new UriSigner('foobar');
        $signed = $signer->sign('http://example.com/foo?user_id=1', new \DateTimeImmutable('2099-01-01 00:00:00'));

        try {
            if (null === ($locale = $libc->setlocale(\LC_CTYPE, 'fr_FR.ISO-8859-1')) || \FFI::isNull($locale)) {
                $this->markTestSkipped('A single-byte locale is required.');
            }
            if ('x_' !== parse_url('?x'."\x85", \PHP_URL_QUERY)) {
                $this->markTestSkipped('This locale does not classify the byte as a control character.');
            }

            $query = 'user_id=2&'.str_replace('user_id=1', 'user'."\x85".'id=1', parse_url($signed, \PHP_URL_QUERY));
            parse_str($query, $params);

            $this->assertSame('2', $params['user_id']);
            $this->assertFalse($signer->check('http://example.com/foo?'.$query));
        } finally {
            setlocale(\LC_CTYPE, $previousLocale);
        }
    }

    public function testCheckRejectsAParameterNameAlias()
    {
        $signer = new UriSigner('foobar');
        $signed = $signer->sign('http://example.com/unsubscribe?user_id=1', new \DateTimeImmutable('2099-01-01 00:00:00'));

        foreach (['user.id=2', 'user%20id=2', 'user+id=2', 'user%5Bid=2', 'user%2Eid=2'] as $alias) {
            $this->assertFalse($signer->check($signed.'&'.$alias), $alias);
        }

        $this->assertFalse($signer->check(str_replace('_hash=', '.hash=x&_hash=', $signed)));
        $this->assertTrue($signer->check($signed));
    }

    #[DataProvider('provideUnsignedPairs')]
    public function testCheckRejectsAPairThatIsNotSigned(string $pair)
    {
        $signer = new UriSigner('foobar');
        $signed = $signer->sign('http://example.com/foo?foo=bar&ids[]=1', new \DateTimeImmutable('2099-01-01 00:00:00'));

        $this->assertFalse($signer->check(str_replace('?', '?'.$pair.'&', $signed)));
        $this->assertFalse($signer->checkRequest(Request::create(str_replace('?', '?'.$pair.'&', $signed))));
    }

    public static function provideUnsignedPairs()
    {
        return [
            // PHP ignores these pairs
            'value without name' => ['=x'],
            'name that starts with a bracket' => ['[x]=1'],
            'space' => ['+'],
            'encoded space' => ['%20'],
            'name after a NUL byte' => ['%00x=1'],
            // PHP lets the signed pair replace these ones
            'duplicated key' => ['foo=baz'],
            'duplicated hash' => ['_hash=x'],
            'duplicated expiration' => ['_expiration=1'],
            'duplicated key of an array' => ['ids=2'],
        ];
    }

    #[DataProvider('provideIgnoredPairs')]
    public function testCheckRejectsPairsPastMaxInputVars(string $pair)
    {
        $signer = new UriSigner('foobar');
        $signed = $signer->sign('http://example.com/foo?foo=bar', new \DateTimeImmutable('2099-01-01 00:00:00'));

        // PHP stops reading after max_input_vars pairs, the ones it ignores included
        $uri = $signed.str_repeat('&'.$pair, (int) \ini_get('max_input_vars')).'&admin=1';

        $this->assertFalse($signer->check($uri));
    }

    public static function provideIgnoredPairs()
    {
        return [
            'value without name' => ['=x'],
            'name that starts with a bracket' => ['[x]=1'],
        ];
    }

    public function testCheckRequestRejectsPairsPastMaxInputVarsWhenTheRequestIsCreatedFromAUri()
    {
        $signer = new UriSigner('foobar');
        $signed = $signer->sign('http://example.com/_fragment?_path=_controller%3Dfoo', new \DateTimeImmutable('2099-01-01 00:00:00'));

        // Request::create() decodes HTML entities before it parses the query: "&lt;" extends the last
        // value that PHP reads, while it starts one more pair in the query string that is checked
        $ignored = str_repeat('=&', (int) \ini_get('max_input_vars') - 1 - substr_count($signed, '&'));
        $request = Request::create(str_replace('?', '?'.$ignored, $signed).'&lt;%26_controller%3Dbar');

        $this->assertSame('_controller=foo<&_controller=bar', $request->query->get('_path'));
        $this->assertFalse($signer->checkRequest($request));
    }

    #[DataProvider('provideUrisToSign')]
    public function testCheckAcceptsWhatSignReturns(string $uri)
    {
        $signer = new UriSigner('foobar');
        $signed = $signer->sign($uri, new \DateTimeImmutable('2099-01-01 00:00:00'));

        $this->assertTrue($signer->check($signed));
        $this->assertTrue($signer->checkRequest(Request::create($signed)));
    }

    public static function provideUrisToSign()
    {
        return [
            'no query' => ['http://example.com/foo'],
            'array parameters' => ['http://example.com/foo?a[z]=1&a[b]=2&ids[]=3&ids[]=1&f[a][b][]=c'],
            'empty values' => ['http://example.com/foo?foo=&bar&baz[]='],
            'duplicated keys' => ['http://example.com/foo?foo=1&foo=2&bar[k]=1&bar=2'],
            'pairs that PHP ignores' => ['http://example.com/foo?=x&[x]=1&+&%00x=1&foo=bar&&'],
            'names that PHP rewrites' => ['http://example.com/foo?foo.bar=1&foo+baz=2&a[b=3'],
            'encoded names and values' => ['http://example.com/foo?a%26b=c%3Dd&e=f%20g+h&%C3%A9=%E2%9C%93'],
        ];
    }

    public function testCheckAcceptsAFragmentThatHoldsPairs()
    {
        $signer = new UriSigner('foobar');

        $this->assertTrue($signer->check($signer->sign('http://example.com/foo?foo=bar#baz=1&baz=2&=x', new \DateTimeImmutable('2099-01-01 00:00:00'))));
    }

    public function testCheckWithDifferentArgSeparator()
    {
        $oldArgSeparatorOutputValue = ini_set('arg_separator.output', '&amp;');

        try {
            $signer = new UriSigner('foobar');

            $this->assertSame(
                'http://example.com/foo?_expiration=2145916800&_hash=xLhnPMzV3KqqHaaUffBUJvtRDAZ4_Z9Y8Sw-gmS-82Q&baz=bay&foo=bar',
                $signer->sign('http://example.com/foo?foo=bar&baz=bay', new \DateTimeImmutable('2038-01-01 00:00:00', new \DateTimeZone('UTC')))
            );
            $this->assertTrue($signer->check($signer->sign('http://example.com/foo?foo=bar&baz=bay', new \DateTimeImmutable('2099-01-01 00:00:00'))));
        } finally {
            ini_set('arg_separator.output', $oldArgSeparatorOutputValue);
        }
    }

    #[Group('legacy')]
    #[IgnoreDeprecations]
    public function testCheckWithDifferentArgSeparatorWithoutExpiration()
    {
        $oldArgSeparatorOutputValue = ini_set('arg_separator.output', '&amp;');

        try {
            $signer = new UriSigner('foobar');

            $this->assertSame(
                'http://example.com/foo?_hash=rIOcC_F3DoEGo_vnESjSp7uU9zA9S_-OLhxgMexoPUM&baz=bay&foo=bar',
                $signer->sign('http://example.com/foo?foo=bar&baz=bay')
            );
            $this->assertTrue($signer->check($signer->sign('http://example.com/foo?foo=bar&baz=bay')));
        } finally {
            ini_set('arg_separator.output', $oldArgSeparatorOutputValue);
        }
    }

    public function testCheckWithRequest()
    {
        $signer = new UriSigner('foobar');

        $this->assertTrue($signer->checkRequest(Request::create($signer->sign('http://example.com/foo', new \DateTimeImmutable('2099-01-01 00:00:00')))));
        $this->assertTrue($signer->checkRequest(Request::create($signer->sign('http://example.com/foo?foo=bar', new \DateTimeImmutable('2099-01-01 00:00:00')))));
        $this->assertTrue($signer->checkRequest(Request::create($signer->sign('http://example.com/foo?foo=bar&0=integer', new \DateTimeImmutable('2099-01-01 00:00:00')))));
    }

    #[Group('legacy')]
    #[IgnoreDeprecations]
    public function testCheckWithRequestWithoutExpiration()
    {
        $signer = new UriSigner('foobar');

        $this->assertTrue($signer->checkRequest(Request::create($signer->sign('http://example.com/foo'))));
        $this->assertTrue($signer->checkRequest(Request::create($signer->sign('http://example.com/foo?foo=bar'))));
        $this->assertTrue($signer->checkRequest(Request::create($signer->sign('http://example.com/foo?foo=bar&0=integer'))));
    }

    public function testCheckWithDifferentParameter()
    {
        $signer = new UriSigner('foobar', 'qux', 'abc');

        $this->assertSame(
            'http://example.com/foo?abc=2145916800&baz=bay&foo=bar&qux=kE4rK2MzeiwrYAKy-_GKvKA6bnzqCbACBdpC3yGnPVU',
            $signer->sign('http://example.com/foo?foo=bar&baz=bay', new \DateTimeImmutable('2038-01-01 00:00:00', new \DateTimeZone('UTC')))
        );
        $this->assertTrue($signer->check($signer->sign('http://example.com/foo?foo=bar&baz=bay', new \DateTimeImmutable('2099-01-01 00:00:00'))));
    }

    #[Group('legacy')]
    #[IgnoreDeprecations]
    public function testCheckWithDifferentParameterWithoutExpiration()
    {
        $signer = new UriSigner('foobar', 'qux', 'abc');

        $this->assertSame(
            'http://example.com/foo?baz=bay&foo=bar&qux=rIOcC_F3DoEGo_vnESjSp7uU9zA9S_-OLhxgMexoPUM',
            $signer->sign('http://example.com/foo?foo=bar&baz=bay')
        );
        $this->assertTrue($signer->check($signer->sign('http://example.com/foo?foo=bar&baz=bay')));
    }

    public function testSignerWorksWithFragments()
    {
        $signer = new UriSigner('foobar');

        $this->assertSame(
            'http://example.com/foo?_expiration=2145916800&_hash=jTdrIE9MJSorNpQmkX6tmOtocxXtHDzIJawcAW4IFYo&bar=foo&foo=bar#foobar',
            $signer->sign('http://example.com/foo?bar=foo&foo=bar#foobar', new \DateTimeImmutable('2038-01-01 00:00:00', new \DateTimeZone('UTC')))
        );

        $this->assertTrue($signer->check($signer->sign('http://example.com/foo?bar=foo&foo=bar#foobar', new \DateTimeImmutable('2099-01-01 00:00:00'))));
    }

    #[Group('legacy')]
    #[IgnoreDeprecations]
    public function testSignerWorksWithFragmentsWithoutExpiration()
    {
        $signer = new UriSigner('foobar');

        $this->assertSame(
            'http://example.com/foo?_hash=EhpAUyEobiM3QTrKxoLOtQq5IsWyWedoXDPqIjzNj5o&bar=foo&foo=bar#foobar',
            $signer->sign('http://example.com/foo?bar=foo&foo=bar#foobar')
        );

        $this->assertTrue($signer->check($signer->sign('http://example.com/foo?bar=foo&foo=bar#foobar')));
    }

    public function testSignWithUriExpiration()
    {
        $signer = new UriSigner('foobar');

        $this->assertSame($signer->sign('http://example.com/foo?foo=bar&bar=foo', new \DateTimeImmutable('2038-01-01 00:00:00', new \DateTimeZone('UTC'))), $signer->sign('http://example.com/foo?bar=foo&foo=bar', 2145916800));
    }

    public function testSignWithDefaultExpiration()
    {
        $clock = new MockClock(new \DateTimeImmutable('2000-01-01 00:00:00', new \DateTimeZone('UTC')));
        $signer = new UriSigner('foobar', clock: $clock, defaultExpiration: new \DateInterval('PT1H'));

        $uri = $signer->sign('http://example.com/foo');
        $this->assertStringContainsString('_expiration=946688400', $uri);
        $this->assertTrue($signer->check($uri));

        $this->assertStringContainsString('_expiration=946684800', $signer->sign('http://example.com/foo', 946684800));
    }

    public function testSignWithDefaultExpirationInSeconds()
    {
        $clock = new MockClock(new \DateTimeImmutable('2000-01-01 00:00:00', new \DateTimeZone('UTC')));
        $signer = new UriSigner('foobar', clock: $clock, defaultExpiration: 3600);

        $uri = $signer->sign('http://example.com/foo');
        $this->assertStringContainsString('_expiration=946688400', $uri);
        $this->assertTrue($signer->check($uri));
    }

    #[Group('legacy')]
    #[IgnoreDeprecations]
    public function testSignWithoutExpirationIsDeprecated()
    {
        $this->expectUserDeprecationMessage('Since symfony/http-foundation 8.2: Not passing an expiration to "Symfony\Component\HttpFoundation\UriSigner::sign()" is deprecated and will be required in 9.0; pass one explicitly, or set a default via the "$defaultExpiration" argument of "Symfony\Component\HttpFoundation\UriSigner::__construct()".');

        (new UriSigner('foobar'))->sign('http://example.com/foo');
    }

    #[Group('legacy')]
    #[IgnoreDeprecations]
    public function testSignWithoutExpirationAndWithReservedHashParameter()
    {
        $signer = new UriSigner('foobar');

        $this->expectException(LogicException::class);

        $signer->sign('http://example.com/foo?_hash=bar');
    }

    #[Group('legacy')]
    #[IgnoreDeprecations]
    public function testSignWithoutExpirationAndWithReservedParameter()
    {
        $signer = new UriSigner('foobar');

        $this->expectException(LogicException::class);

        $signer->sign('http://example.com/foo?_expiration=4070908800');
    }

    public function testSignWithExpirationAndWithReservedHashParameter()
    {
        $signer = new UriSigner('foobar');

        $this->expectException(LogicException::class);

        $signer->sign('http://example.com/foo?_hash=bar', new \DateTimeImmutable('2099-01-01 00:00:00'));
    }

    public function testSignDoesNotExposeVersion()
    {
        $signer = new UriSigner('foobar');
        $expiration = new \DateTimeImmutable('2099-01-01 00:00:00');
        $uri = $signer->sign('http://example.com/foo', $expiration, 'v1');

        parse_str(parse_url($uri, \PHP_URL_QUERY), $params);

        $this->assertArrayNotHasKey('_version', $params);
        $this->assertNotSame($signer->sign('http://example.com/foo', $expiration), $uri);
    }

    public function testSignWithExpirationAndWithReservedParameter()
    {
        $signer = new UriSigner('foobar');

        $this->expectException(LogicException::class);

        $signer->sign('http://example.com/foo?_expiration=4070908800', new \DateTimeImmutable('2099-01-01 00:00:00'));
    }

    public function testCheckWithUriExpiration()
    {
        $signer = new UriSigner('foobar');

        $this->assertFalse($signer->check($signer->sign('http://example.com/foo', new \DateTimeImmutable('2000-01-01 00:00:00'))));
        $this->assertFalse($signer->check($signer->sign('http://example.com/foo?foo=bar', new \DateTimeImmutable('2000-01-01 00:00:00'))));
        $this->assertFalse($signer->check($signer->sign('http://example.com/foo?foo=bar&0=integer', new \DateTimeImmutable('2000-01-01 00:00:00'))));

        $this->assertFalse($signer->check($signer->sign('http://example.com/foo', 1577836800))); // 2000-01-01
        $this->assertFalse($signer->check($signer->sign('http://example.com/foo?foo=bar', 1577836800))); // 2000-01-01
        $this->assertFalse($signer->check($signer->sign('http://example.com/foo?foo=bar&0=integer', 1577836800))); // 2000-01-01

        $relativeUriFromNow1 = $signer->sign('http://example.com/foo', new \DateInterval('PT3S'));
        $relativeUriFromNow2 = $signer->sign('http://example.com/foo?foo=bar', new \DateInterval('PT3S'));
        $relativeUriFromNow3 = $signer->sign('http://example.com/foo?foo=bar&0=integer', new \DateInterval('PT3S'));
        sleep(10);

        $this->assertFalse($signer->check($relativeUriFromNow1));
        $this->assertFalse($signer->check($relativeUriFromNow2));
        $this->assertFalse($signer->check($relativeUriFromNow3));
    }

    public function testCheckWithUriExpirationWithClock()
    {
        $clock = new MockClock();
        $signer = new UriSigner('foobar', clock: $clock);

        $this->assertFalse($signer->check($signer->sign('http://example.com/foo', new \DateTimeImmutable('2000-01-01 00:00:00'))));
        $this->assertFalse($signer->check($signer->sign('http://example.com/foo?foo=bar', new \DateTimeImmutable('2000-01-01 00:00:00'))));
        $this->assertFalse($signer->check($signer->sign('http://example.com/foo?foo=bar&0=integer', new \DateTimeImmutable('2000-01-01 00:00:00'))));

        $this->assertFalse($signer->check($signer->sign('http://example.com/foo', 1577836800))); // 2000-01-01
        $this->assertFalse($signer->check($signer->sign('http://example.com/foo?foo=bar', 1577836800))); // 2000-01-01
        $this->assertFalse($signer->check($signer->sign('http://example.com/foo?foo=bar&0=integer', 1577836800))); // 2000-01-01

        $relativeUriFromNow1 = $signer->sign('http://example.com/foo', new \DateInterval('PT3S'));
        $relativeUriFromNow2 = $signer->sign('http://example.com/foo?foo=bar', new \DateInterval('PT3S'));
        $relativeUriFromNow3 = $signer->sign('http://example.com/foo?foo=bar&0=integer', new \DateInterval('PT3S'));
        $clock->sleep(10);

        $this->assertFalse($signer->check($relativeUriFromNow1));
        $this->assertFalse($signer->check($relativeUriFromNow2));
        $this->assertFalse($signer->check($relativeUriFromNow3));
    }

    public function testCheckWithUriVersion()
    {
        $signer = new UriSigner('foobar');
        $expiration = new \DateTimeImmutable('2099-01-01 00:00:00');

        $this->assertTrue($signer->check($signer->sign('http://example.com/foo', $expiration, 'valid'), 'valid'));
        $this->assertFalse($signer->check($signer->sign('http://example.com/foo', $expiration, 'valid'), 'invalid'));
        $this->assertFalse($signer->check($signer->sign('http://example.com/foo', $expiration, 'missing-on-check')));
    }

    public function testCheckRequestWithUriVersion()
    {
        $signer = new UriSigner('foobar');
        $expiration = new \DateTimeImmutable('2099-01-01 00:00:00');

        $this->assertTrue($signer->checkRequest(Request::create($signer->sign('http://example.com/foo', $expiration, 'valid')), 'valid'));
        $this->assertFalse($signer->checkRequest(Request::create($signer->sign('http://example.com/foo', $expiration, 'valid')), 'invalid'));
        $this->assertFalse($signer->checkRequest(Request::create($signer->sign('http://example.com/foo', $expiration, 'missing-on-check'))));
    }

    public function testUnversionedUriFailsWhenVersionExpected()
    {
        $signer = new UriSigner('foobar');
        $expiration = new \DateTimeImmutable('2099-01-01 00:00:00');

        $this->assertTrue($signer->check($signer->sign('http://example.com/foo', $expiration)));
        $this->assertFalse($signer->check($signer->sign('http://example.com/foo', $expiration), 'any'));
        $this->assertFalse($signer->checkRequest(Request::create($signer->sign('http://example.com/foo', $expiration)), 'any'));
    }

    public function testNonUrlSafeBase64()
    {
        $signer = new UriSigner('foobar');
        $this->assertTrue($signer->check('http://example.com/foo?_hash=rIOcC%2FF3DoEGo%2FvnESjSp7uU9zA9S%2F%2BOLhxgMexoPUM%3D&baz=bay&foo=bar'));
    }

    public function testVerifyUnSignedUri()
    {
        $signer = new UriSigner('foobar');
        $uri = 'http://example.com/foo';

        $this->expectException(UnsignedUriException::class);

        $signer->verify($uri);
    }

    public function testVerifyUnverifiedUri()
    {
        $signer = new UriSigner('foobar');
        $uri = 'http://example.com/foo?_hash=invalid';

        $this->expectException(UnverifiedSignedUriException::class);

        $signer->verify($uri);
    }

    public function testVerifyExpiredUri()
    {
        $signer = new UriSigner('foobar');
        $uri = $signer->sign('http://example.com/foo', 123456);

        $this->expectException(ExpiredSignedUriException::class);

        $signer->verify($uri);
    }

    public function testVerifyWithMatchingVersion()
    {
        $signer = new UriSigner('foobar');
        $uri = $signer->sign('http://example.com/foo', new \DateTimeImmutable('2099-01-01 00:00:00'), 'valid');

        $this->expectNotToPerformAssertions();

        $signer->verify($uri, 'valid');
    }

    public function testVerifyWithVersionMismatch()
    {
        $signer = new UriSigner('foobar');
        $uri = $signer->sign('http://example.com/foo', new \DateTimeImmutable('2099-01-01 00:00:00'), 'valid');

        $this->expectException(UnverifiedSignedUriException::class);

        $signer->verify($uri, 'invalid');
    }

    public function testSignWithTheFirstOfSeveralSecrets()
    {
        $expiration = new \DateTimeImmutable('2099-01-01 00:00:00');
        $signer = new UriSigner(['new-secret', 'old-secret']);

        $this->assertSame((new UriSigner('new-secret'))->sign('http://example.com/foo', $expiration), $signer->sign('http://example.com/foo', $expiration));
    }

    public function testCheckWithAnyOfSeveralSecrets()
    {
        $expiration = new \DateTimeImmutable('2099-01-01 00:00:00');
        $signer = new UriSigner(['new-secret', 'old-secret']);
        $uri = (new UriSigner('old-secret'))->sign('http://example.com/foo', $expiration, 'v1');

        $this->assertTrue($signer->check($uri, 'v1'));
        $this->assertTrue($signer->checkRequest(Request::create($uri), 'v1'));
        $this->assertFalse($signer->check($uri, 'v2'));
        $this->assertFalse($signer->check((new UriSigner('other-secret'))->sign('http://example.com/foo', $expiration)));
    }

    public function testVerifyExpiredUriSignedWithAPreviousSecret()
    {
        $signer = new UriSigner(['new-secret', 'old-secret']);
        $uri = (new UriSigner('old-secret'))->sign('http://example.com/foo', 123456);

        $this->expectException(ExpiredSignedUriException::class);

        $signer->verify($uri);
    }

    #[DataProvider('provideEmptySecrets')]
    public function testConstructorRejectsEmptySecrets(string|array $secret)
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('A non-empty secret is required.');

        new UriSigner($secret);
    }

    public static function provideEmptySecrets(): iterable
    {
        yield 'empty string' => [''];
        yield 'empty list' => [[]];
        yield 'empty string in a list' => [['secret', '']];
    }
}
