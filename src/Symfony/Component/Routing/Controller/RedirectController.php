<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Routing\Controller;

use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\Routing\Exception\ExceptionInterface;
use Symfony\Component\Routing\Exception\InvalidParameterException;
use Symfony\Component\Routing\Exception\RouteNotFoundException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Redirects a request to another URL.
 *
 * @author Fabien Potencier <fabien@symfony.com>
 *
 * @final
 */
class RedirectController
{
    public function __construct(
        private ?UrlGeneratorInterface $router = null,
        private ?int $httpPort = null,
        private ?int $httpsPort = null,
    ) {
    }

    /**
     * Redirects to another route with the given name.
     *
     * The response status code is 302 if the permanent parameter is false (default),
     * and 301 if the redirection is permanent.
     *
     * In case the route name is empty, the status code will be 404 when permanent is false
     * and 410 otherwise.
     *
     * @param string     $route             The route name to redirect to
     * @param bool       $permanent         Whether the redirection is permanent
     * @param bool|array $ignoreAttributes  Whether to ignore attributes or an array of attributes to ignore
     * @param bool       $keepRequestMethod Whether redirect action should keep HTTP request method
     *
     * @throws HttpException In case the route name is empty
     */
    public function redirectAction(Request $request, string $route, bool $permanent = false, bool|array $ignoreAttributes = false, bool $keepRequestMethod = false, bool $keepQueryParams = false): Response
    {
        if ('' == $route) {
            throw new HttpException($permanent ? 410 : 404);
        }

        $attributes = [];
        $query = [];
        if (false === $ignoreAttributes || \is_array($ignoreAttributes)) {
            $attributes = $request->attributes->get('_route_params');

            if ($keepQueryParams) {
                if ($query = $request->server->get('QUERY_STRING')) {
                    $query = HeaderUtils::parseQuery($query);
                } else {
                    $query = $request->query->all();
                }

                // keep the names the query string provides on its own, the parameters of the source route winning
                $query = array_diff_key($query, (array) $attributes);
                $attributes = array_merge($query, $attributes);
            }

            // "_stateless" and "_firewall" are about the source route
            unset($attributes['_stateless'], $attributes['_firewall'], $attributes['route'], $attributes['permanent'], $attributes['ignoreAttributes'], $attributes['keepRequestMethod'], $attributes['keepQueryParams']);
            unset($query['route'], $query['permanent'], $query['ignoreAttributes'], $query['keepRequestMethod'], $query['keepQueryParams']);
            if ($ignoreAttributes) {
                $attributes = array_diff_key($attributes, array_flip($ignoreAttributes));
                $query = array_diff_key($query, array_flip($ignoreAttributes));
            }
        }

        if ($keepRequestMethod) {
            $statusCode = $permanent ? 308 : 307;
        } else {
            $statusCode = $permanent ? 301 : 302;
        }

        $url = $this->generateUrl($route, $attributes);

        // the query string is chosen by the client: it may fill query parameters and path placeholders of the
        // target route, but not its host, which would make the redirection point to a site of its choosing;
        // leaving a parameter out can select another route of the same name, whose host is checked in turn
        while ($query && null !== ($host = self::getUrlHost($url)) && strtolower($host) !== $request->getHost() && $hostParameters = $this->getHostParameters($route, $attributes, $query, $host)) {
            $attributes = array_diff_key($attributes, $hostParameters);
            $query = array_diff_key($query, $hostParameters);
            $url = $this->generateUrl($route, $attributes);
        }

        return new RedirectResponse($url, $statusCode);
    }

    private function generateUrl(string $route, array $attributes): string
    {
        try {
            $url = $this->router->generate($route, $attributes, UrlGeneratorInterface::ABSOLUTE_URL);
        } catch (InvalidParameterException $e) {
            throw new HttpException(404, $e->getMessage(), $e);
        }

        // the generator returns an empty string instead of throwing when requirements are not strict
        if ('' === $url) {
            throw new HttpException(404);
        }

        return $url;
    }

