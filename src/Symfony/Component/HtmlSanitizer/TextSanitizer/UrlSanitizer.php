<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlSanitizer\TextSanitizer;

use League\Uri\Exceptions\SyntaxError;
use League\Uri\UriString;

/**
 * @internal
 */
final class UrlSanitizer
{
    /**
     * Characters with no legitimate place in a URL: explicit-direction BiDi
     * formatting marks plus Unicode whitespace and the zero-width no-break
     * space. ASCII space is tolerated and percent-encoded by parse().
     *
     * The characters are matched as UTF-8 byte sequences: with the "u" modifier,
     * preg_match() returns false on malformed UTF-8, which percent-decoding can
     * produce, and the check would then be skipped.
     */
    private const DENIED_CHARS_PATTERN = '/[\t\n\x0B\f\r]'
        .'|\xC2[\x85\xA0]'                // U+0085, U+00A0
        .'|\xE1\x9A\x80'                  // U+1680
        .'|\xE2\x80[\x80-\x8A\xA8-\xAF]'  // U+2000-U+200A, U+2028-U+202F
        .'|\xE2\x81[\x9F\xA6-\xA9]'       // U+205F, U+2066-U+2069
        .'|\xE3\x80\x80'                  // U+3000
        .'|\xEF\xBB\xBF/';                // U+FEFF

    /**
     * Sanitizes a given URL string.
     *
     * In addition to ensuring $input is a valid URL, this sanitizer checks that:
     *   * the URL's host is allowed ;
     *   * the URL's scheme is allowed ;
     *   * the URL is allowed to be relative if it is ;
     *
     * It also transforms the URL to HTTPS if requested.
     */
    public static function sanitize(?string $input, ?array $allowedSchemes = null, bool $forceHttps = false, ?array $allowedHosts = null, bool $allowRelative = false): ?string
    {
        if (!$input) {
            return null;
        }

        // Schemes that browsers parse per WHATWG, where the authority is optional
        // and the number of slashes is not significant, must carry exactly the two
        // slashes RFC 3986 requires; otherwise the host seen by the browser is not
        // the host this sanitizer checks against the allowed hosts. The same holds
        // for scheme-relative URLs: "///host" is a path for RFC 3986 but an
        // authority for browsers.
        if (false !== strpbrk($input, '\\') || preg_match('~^(?:https?|ftp|wss?):(?!//[^/])|^///~i', $input)) {
            return null;
        }

        $url = self::parse($input);

        // Malformed URL
        if (!$url || !\is_array($url)) {
            return null;
        }

        // No scheme and relative not allowed
        if (!$allowRelative && !$url['scheme']) {
            return null;
        }

        // Forbidden scheme
        if ($url['scheme'] && null !== $allowedSchemes && !\in_array($url['scheme'], $allowedSchemes, true)) {
            return null;
        }

        // A view-source URL wraps another URL, which has to pass the same checks;
        // browsers reject a view-source URL wrapped in another one
        if ('view-source' === $url['scheme']) {
            $nested = substr($input, \strlen('view-source:'));

            if (0 === strncasecmp($nested, 'view-source:', 12) || null === $nested = self::sanitize($nested, $allowedSchemes, $forceHttps, $allowedHosts, $allowRelative)) {
                return null;
            }

            return 'view-source:'.$nested;
        }

        // If the scheme used is not supposed to have a host, do not check the host
        if (!self::isHostlessScheme($url['scheme'])) {
            // An empty authority is never a valid destination, and rebuilding the URL
            // around it changes the number of slashes in front of the path, which
            // browsers would then read as an authority
            if ('' === $url['host']) {
                return null;
            }

            // No host and relative not allowed; "0" is a host, not a missing one
            if (!$allowRelative && null === $url['host']) {
                return null;
            }

            // Forbidden host
            if (null !== $url['host'] && null !== $allowedHosts && !self::isAllowedHost($url['host'], $allowedHosts)) {
                return null;
            }
        }

        // Force HTTPS
        if ($forceHttps && 'http' === $url['scheme']) {
            $url['scheme'] = 'https';
        }

        try {
            return UriString::build($url);
        } catch (SyntaxError) {
            return null;
        }
    }

