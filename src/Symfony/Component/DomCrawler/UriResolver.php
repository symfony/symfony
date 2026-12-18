<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\DomCrawler;

/**
 * The UriResolver class takes an URI (relative, absolute, fragment, etc.)
 * and turns it into an absolute URI against another given base URI.
 *
 * @author Fabien Potencier <fabien@symfony.com>
 * @author Grégoire Pineau <lyrixx@lyrixx.info>
 */
class UriResolver
{
    /**
     * Resolves a URI according to a base URI.
     *
     * For example if $uri=/foo/bar and $baseUri=https://symfony.com it will
     * return https://symfony.com/foo/bar
     *
     * If the $uri is not absolute you must pass an absolute $baseUri
     */
    public static function resolve(string $uri, ?string $baseUri): string
    {
        $uri = trim($uri);

        // absolute URL?
        if (preg_match('/^[a-z][a-z0-9+\-.]*:/i', $uri)) {
            return $uri;
        }

        // keep network-path references that parse_url() rejects, like "//", as is
        if (str_starts_with($uri, '//') && false === parse_url(\strlen($uri) !== strcspn($uri, '?#') ? $uri : $uri.'#')) {
            return $uri;
        }

        if (null === $baseUri) {
            throw new \InvalidArgumentException('The URI is relative, so you must define its base URI passing an absolute URL.');
        }

        // empty URI
        if ('' === $uri) {
            return self::cleanupAnchor($baseUri);
        }

        // an anchor
        if ('#' === $uri[0]) {
            return self::cleanupAnchor($baseUri).$uri;
        }

        $baseUriCleaned = self::cleanupUri($baseUri);

        if ('?' === $uri[0]) {
            return $baseUriCleaned.$uri;
        }

        // absolute URL with relative schema
        if (str_starts_with($uri, '//')) {
            return preg_replace('#^([^/]*)//.*$#s', '$1', $baseUriCleaned).$uri;
        }

        $baseUriCleaned = preg_replace('#^(.*?//[^/]*)(?:\/.*)?$#s', '$1', $baseUriCleaned);

        // An absolute path without dot segments can keep its query and fragment attached.
        if ('/' === $uri[0] && !str_contains($uri, '/.')) {
            return $baseUriCleaned.$uri;
        }

        $pos = strcspn($uri, '?#');
        $queryAndFragment = substr($uri, $pos);
        $uri = substr($uri, 0, $pos);

        if ('/' === $uri[0]) {
            // absolute path
            $path = self::canonicalizePath($uri);
        } else {
            // relative path
            $path = substr($baseUri, \strlen($baseUriCleaned));
            $path = substr($path, 0, strcspn($path, '?#'));
            $path = self::canonicalizePath((str_contains($path, '/') ? substr($path, 0, strrpos($path, '/')) : '').'/'.$uri);
        }

        return $baseUriCleaned.('' === $path || '/' !== $path[0] ? '/' : '').$path.$queryAndFragment;
    }

    /**
     * Returns the canonicalized URI path (see RFC 3986, section 5.2.4).
     */
    private static function canonicalizePath(string $path): string
    {
        if (!str_contains($path, '/.')) {
            return $path;
        }

        if (str_ends_with($path, '/.') || str_ends_with($path, '/..')) {
            $path .= '/';
        }

        $output = [];

        foreach (explode('/', $path) as $segment) {
            if ('..' === $segment) {
                if (\count($output) > 1) {
                    array_pop($output);
                }
            } elseif ('.' !== $segment) {
                $output[] = $segment;
            }
        }

        return implode('/', $output);
    }

    /**
     * Removes the query string and the anchor from the given uri.
     */
    private static function cleanupUri(string $uri): string
    {
        return self::cleanupQuery(self::cleanupAnchor($uri));
    }

    /**
     * Removes the query string from the uri.
     */
    private static function cleanupQuery(string $uri): string
    {
        if (false !== $pos = strpos($uri, '?')) {
            return substr($uri, 0, $pos);
        }

        return $uri;
    }

    /**
     * Removes the anchor from the uri.
     */
    private static function cleanupAnchor(string $uri): string
    {
        if (false !== $pos = strpos($uri, '#')) {
            return substr($uri, 0, $pos);
        }

        return $uri;
    }
}
