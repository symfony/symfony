<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Bundle\WebProfilerBundle\Tests\Csp;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\WebProfilerBundle\Csp\ContentSecurityPolicyHandler;
use Symfony\Bundle\WebProfilerBundle\Csp\NonceGenerator;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

class ContentSecurityPolicyHandlerTest extends TestCase
{
    #[DataProvider('provideRequestAndResponses')]
    public function testGetNonces($nonce, $expectedNonce, Request $request, Response $response)
    {
        $cspHandler = new ContentSecurityPolicyHandler($this->mockNonceGenerator($nonce));

        $this->assertSame($expectedNonce, $cspHandler->getNonces($request, $response));
    }

    #[DataProvider('provideRequestAndResponsesForOnKernelResponse')]
    public function testOnKernelResponse($nonce, $expectedNonce, Request $request, Response $response, array $expectedCsp)
    {
        $cspHandler = new ContentSecurityPolicyHandler($this->mockNonceGenerator($nonce));

        $this->assertSame($expectedNonce, $cspHandler->updateResponseHeaders($request, $response));

        $this->assertFalse($response->headers->has('X-SymfonyProfiler-Script-Nonce'));
        $this->assertFalse($response->headers->has('X-SymfonyProfiler-Style-Nonce'));

        foreach ($expectedCsp as $header => $value) {
            $this->assertSame($value, $response->headers->get($header), $header);
        }
    }

    public static function provideRequestAndResponses(): array
    {
        $nonce = bin2hex(random_bytes(16));

        $requestScriptNonce = 'request-with-headers-script-nonce';
        $requestStyleNonce = 'request-with-headers-style-nonce';

        $responseScriptNonce = 'response-with-headers-script-nonce';
        $responseStyleNonce = 'response-with-headers-style-nonce';

        $requestNonceHeaders = [
            'X-SymfonyProfiler-Script-Nonce' => $requestScriptNonce,
            'X-SymfonyProfiler-Style-Nonce' => $requestStyleNonce,
        ];
        $responseNonceHeaders = [
            'X-SymfonyProfiler-Script-Nonce' => $responseScriptNonce,
            'X-SymfonyProfiler-Style-Nonce' => $responseStyleNonce,
        ];

        return [
            [$nonce, ['csp_script_nonce' => $nonce, 'csp_style_nonce' => $nonce], self::createRequest(), self::createResponse()],
            [$nonce, ['csp_script_nonce' => $requestScriptNonce, 'csp_style_nonce' => $requestStyleNonce], self::createRequest($requestNonceHeaders), self::createResponse($responseNonceHeaders)],
            [$nonce, ['csp_script_nonce' => $requestScriptNonce, 'csp_style_nonce' => $requestStyleNonce], self::createRequest($requestNonceHeaders), self::createResponse()],
            [$nonce, ['csp_script_nonce' => $responseScriptNonce, 'csp_style_nonce' => $responseStyleNonce], self::createRequest(), self::createResponse($responseNonceHeaders)],
        ];
    }

