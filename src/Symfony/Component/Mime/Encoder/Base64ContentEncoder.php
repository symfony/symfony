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
 * @author Fabien Potencier <fabien@symfony.com>
 */
final class Base64ContentEncoder extends Base64Encoder implements ContentEncoderInterface
{
    public function encodeByteStream($stream, int $maxLineLength = 0): iterable
    {
        if (!\is_resource($stream)) {
            throw new \TypeError(\sprintf('Method "%s" takes a stream as a first argument.', __METHOD__));
        }

        if (0 >= $maxLineLength || 76 < $maxLineLength) {
            $maxLineLength = 76;
        }

        $data = $lineBreak = '';
        while (!feof($stream)) {
            if (false === $chunk = fread($stream, 16372)) {
                throw new RuntimeException('Unable to read the content stream.');
            }

            $data .= $chunk;
            if ($length = \strlen($data) - \strlen($data) % (3 * $maxLineLength)) {
                yield $lineBreak.$this->encodeString(substr($data, 0, $length), 'utf-8', 0, $maxLineLength);
                $data = substr($data, $length);
                $lineBreak = "\r\n";
            }
        }

        if ('' !== $data) {
            yield $lineBreak.$this->encodeString($data, 'utf-8', 0, $maxLineLength);
        }
    }

    public function getName(): string
    {
        return 'base64';
    }
}
