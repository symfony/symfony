<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Bridge\PsrHttpMessage\Tests\Factory;

use Nyholm\Psr7\Factory\Psr17Factory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\UploadedFileInterface;
use Symfony\Bridge\PsrHttpMessage\Factory\HttpFoundationFactory;
use Symfony\Bridge\PsrHttpMessage\Tests\Fixtures\Response;
use Symfony\Bridge\PsrHttpMessage\Tests\Fixtures\ServerRequest;
use Symfony\Bridge\PsrHttpMessage\Tests\Fixtures\Stream;
use Symfony\Bridge\PsrHttpMessage\Tests\Fixtures\UploadedFile;
use Symfony\Bridge\PsrHttpMessage\Tests\Fixtures\Uri;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\File\Exception\FileException;
use Symfony\Component\HttpFoundation\File\UploadedFile as HttpFoundationUploadedFile;

/**
 * @author Kévin Dunglas <dunglas@gmail.com>
 */
class HttpFoundationFactoryTest extends TestCase
{
    /** @var HttpFoundationFactory */
    private $factory;

    /** @var string */
    private $tmpDir;

    protected function setUp(): void
    {
        $this->factory = new HttpFoundationFactory();
        $this->tmpDir = sys_get_temp_dir();
    }

    public function testCreateRequest()
    {
        $stdClass = new \stdClass();
        $serverRequest = new ServerRequest(
            '1.1',
            [
                'X-Dunglas-API-Platform' => '1.0',
                'X-data' => ['a', 'b'],
            ],
            new Stream('The body'),
            '/about/kevin',
            'GET',
            'http://les-tilleuls.coop/about/kevin',
            ['country' => 'France'],
            ['city' => 'Lille'],
            ['url' => 'http://les-tilleuls.coop'],
            [
                'doc1' => $this->createUploadedFile('Doc 1', \UPLOAD_ERR_OK, 'doc1.txt', 'text/plain'),
                'nested' => [
                    'docs' => [
                        $this->createUploadedFile('Doc 2', \UPLOAD_ERR_OK, 'doc2.txt', 'text/plain'),
                        $this->createUploadedFile('Doc 3', \UPLOAD_ERR_OK, 'doc3.txt', 'text/plain'),
                    ],
                ],
            ],
            ['url' => 'http://dunglas.fr'],
            ['custom' => $stdClass]
        );

        $symfonyRequest = $this->factory->createRequest($serverRequest);
        $files = $symfonyRequest->files->all();

        $this->assertEquals('http://les-tilleuls.coop', $symfonyRequest->query->get('url'));
        $this->assertEquals('doc1.txt', $files['doc1']->getClientOriginalName());
        $this->assertEquals('doc2.txt', $files['nested']['docs'][0]->getClientOriginalName());
        $this->assertEquals('doc3.txt', $files['nested']['docs'][1]->getClientOriginalName());
        $this->assertEquals('http://dunglas.fr', $symfonyRequest->request->get('url'));
        $this->assertEquals($stdClass, $symfonyRequest->attributes->get('custom'));
        $this->assertEquals('Lille', $symfonyRequest->cookies->get('city'));
        $this->assertEquals('France', $symfonyRequest->server->get('country'));
        $this->assertEquals('The body', $symfonyRequest->getContent());
        $this->assertEquals('1.0', $symfonyRequest->headers->get('X-Dunglas-API-Platform'));
        $this->assertEquals(['a', 'b'], $symfonyRequest->headers->all('X-data'));
    }

    public function testCreateRequestWithQueryParamsNotInSyncWithTheUri()
    {
        // e.g. query params parsed from a raw query string that the URI ends at the "#"
        $serverRequest = (new Psr17Factory())
            ->createServerRequest('GET', 'http://example.com/path?id=1#&id=2')
            ->withQueryParams(['id' => '2']);

        $symfonyRequest = $this->factory->createRequest($serverRequest);

        $this->assertSame(['id' => '2'], $symfonyRequest->query->all());
        $this->assertSame('id=2', $symfonyRequest->server->get('QUERY_STRING'));
        $this->assertSame('/path?id=2', $symfonyRequest->getRequestUri());
    }

