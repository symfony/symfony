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

use Symfony\Component\HttpFoundation\Exception\BadRequestException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestMatcherInterface;

/**
 * Checks the Request URL path info matches a regular expression.
 *
 * @author Fabien Potencier <fabien@symfony.com>
 */
class PathRequestMatcher implements RequestMatcherInterface
{
    public function __construct(private readonly string $regexp)
    {
    }

    public function matches(Request $request): bool
    {
        $match = preg_match('{'.$this->regexp.'}sD', rawurldecode($request->getPathInfo()));

        // PCRE gives up on a subject that exhausts its limits, e.g. a long path: reading this as "no match" would skip the rule
        if (false === $match && \in_array(preg_last_error(), [\PREG_BACKTRACK_LIMIT_ERROR, \PREG_RECURSION_LIMIT_ERROR, \PREG_JIT_STACKLIMIT_ERROR], true)) {
            throw new BadRequestException(\sprintf('Cannot match the path of the request against "%s": "%s".', $this->regexp, preg_last_error_msg()));
        }

        return (bool) $match;
    }
}
