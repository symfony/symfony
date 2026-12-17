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
        // The parser creates unclosed formatting elements like <b> again before each block that follows them, which can exhaust the memory
        // Renaming these elements makes the parser handle them as ordinary elements, as MastermindsParser does
        // The alias has no digits: before PHP 8.4.18 and 8.5.3, the parser drops the letters that follow "</" in a script when a digit comes next
        do {
            $alias = 'x'.strtr(bin2hex(random_bytes(8)), '0123456789', 'ghijklmnop');
        } while (false !== stripos($html, $alias));

        $html = preg_replace('~<(/?)(?=(?:a|b|big|code|em|font|i|nobr|s|small|strike|strong|tt|u)[\t\n\f\r />])~i', '<$1'.$alias, $html);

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

        if (!$element->hasChildNodes()) {
            return null;
        }

        $xpath = new \Dom\XPath($document);

        foreach ($xpath->query(\sprintf('.//*[starts-with(local-name(), "%s")]', $alias), $element) as $node) {
            $node->rename($node->namespaceURI, substr($node->localName, \strlen($alias)));
        }

        // The alias is also found where the input contained these tags in text or attribute values
        foreach ($xpath->query(\sprintf('.//text()[contains(., "%1$s")] | .//@*[contains(., "%1$s")]', $alias), $element) as $node) {
            $node->nodeValue = str_replace(['<'.$alias, '</'.$alias], ['<', '</'], $node->nodeValue);
        }

        return $element;
    }
}
