<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HttpClient\Response;

use Symfony\Component\HttpClient\Exception\JsonException;
use Symfony\Component\HttpClient\Internal\UrlRedactor;

/**
 * @internal
 */
trait JsonDecoderTrait
{
    private function decodeJson(string $content): array
    {
        if ('' === $content) {
            throw new JsonException('Response body is empty.');
        }

        try {
            $content = json_decode($content, true, 512, \JSON_BIGINT_AS_STRING | \JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new JsonException($e->getMessage().\sprintf(' for "%s".', UrlRedactor::redact($this->getInfo('url'))), $e->getCode());
        }

        if (!\is_array($content)) {
            throw new JsonException(\sprintf('JSON content was expected to decode to an array, "%s" returned for "%s".', get_debug_type($content), UrlRedactor::redact($this->getInfo('url'))));
        }

        return $content;
    }
}
