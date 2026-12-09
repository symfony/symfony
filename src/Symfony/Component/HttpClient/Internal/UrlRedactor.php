<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HttpClient\Internal;

use Symfony\Component\HttpClient\Recorder\Redactor\DefaultRedactor;

/**
 * Masks the sensitive query parameters of the URLs written to exception messages and logs.
 *
 * @author Oskar Stark <oskarstark@googlemail.com>
 *
 * @internal
 */
final class UrlRedactor
{
    private static ?DefaultRedactor $redactor = null;

    public static function redact(string $url): string
    {
        // like OpenTelemetry does in url.full; the mask of DefaultRedactor stays unchanged, as it is part of the recorded HAR files
        return str_replace('%5BREDACTED%5D', 'REDACTED', (self::$redactor ??= new DefaultRedactor())->redactUrl($url));
    }
}
