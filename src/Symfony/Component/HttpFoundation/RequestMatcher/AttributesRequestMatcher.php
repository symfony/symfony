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
 * Checks the Request attributes matches all regular expressions.
 *
 * @author Fabien Potencier <fabien@symfony.com>
 */
class AttributesRequestMatcher implements RequestMatcherInterface
{
    /**
     * @param array<string, string> $regexps
     */
    public function __construct(private readonly array $regexps)
    {
    }

    public function matches(Request $request): bool
    {
        foreach ($this->regexps as $key => $regexp) {
            $attribute = $request->attributes->get($key);
            if (!\is_string($attribute)) {
                return false;
            }
            // "s" and "D" make "." and "$" read newlines the same way as the router
            if (!$match = preg_match('{'.$regexp.'}sD', $attribute)) {
                // PCRE gives up on a subject that exhausts its limits, e.g. a long value: reading this as "no match" would skip the rule
                if (false === $match && \in_array(preg_last_error(), [\PREG_BACKTRACK_LIMIT_ERROR, \PREG_RECURSION_LIMIT_ERROR, \PREG_JIT_STACKLIMIT_ERROR], true)) {
                    throw new BadRequestException(\sprintf('Cannot match the "%s" attribute of the request against "%s": "%s".', $key, $regexp, preg_last_error_msg()));
                }

                return false;
            }
        }

        return true;
    }
}
