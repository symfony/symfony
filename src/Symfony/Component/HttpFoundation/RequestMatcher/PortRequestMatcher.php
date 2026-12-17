<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HttpFoundation\RequestMatcher;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestMatcherInterface;

/**
 * Checks the HTTP port of a Request.
 *
 * @author Fabien Potencier <fabien@symfony.com>
 */
class PortRequestMatcher implements RequestMatcherInterface
{
    public function __construct(private readonly int $port)
    {
    }

    public function matches(Request $request): bool
    {
        // match the port the request was received on: Request::getPort() reads the Host header, whose port the client chooses
        $port = $request->server->get('SERVER_PORT');

        if (null === $port || $request->isFromTrustedProxy() && (Request::getTrustedHeaderSet() & Request::HEADER_X_FORWARDED_PORT) && $request->headers->has('X-Forwarded-Port')) {
            $port = $request->getPort();
        }

        return (int) $port === $this->port;
    }
}