    public static function provideRequestAndResponsesForOnKernelResponse(): array
    {
        $nonce = bin2hex(random_bytes(16));

        $requestScriptNonce = 'request-with-headers-script-nonce';
        $requestStyleNonce = 'request-with-headers-style-nonce';

        $responseScriptNonce = 'response-with-headers-script-nonce';
        $responseStyleNonce = 'response-with-headers-style-nonce';

        $requestNonceHeaders = [
            'X-SymfonyProfiler-Script-Nonce' => $requestScriptNonce,
            'X-SymfonyProfiler-Style-Nonce' => $requestStyleNonce,
        ];
        $responseNonceHeaders = [
            'X-SymfonyProfiler-Script-Nonce' => $responseScriptNonce,
            'X-SymfonyProfiler-Style-Nonce' => $responseStyleNonce,
        ];

        return [
            [
                $nonce,
                ['csp_script_nonce' => $nonce, 'csp_style_nonce' => $nonce],
                self::createRequest(),
                self::createResponse(),
                ['Content-Security-Policy' => null, 'Content-Security-Policy-Report-Only' => null, 'X-Content-Security-Policy' => null],
            ],
            [
                $nonce, ['csp_script_nonce' => $requestScriptNonce, 'csp_style_nonce' => $requestStyleNonce],
                self::createRequest($requestNonceHeaders),
                self::createResponse($responseNonceHeaders),
                ['Content-Security-Policy' => null, 'Content-Security-Policy-Report-Only' => null, 'X-Content-Security-Policy' => null],
            ],
            [
                $nonce,
                ['csp_script_nonce' => $requestScriptNonce, 'csp_style_nonce' => $requestStyleNonce],
                self::createRequest($requestNonceHeaders),
                self::createResponse(),
                ['Content-Security-Policy' => null, 'Content-Security-Policy-Report-Only' => null, 'X-Content-Security-Policy' => null],
            ],
            [
                $nonce,
                ['csp_script_nonce' => $responseScriptNonce, 'csp_style_nonce' => $responseStyleNonce],
                self::createRequest(),
                self::createResponse($responseNonceHeaders),
                ['Content-Security-Policy' => null, 'Content-Security-Policy-Report-Only' => null, 'X-Content-Security-Policy' => null],
            ],
            [
                $nonce,
                ['csp_script_nonce' => $nonce, 'csp_style_nonce' => $nonce],
                self::createRequest(),
                self::createResponse(['Content-Security-Policy' => 'frame-ancestors https: ; form-action: https:', 'Content-Security-Policy-Report-Only' => 'frame-ancestors http: ; form-action: http:']),
                ['Content-Security-Policy' => 'frame-ancestors https: ; form-action: https:', 'Content-Security-Policy-Report-Only' => 'frame-ancestors http: ; form-action: http:', 'X-Content-Security-Policy' => null],
            ],
            [
                $nonce,
                ['csp_script_nonce' => $nonce, 'csp_style_nonce' => $nonce],
                self::createRequest(),
                self::createResponse(['Content-Security-Policy' => 'default-src \'self\' domain.com; script-src \'self\' \'unsafe-inline\'', 'Content-Security-Policy-Report-Only' => 'default-src \'self\' domain-report-only.com; script-src \'self\' \'unsafe-inline\'']),
                ['Content-Security-Policy' => 'default-src \'self\' domain.com; script-src \'self\' \'unsafe-inline\'; style-src \'self\' domain.com \'unsafe-inline\' \'nonce-'.$nonce.'\'', 'Content-Security-Policy-Report-Only' => 'default-src \'self\' domain-report-only.com; script-src \'self\' \'unsafe-inline\'; style-src \'self\' domain-report-only.com \'unsafe-inline\' \'nonce-'.$nonce.'\'', 'X-Content-Security-Policy' => null],
            ],
            [
                $nonce,
                ['csp_script_nonce' => $nonce, 'csp_style_nonce' => $nonce],
                self::createRequest(),
                self::createResponse(['Content-Security-Policy' => 'default-src \'self\' domain.com; script-src \'self\' \'unsafe-inline\'; script-src-elem \'self\'; style-src \'self\' \'unsafe-inline\'; style-src-elem \'self\'', 'Content-Security-Policy-Report-Only' => 'default-src \'self\' domain-report-only.com; script-src \'self\' \'unsafe-inline\'; script-src-elem \'self\'; style-src \'self\' \'unsafe-inline\'; style-src-elem \'self\'']),
                ['Content-Security-Policy' => 'default-src \'self\' domain.com; script-src \'self\' \'unsafe-inline\'; script-src-elem \'self\' \'unsafe-inline\' \'nonce-'.$nonce.'\'; style-src \'self\' \'unsafe-inline\'; style-src-elem \'self\' \'unsafe-inline\' \'nonce-'.$nonce.'\'', 'Content-Security-Policy-Report-Only' => 'default-src \'self\' domain-report-only.com; script-src \'self\' \'unsafe-inline\'; script-src-elem \'self\' \'unsafe-inline\' \'nonce-'.$nonce.'\'; style-src \'self\' \'unsafe-inline\'; style-src-elem \'self\' \'unsafe-inline\' \'nonce-'.$nonce.'\'', 'X-Content-Security-Policy' => null],
            ],
            [
                $nonce,
                ['csp_script_nonce' => $nonce, 'csp_style_nonce' => $nonce],
                self::createRequest(),
                self::createResponse(['Content-Security-Policy' => 'default-src \'none\'', 'Content-Security-Policy-Report-Only' => 'default-src \'none\'']),
                ['Content-Security-Policy' => 'default-src \'none\'; script-src \'unsafe-inline\' \'nonce-'.$nonce.'\'; style-src \'unsafe-inline\' \'nonce-'.$nonce.'\'', 'Content-Security-Policy-Report-Only' => 'default-src \'none\'; script-src \'unsafe-inline\' \'nonce-'.$nonce.'\'; style-src \'unsafe-inline\' \'nonce-'.$nonce.'\'', 'X-Content-Security-Policy' => null],
            ],
            [
                $nonce,
                ['csp_script_nonce' => $nonce, 'csp_style_nonce' => $nonce],
                self::createRequest(),
                self::createResponse(['Content-Security-Policy' => 'script-src \'self\' \'unsafe-inline\'']),
                ['Content-Security-Policy' => 'script-src \'self\' \'unsafe-inline\'', 'X-Content-Security-Policy' => null],
            ],
            [
                $nonce,
                ['csp_script_nonce' => $nonce, 'csp_style_nonce' => $nonce],
                self::createRequest(),
                self::createResponse(['Content-Security-Policy' => 'script-src \'self\'; style-src \'self\'']),
                ['Content-Security-Policy' => 'script-src \'self\' \'unsafe-inline\' \'nonce-'.$nonce.'\'; style-src \'self\' \'unsafe-inline\' \'nonce-'.$nonce.'\'', 'X-Content-Security-Policy' => null],
            ],
            [
                $nonce,
                ['csp_script_nonce' => $nonce, 'csp_style_nonce' => $nonce],
                self::createRequest(),
                self::createResponse(['X-Content-Security-Policy' => 'script-src \'self\' \'unsafe-inline\'']),
                ['X-Content-Security-Policy' => 'script-src \'self\' \'unsafe-inline\'', 'Content-Security-Policy' => null],
            ],
            [
                $nonce,
                ['csp_script_nonce' => $nonce, 'csp_style_nonce' => $nonce],
                self::createRequest(),
                self::createResponse(['X-Content-Security-Policy' => 'script-src \'self\'']),
                ['X-Content-Security-Policy' => 'script-src \'self\' \'unsafe-inline\' \'nonce-'.$nonce.'\'', 'Content-Security-Policy' => null],
            ],
            [
                $nonce,
                ['csp_script_nonce' => $nonce, 'csp_style_nonce' => $nonce],
                self::createRequest(),
                self::createResponse(['X-Content-Security-Policy' => 'script-src \'self\' \'unsafe-inline\' \'sha384-LALALALALAAL\'']),
                ['X-Content-Security-Policy' => 'script-src \'self\' \'unsafe-inline\' \'sha384-LALALALALAAL\' \'nonce-'.$nonce.'\'', 'Content-Security-Policy' => null],
            ],
            [
                $nonce,
                ['csp_script_nonce' => $nonce, 'csp_style_nonce' => $nonce],
                self::createRequest(),
                self::createResponse(['Content-Security-Policy' => 'script-src \'self\'; style-src \'self\'', 'X-Content-Security-Policy' => 'script-src \'self\' \'unsafe-inline\'; style-src \'self\'']),
                ['Content-Security-Policy' => 'script-src \'self\' \'unsafe-inline\' \'nonce-'.$nonce.'\'; style-src \'self\' \'unsafe-inline\' \'nonce-'.$nonce.'\'', 'X-Content-Security-Policy' => 'script-src \'self\' \'unsafe-inline\'; style-src \'self\' \'unsafe-inline\' \'nonce-'.$nonce.'\''],
            ],
        ];
    }

