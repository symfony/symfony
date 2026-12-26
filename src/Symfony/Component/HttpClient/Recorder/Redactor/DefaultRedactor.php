<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HttpClient\Recorder\Redactor;

/**
 * Masks credentials and tokens defined by:
 *   - RFC 6749 (OAuth 2.0): access_token, refresh_token, client_secret, password, code
 *   - RFC 7521 / RFC 7523 (assertion grants): assertion, client_assertion
 *   - RFC 7591 (dynamic client registration): registration_access_token
 *   - RFC 7636 (PKCE): code_verifier
 *   - RFC 7662 / RFC 7009 (introspection, revocation): token
 *   - RFC 8628 (device flow): device_code, user_code, verification_uri_complete
 *   - RFC 8693 (token exchange): subject_token, actor_token
 *   - RFC 9449 (DPoP): DPoP header
 *   - OpenID Connect Core 1.0: id_token
 *   - OpenID Connect Back-Channel Logout 1.0: logout_token
 *   - OpenID Connect CIBA Core 1.0: auth_req_id
 *   - SAML 2.0 Bindings: SAMLRequest, SAMLResponse, SAMLart
 * plus common non-standard names (api_key, x-api-key, x-auth-token, secret, key).
 * See https://www.iana.org/assignments/oauth-parameters/oauth-parameters.xhtml
 *
 * Bodies are masked when they are forms (urlencoded or multipart), JSON documents, JSON lines or server-sent events
 * with JSON data. Any other format is recorded as is.
 */
final class DefaultRedactor implements RedactorInterface
{
    private const MASK = '[REDACTED]';

    private const DEFAULT_HEADERS = [
        'authorization',
        'proxy-authorization',
        'cookie',
        'set-cookie',
        'x-api-key',
        'x-auth-token',
        'dpop',
    ];

    private const DEFAULT_QUERY_PARAMS = [
        'token',
        'access_token',
        'api_key',
        'apikey',
        'secret',
        'password',
        'key',
        'client_secret',
        'code',
        'id_token',
        'refresh_token',
        'user_code',
        'samlrequest',
        'samlresponse',
        'samlart',
    ];

    private const DEFAULT_BODY_FIELDS = [
        'password',
        'secret',
        'token',
        'access_token',
        'api_key',
        'client_secret',
        'authorization',
        'refresh_token',
        'id_token',
        'client_assertion',
        'assertion',
        'code_verifier',
        'device_code',
        'user_code',
        'verification_uri_complete',
        'subject_token',
        'actor_token',
        'registration_access_token',
        'auth_req_id',
        'logout_token',
        'samlresponse',
        'samlrequest',
        'samlart',
    ];

    private readonly array $headerDenyList;
    private readonly array $queryParamDenyList;
    private readonly array $bodyFieldDenyList;
    private readonly array $formFieldDenyList;

    /**
     * @param string[] $names  header, query-string, form and JSON field names to mask, added to the built-in lists (case-insensitive)
     * @param string[] $except names never masked, removed from the built-in lists (case-insensitive)
     */
    public function __construct(array $names = [], array $except = [])
    {
        $names = array_map(strtolower(...), $names);
        $except = array_map(strtolower(...), $except);

        $this->headerDenyList = array_values(array_diff(array_merge(self::DEFAULT_HEADERS, $names), $except));
        $this->queryParamDenyList = array_values(array_diff(array_merge(self::DEFAULT_QUERY_PARAMS, $names), $except));
        $this->bodyFieldDenyList = array_values(array_diff(array_merge(self::DEFAULT_BODY_FIELDS, $names), $except));
        $this->formFieldDenyList = array_merge($this->bodyFieldDenyList, $this->queryParamDenyList);
    }

    /**
     * Masks a URL with the default deny-list, for exception messages and log lines
     * that report a request URL as text.
     *
     * @internal
     */
    public static function redactUrlForMessage(string $url): string
    {
        static $redactor;

        return ($redactor ??= new self())->redactUrl($url);
    }

