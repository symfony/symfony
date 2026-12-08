<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlSanitizer\Parser;

/**
 * Parser using PHP 8.4's new Dom API.
 */
final class NativeParser implements ParserInterface
{
    public function __construct()
    {
        if (\PHP_VERSION_ID < 80400) {
            throw new \LogicException(self::class.' requires PHP 8.4 or higher.');
        }
    }

    public function parse(string $html, string $context = 'body'): ?\Dom\Node
    {
        // Wrapping the input does not work for these elements: the parser ignores their start tag, turns "image" into "img" or reads "</plaintext>" as text
        if (\in_array($context, ['caption', 'col', 'colgroup', 'image', 'plaintext', 'tbody', 'td', 'tfoot', 'th', 'thead', 'tr'], true)) {
            $document = \Dom\HTMLDocument::createEmpty();
            // PHP frees a detached tree recursively, which overflows the stack on deeply nested input
            $element = $document->appendChild($document->createElement($context));
            $element->innerHTML = $html;
        } else {
            // Without an explicit body, a frameset in the input replaces the implied body and the context element with it
            $body = \in_array($context, ['body', 'frameset', 'head', 'html'], true) ? '' : '<body>';
            $document = @\Dom\HTMLDocument::createFromString(\sprintf('<!DOCTYPE html>%s<%s>%s</%2$s>', $body, $context, $html), 0, 'UTF-8');
            $element = $document->getElementsByTagName($context)->item(0);
        }

        return $element->hasChildNodes() ? $element : null;
    }
}