    public function testCreateRequestKeepsTheQueryStringOfTheUriInSyncWithQueryParams()
    {
        $serverRequest = (new Psr17Factory())
            ->createServerRequest('GET', 'http://example.com/path?b=1&a=%41&c%5B%5D=x+y')
            ->withQueryParams(['b' => '1', 'a' => 'A', 'c' => ['x y']]);

        $symfonyRequest = $this->factory->createRequest($serverRequest);

        $this->assertSame('b=1&a=%41&c%5B%5D=x+y', $symfonyRequest->server->get('QUERY_STRING'));
        $this->assertSame('/path?b=1&a=%41&c%5B%5D=x+y', $symfonyRequest->getRequestUri());
    }

    public function testCreateRequestKeepsTheQueryStringOfTheUriWithoutQueryParams()
    {
        $serverRequest = new ServerRequest('1.1', [], new Stream(), '/path?a=1', 'GET', 'http://example.com/path?a=1');

        $symfonyRequest = $this->factory->createRequest($serverRequest);

        $this->assertSame('a=1', $symfonyRequest->server->get('QUERY_STRING'));
        $this->assertSame('/path?a=1', $symfonyRequest->getRequestUri());
    }

    #[DataProvider('provideHeadersWithUnderscores')]
    public function testCreateRequestIgnoresHeaderNamesWithUnderscores(array $headers, array $expected, array $server = [])
    {
        $serverRequest = new ServerRequest('1.1', $headers, new Stream(), '/', 'GET', null, $server);

        $this->assertSame($expected, $this->factory->createRequest($serverRequest)->headers->all('X-Forwarded-For'));
    }

    public static function provideHeadersWithUnderscores(): iterable
    {
        yield [['X_Forwarded_For' => ['127.0.0.1']], []];
        yield [['X-Forwarded-For' => ['203.0.113.9'], 'X_Forwarded_For' => ['127.0.0.1']], ['203.0.113.9']];
        yield [['X-Forwarded-For' => ['203.0.113.9'], 'x_forwarded-for' => ['127.0.0.1']], ['203.0.113.9']];
        yield [['X_Forwarded_For' => ['127.0.0.1']], [], ['HTTP_X_FORWARDED_FOR' => '127.0.0.1']];
        yield [['X-Forwarded-For' => ['203.0.113.9'], 'X_Forwarded_For' => ['127.0.0.1']], ['203.0.113.9'], ['HTTP_X_FORWARDED_FOR' => '127.0.0.1']];
    }

    public function testCreateRequestIgnoresContentHeaderNamesWithUnderscoresInServerParams()
    {
        $headers = ['Content-Type' => ['text/plain'], 'Content_Type' => ['application/json'], 'Content_Length' => ['999']];
        $serverRequest = new ServerRequest('1.1', $headers, new Stream(), '/', 'POST', null, ['CONTENT_TYPE' => 'application/json', 'CONTENT_LENGTH' => '999']);

        $request = $this->factory->createRequest($serverRequest);

        $this->assertSame('text/plain', $request->headers->get('Content-Type'));
        $this->assertNull($request->headers->get('Content-Length'));
        $this->assertFalse($request->server->has('CONTENT_TYPE'));
        $this->assertFalse($request->server->has('CONTENT_LENGTH'));
    }

    public function testCreateRequestWithStreamedBody()
    {
        $serverRequest = new ServerRequest(
            '1.1',
            [],
            new Stream('The body'),
            '/',
            'GET',
            null,
            [],
            [],
            [],
            [],
            null,
            []
        );

        $symfonyRequest = $this->factory->createRequest($serverRequest, true);
        $this->assertEquals('The body', $symfonyRequest->getContent());
    }

    public function testCreateRequestWithNullParsedBody()
    {
        $serverRequest = new ServerRequest(
            '1.1',
            [],
            new Stream(),
            '/',
            'GET',
            null,
            [],
            [],
            [],
            [],
            null,
            []
        );

        $this->assertCount(0, $this->factory->createRequest($serverRequest)->request);
    }

    public function testCreateRequestWithObjectParsedBody()
    {
        $serverRequest = new ServerRequest(
            '1.1',
            [],
            new Stream(),
            '/',
            'GET',
            null,
            [],
            [],
            [],
            [],
            new \stdClass(),
            []
        );

        $this->assertCount(0, $this->factory->createRequest($serverRequest)->request);
    }

