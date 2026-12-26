<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HttpClient\Tests\Recorder\Redactor;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\Recorder\Redactor\DefaultRedactor;

class DefaultRedactorTest extends TestCase
{
    public function testRedactUrlMasksDenyListedQueryParamsOnly()
    {
        $redactor = new DefaultRedactor();

        $this->assertSame(
            'https://example.com/path?foo=bar&token=%5BREDACTED%5D',
            $redactor->redactUrl('https://example.com/path?foo=bar&token=secret')
        );
    }

    public function testRedactUrlMasksTheSignatureOfPresignedUrls()
    {
        $redactor = new DefaultRedactor();

        $this->assertSame(
            'https://bucket.s3.amazonaws.com/file.pdf?X-Amz-Algorithm=AWS4-HMAC-SHA256&X-Amz-Credential=%5BREDACTED%5D&X-Amz-Expires=300&X-Amz-Signature=%5BREDACTED%5D&X-Amz-Security-Token=%5BREDACTED%5D',
            $redactor->redactUrl('https://bucket.s3.amazonaws.com/file.pdf?X-Amz-Algorithm=AWS4-HMAC-SHA256&X-Amz-Credential=AKIA%2F20261209&X-Amz-Expires=300&X-Amz-Signature=abc123&X-Amz-Security-Token=xyz')
        );
        $this->assertSame(
            'https://bucket.s3.amazonaws.com/file.pdf?AWSAccessKeyId=%5BREDACTED%5D&Expires=1700000000&Signature=%5BREDACTED%5D',
            $redactor->redactUrl('https://bucket.s3.amazonaws.com/file.pdf?AWSAccessKeyId=AKIA&Expires=1700000000&Signature=abc%3D')
        );
        $this->assertSame(
            'https://storage.googleapis.com/bucket/file.pdf?X-Goog-Algorithm=GOOG4-RSA-SHA256&X-Goog-Signature=%5BREDACTED%5D',
            $redactor->redactUrl('https://storage.googleapis.com/bucket/file.pdf?X-Goog-Algorithm=GOOG4-RSA-SHA256&X-Goog-Signature=abc123')
        );
        $this->assertSame(
            'https://account.blob.core.windows.net/container/file.pdf?sv=2022-11-02&se=2026-12-31&sp=r&sig=%5BREDACTED%5D',
            $redactor->redactUrl('https://account.blob.core.windows.net/container/file.pdf?sv=2022-11-02&se=2026-12-31&sp=r&sig=abc%3D')
        );
    }

    public function testRedactUrlLeavesUrlWithoutQueryUntouched()
    {
        $redactor = new DefaultRedactor();

        $this->assertSame('https://example.com/path', $redactor->redactUrl('https://example.com/path'));
    }

    public function testRedactUrlIsDeterministic()
    {
        $redactor = new DefaultRedactor();
        $url = 'https://example.com/path?token=secret&foo=bar';

        $this->assertSame($redactor->redactUrl($url), $redactor->redactUrl($url));
    }

    public function testRedactHeadersMasksDenyListedHeadersOnly()
    {
        $redactor = new DefaultRedactor();

        $redacted = $redactor->redactHeaders([
            'authorization' => ['Bearer secret'],
            'x-custom' => ['keep-me'],
        ]);

        $this->assertSame(['[REDACTED]'], $redacted['authorization']);
        $this->assertSame(['keep-me'], $redacted['x-custom']);
    }

    public function testRedactBodyMasksDenyListedJsonFieldsOnly()
    {
        $redactor = new DefaultRedactor();

        $redacted = $redactor->redactBody(json_encode(['username' => 'bob', 'password' => 'hunter2']));
        $decoded = json_decode($redacted, true);

        $this->assertSame('bob', $decoded['username']);
        $this->assertSame('[REDACTED]', $decoded['password']);
    }

    public function testRedactBodyLeavesNonJsonBodyUntouched()
    {
        $redactor = new DefaultRedactor();

        $this->assertSame('not-json=1', $redactor->redactBody('not-json=1'));
    }

    public function testRedactBodyLeavesNullAndEmptyUntouched()
    {
        $redactor = new DefaultRedactor();

        $this->assertNull($redactor->redactBody(null));
        $this->assertSame('', $redactor->redactBody(''));
    }

