<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HttpKernel;

use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Request;

/**
 * Signs URIs.
 *
 * @author Fabien Potencier <fabien@symfony.com>
 */
class UriSigner
{
    private $secret;
    private $parameter;

    /**
     * @param string $secret    A secret
     * @param string $parameter Query string parameter to use
     */
    public function __construct(string $secret, string $parameter = '_hash')
    {
        $this->secret = $secret;
        $this->parameter = $parameter;
    }

    /**
     * Signs a URI.
     *
     * The given URI is signed by adding the query string parameter
     * which value depends on the URI and the secret.
     *
     * @return string
     */
    public function sign(string $uri)
    {
        $url = parse_url($uri);
        if (isset($url['query'])) {
            parse_str($url['query'], $params);
        } else {
            $params = [];
        }

        $uri = $this->buildUrl($url, $params);
        $params[$this->parameter] = $this->computeHash($uri);

        return $this->buildUrl($url, $params);
    }

    /**
     * Checks that a URI contains the correct hash.
     *
     * @return bool
     */
    public function check(string $uri)
    {
        $url = parse_url($uri);
        if (isset($url['query'])) {
            parse_str($url['query'], $params);
        } else {
            $params = [];
        }

        if (!\is_string($hash = $params[$this->parameter] ?? null) || '' === $hash) {
            return false;
        }

        // parse_url() rewrites every control character to an underscore, while PHP keeps it when it
        // fills $_GET: such a URI is not the one the application reads, and sign() never returns one.
        // Check with parse_url() because its C locale can differ from PCRE's.
        $bytes = 'x'.str_replace('#', '', count_chars($uri, 3));
        if ($bytes !== parse_url('?'.$bytes, \PHP_URL_QUERY)) {
            return false;
        }

        // sign() only writes names as parse_str() returns them. A name that PHP rewrites (e.g. "user.id",
        // read as "user_id") would merge here with the signed parameter, while its value is the one the
        // application reads. This also rejects an alias of the hash parameter such as ".hash".
        if (array_keys($params) !== array_keys(HeaderUtils::parseQuery(isset($url['query']) ? $url['query'] : ''))) {
            return false;
        }

        // sign() writes one pair per value. PHP ignores some pairs, lets a later pair replace an earlier one
        // and stops reading after max_input_vars pairs: none of those is hashed, while another reader of
        // the same query string can take them into account.
        $values = 0;
        array_walk_recursive($params, static function () use (&$values) { ++$values; });
        if ($values !== \count(preg_split('/['.preg_quote(\ini_get('arg_separator.input'), '/').']/', $url['query'], -1, \PREG_SPLIT_NO_EMPTY))) {
            return false;
        }

        unset($params[$this->parameter]);

        return hash_equals($this->computeHash($this->buildUrl($url, $params)), $hash);
    }

    public function checkRequest(Request $request): bool
    {
        $qs = ($qs = $request->server->get('QUERY_STRING')) ? '?'.$qs : '';

        // we cannot use $request->getUri() here as we want to work with the original URI (no query string reordering)
        return $this->check($request->getSchemeAndHttpHost().$request->getBaseUrl().$request->getPathInfo().$qs);
    }

    private function computeHash(string $uri): string
    {
        return base64_encode(hash_hmac('sha256', $uri, $this->secret, true));
    }

    private function buildUrl(array $url, array $params = []): string
    {
        ksort($params, \SORT_STRING);
        $url['query'] = http_build_query($params, '', '&');

        $scheme = isset($url['scheme']) ? $url['scheme'].'://' : '';
        $host = $url['host'] ?? '';
        $port = isset($url['port']) ? ':'.$url['port'] : '';
        $user = $url['user'] ?? '';
        $pass = isset($url['pass']) ? ':'.$url['pass'] : '';
        $pass = ($user || $pass) ? "$pass@" : '';
        $path = $url['path'] ?? '';
        $query = isset($url['query']) && $url['query'] ? '?'.$url['query'] : '';
        $fragment = isset($url['fragment']) ? '#'.$url['fragment'] : '';

        return $scheme.$user.$pass.$host.$port.$path.$query.$fragment;
    }
}
