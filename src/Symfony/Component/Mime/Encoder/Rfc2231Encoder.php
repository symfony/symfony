<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Mime\Encoder;

use Symfony\Component\Mime\CharacterStream;

/**
 * @author Chris Corbyn
 */
final class Rfc2231Encoder implements EncoderInterface
{
    /**
     * Takes an unencoded string and produces a string encoded according to RFC 2231 from it.
     */
    public function encodeString(string $string, ?string $charset = 'utf-8', int $firstLineOffset = 0, int $maxLineLength = 0): string
    {
        $lines = [];
        $lineCount = 0;
        $lines[] = '';
        $currentLine = &$lines[$lineCount++];

        if (0 >= $maxLineLength) {
            $maxLineLength = 75;
        }

        if ('utf-8' === $charset && false !== preg_match_all('/.{1,4}/us', $string, $matches)) {
            $chunks = $matches[0];
        } else {
            $chunks = $this->getChunks($string, $charset);
        }
        $thisLineLength = $maxLineLength - $firstLineOffset;

        foreach ($chunks as $char) {
            $encodedChar = rawurlencode($char);
            if ('' !== $currentLine && \strlen($currentLine) + \strlen($encodedChar) > $thisLineLength) {
                $lines[] = '';
                $currentLine = &$lines[$lineCount++];
                $thisLineLength = $maxLineLength;
            }
            $currentLine .= $encodedChar;
        }

        return implode("\r\n", $lines);
    }

    /**
     * @return \Generator<string>
     */
    private function getChunks(string $string, ?string $charset): \Generator
    {
        $charStream = new CharacterStream($string, $charset);
        while (null !== $char = $charStream->read(4)) {
            yield $char;
        }
    }
}
