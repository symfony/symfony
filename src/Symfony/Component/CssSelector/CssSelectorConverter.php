<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\CssSelector;

use Symfony\Component\CssSelector\Parser\Shortcut\ClassParser;
use Symfony\Component\CssSelector\Parser\Shortcut\ElementParser;
use Symfony\Component\CssSelector\Parser\Shortcut\EmptyStringParser;
use Symfony\Component\CssSelector\Parser\Shortcut\HashParser;
use Symfony\Component\CssSelector\XPath\Extension\HtmlExtension;
use Symfony\Component\CssSelector\XPath\Translator;

/**
 * CssSelectorConverter is the main entry point of the component and can convert CSS
 * selectors to XPath expressions.
 *
 * @author Christophe Coevoet <stof@notk.org>
 */
class CssSelectorConverter
{
    public static int $maxCachedItems = 1024;

    private array $cache;

    /** @var array<int, Translator> */
    private static array $translators = [];
    private static array $xmlCache = [];
    private static array $htmlCache = [];

    /**
     * @param bool $html Whether HTML support should be enabled. Disable it for XML documents
     */
    public function __construct(
        private readonly bool $html = true,
    ) {
        if ($html) {
            $this->cache = &self::$htmlCache;
        } else {
            $this->cache = &self::$xmlCache;
        }
    }

    /**
     * Translates a CSS expression to its XPath equivalent.
     *
     * Optionally, a prefix can be added to the resulting XPath
     * expression with the $prefix parameter.
     */
    public function toXPath(string $cssExpr, string $prefix = 'descendant-or-self::'): string
    {
        $cacheKey = $prefix."\0".$cssExpr;

        if (isset($this->cache[$cacheKey])) {
            // Move the item last in cache (LRU)
            $value = $this->cache[$cacheKey];
            unset($this->cache[$cacheKey]);

            return $this->cache[$cacheKey] = $value;
        }

        if (\count($this->cache) >= self::$maxCachedItems) {
            // Evict the oldest entry
            unset($this->cache[array_key_first($this->cache)]);
        }

        $translator = self::$translators[(int) $this->html] ??= self::createTranslator($this->html);

        return $this->cache[$cacheKey] = $translator->cssToXPath($cssExpr, $prefix);
    }

    private static function createTranslator(bool $html): Translator
    {
        $translator = new Translator();
        if ($html) {
            $translator->registerExtension(new HtmlExtension($translator));
        }

        return $translator
            ->registerParserShortcut(new EmptyStringParser())
            ->registerParserShortcut(new ElementParser())
            ->registerParserShortcut(new ClassParser())
            ->registerParserShortcut(new HashParser())
        ;
    }
}
