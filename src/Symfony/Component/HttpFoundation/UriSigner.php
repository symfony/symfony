<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HttpFoundation;

/**
 * @author Fabien Potencier <fabien@symfony.com>
 */
class UriSigner
{
    private string $secret;
    private string $parameter;

    /**
     * @param string $parameter Query string parameter to use
     */
    public function __construct(#[\SensitiveParameter] string $secret, string $parameter = '_hash')
    {
        if (!$secret) {
            throw new \InvalidArgumentException('A non-empty secret is required.');
        }

        $this->secret = $secret;
        $this->parameter = $parameter;
    }

    /**
     * Signs a URI.
     *
     * The given URI is signed by adding the query string parameter
     * which value depends on the URI and the secret.
     */
    public function sign(string $uri): string
    {
        $url = parse_url($uri);
        $params = [];

        if (isset($url['query'])) {
            parse_str($url['query'], $params);
        }

        $uri = $this->buildUrl($url, $params);
        $params[$this->parameter] = $this->computeHash($uri);

        return $this->buildUrl($url, $params);
    }

    /**
     * Checks that a URI contains the correct hash.
     */
    public function check(string $uri): bool
    {
        $url = parse_url($uri);
        $params = [];

        if (isset($url['query'])) {
            @parse_str($url['query'], $params);
        }

        if (!\is_string($hash = $params[$this->parameter] ?? null) || '' === $hash) {
            return false;
        }

        // parse_url() replaces control bytes with underscores. PHP preserves them in $_GET.
        // Check using parse_url() because its C locale can differ from PCRE's.
        $bytes = 'x'.str_replace('#', '', count_chars($uri, 3));
        if ($bytes !== parse_url('?'.$bytes, \PHP_URL_QUERY)) {
            return false;
        }

        // PHP rewrites names like "user.id" to "user_id". Reject these aliases,
        // including aliases of the hash parameter, because sign() never emits them.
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
        $query = $url['query'] ? '?'.$url['query'] : '';
        $fragment = isset($url['fragment']) ? '#'.$url['fragment'] : '';

        return $scheme.$user.$pass.$host.$port.$path.$query.$fragment;
    }
}

if (!class_exists(\Symfony\Component\HttpKernel\UriSigner::class, false)) {
    class_alias(UriSigner::class, \Symfony\Component\HttpKernel\UriSigner::class);
}