    #[DataProvider('provideCspHeadersToParseLikeBrowsers')]
    public function testCspHeaderIsParsedLikeBrowsersDo(string $csp, string $expectedCsp)
    {
        $cspHandler = new ContentSecurityPolicyHandler($this->mockNonceGenerator('abc'));
        $response = self::createResponse(['Content-Security-Policy' => $csp]);

        $cspHandler->updateResponseHeaders(self::createRequest(), $response);

        $this->assertSame($expectedCsp, $response->headers->get('Content-Security-Policy'));
    }

    public static function provideCspHeadersToParseLikeBrowsers(): iterable
    {
        yield 'tab after a directive name' => [
            "script-src\t'self'; style-src 'self'",
            "script-src 'self' 'unsafe-inline' 'nonce-abc'; style-src 'self' 'unsafe-inline' 'nonce-abc'",
        ];

        yield 'directive names in upper case' => [
            "Script-Src 'self'; STYLE-SRC 'self'",
            "script-src 'self' 'unsafe-inline' 'nonce-abc'; style-src 'self' 'unsafe-inline' 'nonce-abc'",
        ];

        yield 'first of duplicate directives' => [
            "script-src 'self'; script-src 'unsafe-inline'; style-src 'self'",
            "script-src 'self' 'unsafe-inline' 'nonce-abc'; style-src 'self' 'unsafe-inline' 'nonce-abc'",
        ];

        yield 'empty directives' => [
            "default-src 'self';; ",
            "default-src 'self'; script-src 'self' 'unsafe-inline' 'nonce-abc'; style-src 'self' 'unsafe-inline' 'nonce-abc'",
        ];

        yield 'several spaces between sources' => [
            "script-src  'self'  ; style-src 'self'",
            "script-src 'self' 'unsafe-inline' 'nonce-abc'; style-src 'self' 'unsafe-inline' 'nonce-abc'",
        ];
    }

