<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Security\Http;

use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Exception\ExceptionInterface;
use Symfony\Component\Routing\Exception\MethodNotAllowedException;
use Symfony\Component\Routing\Exception\ResourceNotFoundException;
use Symfony\Component\Routing\Generator\ConfigurableRequirementsInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Routing\Matcher\RequestMatcherInterface;
use Symfony\Component\Routing\Matcher\UrlMatcherInterface;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;
use Symfony\Component\Routing\Router;
use Symfony\Component\Routing\RouterInterface;

/**
 * Encapsulates the logic needed to create sub-requests, redirect the user, and match URLs.
 *
 * @author Fabien Potencier <fabien@symfony.com>
 */
class HttpUtils
{
    private ?UrlGeneratorInterface $urlGenerator;
    private UrlMatcherInterface|RequestMatcherInterface|null $urlMatcher;
    private ?string $domainRegexp;
    private ?string $secureDomainRegexp;

    /**
     * @param $domainRegexp       A regexp the target of HTTP redirections must match, scheme included
     * @param $secureDomainRegexp A regexp the target of HTTP redirections must match when the scheme is "https"
     *
     * @throws \InvalidArgumentException
     */
    public function __construct(?UrlGeneratorInterface $urlGenerator = null, UrlMatcherInterface|RequestMatcherInterface|null $urlMatcher = null, ?string $domainRegexp = null, ?string $secureDomainRegexp = null)
    {
        $this->urlGenerator = $urlGenerator;
        $this->urlMatcher = $urlMatcher;
        $this->domainRegexp = $domainRegexp;
        $this->secureDomainRegexp = $secureDomainRegexp;
    }

    /**
     * Creates a redirect Response.
     *
     * @param string $path   A path (an absolute path (/foo), an absolute URL (http://...), or a route name (foo))
     * @param int    $status The HTTP status code (302 "Found" by default)
     */
    public function createRedirectResponse(Request $request, string $path, int $status = 302): RedirectResponse
    {
        // The host ends at the first "/", "\", "?" or "#", as in browsers.
        // A "\" right after the host fails the check, because other URL parsers don't end the host there.
        if (null !== $this->secureDomainRegexp && 'https' === $this->urlMatcher->getContext()->getScheme() && preg_match('#^https?:[/\\\\]{2,}+[^/\\\\?\#]*+\\\\?#i', $path, $host) && !preg_match(\sprintf($this->secureDomainRegexp, preg_quote($request->getHttpHost())), $host[0])) {
            $path = '/';
        }
        if (null !== $this->domainRegexp && preg_match('#^https?:[/\\\\]{2,}+[^/\\\\?\#]*+\\\\?#i', $path, $host) && !preg_match(\sprintf($this->domainRegexp, preg_quote($request->getHttpHost())), $host[0])) {
            $path = '/';
        }

        return new RedirectResponse($this->generateUri($request, $path), $status);
    }

    /**
     * Creates a Request.
     *
     * @param string $path A path (an absolute path (/foo), an absolute URL (http://...), or a route name (foo))
     */
    public function createRequest(Request $request, string $path): Request
    {
        $server = $request->server->all();

        if ($trustedProxies = Request::getTrustedProxies()) {
            Request::setTrustedProxies([], Request::getTrustedHeaderSet());
        }
        $request->server->remove('SYMFONY_SUB_REQUEST_TRUSTED_HEADER_SET');

        // Trusted proxies are disabled above, so getBaseUrl() now returns only the
        // webserver-derived portion of the base URL (e.g. an Apache "Alias /myapp …"
        // sub-directory install). That portion must remain in the generated sub-request
        // URI so it can re-detect its own base URL from SCRIPT_NAME/REQUEST_URI; only
        // the trusted-proxy prefix is dropped from the URL generator's context here,
        // otherwise it would be doubled once the sub-request is processed.
        $context = $this->urlGenerator?->getContext();
        $contextBaseUrl = $context?->getBaseUrl();
        $realBaseUrl = null !== $context ? $request->getBaseUrl() : null;
        if ($resetBaseUrl = $contextBaseUrl !== $realBaseUrl) {
            $context->setBaseUrl($realBaseUrl);
        }

        try {
            // an empty content keeps the sub-request from reading the body of the main request from php://input
            $newRequest = Request::create($this->generateUri($request, $path), 'get', [], $request->cookies->all(), [], $server, '');
        } finally {
            if ($trustedProxies) {
                Request::setTrustedProxies($trustedProxies, Request::getTrustedHeaderSet());
            }
            if (isset($server['SYMFONY_SUB_REQUEST_TRUSTED_HEADER_SET'])) {
                $request->server->set('SYMFONY_SUB_REQUEST_TRUSTED_HEADER_SET', $server['SYMFONY_SUB_REQUEST_TRUSTED_HEADER_SET']);
            }
            if ($resetBaseUrl) {
                $context->setBaseUrl($contextBaseUrl);
            }
        }

        static $setSession;

        $setSession ??= \Closure::bind(static function ($newRequest, $request) { $newRequest->session = $request->session; }, null, Request::class);
        $setSession($newRequest, $request);

        if ($request->attributes->has(SecurityRequestAttributes::AUTHENTICATION_ERROR)) {
            $newRequest->attributes->set(SecurityRequestAttributes::AUTHENTICATION_ERROR, $request->attributes->get(SecurityRequestAttributes::AUTHENTICATION_ERROR));
        }
        if ($request->attributes->has(SecurityRequestAttributes::ACCESS_DENIED_ERROR)) {
            $newRequest->attributes->set(SecurityRequestAttributes::ACCESS_DENIED_ERROR, $request->attributes->get(SecurityRequestAttributes::ACCESS_DENIED_ERROR));
        }
        if ($request->attributes->has(SecurityRequestAttributes::LAST_USERNAME)) {
            $newRequest->attributes->set(SecurityRequestAttributes::LAST_USERNAME, $request->attributes->get(SecurityRequestAttributes::LAST_USERNAME));
        }

        if ($request->get('_format')) {
            $newRequest->attributes->set('_format', $request->get('_format'));
        }
        if ($request->getDefaultLocale() !== $request->getLocale()) {
            $newRequest->setLocale($request->getLocale());
        }

        return $newRequest;
    }