    /**
     * Parses a given URL and returns an array of its components.
     *
     * @return array{
     *     scheme:?string,
     *     user:?string,
     *     pass:?string,
     *     host:?string,
     *     port:?int,
     *     path:string,
     *     query:?string,
     *     fragment:?string
     * }|null
     */
    public static function parse(string $url): ?array
    {
        if (!$url) {
            return null;
        }

        try {
            // Reject explicit-direction BiDi formatting characters and non-space
            // whitespace: they have no legitimate place in a URL and enable
            // visual spoofing of the rendered href when the URL is later
            // embedded in HTML or decoded by a downstream consumer.
            if (preg_match(self::DENIED_CHARS_PATTERN, $url)) {
                return null;
            }

            // Browsers tolerate spaces inside path/query/fragment by transparently
            // percent-encoding them. Mirror that behavior, but never inside the
            // scheme or authority (where spaces are illegal); the whitespace check
            // below rejects any space that didn't fit in the encoded slice.
            if (str_contains($url, ' ')) {
                if (str_starts_with($url, ' ')) {
                    return null;
                }

                if (false !== $i = strpos($url, '://')) {
                    $i += 3 + strcspn($url, '/?#', $i + 3);
                } elseif (str_starts_with($url, '//')) {
                    $i = 2 + strcspn($url, '/?#', 2);
                } elseif (preg_match('#^[a-z][a-z0-9+.\-]*:#i', $url)) {
                    // Hostless scheme (data:, mailto:, …): browsers percent-encode spaces
                    // in the query, as in "mailto:a@b.c?subject=Hello World". Leave the
                    // path untouched and let the whitespace check reject it.
                    $i = strcspn($url, '?');
                } else {
                    $i = 0;
                }

                $url = substr($url, 0, $i).str_replace(' ', '%20', substr($url, $i));
            }

            if (preg_match('/\s/', $url)) {
                return null;
            }

            $parsedUrl = UriString::parse($url);
            if (isset($parsedUrl['scheme'])) {
                $parsedUrl['scheme'] = strtolower($parsedUrl['scheme']);
            }

            // Without a scheme and an authority, RFC 3986 forbids a colon in the first path segment (section 4.2), which would otherwise be read as a scheme.
            // Older league/uri versions only reject it when a slash follows (":foo/"), so check it here for every version.
            if (!isset($parsedUrl['scheme']) && !isset($parsedUrl['host']) && preg_match('#^[^/:]*+:#', $parsedUrl['path'])) {
                return null;
            }

            if (isset($parsedUrl['host']) && self::decodeUnreservedCharacters($parsedUrl['host']) !== $parsedUrl['host']) {
                return null;
            }

            // Reject denied characters reachable via percent-encoding in any
            // component; otherwise the upfront check is bypassed by encoding.
            // Percent-encoded line breaks and tabs are legitimate in the query
            // and fragment of hostless schemes: RFC 6068 requires %0D%0A for
            // line breaks in the body of a mailto URL.
            $isHostless = self::isHostlessScheme($parsedUrl['scheme']);
            foreach (['user', 'pass', 'host', 'path', 'query', 'fragment'] as $part) {
                if (!isset($parsedUrl[$part])) {
                    continue;
                }

                $decoded = rawurldecode($parsedUrl[$part]);

                if ($isHostless && ('query' === $part || 'fragment' === $part)) {
                    $decoded = str_replace(["\r", "\n", "\t"], '', $decoded);
                }

                if (preg_match(self::DENIED_CHARS_PATTERN, $decoded)) {
                    return null;
                }
            }

            return $parsedUrl;
        } catch (SyntaxError) {
            return null;
        }
    }

    private static function isHostlessScheme(?string $scheme): bool
    {
        return \in_array($scheme, ['blob', 'chrome', 'data', 'file', 'geo', 'mailto', 'maps', 'tel', 'sms'], true);
    }

    private static function isAllowedHost(?string $host, array $allowedHosts): bool
    {
        if (null === $host) {
            return \in_array(null, $allowedHosts, true);
        }

        $parts = array_reverse(explode('.', strtolower($host)));

        foreach ($allowedHosts as $allowedHost) {
            if (self::matchAllowedHostParts($parts, array_reverse(explode('.', strtolower($allowedHost))))) {
                return true;
            }
        }

        return false;
    }

    private static function matchAllowedHostParts(array $uriParts, array $trustedParts): bool
    {
        // Check each chunk of the domain is valid
        foreach ($trustedParts as $key => $trustedPart) {
            if (!\array_key_exists($key, $uriParts) || $uriParts[$key] !== $trustedPart) {
                return false;
            }
        }

        return true;
    }

    /**
     * Implementation borrowed from League\Uri\Encoder::decodeUnreservedCharacters().
     */
    private static function decodeUnreservedCharacters(string $host): string
    {
        return preg_replace_callback(
            ',%(2[1-9A-Fa-f]|[3-7][0-9A-Fa-f]|61|62|64|65|66|7[AB]|5F),',
            static fn (array $matches): string => rawurldecode($matches[0]),
            $host
        );
    }
}
