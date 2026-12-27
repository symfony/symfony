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

use Symfony\Component\Mime\Exception\RuntimeException;

/**
 * @author Lars Strojny
 */
final class QpContentEncoder implements ContentEncoderInterface
{
    public function encodeByteStream($stream, int $maxLineLength = 0): iterable
    {
        if (!\is_resource($stream)) {
            throw new \TypeError(\sprintf('Method "%s" takes a stream as a first argument.', __METHOD__));
        }

        // we don't use PHP stream filters here as the content should be small enough
        $content = '';
        while (!feof($stream)) {
            if (false === $chunk = fread($stream, 16372)) {
                throw new RuntimeException('Unable to read the content stream.');
            }
            $content .= $chunk;
        }

        yield $this->encodeString($content, 'utf-8', 0, $maxLineLength);
    }

    public function getName(): string
    {
        return 'quoted-printable';
    }

    public function encodeString(string $string, ?string $charset = 'utf-8', int $firstLineOffset = 0, int $maxLineLength = 0): string
    {
        // quoted_printable_encode() only starts a new line and encodes the space before it at CRLF
        $string = preg_replace('~\r\n?|\n~', "\r\n", $string);

        return substr(quoted_printable_encode($string."\r\n"), 0, -2);
    }
}