    /**
     * Checks that a given path matches the Request.
     *
     * @param string $path A path (an absolute path (/foo), an absolute URL (http://...), or a route name (foo))
     *
     * @return bool true if the path is the same as the one from the Request, false otherwise
     */
    public function checkRequestPath(Request $request, string $path): bool
    {
        if ('/' !== $path[0]) {
            // Shortcut if request has already been matched before
            if ($request->attributes->has('_route')) {
                return $path === $request->attributes->get('_route') || $this->targetsMatchedRoute($request, $path, $request->attributes->get('_route'), $request->attributes->get('_route_params', []));
            }

            try {
                // matching a request is more powerful than matching a URL path + context, so try that first
                if ($this->urlMatcher instanceof RequestMatcherInterface) {
                    $parameters = $this->urlMatcher->matchRequest($request);
                } else {
                    $parameters = $this->urlMatcher->match($request->getPathInfo());
                }

                return isset($parameters['_route']) && ($path === $parameters['_route'] || $this->targetsMatchedRoute($request, $path, $parameters['_route'], $parameters));
            } catch (MethodNotAllowedException) {
                return false;
            } catch (ResourceNotFoundException) {
                return false;
            }
        }

        return $path === rawurldecode($request->getPathInfo());
    }

    /**
     * Generates a URI, based on the given path or absolute URL.
     *
     * @param string $path A path (an absolute path (/foo), an absolute URL (http://...), or a route name (foo))
     *
     * @throws \LogicException
     */
    public function generateUri(Request $request, string $path): string
    {
        $url = parse_url($path);

        if ('' === $path || isset($url['scheme'], $url['host'])) {
            return $path;
        }

        if ('/' === $path[0]) {
            return $request->getUriForPath($path);
        }

        if (null === $this->urlGenerator) {
            throw new \LogicException('You must provide a UrlGeneratorInterface instance to be able to use routes.');
        }

        // only scalars and stringables can fill path variables, the query string is removed below
        $parameters = [];
        foreach ($request->attributes->all() as $key => $value) {
            if ($value instanceof \Stringable) {
                $parameters[$key] = (string) $value;
            } elseif (!\is_array($value) && !\is_object($value)) {
                $parameters[$key] = $value;
            }
        }

        $url = $this->urlGenerator->generate($path, $parameters, UrlGeneratorInterface::ABSOLUTE_URL);

        // unnecessary query string parameters must be removed from URL
        // (ie. query parameters that are presents in $attributes)
        // fortunately, they all are, so we have to remove entire query string
        $position = strpos($url, '?');
        if (false !== $position) {
            $fragment = parse_url($url, \PHP_URL_FRAGMENT);
            $url = substr($url, 0, $position);
            // fragment must be preserved
            if ($fragment) {
                $url .= "#$fragment";
            }
        }

        return $url;
    }

    /**
     * Tells whether the given route name designates the route that matched the current request.
     *
     * This makes route aliases work, since matching a request always yields the canonical route name.
     */
    private function targetsMatchedRoute(Request $request, string $route, mixed $matchedRoute, array $parameters): bool
    {
        if (!$this->urlGenerator instanceof RouterInterface || !\is_string($matchedRoute)) {
            return false;
        }

        unset($parameters['_route'], $parameters['_controller']);

        // a parameter that doesn't match the requirements of the route should fail the check instead of logging an error
        $generator = $this->urlGenerator instanceof Router ? $this->urlGenerator->getGenerator() : $this->urlGenerator;
        $generator = $generator instanceof ConfigurableRequirementsInterface ? $generator : null;
        $strictRequirements = $generator?->isStrictRequirements();
        $generator?->setStrictRequirements(true);

        try {
            $url = $this->urlGenerator->generate($route, $parameters);
        } catch (ExceptionInterface) {
            return false;
        } finally {
            $generator?->setStrictRequirements($strictRequirements);
        }

        if ($url !== $request->getBaseUrl().$request->getPathInfo()) {
            return false;
        }

        // another route can have the same path, with other methods or conditions: generating a URL ignores them
        $routes = $this->urlGenerator->getRouteCollection();
        $locale = $parameters['_locale'] ?? $this->urlGenerator->getContext()->getParameter('_locale');

        return null !== ($target = self::getRoute($routes, $matchedRoute, $locale)) && $target === self::getRoute($routes, $route, $locale);
    }

    /**
     * Returns the route that the URL generator uses for the given name.
     */
    private static function getRoute(RouteCollection $routes, string $name, mixed $locale): ?Route
    {
        if (\is_string($locale) && '' !== $locale) {
            do {
                if (null !== ($route = $routes->get($name.'.'.$locale)) && $route->getDefault('_canonical_route') === $name) {
                    return $route;
                }
            } while (false !== $locale = strstr($locale, '_', true));
        }

        return $routes->get($name);
    }
}
