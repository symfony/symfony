<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\ErrorHandler\Tests\ErrorRenderer;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\ErrorHandler\ErrorRenderer\SerializerErrorRenderer;
use Symfony\Component\ErrorHandler\Exception\FlattenException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Serializer\Encoder\JsonEncoder;
use Symfony\Component\Serializer\Encoder\XmlEncoder;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;
use Symfony\Component\Serializer\Normalizer\ProblemNormalizer;
use Symfony\Component\Serializer\Serializer;

class SerializerErrorRendererTest extends TestCase
{
    public function testNoCurrentRequestFallsBackToHtml()
    {
        $renderer = new SerializerErrorRenderer(new Serializer([new ProblemNormalizer()], [new JsonEncoder()]), SerializerErrorRenderer::getPreferredFormat(new RequestStack()));

        $this->assertStringContainsString('<h2>The server returned a "500 Internal Server Error".</h2>', $renderer->render(new \RuntimeException())->getAsString());
    }

    public function testDefaultContent()
    {
        $errorRenderer = new SerializerErrorRenderer(new Serializer(), 'html');

        self::assertStringContainsString('<h2>The server returned a "500 Internal Server Error".</h2>', $errorRenderer->render(new \RuntimeException())->getAsString());
    }

    public function testSerializerContent()
    {
        $stack = new RequestStack();
        $stack->push(Request::create('/', 'GET', [], [], [], ['HTTP_ACCEPT' => 'application/json']));
        $errorRenderer = new SerializerErrorRenderer(
            new Serializer([new ProblemNormalizer()], [new JsonEncoder()]),
            SerializerErrorRenderer::getPreferredFormat($stack)
        );

        $flattenException = $errorRenderer->render(new \RuntimeException('Foo'));

        $this->assertSame('{"type":"https:\/\/tools.ietf.org\/html\/rfc2616#section-10","title":"An error occurred","status":500,"detail":"Internal Server Error"}', $flattenException->getAsString());
        $this->assertSame('application/problem+json', $flattenException->getHeaders()['Content-Type']);
    }

    public function testProblemFormatIsRenderedAsJson()
    {
        $errorRenderer = new SerializerErrorRenderer(new Serializer([new ProblemNormalizer()], [new JsonEncoder()]), 'problem');

        $flattenException = $errorRenderer->render(new \RuntimeException('Foo'));

        $this->assertSame('{"type":"https:\/\/tools.ietf.org\/html\/rfc2616#section-10","title":"An error occurred","status":500,"detail":"Internal Server Error"}', $flattenException->getAsString());
        $this->assertSame('application/problem+json', $flattenException->getHeaders()['Content-Type']);
    }

    public function testCustomNormalizerKeepsJsonContentType()
    {
        $normalizer = new class implements NormalizerInterface {
            public function normalize(mixed $data, ?string $format = null, array $context = []): array
            {
                return ['message' => $data->getMessage()];
            }

            public function supportsNormalization(mixed $data, ?string $format = null, array $context = []): bool
            {
                return $data instanceof FlattenException;
            }

            public function getSupportedTypes(?string $format): array
            {
                return [FlattenException::class => true];
            }
        };
        $errorRenderer = new SerializerErrorRenderer(new Serializer([$normalizer, new ProblemNormalizer()], [new JsonEncoder()]), 'json');

        $flattenException = $errorRenderer->render(new \RuntimeException('Foo'));

        $this->assertSame('{"message":"Foo"}', $flattenException->getAsString());
        $this->assertSame('application/json', $flattenException->getHeaders()['Content-Type']);
    }

    public function testUnknownFormatFallsBackToHtml()
    {
        $renderer = new SerializerErrorRenderer(new Serializer(), 'unknown');
        $exception = $renderer->render(new NotFoundHttpException());

        $this->assertSame(404, $exception->getStatusCode());
        $this->assertStringContainsString('<h2>The server returned a "404 Not Found".</h2>', $exception->getAsString());
    }

    public function testXmlContentType()
    {
        $errorRenderer = new SerializerErrorRenderer(new Serializer([new ProblemNormalizer()], [new XmlEncoder()]), 'xml');

        $flattenException = $errorRenderer->render(new \RuntimeException('Foo'));

        $this->assertStringContainsString('<response><type>', $flattenException->getAsString());
        $this->assertSame('text/xml', $flattenException->getHeaders()['Content-Type']);
    }

    #[DataProvider('provideVaryHeaders')]
    public function testVaryHeaderKeepsAcceptWhenTheExceptionSetsOne(string $format, array $headers, string $expected)
    {
        $exception = new NotFoundHttpException('', null, 0, $headers);
        $errorRenderer = new SerializerErrorRenderer(new Serializer([new ProblemNormalizer()], [new JsonEncoder()]), $format);

        $response = new Response('', 404, $errorRenderer->render($exception)->getHeaders());

        $this->assertSame([$expected], $response->headers->all('Vary'));
    }

    public static function provideVaryHeaders(): iterable
    {
        yield ['json', [], 'Accept'];
        yield ['json', ['Vary' => 'X-Tenant'], 'X-Tenant, Accept'];
        yield ['json', ['vary' => 'X-Tenant'], 'X-Tenant, Accept'];
        yield ['html', ['vary' => 'X-Tenant'], 'X-Tenant, Accept'];
        yield ['json', ['Vary' => ['Origin', 'Accept-Encoding']], 'Origin, Accept-Encoding, Accept'];
        yield ['json', ['Vary' => 'Origin, Accept'], 'Origin, Accept'];
        yield ['json', ['Vary' => 'accept'], 'accept'];
        yield ['json', ['Vary' => '*'], '*'];
        yield ['json', ['Vary' => ''], 'Accept'];
    }
}
