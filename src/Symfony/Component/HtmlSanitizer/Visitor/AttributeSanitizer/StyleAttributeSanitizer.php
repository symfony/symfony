<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlSanitizer\Visitor\AttributeSanitizer;

use Symfony\Component\HtmlSanitizer\HtmlSanitizerConfig;

/**
 * Keeps only the allowed CSS properties of style attributes.
 *
 * The name of a property is not enough to trust it, since "background" can hold a color or load a URL.
 * Values are not parsed: they are dropped as soon as they contain anything else than the few constructs that are known to be harmless.
 *
 * @author Oskar Stark <oskarstark@googlemail.com>
 *
 * @internal
 */
final class StyleAttributeSanitizer implements AttributeSanitizerInterface
{
    /**
     * None of these characters can end a declaration, or start a function, an escape, a comment, a block or an at-rule.
     */
    private const CHARS = '[\p{L}\p{N} #%,./_-]';

    /**
     * Color functions, quoted names, and everything that needs neither parentheses nor quotes.
     */
    private const VALUE_PATTERN = '~^(?:(?<![\w-])(?:(?:rgb|hsl)a?|hwb|(?:ok)?(?:lab|lch))\('.self::CHARS.'++\)|"'.self::CHARS.'*+"|\''.self::CHARS.'*+\'|'.self::CHARS.')++$~Diu';

    public function getSupportedElements(): ?array
    {
        return null;
    }

    public function getSupportedAttributes(): array
    {
        return ['style'];
    }

    public function sanitizeAttribute(string $element, string $attribute, string $value, HtmlSanitizerConfig $config): ?string
    {
        if (null === $allowedProperties = $config->getAllowedCssProperties()) {
            return $value;
        }

        // Without "!important", the page can still override the style of the content
        $value = preg_replace('~(?:[ \t\n\f\r]|/\*.*?(?:\*/|$)|!\s*+important)++~Dis', ' ', $value) ?? '';
        $declarations = [];

        foreach (explode(';', $value) as $declaration) {
            [$property, $propertyValue] = array_map('trim', explode(':', $declaration, 2)) + [1 => ''];

            // Only custom properties are case-sensitive
            if (!str_starts_with($property, '--')) {
                $property = strtolower($property);
            }

            if (\in_array($property, $allowedProperties, true) && preg_match(self::VALUE_PATTERN, $propertyValue)) {
                $declarations[] = $property.': '.$propertyValue;
            }
        }

        return $declarations ? implode('; ', $declarations) : null;
    }
}
