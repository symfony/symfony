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

/**
 * RFC 9651 field syntax shared by HTTP kernels and listeners.
 *
 * @internal
 */
final class StructuredField
{
    private const STRING = '"(?:[\x20\x21\x23-\x5B\x5D-\x7E]|\\\\["\\\\])*+"';
    private const BARE_ITEM = '-?\d{1,12}\.\d{1,3}|-?\d{1,15}|'.self::STRING.'|[A-Za-z*][-!#$%&\'*+.^_`|~0-9A-Za-z:/]*|:[A-Za-z0-9+/=]*:|\?[01]|@-?\d{1,15}|%"(?:[\x20\x21\x23\x24\x26-\x7E]|%[0-9a-f]{2})*"';
    public const PARAMETER = '; *[a-z*][-a-z0-9_.*]*(?:=('.self::BARE_ITEM.'))?';

    public static function parseString(string $value): ?string
    {
        $value = trim($value, ' ');
        if (!preg_match('{^'.self::STRING.'}', $value, $matches)) {
            return null;
        }

        $string = $matches[0];
        $offset = \strlen($string);

        // Ignore parameters, but validate each one before discarding it.
        while ($offset < \strlen($value)) {
            if (!preg_match('{\G'.self::PARAMETER.'}', $value, $matches, 0, $offset)) {
                return null;
            }

            $parameter = $matches[1] ?? '';
            if (str_starts_with($parameter, ':') && false === base64_decode(substr($parameter, 1, -1), true)) {
                return null;
            }
            if (str_starts_with($parameter, '%') && !preg_match('//u', rawurldecode(substr($parameter, 2, -1)))) {
                return null;
            }

            $offset += \strlen($matches[0]);
        }

        return stripslashes(substr($string, 1, -1));
    }
}
