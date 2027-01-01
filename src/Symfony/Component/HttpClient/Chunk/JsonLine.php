<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HttpClient\Chunk;

use Symfony\Component\HttpClient\Exception\JsonException;

final class JsonLine extends DataChunk
{
    public function __construct(
        string $content,
        private readonly int $lineNumber,
    ) {
        parent::__construct(-1, $content);
    }

    /**
     * @throws JsonException When the line isn't valid JSON
     */
    public function getValue(): mixed
    {
        try {
            return json_decode($this->getContent(), true, 512, \JSON_BIGINT_AS_STRING | \JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new JsonException(\sprintf('Invalid JSON on line %d: "%s".', $this->lineNumber, $e->getMessage()), $e->getCode(), $e);
        }
    }
}