    /**
     * Returns the parameters of the query string that fill a placeholder of the host of the target route.
     *
     * A parameter fills the host when another value of the parameter changes the host. The routes are not
     * read, because that would load all of them on each redirection in production.
     */
    private function getHostParameters(string $route, array $attributes, array $query, string $host): array
    {
        $hostParameters = [];

        foreach ($query as $name => $value) {
            // the value of a host placeholder is found as is in the host
            if (!\is_scalar($value) || '' === $value = (string) $value) {
                continue;
            }
            if (false === stripos($host, $value)) {
                continue;
            }

            // Try values that fit common route requirements, including valid IPv6 literals.
            $otherValues = [
                strtr($value, 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789', 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz1234567890'),
                strtr($value, 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789', 'bcdefghijklmnopqrstuvwxyzaBCDEFGHIJKLMNOPQRSTUVWXYZA1234567890'),
                $value.$value,
            ];
            if ('[' === $value[0] && ']' === $value[-1]) {
                array_unshift($otherValues, '[::1]' !== $value ? '[::1]' : '[::2]');
            }

            // If none can be generated, assume the parameter fills the host.
            $fillsHost = true;
            foreach ($otherValues as $otherValue) {
                if ($otherValue === $value) {
                    continue;
                }

                try {
                    $otherUrl = $this->router->generate($route, [$name => $otherValue] + $attributes, UrlGeneratorInterface::ABSOLUTE_URL);
                } catch (RouteNotFoundException) {
                    // Keep a route selector such as "_locale".
                    $fillsHost = false;
                    break;
                } catch (ExceptionInterface) {
                    continue;
                }

                if ('' !== $otherUrl) {
                    $fillsHost = self::getUrlHost($otherUrl) !== $host;
                    break;
                }
            }

            if ($fillsHost) {
                $hostParameters[$name] = true;
            }
        }

        return $hostParameters;
    }

    /**
     * Redirects to a URL.
     *
     * The response status code is 302 if the permanent parameter is false (default),
     * and 301 if the redirection is permanent.
     *
     * In case the path is empty, the status code will be 404 when permanent is false
     * and 410 otherwise.
     *
     * @param string      $path              The absolute path or URL to redirect to
     * @param bool        $permanent         Whether the redirect is permanent or not
     * @param string|null $scheme            The URL scheme (null to keep the current one)
     * @param int|null    $httpPort          The HTTP port (null to keep the current one for the same scheme or the default configured port)
     * @param int|null    $httpsPort         The HTTPS port (null to keep the current one for the same scheme or the default configured port)
     * @param bool        $keepRequestMethod Whether redirect action should keep HTTP request method
     *
     * @throws HttpException In case the path is empty
     */
    public function urlRedirectAction(Request $request, string $path, bool $permanent = false, ?string $scheme = null, ?int $httpPort = null, ?int $httpsPort = null, bool $keepRequestMethod = false): Response
    {
        if ('' === $path) {
            throw new HttpException($permanent ? 410 : 404);
        }

        if ($keepRequestMethod) {
            $statusCode = $permanent ? 308 : 307;
        } else {
            $statusCode = $permanent ? 301 : 302;
        }

        if (!\in_array($scheme = strtolower($scheme ?? ''), ['http', 'https'], true)) {
            $scheme = $request->getScheme();
        }

        if (str_starts_with($path, '//')) {
            $path = $scheme.':'.$path;
        }

        $urlParts = parse_url($path);

        // redirect if the path is a full URL
        // a host is required for http(s) URLs, since browsers resolve "https:\\example.com" to another host
        if (isset($urlParts['scheme']) && (isset($urlParts['host']) || !\in_array(strtolower($urlParts['scheme']), ['http', 'https'], true))) {
            return new RedirectResponse($path, $statusCode);
        }

        if ($qs = $request->server->get('QUERY_STRING') ?: $request->getQueryString()) {
            if (!str_contains($path, '?')) {
                $qs = '?'.$qs;
            } else {
                $qs = '&'.$qs;
            }
        }

        $port = '';
        if ('http' === $scheme) {
            if (null === $httpPort) {
                if ('http' === $request->getScheme()) {
                    $httpPort = $request->getPort();
                } else {
                    $httpPort = $this->httpPort;
                }
            }

            if (null !== $httpPort && 80 != $httpPort) {
                $port = ":$httpPort";
            }
        } elseif ('https' === $scheme) {
            if (null === $httpsPort) {
                if ('https' === $request->getScheme()) {
                    $httpsPort = $request->getPort();
                } else {
                    $httpsPort = $this->httpsPort;
                }
            }

            if (null !== $httpsPort && 443 != $httpsPort) {
                $port = ":$httpsPort";
            }
        }

        // a path that doesn't start with "/" would change the host
        if (!str_starts_with($path, '/')) {
            $path = '/'.$path;
        }

        $url = $scheme.'://'.$request->getHost().$port.$request->getBaseUrl().$path.$qs;

        return new RedirectResponse($url, $statusCode);
    }

    public function __invoke(Request $request): Response
    {
        $p = $request->attributes->get('_route_params', []);

        if (\array_key_exists('route', $p)) {
            if (\array_key_exists('path', $p)) {
                throw new \RuntimeException(\sprintf('Ambiguous redirection settings, use the "path" or "route" parameter, not both: "%s" and "%s" found respectively in "%s" routing configuration.', $p['path'], $p['route'], $request->attributes->get('_route')));
            }

            return $this->redirectAction($request, $p['route'], $p['permanent'] ?? false, $p['ignoreAttributes'] ?? false, $p['keepRequestMethod'] ?? false, $p['keepQueryParams'] ?? false);
        }

        if (\array_key_exists('path', $p)) {
            return $this->urlRedirectAction($request, $p['path'], $p['permanent'] ?? false, $p['scheme'] ?? null, $p['httpPort'] ?? null, $p['httpsPort'] ?? null, $p['keepRequestMethod'] ?? false);
        }

        throw new \RuntimeException(\sprintf('The parameter "path" or "route" is required to configure the redirect action in "%s" routing configuration.', $request->attributes->get('_route')));
    }

    /**
     * Returns the host of a generated URL, byte for byte.
     *
     * parse_url() is not used because it replaces control characters, and more bytes depending on the locale.
     */
    private static function getUrlHost(string $url): ?string
    {
        if (!preg_match('#^(?:[a-zA-Z][a-zA-Z0-9+.\-]*+:)?//([^/?\#\\\\]*+)#', $url, $m)) {
            return null;
        }

        return preg_replace('/:[0-9]*+$/D', '', $m[1]);
    }
}

if (!class_exists('Symfony\Bundle\FrameworkBundle\Controller\RedirectController', false)) {
    class_alias(RedirectController::class, 'Symfony\Bundle\FrameworkBundle\Controller\RedirectController');
}
