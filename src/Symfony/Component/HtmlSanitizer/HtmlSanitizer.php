<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlSanitizer;

use Symfony\Component\HtmlSanitizer\Parser\NativeParser;
use Symfony\Component\HtmlSanitizer\Parser\ParserInterface;
use Symfony\Component\HtmlSanitizer\Reference\W3CReference;
use Symfony\Component\HtmlSanitizer\TextSanitizer\StringSanitizer;
use Symfony\Component\HtmlSanitizer\Visitor\DomVisitor;

/**
 * @author Titouan Galopin <galopintitouan@gmail.com>
 */
final class HtmlSanitizer implements HtmlSanitizerInterface
{
    private readonly ParserInterface $parser;

    /**
     * @var array<string, DomVisitor>
     */
    private array $domVisitors = [];

    public function __construct(
        private HtmlSanitizerConfig $config,
        ?ParserInterface $parser = null,
    ) {
        $this->parser = $parser ?? new NativeParser();
    }

    public function sanitize(string $input): string
    {
        return $this->sanitizeFor(W3CReference::CONTEXT_BODY, $input);
    }

    public function sanitizeFor(string $element, string $input): string
    {
        $element = StringSanitizer::htmlLower($element);
        $context = W3CReference::CONTEXTS_MAP[$element] ?? W3CReference::CONTEXT_BODY;
        $element = isset(W3CReference::BODY_ELEMENTS[$element]) ? $element : $context;

        // Prevent DOS attack induced by extremely long HTML strings
        if (-1 !== ($maxLength = $this->config->getMaxInputLength()) && \strlen($input) > $maxLength) {
            // Don't cut a multibyte character, which would make the input invalid UTF-8
            while (0 < $maxLength && 0x80 === (\ord($input[$maxLength]) & 0xC0)) {
                --$maxLength;
            }

            $input = substr($input, 0, $maxLength);
        }

        // Text context: early return with HTML encoding
        if (W3CReference::CONTEXT_TEXT === $context) {
            return StringSanitizer::encodeHtmlEntities($input);
        }

        // Other context: build a DOM visitor
        $this->domVisitors[$context] ??= $this->createDomVisitorForContext($context);

        // Only operate on valid UTF-8 strings. This is necessary to prevent cross
        // site scripting issues on Internet Explorer 6. Idea from Drupal (filter_xss).
        if (!$this->isValidUtf8($input)) {
            return '';
        }

        // Remove NULL character and HTML entities for null byte
        $input = str_replace(\chr(0), '�', $input);

        if ('' === trim($input)) {
            return '';
        }

        // Plain text needs no parsing, only the normalization of line breaks that the parser would do
        if (W3CReference::CONTEXT_BODY === $element && $this->parser instanceof NativeParser && !str_contains($input, '<') && !str_contains($input, '&')) {
            return StringSanitizer::encodeHtmlEntities(str_replace(["\r\n", "\r"], "\n", $input));
        }

        // Parse as HTML
        if (!$parsed = $this->parser->parse($input, $element)) {
            return '';
        }

        // PHP frees a detached tree recursively, which overflows the stack on deeply nested input
        if ($parsed instanceof \DOMDocumentFragment && $parsed->ownerDocument) {
            $parsed = self::attachToDocument($parsed);
        }

        // Visit the DOM tree and render the sanitized nodes
        return $this->domVisitors[$context]->visit($parsed)?->render() ?? '';
    }

    private static function attachToDocument(\DOMDocumentFragment $fragment): \DOMElement
    {
        $document = $fragment->ownerDocument;
        $element = $document->appendChild($document->createElement('body'));

        // Moving a whole subtree would add a prefix to the names of its SVG and MathML elements, so nodes are moved one at a time
        $stack = [[$element, iterator_to_array($fragment->childNodes)]];

        while ($stack) {
            [$parent, $nodes] = array_pop($stack);

            foreach ($nodes as $node) {
                $children = [];
                while ($child = $node->firstChild) {
                    $children[] = $node->removeChild($child);
                }

                $parent->appendChild($node);

                if ($children) {
                    $stack[] = [$node, $children];
                }
            }
        }

        return $element;
    }

    private function isValidUtf8(string $html): bool
    {
        // preg_match() fails silently on strings containing invalid UTF-8.
        return '' === $html || preg_match('//u', $html);
    }

    private function createDomVisitorForContext(string $context): DomVisitor
    {
        $elementsConfig = [];

        // With the default Drop action, blocked elements of the other context stay dropped
        $blockInEveryContext = HtmlSanitizerAction::Drop !== $this->config->getDefaultAction();

        // Head: only a few elements are allowed
        if (W3CReference::CONTEXT_HEAD === $context) {
            foreach ($this->config->getAllowedElements() as $allowedElement => $allowedAttributes) {
                if (\array_key_exists($allowedElement, W3CReference::HEAD_ELEMENTS)) {
                    $elementsConfig[$allowedElement] = $allowedAttributes;
                }
            }

            foreach ($this->config->getBlockedElements() as $blockedElement => $v) {
                if ($blockInEveryContext || \array_key_exists($blockedElement, W3CReference::HEAD_ELEMENTS)) {
                    $elementsConfig[$blockedElement] = HtmlSanitizerAction::Block;
                }
            }

            foreach ($this->config->getDroppedElements() as $droppedElement => $v) {
                $elementsConfig[$droppedElement] = HtmlSanitizerAction::Drop;
            }

            return new DomVisitor($this->config, $elementsConfig);
        }

        // Body: allow any configured element that isn't in <head>
        foreach ($this->config->getAllowedElements() as $allowedElement => $allowedAttributes) {
            if (!\array_key_exists($allowedElement, W3CReference::HEAD_ELEMENTS)) {
                $elementsConfig[$allowedElement] = $allowedAttributes;
            }
        }

        foreach ($this->config->getBlockedElements() as $blockedElement => $v) {
            if ($blockInEveryContext || !\array_key_exists($blockedElement, W3CReference::HEAD_ELEMENTS)) {
                $elementsConfig[$blockedElement] = HtmlSanitizerAction::Block;
            }
        }

        foreach ($this->config->getDroppedElements() as $droppedElement => $v) {
            $elementsConfig[$droppedElement] = HtmlSanitizerAction::Drop;
        }

        return new DomVisitor($this->config, $elementsConfig);
    }
}
