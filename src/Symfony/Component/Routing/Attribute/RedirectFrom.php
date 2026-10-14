<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Routing\Attribute;

/**
 * Adds a route that redirects to the route defined by the #[Route] attribute next to it.
 *
 *     #[Route('/blog/{slug}', name: 'blog_show')]
 *     #[RedirectFrom('/articles/{slug}', permanent: true)]
 *     public function show(string $slug): Response
 *
 * The redirect route is named after the route it redirects to, with a "_redirect" suffix, unless a name is given.
 * The #[Route] attribute of the class prefixes its name, but not its path.
 * It gets the host, requirements, options, schemes, methods, condition, priority, firewall and stateless option of the route it redirects to,
 * and the defaults of the variables of the host and of the variables that both paths have.
 * The _locale of its path is ignored when that route has a path without locale and no {_locale} placeholder, as it could end up in the query string.
 * With keepQueryParams, the _locale of the query string is ignored when that route is localized and has no {_locale} placeholder, as it could select a locale that the route doesn't have.
 * It comes right after that route, before the routes declared below it.
 */
#[\Attribute(\Attribute::IS_REPEATABLE | \Attribute::TARGET_CLASS | \Attribute::TARGET_METHOD)]
final class RedirectFrom
{
    /**
     * @param string      $path              The path to redirect from (i.e. "/articles/{slug}")
     * @param string|null $name              The name of the redirect route
     * @param bool        $permanent         Whether the redirection is permanent
     * @param bool|array  $ignoreAttributes  Whether to ignore the route attributes, or the list of attributes to ignore
     * @param bool        $keepRequestMethod Whether the redirection keeps the HTTP request method
     * @param bool        $keepQueryParams   Whether the redirection keeps the query parameters
     *
     * @stable-parameter-names
     */
    public function __construct(
        public string $path,
        public ?string $name = null,
        public bool $permanent = false,
        public bool|array $ignoreAttributes = false,
        public bool $keepRequestMethod = false,
        public bool $keepQueryParams = false,
    ) {
    }
}