    public function testRedactBodyMasksOAuthTokenResponse()
    {
        $redactor = new DefaultRedactor();

        $redacted = $redactor->redactBody('{"access_token":"at","token_type":"Bearer","expires_in":3600,"refresh_token":"rt","id_token":"it","scope":"openid"}');
        $decoded = json_decode($redacted, true);

        $this->assertSame('[REDACTED]', $decoded['access_token']);
        $this->assertSame('Bearer', $decoded['token_type']);
        $this->assertSame(3600, $decoded['expires_in']);
        $this->assertSame('[REDACTED]', $decoded['refresh_token']);
        $this->assertSame('[REDACTED]', $decoded['id_token']);
        $this->assertSame('openid', $decoded['scope']);
    }

    public function testRedactBodyLeavesJsonErrorCodeUntouched()
    {
        $redactor = new DefaultRedactor();

        $redacted = $redactor->redactBody('{"code":"E_NOT_FOUND","message":"nope"}');
        $decoded = json_decode($redacted, true);

        $this->assertSame('E_NOT_FOUND', $decoded['code']);
        $this->assertSame('nope', $decoded['message']);
    }

    public function testRedactBodyMasksFormEncodedTokenRequest()
    {
        $redactor = new DefaultRedactor();

        $redacted = $redactor->redactBody('grant_type=authorization_code&code=abc&client_secret=s3cr3t&redirect_uri=https%3A%2F%2Fapp%2Fcb&code_verifier=v');
        parse_str($redacted, $result);

        $this->assertSame('authorization_code', $result['grant_type']);
        $this->assertSame('[REDACTED]', $result['code']);
        $this->assertSame('[REDACTED]', $result['client_secret']);
        $this->assertSame('https://app/cb', $result['redirect_uri']);
        $this->assertSame('[REDACTED]', $result['code_verifier']);
    }

    public function testRedactBodyMasksSamlFormPost()
    {
        $redactor = new DefaultRedactor();

        $redacted = $redactor->redactBody('SAMLResponse=PHNhbWxwOlJlc3BvbnNlPg&RelayState=abc');
        parse_str($redacted, $result);

        $this->assertSame('[REDACTED]', $result['SAMLResponse']);
        $this->assertSame('abc', $result['RelayState']);
    }

    public function testRedactUrlMasksFragment()
    {
        $redactor = new DefaultRedactor();

        $redacted = $redactor->redactUrl('https://app.example/cb#access_token=tok&state=xyz&token_type=bearer');

        $this->assertStringContainsString('access_token=%5BREDACTED%5D', $redacted);
        $this->assertStringContainsString('state=xyz', $redacted);
        $this->assertStringContainsString('token_type=bearer', $redacted);
    }

    public function testRedactHeadersRewritesLocation()
    {
        $redactor = new DefaultRedactor();

        $redacted = $redactor->redactHeaders([
            'location' => ['https://app.example/cb?code=abc&state=xyz'],
            'dpop' => ['proof'],
        ]);

        $this->assertStringContainsString('code=%5BREDACTED%5D', $redacted['location'][0]);
        $this->assertStringContainsString('state=xyz', $redacted['location'][0]);
        $this->assertSame(['[REDACTED]'], $redacted['dpop']);
    }

    public function testConstructorArgumentsAreAddedToTheDefaults()
    {
        $redactor = new DefaultRedactor(['X-Custom-Secret', 'session', 'pin']);

        $redacted = $redactor->redactHeaders([
            'authorization' => ['Bearer secret'],
            'X-Custom-Secret' => ['custom-value'],
        ]);
        $this->assertSame(['[REDACTED]'], $redacted['authorization']);
        $this->assertSame(['[REDACTED]'], $redacted['X-Custom-Secret']);

        $this->assertSame(
            'https://example.com/path?foo=bar&token=%5BREDACTED%5D&session=%5BREDACTED%5D',
            $redactor->redactUrl('https://example.com/path?foo=bar&token=secret&session=value')
        );

        $redactedBody = $redactor->redactBody(json_encode(['username' => 'bob', 'password' => 'hunter2', 'pin' => '1234']));
        $decoded = json_decode($redactedBody, true);
        $this->assertSame('bob', $decoded['username']);
        $this->assertSame('[REDACTED]', $decoded['password']);
        $this->assertSame('[REDACTED]', $decoded['pin']);
    }

