<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Bundle\SecurityBundle\Tests\Functional\Bundle\AccessTokenBundle\Security\Http;

use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\HttpClient\Response\MockResponse;

final class OidcDiscoveryResponseFactory
{
    public function __invoke(string $method, string $url): MockResponse
    {
        return match ($url) {
            'https://www.example.com/.well-known/openid-configuration' => new JsonMockResponse([
                'issuer' => 'https://www.example.com',
                'jwks_uri' => 'https://www.example.com/jwks',
                'userinfo_endpoint' => 'https://www.example.com/userinfo',
            ]),
            'https://www.example.com/jwks' => new JsonMockResponse(['keys' => [[
                'kty' => 'EC',
                'use' => 'sig',
                'crv' => 'P-256',
                'x' => '0QEAsI1wGI-dmYatdUZoWSRWggLEpyzopuhwk-YUnA4',
                'y' => 'KYl-qyZ26HobuYwlQh-r0iHX61thfP82qqEku7i0woo',
            ]]]),
            default => new MockResponse('', ['http_code' => 404]),
        };
    }
}
