<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Mime\HtmlToTextConverter;

/**
 * @author Fabien Potencier <fabien@symfony.com>
 */
class DefaultHtmlToTextConverter implements HtmlToTextConverterInterface
{
    public function convert(string $html, string $charset): string
    {
        $text = '';
        $offset = 0;
        $tags = ['head' => true, 'style' => true, 'script' => true];

        while ($tags && preg_match('{<('.implode('|', array_keys($tags)).')\b}i', $html, $m, \PREG_OFFSET_CAPTURE, $offset)) {
            $tag = strtolower($m[1][0]);

            // when a tag isn't closed, the next ones with the same name aren't either
            if (false === $end = stripos($html, '</'.$tag.'>', $m[1][1] + \strlen($tag))) {
                unset($tags[$tag]);
                continue;
            }

            $text .= substr($html, $offset, $m[0][1] - $offset);
            $offset = $end + \strlen($tag) + 3;
        }

        $text = strip_tags($text.substr($html, $offset));

        if ('utf-8' === strtolower($charset)) {
            return html_entity_decode($text, \ENT_QUOTES | \ENT_HTML5, 'UTF-8');
        }

        try {
            return mb_convert_encoding(html_entity_decode(mb_convert_encoding($text, 'UTF-8', $charset), \ENT_QUOTES | \ENT_HTML5, 'UTF-8'), $charset, 'UTF-8');
        } catch (\ValueError) {
            return $text;
        }
    }
}