    public function testRedactBodyMasksNestedJsonObjectsUnderDenyListedKeys()
    {
        $redactor = new DefaultRedactor();

        $redacted = $redactor->redactBody('{"password":{"value":"hunter2"},"token":{"access_token":"x","expires_in":3600},"username":"bob"}');
        $decoded = json_decode($redacted, true);

        $this->assertSame('[REDACTED]', $decoded['password']);
        $this->assertSame('[REDACTED]', $decoded['token']);
        $this->assertSame('bob', $decoded['username']);
    }

    public function testRedactBodyMasksBracketStyleFormFields()
    {
        $redactor = new DefaultRedactor();

        $redacted = $redactor->redactBody('user[password]=secret&user[name]=bob&foo=bar');
        parse_str($redacted, $result);

        $this->assertSame('[REDACTED]', $result['user']['password']);
        $this->assertSame('bob', $result['user']['name']);
        $this->assertSame('bar', $result['foo']);
    }

    public function testRedactUrlMasksBracketStyleQueryParams()
    {
        $redactor = new DefaultRedactor();

        $redacted = $redactor->redactUrl('https://example.com/x?session[api_key]=xyz&a=1');

        $this->assertSame('https://example.com/x?session[api_key]=%5BREDACTED%5D&a=1', $redacted);
    }

    public function testRedactUrlMasksQueryPairsInPlace()
    {
        $redactor = new DefaultRedactor();

        $this->assertSame('https://example.com/x?tag=1&tag=2&a.b=c&flag', $redactor->redactUrl('https://example.com/x?tag=1&tag=2&a.b=c&flag'));
        $this->assertSame('https://example.com/x?tag=2', $redactor->redactUrl('https://example.com/x?tag=2'));
        $this->assertSame('https://example.com/x?a.b=c&token=%5BREDACTED%5D&token=%5BREDACTED%5D&flag', $redactor->redactUrl('https://example.com/x?a.b=c&token=1&token=2&flag'));
    }

    public function testRedactUrlMasksFragmentPairsInPlace()
    {
        $redactor = new DefaultRedactor();

        $this->assertSame('https://example.com/cb#a.b=c&access_token=%5BREDACTED%5D&flag', $redactor->redactUrl('https://example.com/cb#a.b=c&access_token=t&flag'));
    }

    public function testRedactBodyMasksFormPairsInPlace()
    {
        $redactor = new DefaultRedactor();

        $this->assertSame('a.b=1&password=%5BREDACTED%5D&a.b=2', $redactor->redactBody('a.b=1&password=x&a.b=2'));
    }

    public function testRedactUrlMasksUserInfo()
    {
        $redactor = new DefaultRedactor();

        $this->assertSame(
            'https://%5BREDACTED%5D@example.com/path',
            $redactor->redactUrl('https://user:pw@example.com/path')
        );

        $redacted = $redactor->redactUrl('https://user:pw@example.com/path?token=t&a=1');
        $this->assertStringContainsString('%5BREDACTED%5D@example.com/path?', $redacted);
        $this->assertStringContainsString('token=%5BREDACTED%5D', $redacted);
        $this->assertStringContainsString('a=1', $redacted);
        $this->assertStringNotContainsString('user:pw', $redacted);
    }

    public function testRedactBodyLeavesUntouchedJsonByteIdentical()
    {
        $redactor = new DefaultRedactor();
        $body = '{"url":"https://x/y","name":"caf\u00e9"}';

        $this->assertSame($body, $redactor->redactBody($body));
    }

    public function testRedactBodyKeepsTheRestOfTheJsonByteIdenticalWhenMasking()
    {
        $redactor = new DefaultRedactor();

        $this->assertSame(
            '{"meta":{},"password":"[REDACTED]","n":1.0,"big":12345678901234567890,"url":"https:\\/\\/x\\/y","name":"caf\\u00e9"}',
            $redactor->redactBody('{"meta":{},"password":"x","n":1.0,"big":12345678901234567890,"url":"https:\\/\\/x\\/y","name":"caf\\u00e9"}')
        );
    }