    public function testCreateRequestWithUri()
    {
        $serverRequest = new ServerRequest(
            '1.1',
            [],
            new Stream(),
            '/',
            'GET',
            new Uri('http://les-tilleuls.coop/about/kevin'),
            [],
            [],
            [],
            [],
            null,
            []
        );

        $this->assertEquals('/about/kevin', $this->factory->createRequest($serverRequest)->getPathInfo());
    }

    public function testCreateRequestWithProtocolVersion()
    {
        $serverRequest = new ServerRequest(
            '2.0',
            [],
            new Stream(),
            '/',
            'GET',
            null,
            ['SERVER_PROTOCOL' => 'HTTP/1.1'],
            [],
            [],
            [],
            null,
            []
        );

        $this->assertSame('HTTP/2.0', $this->factory->createRequest($serverRequest)->getProtocolVersion());
    }

    public function testCreateUploadedFile()
    {
        $uploadedFile = $this->createUploadedFile('An uploaded file.', \UPLOAD_ERR_OK, 'myfile.txt', 'text/plain');
        $symfonyUploadedFile = $this->callCreateUploadedFile($uploadedFile);
        $size = $symfonyUploadedFile->getSize();

        $filename = 'sf_psr-http-message-bridge_'.hash('xxh32', __FILE__);
        $symfonyUploadedFile->move($this->tmpDir, $filename);

        $this->assertEquals($uploadedFile->getSize(), $size);
        $this->assertEquals(\UPLOAD_ERR_OK, $symfonyUploadedFile->getError());
        $this->assertEquals('myfile.txt', $symfonyUploadedFile->getClientOriginalName());
        $this->assertEquals('txt', $symfonyUploadedFile->getClientOriginalExtension());
        $this->assertEquals('text/plain', $symfonyUploadedFile->getClientMimeType());
        $this->assertEquals('An uploaded file.', file_get_contents($this->tmpDir.'/'.$filename));
    }

    public function testCreateRequestRemovesTheTemporaryFilesOfUploads()
    {
        $psr17Factory = new Psr17Factory();
        $uploadedFile = $psr17Factory->createUploadedFile($psr17Factory->createStream('An uploaded file.'), 17, \UPLOAD_ERR_OK, 'myfile.txt', 'text/plain');
        $serverRequest = $psr17Factory->createServerRequest('POST', 'http://localhost/')->withUploadedFiles(['file' => $uploadedFile]);

        $request = $this->factory->createRequest($serverRequest);
        $path = $request->files->get('file')->getPathname();

        $this->assertSame('An uploaded file.', file_get_contents($path));

        unset($request);

        $this->assertFileDoesNotExist($path);
    }

    public function testCreateUploadedFileKeepsTheMovedFile()
    {
        $uploadedFile = $this->createUploadedFile('An uploaded file.', \UPLOAD_ERR_OK, 'myfile.txt', 'text/plain');
        $symfonyUploadedFile = $this->callCreateUploadedFile($uploadedFile);
        $target = $symfonyUploadedFile->move($this->tmpDir, uniqid('', true));

        unset($symfonyUploadedFile);

        $this->assertSame('An uploaded file.', file_get_contents($target));
        unlink($target);
    }

    public function testCreateUploadedFileWithError()
    {
        $uploadedFile = $this->createUploadedFile('Error.', \UPLOAD_ERR_CANT_WRITE, 'e', 'text/plain');
        $symfonyUploadedFile = $this->callCreateUploadedFile($uploadedFile);

        $this->assertEquals(\UPLOAD_ERR_CANT_WRITE, $symfonyUploadedFile->getError());

        $this->expectException(FileException::class);
        $this->expectExceptionMessage('The file "e" could not be written on disk.');

        $symfonyUploadedFile->move($this->tmpDir, 'shouldFail.txt');
    }

    #[DataProvider('provideUploadErrors')]
    public function testCreateUploadedFileWithErrorDoesNotReadTheStream(int $error)
    {
        $psr17Factory = new Psr17Factory();
        $uploadedFile = $psr17Factory->createUploadedFile($psr17Factory->createStream(), 0, $error, 'a.php', 'image/jpeg');

        $symfonyUploadedFile = $this->callCreateUploadedFile($uploadedFile);

        $this->assertSame($error, $symfonyUploadedFile->getError());
        $this->assertFalse($symfonyUploadedFile->isValid());
        $this->assertSame('a.php', $symfonyUploadedFile->getClientOriginalName());
    }

