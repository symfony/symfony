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
        $text = strip_tags(preg_replace('{<(head|style)\b.*?</\1>}is', '', $html));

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