    public function testRedactBodyKeepsTheJsonFormattingWhenMasking()
    {
        $redactor = new DefaultRedactor();

        $body = <<<'JSON'
            {
                "user": {
                    "name": "bob",
                    "password" : "hunter2" ,
                    "roles": ["a", "b"]
                },
                "tokens": [{"access_token": {"nested": true}}, {"scope": "openid"}]
            }
            JSON;

        $this->assertSame(<<<'JSON'
            {
                "user": {
                    "name": "bob",
                    "password" : "[REDACTED]" ,
                    "roles": ["a", "b"]
                },
                "tokens": [{"access_token": "[REDACTED]"}, {"scope": "openid"}]
            }
            JSON, $redactor->redactBody($body));
    }

    public function testRedactBodyDoesNotMatchKeysInsideStringValues()
    {
        $redactor = new DefaultRedactor();
        $body = '{"note":"a \\"password\\": \\"x\\" inside","password":"secret"}';

        $this->assertSame('{"note":"a \\"password\\": \\"x\\" inside","password":"[REDACTED]"}', $redactor->redactBody($body));
    }

    public function testRedactBodyMatchesEscapedKeys()
    {
        $redactor = new DefaultRedactor();

        $this->assertSame('{"pass\\u0077ord":"[REDACTED]"}', $redactor->redactBody('{"pass\\u0077ord":"secret"}'));
    }

    public function testRedactBodyHandlesLargeBodies()
    {
        $redactor = new DefaultRedactor();
        $body = json_encode(['data' => array_fill(0, 20000, ['id' => 1, 'tags' => ['a', 'b'], 'meta' => ['deep' => [1, 2]]]), 'access_token' => 'secret']);

        $this->assertSame(str_replace('"secret"', '"[REDACTED]"', $body), $redactor->redactBody($body));
    }

    public function testExceptRemovesNamesFromAllLists()
    {
        $redactor = new DefaultRedactor(['pin'], ['Code', 'PIN', 'Authorization']);

        $this->assertSame('https://example.com/cb?code=abc&state=xyz', $redactor->redactUrl('https://example.com/cb?code=abc&state=xyz'));
        $this->assertSame('code=abc&state=xyz', $redactor->redactBody('code=abc&state=xyz'));
        $this->assertSame('{"pin":"1234"}', $redactor->redactBody('{"pin":"1234"}'));
        $this->assertSame(['authorization' => ['Bearer x']], $redactor->redactHeaders(['authorization' => ['Bearer x']]));
        $this->assertSame('{"password":"[REDACTED]"}', $redactor->redactBody('{"password":"secret"}'));
    }

    public function testAddedNamesAreMaskedEverywhere()
    {
        $redactor = new DefaultRedactor(['Pin']);

        $this->assertSame(['pin' => ['[REDACTED]']], $redactor->redactHeaders(['pin' => ['1234']]));
        $this->assertSame('https://example.com/?pin=%5BREDACTED%5D', $redactor->redactUrl('https://example.com/?pin=1234'));
        $this->assertSame('pin=%5BREDACTED%5D&a=b', $redactor->redactBody('pin=1234&a=b'));
        $this->assertSame('{"pin":"[REDACTED]"}', $redactor->redactBody('{"pin":"1234"}'));
    }

    public function testRedactBodyMasksCodeInFormPostResponse()
    {
        $redactor = new DefaultRedactor();

        parse_str($redactor->redactBody('code=abc&state=xyz'), $result);

        $this->assertSame('[REDACTED]', $result['code']);
        $this->assertSame('xyz', $result['state']);
    }

    public function testRedactBodyLeavesUntouchedFormBodyByteIdentical()
    {
        $redactor = new DefaultRedactor();
        $body = 'a.b=1&a.b=2&foo=bar';

        $this->assertSame($body, $redactor->redactBody($body));
    }

    #[DataProvider('provideFormBodies')]
    public function testRedactBodyMasksFormsWithAnyKindOfPairs(string $expected, string $body)
    {
        $this->assertSame($expected, (new DefaultRedactor())->redactBody($body));
    }

