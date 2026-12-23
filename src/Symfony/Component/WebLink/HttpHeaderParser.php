<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\WebLink;

use Psr\Link\EvolvableLinkProviderInterface;

/**
 * Parses a list of HTTP Link headers into a list of Link instances.
 *
 * @see https://www.rfc-editor.org/rfc/rfc8288.html
 *
 * @author Jérôme Tamarelle <jerome@tamarelle.net>
 */
class HttpHeaderParser
{
    // Regex to match each link entry: <...>; param1=...; param2=...
    private const LINK_PATTERN = '/<([^>]*)>\s*((?:\s*;\s*[a-zA-Z0-9!#$%&\'*+\-.^_`|~]+(?:\s*=\s*(?:"(?:[^"\\\\]|\\\\.)*"|[^";,\s]+))?)*)/';

    // Regex to match parameters: ; key[=value]
    private const PARAM_PATTERN = '/;\s*([a-zA-Z0-9!#$%&\'*+\-.^_`|~]+)(?:\s*=\s*(?:"((?:[^"\\\\]|\\\\.)*)"|([^";,\s]+)))?/';

    private static \Closure $createLink;
    private static \Closure $createLinkProvider;

    /**
     * @param string|string[] $headers Value of the "Link" HTTP header
     */
    public function parse(string|array $headers): EvolvableLinkProviderInterface
    {
        if (\is_array($headers)) {
            $headers = implode(', ', $headers);
        }
        $links = [];

        if (!preg_match_all(self::LINK_PATTERN, $headers, $matches, \PREG_SET_ORDER)) {
            return new GenericLinkProvider();
        }

        self::$createLink ??= \Closure::bind(
            static function (string $href, array $rels, array $attributes): Link {
                $link = new Link(null, $href);
                $link->rel = array_combine($rels, $rels);
                $link->attributes = $attributes;

                return $link;
            },
            null,
            Link::class
        );
        self::$createLinkProvider ??= \Closure::bind(
            static function (array $links): GenericLinkProvider {
                $provider = new GenericLinkProvider();
                foreach ($links as $link) {
                    $provider->links[spl_object_id($link)] = $link;
                }

                return $provider;
            },
            null,
            GenericLinkProvider::class
        );

        foreach ($matches as $match) {
            $href = $match[1];
            $attributesString = $match[2];

            $attributes = [];
            $rels = null;
            if (preg_match_all(self::PARAM_PATTERN, $attributesString, $attributeMatches, \PREG_SET_ORDER | \PREG_UNMATCHED_AS_NULL)) {
                foreach ($attributeMatches as $pm) {
                    // Parameter names are case-insensitive, see https://www.rfc-editor.org/rfc/rfc8288#appendix-B.3
                    $key = strtolower($pm[1]);
                    $value = match (true) {
                        // Quoted value, unescape quoted pairs
                        null !== $pm[2] => preg_replace('/\\\\(.)/s', '$1', $pm[2]),
                        null !== $pm[3] => $pm[3],
                        // No value
                        default => true,
                    };

                    if ('rel' === $key) {
                        // Only the first occurrence of the "rel" attribute is read
                        // Relation types are case-insensitive, see https://www.rfc-editor.org/rfc/rfc8288#appendix-B.2
                        $rels ??= true === $value ? [] : preg_split('/\s+/', strtolower($value), 0, \PREG_SPLIT_NO_EMPTY);
                    } elseif (\is_array($attributes[$key] ?? null)) {
                        $attributes[$key][] = $value;
                    } elseif (isset($attributes[$key])) {
                        $attributes[$key] = [$attributes[$key], $value];
                    } else {
                        $attributes[$key] = $value;
                    }
                }
            }

            $links[] = (self::$createLink)($href, $rels ?? [], $attributes);
        }

        return (self::$createLinkProvider)($links);
    }
}