    public static function provideUploadErrors(): iterable
    {
        yield 'UPLOAD_ERR_INI_SIZE' => [\UPLOAD_ERR_INI_SIZE];
        yield 'UPLOAD_ERR_FORM_SIZE' => [\UPLOAD_ERR_FORM_SIZE];
        yield 'UPLOAD_ERR_PARTIAL' => [\UPLOAD_ERR_PARTIAL];
        yield 'UPLOAD_ERR_NO_FILE' => [\UPLOAD_ERR_NO_FILE];
        yield 'UPLOAD_ERR_NO_TMP_DIR' => [\UPLOAD_ERR_NO_TMP_DIR];
        yield 'UPLOAD_ERR_CANT_WRITE' => [\UPLOAD_ERR_CANT_WRITE];
        yield 'UPLOAD_ERR_EXTENSION' => [\UPLOAD_ERR_EXTENSION];
    }

    private function createUploadedFile(string $content, int $error, string $clientFileName, string $clientMediaType): UploadedFile
    {
        $filePath = tempnam($this->tmpDir, 'sftest');
        file_put_contents($filePath, $content);

        return new UploadedFile($filePath, filesize($filePath), $error, $clientFileName, $clientMediaType);
    }

    private function callCreateUploadedFile(UploadedFileInterface $uploadedFile): HttpFoundationUploadedFile
    {
        $reflection = new \ReflectionClass($this->factory);
        $createUploadedFile = $reflection->getMethod('createUploadedFile');

        return $createUploadedFile->invokeArgs($this->factory, [$uploadedFile]);
    }

    public function testCreateResponse()
    {
        $response = new Response(
            '1.0',
            [
                'X-Symfony' => ['2.8'],
                'Set-Cookie' => [
                    'theme=light',
                    'test',
                    'ABC=AeD; Domain=dunglas.fr; Path=/kevin; Expires=Wed, 13 Jan 2021 22:23:01 GMT; Secure; HttpOnly; SameSite=Strict',
                ],
            ],
            new Stream('The response body'),
            200
        );

        $symfonyResponse = $this->factory->createResponse($response);

        $this->assertEquals('1.0', $symfonyResponse->getProtocolVersion());
        $this->assertEquals('2.8', $symfonyResponse->headers->get('X-Symfony'));

        $cookies = $symfonyResponse->headers->getCookies();
        $this->assertEquals('theme', $cookies[0]->getName());
        $this->assertEquals('light', $cookies[0]->getValue());
        $this->assertEquals(0, $cookies[0]->getExpiresTime());
        $this->assertNull($cookies[0]->getDomain());
        $this->assertEquals('/', $cookies[0]->getPath());
        $this->assertFalse($cookies[0]->isSecure());
        $this->assertFalse($cookies[0]->isHttpOnly());

        $this->assertEquals('test', $cookies[1]->getName());
        $this->assertNull($cookies[1]->getValue());

        $this->assertEquals('ABC', $cookies[2]->getName());
        $this->assertEquals('AeD', $cookies[2]->getValue());
        $this->assertEquals(strtotime('Wed, 13 Jan 2021 22:23:01 GMT'), $cookies[2]->getExpiresTime());
        $this->assertEquals('dunglas.fr', $cookies[2]->getDomain());
        $this->assertEquals('/kevin', $cookies[2]->getPath());
        $this->assertTrue($cookies[2]->isSecure());
        $this->assertTrue($cookies[2]->isHttpOnly());
        if (\defined('Symfony\Component\HttpFoundation\Cookie::SAMESITE_STRICT')) {
            $this->assertEquals(Cookie::SAMESITE_STRICT, $cookies[2]->getSameSite());
        }

        $this->assertEquals('The response body', $symfonyResponse->getContent());
        $this->assertEquals(200, $symfonyResponse->getStatusCode());

        $symfonyResponse = $this->factory->createResponse($response, true);

        ob_start();
        $symfonyResponse->sendContent();
        $sentContent = ob_get_clean();

        $this->assertEquals('The response body', $sentContent);
        $this->assertEquals(200, $symfonyResponse->getStatusCode());
    }
}
