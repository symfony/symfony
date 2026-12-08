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
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Serializer\Encoder\JsonEncoder;
use Symfony\Component\Serializer\Normalizer\ProblemNormalizer;
use Symfony\Component\Serializer\Serializer;

class SerializerErrorRendererTest extends TestCase
{
    public function testDefaultContent()
    {
        $errorRenderer = new SerializerErrorRenderer(new Serializer(), 'html');

        self::assertStringContainsString('<h2>The server returned a "500 Internal Server Error".</h2>', $errorRenderer->render(new \RuntimeException())->getAsString());
    }

    public function testSerializerContent()
    {
        $exception = new \RuntimeException('Foo');
        $errorRenderer = new SerializerErrorRenderer(
            new Serializer([new ProblemNormalizer()], [new JsonEncoder()]),
            static fn () => 'json'
        );

        $this->assertSame('{"type":"https:\/\/tools.ietf.org\/html\/rfc2616#section-10","title":"An error occurred","status":500,"detail":"Internal Server Error"}', $errorRenderer->render($exception)->getAsString());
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