    public static function provideFormBodies(): iterable
    {
        yield 'field without a value' => ['user=a&password=%5BREDACTED%5D&remember', 'user=a&password=x&remember'];
        yield 'field without a value first' => ['remember&password=%5BREDACTED%5D', 'remember&password=x'];
        yield 'empty pairs' => ['&user=a&&password=%5BREDACTED%5D&', '&user=a&&password=x&'];
        yield 'final newline' => ["password=%5BREDACTED%5D\r\n", "password=x\r\n"];
        yield 'unencoded spaces' => ['message=a b&password=%5BREDACTED%5D&user=a', 'message=a b&password=x y&user=a'];
        yield 'many fields' => [str_repeat('a=b&', 20000).'password=%5BREDACTED%5D', str_repeat('a=b&', 20000).'password=x'];
    }

    #[DataProvider('provideTextsWithUrls')]
    public function testRedactBodyLeavesTextsWithUrlsUntouched(string $body)
    {
        $this->assertSame($body, (new DefaultRedactor())->redactBody($body));
    }

    public static function provideTextsWithUrls(): iterable
    {
        yield 'HTML' => ["<!DOCTYPE html>\n<script src=\"https://example.com/js?v=3&key=x\"></script>\n<p>Hello</p>"];
        yield 'HTML without spaces before the first "&"' => ['<title>a&b</title><a href="/?a=1&token=x">c</a> <p>Hello</p>'];
        yield 'script' => ['(()=>{var u="/?a=1&token=x";f(u)})()'];
        yield 'plain text' => ['See https://example.com/?a=1&token=x for more'];
    }

    #[DataProvider('provideEndOfLines')]
    public function testRedactBodyMasksMultipartFields(string $eol)
    {
        $body = <<<'EOF'
            --boundary
            Content-Disposition: form-data; name="user[name]"

            bob
            --boundary
            Content-Type: text/plain; charset=utf-8
            Content-Disposition: form-data; name="user[password]"

            x

            y
            --boundary
            content-disposition: form-data; filename="token"; name=file
            Content-Type: application/json

            {"id": 1, "access_token": "x"}
            --boundary--

            EOF;
        $expected = str_replace(["x\n\ny", '"x"'], ['[REDACTED]', '"[REDACTED]"'], $body);

        $this->assertSame(str_replace("\n", $eol, $expected), (new DefaultRedactor())->redactBody(str_replace("\n", $eol, $body)));
    }

    public static function provideEndOfLines(): iterable
    {
        yield ["\r\n"];
        yield ["\n"];
    }

    #[DataProvider('provideBodiesWithSeveralJsonDocuments')]
    public function testRedactBodyMasksEachJsonDocument(string $expected, string $body)
    {
        $this->assertSame($expected, (new DefaultRedactor())->redactBody($body));
    }

    public static function provideBodiesWithSeveralJsonDocuments(): iterable
    {
        yield 'JSON lines' => [
            "{\"id\": 1}\n{\"password\": \"[REDACTED]\"}\r\n\n[{\"token\": \"[REDACTED]\"}]\nnot json\n",
            "{\"id\": 1}\n{\"password\": \"x\"}\r\n\n[{\"token\": \"x\"}]\nnot json\n",
        ];
        yield 'server-sent events' => [
            "event: login\ndata: {\"access_token\": \"[REDACTED]\"}\n\ndata:{\"token\":\"[REDACTED]\"}\n\ndata: [DONE]\n\n",
            "event: login\ndata: {\"access_token\": \"x\"}\n\ndata:{\"token\":\"x\"}\n\ndata: [DONE]\n\n",
        ];
        yield 'server-sent event with data on several lines' => [
            "data: {\ndata:   \"token\": \"[REDACTED]\",\ndata:   \"id\": 1\ndata: }\n\n",
            "data: {\ndata:   \"token\": {\ndata:     \"value\": \"x\"\ndata:   },\ndata:   \"id\": 1\ndata: }\n\n",
        ];
        yield 'server-sent events without an empty line in between' => [
            "data: {\"token\": \"[REDACTED]\"}\ndata: {\"token\": \"[REDACTED]\"}\n",
            "data: {\"token\": \"x\"}\ndata: {\"token\": \"x\"}\n",
        ];
    }
}