    public function redactUrl(string $url): string
    {
        [$url, $fragment] = explode('#', $url, 2) + [1 => null];
        [$url, $query] = explode('?', $url, 2) + [1 => null];

        if (preg_match('#^([a-zA-Z][a-zA-Z0-9+.-]*+://)[^/@]*+@#', $url, $m)) {
            $url = $m[1].rawurlencode(self::MASK).'@'.substr($url, \strlen($m[0]));
        }

        if (null !== $query) {
            $url .= '?'.$this->maskPairs($query, $this->queryParamDenyList);
        }

        if (null !== $fragment) {
            $url .= '#'.(str_contains($fragment, '=') ? $this->maskPairs($fragment, $this->queryParamDenyList) : $fragment);
        }

        return $url;
    }

    public function redactHeaders(array $headers): array
    {
        $redacted = [];

        foreach ($headers as $name => $values) {
            $values = (array) $values;
            $lowerName = strtolower((string) $name);

            if (\in_array($lowerName, $this->headerDenyList, true)) {
                $redacted[$name] = array_fill(0, \count($values), self::MASK);
            } elseif ('location' === $lowerName) {
                $redacted[$name] = array_map($this->redactUrl(...), $values);
            } else {
                $redacted[$name] = $values;
            }
        }

        return $redacted;
    }

    public function redactBody(?string $body): ?string
    {
        if (null === $body || '' === $body) {
            return $body;
        }

        if (self::isJson($body)) {
            return $this->maskJson($body);
        }

        if (preg_match('/^--([^\r\n]++)(\r?\n)(?=[\w-]++:|\r?\n)/', $body, $m)) {
            return $this->redactMultipartBody($body, $m[1], $m[2]);
        }

        return $this->redactFormEncodedBody($this->redactJsonLines($body));
    }

    private static function isJson(string $body): bool
    {
        return \in_array($body[strspn($body, " \t\n\r")] ?? '', ['{', '['], true) && json_validate($body);
    }

    /**
     * Masks the content of the parts that have a deny-listed name. The other ones are redacted as a body of their own.
     */
    private function redactMultipartBody(string $body, string $boundary, string $eol): string
    {
        $parts = explode($eol.'--'.$boundary, $eol.$body);

        foreach ($parts as $i => $part) {
            if (0 === $i || false === $contentAt = strpos($part, $eol.$eol)) {
                continue;
            }

            $contentAt += 2 * \strlen($eol);
            $headers = substr($part, 0, $contentAt);
            $content = substr($part, $contentAt);

            if (preg_match('/^Content-Disposition:[^\r\n]*?;\s*+name=(?|"([^"\r\n]*+)"|([^\s;]++))/im', $headers, $m) && self::isDenied($m[1], $this->formFieldDenyList)) {
                $parts[$i] = $headers.self::MASK;
            } else {
                $parts[$i] = $headers.$this->redactBody($content);
            }
        }

        return substr(implode($eol.'--'.$boundary, $parts), \strlen($eol));
    }

    /**
     * Masks the JSON documents found on lines of their own (JSON lines) and in the data of server-sent events.
     */
    private function redactJsonLines(string $body): string
    {
        $lines = explode("\n", $body);
        $redacted = [];

        for ($i = 0, $count = \count($lines); $i < $count; ++$i) {
            $prefix = str_starts_with($lines[$i], 'data:') ? 'data:' : '';
            $json = [substr($lines[$i], \strlen($prefix))];

            // the data of an event can span several lines
            while ($prefix && str_starts_with($lines[$i + 1] ?? '', $prefix)) {
                $json[] = substr($lines[++$i], \strlen($prefix));
            }

            if (self::isJson($document = implode("\n", $json))) {
                $json = explode("\n", $this->maskJson($document));
            } else {
                $json = array_map(fn ($line) => self::isJson($line) ? $this->maskJson($line) : $line, $json);
            }

            foreach ($json as $line) {
                $redacted[] = $prefix.$line;
            }
        }

        return implode("\n", $redacted);
    }