    #[DataProvider('provideCspHeadersWithKeywordsInAnyCase')]
    public function testCspKeywordsAreCaseInsensitive(string $csp, string $expectedCsp)
    {
        $cspHandler = new ContentSecurityPolicyHandler($this->mockNonceGenerator('abc'));
        $response = self::createResponse(['Content-Security-Policy' => $csp]);

        $cspHandler->updateResponseHeaders(self::createRequest(), $response);

        $this->assertSame($expectedCsp, $response->headers->get('Content-Security-Policy'));
    }

    public static function provideCspHeadersWithKeywordsInAnyCase(): iterable
    {
        yield 'unsafe-inline in upper case' => [
            "script-src 'self' 'UNSAFE-INLINE'; style-src 'self' 'Unsafe-Inline'",
            "script-src 'self' 'UNSAFE-INLINE'; style-src 'self' 'Unsafe-Inline'",
        ];

        yield 'nonce in upper case' => [
            "script-src 'self' 'unsafe-inline' 'NONCE-xyz'; style-src 'self' 'UNSAFE-INLINE' 'Nonce-xyz'",
            "script-src 'self' 'unsafe-inline' 'NONCE-xyz' 'nonce-abc'; style-src 'self' 'UNSAFE-INLINE' 'Nonce-xyz' 'nonce-abc'",
        ];

        yield 'hash algorithm in upper case' => [
            "script-src 'unsafe-inline' 'SHA256-xyz='; style-src 'self'",
            "script-src 'unsafe-inline' 'SHA256-xyz=' 'nonce-abc'; style-src 'self' 'unsafe-inline' 'nonce-abc'",
        ];

        yield 'none in upper case' => [
            "default-src 'NONE'",
            "default-src 'NONE'; script-src 'unsafe-inline' 'nonce-abc'; style-src 'unsafe-inline' 'nonce-abc'",
        ];
    }

    #[DataProvider('provideCspHeadersWithStrictDynamic')]
    public function testStrictDynamicDisablesUnsafeInlineForScripts(string $csp, string $expectedCsp)
    {
        $cspHandler = new ContentSecurityPolicyHandler($this->mockNonceGenerator('abc'));
        $response = self::createResponse(['Content-Security-Policy' => $csp]);

        $cspHandler->updateResponseHeaders(self::createRequest(), $response);

        $this->assertSame($expectedCsp, $response->headers->get('Content-Security-Policy'));
    }

    public static function provideCspHeadersWithStrictDynamic(): iterable
    {
        yield 'script-src' => [
            "script-src 'strict-dynamic' 'unsafe-inline' https:; style-src 'unsafe-inline'",
            "script-src 'strict-dynamic' 'unsafe-inline' https: 'nonce-abc'; style-src 'unsafe-inline'",
        ];

        yield 'script-src-elem' => [
            "script-src 'unsafe-inline'; script-src-elem 'strict-dynamic' 'unsafe-inline'; style-src 'unsafe-inline'",
            "script-src 'unsafe-inline'; script-src-elem 'strict-dynamic' 'unsafe-inline' 'nonce-abc'; style-src 'unsafe-inline'",
        ];

        yield 'default-src' => [
            "default-src 'strict-dynamic' 'unsafe-inline'",
            "default-src 'strict-dynamic' 'unsafe-inline'; script-src 'strict-dynamic' 'unsafe-inline' 'nonce-abc'",
        ];

        yield 'keyword in upper case' => [
            "script-src 'STRICT-DYNAMIC' 'unsafe-inline'; style-src 'unsafe-inline'",
            "script-src 'STRICT-DYNAMIC' 'unsafe-inline' 'nonce-abc'; style-src 'unsafe-inline'",
        ];
    }

    private static function createRequest(array $headers = [])
    {
        $request = new Request();
        $request->headers->add($headers);

        return $request;
    }

    private static function createResponse(array $headers = [])
    {
        $response = new Response();
        $response->headers->add($headers);

        return $response;
    }

    private function mockNonceGenerator($value)
    {
        $generator = $this->createStub(NonceGenerator::class);

        $generator
            ->method('generate')
            ->willReturn($value);

        return $generator;
    }

    public function testResetReEnablesCsp()
    {
        $cspHandler = new ContentSecurityPolicyHandler($this->createStub(NonceGenerator::class));

        $cspHandler->disableCsp();
        $cspHandler->reset();

        $response = new Response();
        $response->headers->set('Content-Security-Policy', "default-src 'self'");
        $cspHandler->updateResponseHeaders(new Request(), $response);

        $this->assertTrue($response->headers->has('Content-Security-Policy'));
    }
}