    /**
     * Masks deny-listed members in place, so that everything else stays byte-identical:
     * decoding and re-encoding would turn {} into [], 1.0 into 1 and lose the precision of big integers.
     *
     * The document must be valid JSON; it is scanned once, without regular expressions, so that large bodies are handled too.
     */
    private function maskJson(string $json): string
    {
        $redacted = '';
        $copyFrom = 0;
        $containers = [];
        $expectKey = false;
        $length = \strlen($json);

        for ($i = 0; $i < $length;) {
            switch ($json[$i]) {
                case '"':
                    $end = self::skipString($json, $i);

                    if (!$expectKey) {
                        $i = $end;
                        break;
                    }

                    $expectKey = false;
                    $key = json_decode(substr($json, $i, $end - $i));
                    $i = $end + strspn($json, " \t\n\r", $end) + 1; // past the colon
                    $i += strspn($json, " \t\n\r", $i);

                    if (\in_array(strtolower($key), $this->bodyFieldDenyList, true)) {
                        $redacted .= substr($json, $copyFrom, $i - $copyFrom).json_encode(self::MASK);
                        $i = $copyFrom = self::skipValue($json, $i);
                    }
                    break;

                case '{':
                    $containers[] = '{';
                    $expectKey = true;
                    ++$i;
                    break;

                case '[':
                    $containers[] = '[';
                    ++$i;
                    break;

                case '}':
                case ']':
                    array_pop($containers);
                    ++$i;
                    break;

                case ',':
                    $expectKey = '{' === end($containers);
                    ++$i;
                    break;

                default:
                    $i += strcspn($json, '"{}[],', $i);
            }
        }

        return $redacted.substr($json, $copyFrom);
    }

    /**
     * Returns the offset right after the string starting at $i.
     */
    private static function skipString(string $json, int $i): int
    {
        while (true) {
            $i += 1 + strcspn($json, '"\\', $i + 1);

            if ('"' === $json[$i]) {
                return $i + 1;
            }

            ++$i; // the escaped character is skipped by the next strcspn()
        }
    }

    /**
     * Returns the offset right after the value starting at $i.
     */
    private static function skipValue(string $json, int $i): int
    {
        if ('"' === $json[$i]) {
            return self::skipString($json, $i);
        }

        if ('{' !== $json[$i] && '[' !== $json[$i]) {
            return $i + strcspn($json, " \t\n\r,}]", $i);
        }

        for ($depth = 0;;) {
            $i += strcspn($json, '"{}[]', $i);

            if ('"' === $json[$i]) {
                $i = self::skipString($json, $i);
            } elseif ('{' === $json[$i] || '[' === $json[$i]) {
                ++$depth;
                ++$i;
            } elseif (0 === --$depth) {
                return $i + 1;
            } else {
                ++$i;
            }
        }
    }

    private function redactFormEncodedBody(string $body): string
    {
        $form = rtrim($body, "\r\n");

        // a text with URLs in it, e.g. an HTML page, is not a form: everything up to the next "&" would be masked
        if (!preg_match('/^(?:[^=&\s<>(){}"\']*+[=&]|\S++$)/D', $form)) {
            return $body;
        }

        return $this->maskPairs($form, $this->formFieldDenyList).substr($body, \strlen($form));
    }

    /**
     * Masks the values of deny-listed "name=value" pairs in place, so that everything else stays byte-identical:
     * parsing and rebuilding would merge repeated names, rename "a.b" to "a_b" and turn "flag" into "flag=".
     */
    private function maskPairs(string $pairs, array $denyList): string
    {
        $pairs = explode('&', $pairs);

        foreach ($pairs as $i => $pair) {
            if (false === $eq = strpos($pair, '=')) {
                continue;
            }

            if (self::isDenied(urldecode(substr($pair, 0, $eq)), $denyList)) {
                $pairs[$i] = substr($pair, 0, $eq + 1).urlencode(self::MASK);
            }
        }

        return implode('&', $pairs);
    }

    /**
     * A nested name like "user[password]" is deny-listed when any of its segments is.
     */
    private static function isDenied(string $name, array $denyList): bool
    {
        foreach (preg_split('/[\[\]]++/', $name, -1, \PREG_SPLIT_NO_EMPTY) as $segment) {
            if (\in_array(strtolower($segment), $denyList, true)) {
                return true;
            }
        }

        return false;
    }
}
