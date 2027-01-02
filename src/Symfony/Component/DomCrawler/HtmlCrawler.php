<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\DomCrawler;

/**
 * HtmlCrawler eases navigation of a list of \Dom\Node objects.
 *
 * It is the counterpart of Crawler for the DOM classes that follow the HTML standard.
 * CSS selectors are evaluated by the native selector engine of PHP instead of being converted to XPath.
 *
 * @author Nicolas Grekas <p@tchwork.com>
 *
 * @implements \IteratorAggregate<int, \Dom\Node>
 */
class HtmlCrawler implements \Countable, \IteratorAggregate
{
    private ?string $baseHref;
    private ?\Dom\Document $document = null;

    /**
     * @var array<int, \Dom\Node>
     */
    private array $nodes = [];

    /**
     * @var array<int, true>
     */
    private array $nodeIds = [];

    /**
     * @param \Dom\NodeList<\Dom\Node>|\Dom\Node|\Dom\Node[]|string|null $node A Node to use as the base for the crawling
     */
    public function __construct(
        \Dom\NodeList|\Dom\Node|array|string|null $node = null,
        protected ?string $uri = null,
        ?string $baseHref = null,
    ) {
        $this->baseHref = $baseHref ?: $uri;

        $this->add($node);
    }

    /**
     * Returns the current URI.
     */
    public function getUri(): ?string
    {
        return $this->uri;
    }

    /**
     * Returns base href.
     */
    public function getBaseHref(): ?string
    {
        return $this->baseHref;
    }

    /**
     * Removes all the nodes.
     */
    public function clear(): void
    {
        $this->nodes = [];
        $this->nodeIds = [];
        $this->document = null;
    }

    /**
     * Adds a node to the current list of nodes.
     *
     * This method uses the appropriate specialized add*() method based
     * on the type of the argument.
     *
     * @param \Dom\NodeList<\Dom\Node>|\Dom\Node|\Dom\Node[]|string|null $node
     */
    public function add(\Dom\NodeList|\Dom\Node|array|string|null $node): void
    {
        if ($node instanceof \Dom\NodeList) {
            $this->addNodeList($node);
        } elseif ($node instanceof \Dom\Node) {
            $this->addNode($node);
        } elseif (\is_array($node)) {
            $this->addNodes($node);
        } elseif (\is_string($node)) {
            $this->addHtmlContent($node);
        }
    }

    /**
     * Adds an HTML content to the list of nodes.
     *
     * Parsing errors are ignored, unless internal errors are enabled via libxml_use_internal_errors(true).
     * In that case, get them via libxml_get_errors().
     *
     * @param string|null $charset When null or unknown: the charset is read from the content, with UTF-8 as a fallback; a byte order mark always wins
     */
    public function addHtmlContent(string $content, ?string $charset = null): void
    {
        $options = libxml_use_internal_errors() ? 0 : \LIBXML_NOERROR;

        // PHP only removes the byte order mark when no charset is given
        if (preg_match('/^(?:\xEF\xBB\xBF|\xFE\xFF|\xFF\xFE)/', $content)) {
            $charset = null;
        }

        // Elements must be in the HTML namespace, because the selector engine only applies HTML semantics to them
        try {
            $document = \Dom\HTMLDocument::createFromString($content, $options, $charset);
        } catch (\ValueError) {
            $document = \Dom\HTMLDocument::createFromString($content, $options);
        }

        $this->addDocument($document);

        if ('' === $baseHref = $document->querySelector('base[href]')?->getAttribute('href') ?? '') {
            return;
        }

        if ($this->baseHref) {
            $linkNode = $document->createElement('a');
            $linkNode->setAttribute('href', $baseHref);
            $baseHref = (new HtmlLink($linkNode, $this->baseHref))->getUri();
        }

        $this->baseHref = $baseHref;
    }

    /**
     * Adds a \Dom\Document to the list of nodes.
     */
    public function addDocument(\Dom\Document $dom): void
    {
        if ($dom->documentElement) {
            $this->addNode($dom->documentElement);
        }
    }

    /**
     * Adds a \Dom\NodeList to the list of nodes.
     *
     * @param \Dom\NodeList<\Dom\Node> $nodes
     */
    public function addNodeList(\Dom\NodeList $nodes): void
    {
        foreach ($nodes as $node) {
            $this->addNode($node);
        }
    }

    /**
     * Adds an array of \Dom\Node instances to the list of nodes.
     *
     * @param \Dom\Node[] $nodes
     */
    public function addNodes(array $nodes): void
    {
        foreach ($nodes as $node) {
            $this->add($node);
        }
    }

    /**
     * Adds a \Dom\Node instance to the list of nodes.
     */
    public function addNode(\Dom\Node $node): void
    {
        if ($node instanceof \Dom\Document && !$node = $node->documentElement) {
            return;
        }

        if (null !== $this->document && $this->document !== $node->ownerDocument) {
            throw new \InvalidArgumentException('Attaching DOM nodes from multiple documents in the same crawler is forbidden.');
        }

        $this->document ??= $node->ownerDocument;

        // Don't add duplicate nodes in the Crawler
        $id = spl_object_id($node);
        if (isset($this->nodeIds[$id])) {
            return;
        }

        $this->nodeIds[$id] = true;
        $this->nodes[] = $node;
    }

    /**
     * Returns a node given its position in the node list.
     */
    public function eq(int $position): static
    {
        if (isset($this->nodes[$position])) {
            return $this->createSubCrawler($this->nodes[$position]);
        }

        return $this->createSubCrawler(null);
    }

    /**
     * Calls an anonymous function on each node of the list.
     *
     * The anonymous function receives the position and the node wrapped
     * in an HtmlCrawler instance as arguments.
     *
     * Example:
     *
     *     $crawler->filter('h1')->each(fn ($node, $i) => $node->text());
     *
     * @template R of mixed
     *
     * @param-immediately-invoked-callable $closure
     *
     * @param \Closure(static, int):R $closure
     *
     * @return list<R> An array of values returned by the anonymous function
     */
    public function each(\Closure $closure): array
    {
        $data = [];
        foreach ($this->nodes as $i => $node) {
            $data[] = $closure($this->createSubCrawler($node), $i);
        }

        return $data;
    }

    /**
     * Slices the list of nodes by $offset and $length.
     */
    public function slice(int $offset = 0, ?int $length = null): static
    {
        return $this->createSubCrawler(\array_slice($this->nodes, $offset, $length));
    }

    /**
     * Reduces the list of nodes by calling an anonymous function.
     *
     * To remove a node from the list, the anonymous function must return false.
     *
     * @param-immediately-invoked-callable $closure
     *
     * @param \Closure(static, int):bool $closure
     */
    public function reduce(\Closure $closure): static
    {
        $nodes = [];
        foreach ($this->nodes as $i => $node) {
            if (false !== $closure($this->createSubCrawler($node), $i)) {
                $nodes[] = $node;
            }
        }

        return $this->createSubCrawler($nodes);
    }

    /**
     * Returns the first node of the current selection.
     */
    public function first(): static
    {
        return $this->eq(0);
    }

    /**
     * Returns the last node of the current selection.
     */
    public function last(): static
    {
        return $this->eq(\count($this->nodes) - 1);
    }

    /**
     * Returns the siblings nodes of the current selection.
     *
     * @throws \InvalidArgumentException When the current node is empty
     */
    public function siblings(): static
    {
        $node = $this->getFirstNode();

        return $this->createSubCrawler($this->sibling($node->parentNode->firstChild ?? $node));
    }

    /**
     * Returns whether the first node of the list matches the provided selector.
     */
    public function matches(string $selector): bool
    {
        $node = $this->getNode(0);

        return $node instanceof \Dom\Element && $node->matches($selector);
    }

    /**
     * Returns the first node, among the current one and its ancestors, that matches the provided selector.
     *
     * @throws \InvalidArgumentException When current node is empty
     */
    public function closest(string $selector): ?static
    {
        $node = $this->getFirstNode();
        $match = $node instanceof \Dom\Element ? $node->closest($selector) : null;

        return $match ? $this->createSubCrawler($match) : null;
    }

    /**
     * Returns the next siblings nodes of the current selection.
     *
     * @throws \InvalidArgumentException When current node is empty
     */
    public function nextAll(): static
    {
        return $this->createSubCrawler($this->sibling($this->getFirstNode()));
    }

    /**
     * Returns the previous sibling nodes of the current selection.
     *
     * @throws \InvalidArgumentException When current node is empty
     */
    public function previousAll(): static
    {
        return $this->createSubCrawler($this->sibling($this->getFirstNode(), 'previousSibling'));
    }

    /**
     * Returns the ancestors of the current selection.
     *
     * @throws \InvalidArgumentException When the current node is empty
     */
    public function ancestors(): static
    {
        $node = $this->getFirstNode();
        $nodes = [];

        while ($node = $node->parentElement) {
            $nodes[] = $node;
        }

        return $this->createSubCrawler($nodes);
    }

    /**
     * Returns the children nodes of the current selection.
     *
     * @throws \InvalidArgumentException When the current node is empty
     */
    public function children(?string $selector = null): static
    {
        $node = $this->getFirstNode();

        if (null === $selector || 1 === \count($this->nodes)) {
            $children = $node->firstChild ? $this->sibling($node->firstChild) : [];

            if (null !== $selector) {
                $children = array_values(array_filter($children, static fn (\Dom\Element $child) => $child->matches($selector)));
            }

            return $this->createSubCrawler($children);
        }

        $crawler = $this->createSubCrawler(null);
        $roots = [];
        foreach ($this->nodes as $node) {
            $root = $node->getRootNode();
            $roots[spl_object_id($root)] = $root;
        }

        // search from the root to get the children in document order
        foreach ($roots as $root) {
            foreach ($root instanceof \Dom\ParentNode ? $root->querySelectorAll($selector) : [] as $candidate) {
                if (isset($this->nodeIds[spl_object_id($candidate->parentNode)])) {
                    $crawler->addNode($candidate);
                }
            }
        }

        return $crawler;
    }

    /**
     * Returns the attribute value of the first node of the list.
     *
     * @param string|null $default When not null: the value to return when the node or attribute is empty
     *
     * @throws \InvalidArgumentException When current node is empty
     */
    public function attr(string $attribute, ?string $default = null): ?string
    {
        if (!$this->nodes && null !== $default) {
            return $default;
        }

        $node = $this->getFirstNode();

        return $node instanceof \Dom\Element ? $node->getAttribute($attribute) ?? $default : $default;
    }

    /**
     * Returns the node name of the first node of the list.
     *
     * @throws \InvalidArgumentException When the current node is empty
     */
    public function nodeName(): string
    {
        return self::getNodeName($this->getFirstNode());
    }

    /**
     * Returns the text of the first node of the list.
     *
     * Pass true as the second argument to normalize whitespaces.
     *
     * @param string|null $default             When not null: the value to return when the current node is empty
     * @param bool        $normalizeWhitespace Whether whitespaces should be trimmed and normalized to single spaces
     *
     * @throws \InvalidArgumentException When current node is empty
     */
    public function text(?string $default = null, bool $normalizeWhitespace = true): string
    {
        if (!$this->nodes && null !== $default) {
            return $default;
        }

        $text = $this->getFirstNode()->textContent;

        return $normalizeWhitespace ? self::normalizeWhitespace($text) : $text;
    }

    /**
     * Returns only the inner text that is the direct descendent of the current node, excluding any child nodes.
     *
     * @param bool $normalizeWhitespace Whether whitespaces should be trimmed and normalized to single spaces
     *
     * @throws \InvalidArgumentException When the current node is empty
     */
    public function innerText(bool $normalizeWhitespace = true): string
    {
        foreach ($this->getFirstNode()->childNodes as $childNode) {
            if (!$childNode instanceof \Dom\Text) {
                continue;
            }
            if (!$normalizeWhitespace) {
                return $childNode->data;
            }
            if ('' !== trim($childNode->data)) {
                return self::normalizeWhitespace($childNode->data);
            }
        }

        return '';
    }

    /**
     * Returns the first node of the list as HTML.
     *
     * @param string|null $default When not null: the value to return when the current node is empty
     *
     * @throws \InvalidArgumentException When the current node is empty
     */
    public function html(?string $default = null): string
    {
        if (!$this->nodes && null !== $default) {
            return $default;
        }

        $node = $this->getFirstNode();

        return $node instanceof \Dom\Element ? $node->innerHTML : '';
    }

    /**
     * Returns the first node of the list as HTML, including the node itself.
     *
     * @throws \InvalidArgumentException When the current node is empty
     */
    public function outerHtml(): string
    {
        $node = $this->getFirstNode();
        $document = $node->ownerDocument;

        // \Dom\Element::$outerHTML requires PHP 8.5
        return $document instanceof \Dom\XMLDocument ? $document->saveXml($node) : $document->saveHtml($node);
    }

    /**
     * Evaluates an XPath expression.
     *
     * Since an XPath expression might evaluate to either a simple type or a \Dom\NodeList,
     * this method will return either an array of simple types or a new HtmlCrawler instance.
     *
     * @see self::filterXPath() for the rules that apply to the names of elements
     */
    public function evaluate(string $xpath): array|static
    {
        if (null === $this->document) {
            throw new \LogicException('Cannot evaluate the expression on an uninitialized crawler.');
        }

        $xpath = $this->prefixXPath($xpath);
        $domxpath = $this->createDOMXPath($this->document);
        $data = [];

        foreach ($this->nodes as $node) {
            $data[] = $domxpath->evaluate($xpath, $node, false);
        }

        if (($data[0] ?? null) instanceof \Dom\NodeList) {
            return $this->createSubCrawler($data);
        }

        return $data;
    }

    /**
     * Extracts information from the list of nodes.
     *
     * You can extract attributes or/and the node value (_text).
     *
     * Example:
     *
     *     $crawler->filter('h1 a')->extract(['_text', 'href']);
     */
    public function extract(array $attributes): array
    {
        $count = \count($attributes);

        $data = [];
        foreach ($this->nodes as $node) {
            $elements = [];
            foreach ($attributes as $attribute) {
                $elements[] = match ($attribute) {
                    '_text' => $node->textContent,
                    '_name' => self::getNodeName($node),
                    default => $node instanceof \Dom\Element ? $node->getAttribute($attribute) ?? '' : '',
                };
            }

            $data[] = 1 === $count ? $elements[0] : $elements;
        }

        return $data;
    }

    /**
     * Filters the list of nodes with an XPath expression.
     *
     * The XPath expression is evaluated in the context of the crawler, which
     * is considered as a fake parent of the elements inside it.
     * This means that a child selector "div" or "./div" will match only
     * the div elements of the current crawler, not their children.
     *
     * As in browsers, names without a prefix match elements of the HTML namespace only.
     * Use an expression like "//*[local-name() = 'svg']" to match other elements.
     */
    public function filterXPath(string $xpath): static
    {
        $crawler = $this->createSubCrawler(null);

        if (null === $this->document) {
            return $crawler;
        }

        $xpath = $this->prefixXPath($this->relativize($xpath));
        $domxpath = $this->createDOMXPath($this->document);

        foreach ($this->nodes as $node) {
            $crawler->addNodeList($domxpath->query($xpath, $node, false));
        }

        return $crawler;
    }

    /**
     * Filters the list of nodes with a CSS selector.
     *
     * The current nodes are matched too, not only their descendants.
     *
     * @throws \DOMException If the selector is invalid or not supported by PHP
     */
    public function filter(string $selector): static
    {
        $crawler = $this->createSubCrawler(null);

        foreach ($this->nodes as $node) {
            if ($node instanceof \Dom\Element && $node->matches($selector)) {
                $crawler->addNode($node);
            }

            if ($node instanceof \Dom\ParentNode) {
                $crawler->addNodeList($node->querySelectorAll($selector));
            }
        }

        return $crawler;
    }

    /**
     * Selects links by name or alt value for clickable images.
     */
    public function selectLink(string $value): static
    {
        return $this->filterElements('a', static function (\Dom\Element $node) use ($value): bool {
            if (self::containsWords($node->textContent, $value)) {
                return true;
            }

            for ($child = $node->firstElementChild; $child; $child = $child->nextElementSibling) {
                if ('img' === $child->localName && self::containsWords($child->getAttribute('alt'), $value)) {
                    return true;
                }
            }

            return false;
        });
    }

    /**
     * Selects images by alt value.
     */
    public function selectImage(string $value): static
    {
        return $this->filterElements('img', static fn (\Dom\Element $node) => str_contains(self::normalizeWhitespace($node->getAttribute('alt') ?? ''), $value));
    }

    /**
     * Selects a button by its text content, id, value, name or alt attribute.
     */
    public function selectButton(string $value): static
    {
        return $this->filterElements('input, button', static function (\Dom\Element $node) use ($value): bool {
            if ($value === $node->getAttribute('id') || $value === $node->getAttribute('name')) {
                return true;
            }

            if ('button' === $node->localName) {
                return self::containsWords($node->textContent, $value) || self::containsWords($node->getAttribute('value'), $value);
            }

            return match (strtolower($node->getAttribute('type') ?? '')) {
                'submit', 'button' => self::containsWords($node->getAttribute('value'), $value),
                'image' => self::containsWords($node->getAttribute('alt'), $value),
                default => false,
            };
        });
    }

    /**
     * Returns an HtmlLink object for the first node in the list.
     *
     * @throws \InvalidArgumentException If the current node list is empty or the selected node is not an element
     */
    public function link(string $method = 'get'): HtmlLink
    {
        return new HtmlLink(self::ensureElement($this->getFirstNode()), $this->baseHref, $method);
    }

    /**
     * Returns an array of HtmlLink objects for the nodes in the list.
     *
     * @return HtmlLink[]
     *
     * @throws \InvalidArgumentException If the current node list contains nodes that are not elements
     */
    public function links(): array
    {
        return array_map(fn (\Dom\Node $node) => new HtmlLink(self::ensureElement($node), $this->baseHref, 'get'), $this->nodes);
    }

    /**
     * Returns an HtmlImage object for the first node in the list.
     *
     * @throws \InvalidArgumentException If the current node list is empty or the selected node is not an element
     */
    public function image(): HtmlImage
    {
        return new HtmlImage(self::ensureElement($this->getFirstNode()), $this->baseHref);
    }

    /**
     * Returns an array of HtmlImage objects for the nodes in the list.
     *
     * @return HtmlImage[]
     *
     * @throws \InvalidArgumentException If the current node list contains nodes that are not elements
     */
    public function images(): array
    {
        return array_map(fn (\Dom\Node $node) => new HtmlImage(self::ensureElement($node), $this->baseHref), $this->nodes);
    }

    /**
     * Returns an HtmlForm object for the first node in the list.
     *
     * @throws \InvalidArgumentException If the current node list is empty or the selected node is not an element
     */
    public function form(?array $values = null, ?string $method = null): HtmlForm
    {
        $form = new HtmlForm(self::ensureElement($this->getFirstNode()), $this->uri, $method, $this->baseHref);

        if (null !== $values) {
            $form->setValues($values);
        }

        return $form;
    }

    public function getNode(int $position): ?\Dom\Node
    {
        return $this->nodes[$position] ?? null;
    }

    public function count(): int
    {
        return \count($this->nodes);
    }

    /**
     * @return \ArrayIterator<int, \Dom\Node>
     */
    public function getIterator(): \ArrayIterator
    {
        return new \ArrayIterator($this->nodes);
    }

    /**
     * @throws \InvalidArgumentException When the current node list is empty
     */
    private function getFirstNode(): \Dom\Node
    {
        return $this->nodes[0] ?? throw new \InvalidArgumentException('The current node list is empty.');
    }

    /**
     * @throws \InvalidArgumentException When the node is not an element
     */
    private static function ensureElement(\Dom\Node $node): \Dom\Element
    {
        return $node instanceof \Dom\Element ? $node : throw new \InvalidArgumentException(\sprintf('The selected node should be instance of Dom\Element, got "%s".', get_debug_type($node)));
    }

    /**
     * Returns the local name of elements, because their node name is in upper case.
     */
    private static function getNodeName(\Dom\Node $node): string
    {
        return $node instanceof \Dom\Element ? $node->localName : $node->nodeName;
    }

    /**
     * @return list<\Dom\Element>
     */
    private function sibling(\Dom\Node $node, string $siblingDir = 'nextSibling'): array
    {
        $nodes = [];

        do {
            if ($node !== $this->nodes[0] && $node instanceof \Dom\Element) {
                $nodes[] = $node;
            }
        } while ($node = $node->$siblingDir);

        return $nodes;
    }

    /**
     * @param \Closure(\Dom\Element):bool $accept
     */
    private function filterElements(string $selector, \Closure $accept): static
    {
        return $this->createSubCrawler(array_values(array_filter($this->filter($selector)->nodes, $accept)));
    }

    private static function containsWords(?string $text, string $words): bool
    {
        return str_contains(' '.self::normalizeWhitespace($text ?? '').' ', ' '.$words.' ');
    }

    private static function normalizeWhitespace(string $string): string
    {
        return trim(preg_replace("/(?:[ \n\r\t\x0C]{2,}+|[\n\r\t\x0C])/", ' ', $string), " \n\r\t\x0C");
    }

    private function createDOMXPath(\Dom\Document $document): \Dom\XPath
    {
        $domxpath = new \Dom\XPath($document);
        $domxpath->registerNamespace('html', 'http://www.w3.org/1999/xhtml');

        return $domxpath;
    }

    /**
     * Adds the "html" prefix to the names of elements that have no prefix, since XPath 1.0 has no default namespace.
     *
     * @see https://html.spec.whatwg.org/multipage/infrastructure.html#interactions-with-xpath-and-xslt
     *
     * @throws \InvalidArgumentException When the expression uses another prefix
     */
    private function prefixXPath(string $xpath): string
    {
        $tokens = <<<'REGEXP'
            /
                (?<operand> "[^"]*+" | '[^']*+' | \$[\w.\x80-\xFF-]++ | \.?\d[\d.]*+ | \.\.? )
              | (?<name> [A-Za-z_\x80-\xFF][\w.\x80-\xFF-]*+ ) (?=\s*+ (?<next> ::? | \( )? )
              | ::
              | \S
            /x
            REGEXP;

        $previous = $axis = '';
        $isAfterOperand = false;

        return preg_replace_callback($tokens, static function (array $m) use (&$previous, &$axis, &$isAfterOperand): string {
            $before = $previous;
            $previous = $m[0];

            if (null === $name = $m['name']) {
                // "*" is a multiplication after an operand, and a wildcard elsewhere
                $isAfterOperand = null !== $m['operand'] || ')' === $m[0] || ']' === $m[0] || '*' === $m[0] && !$isAfterOperand;

                return $m[0];
            }

            // after an operand, the name is an operator: "and", "or", "div" or "mod"
            if ($isAfterOperand) {
                $isAfterOperand = false;

                return $name;
            }

            if (':' === $m['next'] && 'html' !== $name) {
                throw new \InvalidArgumentException(\sprintf('Could not find a namespace for the prefix: "%s".', $name));
            }

            if ('::' === $m['next']) {
                $axis = $name;
            }

            // the name of an axis, of a function, of a node type or of a prefix
            if (null !== $m['next']) {
                return $name;
            }

            $isAfterOperand = true;

            if (':' === $before || '@' === $before || '::' === $before && 'attribute' === $axis) {
                return $name;
            }

            return 'html:'.$name;
        }, $xpath, -1, $count, \PREG_UNMATCHED_AS_NULL);
    }

    /**
     * Make the XPath relative to the current context.
     *
     * The returned XPath will match elements matching the XPath inside the current crawler
     * when running in the context of a node of the crawler.
     */
    private function relativize(string $xpath): string
    {
        $expressions = [];

        // An expression which will never match to replace expressions which cannot match in the crawler
        $nonMatchingExpression = 'a[name() = "b"]';

        $xpathLen = \strlen($xpath);
        $openedBrackets = 0;
        $startPosition = strspn($xpath, " \t\n\r\0\x0B");

        for ($i = $startPosition; $i <= $xpathLen; ++$i) {
            $i += strcspn($xpath, '"\'[]|', $i);

            if ($i < $xpathLen) {
                switch ($xpath[$i]) {
                    case '"':
                    case "'":
                        if (false === $i = strpos($xpath, $xpath[$i], $i + 1)) {
                            return $xpath; // The XPath expression is invalid
                        }
                        continue 2;
                    case '[':
                        ++$openedBrackets;
                        continue 2;
                    case ']':
                        --$openedBrackets;
                        continue 2;
                }
            }
            if ($openedBrackets) {
                continue;
            }

            if ($startPosition < $xpathLen && '(' === $xpath[$startPosition]) {
                // If the union is inside some braces, we need to preserve the opening braces and apply
                // the change only inside it.
                $j = 1 + strspn($xpath, "( \t\n\r\0\x0B", $startPosition + 1);
                $parenthesis = substr($xpath, $startPosition, $j);
                $startPosition += $j;
            } else {
                $parenthesis = '';
            }
            $expression = rtrim(substr($xpath, $startPosition, $i - $startPosition));

            if (str_starts_with($expression, 'self::*/')) {
                $expression = './'.substr($expression, 8);
            }

            // add prefix before absolute element selector
            if ('' === $expression) {
                $expression = $nonMatchingExpression;
            } elseif (str_starts_with($expression, '//')) {
                $expression = 'descendant-or-self::'.substr($expression, 2);
            } elseif (str_starts_with($expression, './/')) {
                $expression = 'descendant-or-self::'.substr($expression, 3);
            } elseif (str_starts_with($expression, './')) {
                $expression = 'self::'.substr($expression, 2);
            } elseif (str_starts_with($expression, 'child::')) {
                $expression = 'self::'.substr($expression, 7);
            } elseif ('/' === $expression[0] || '.' === $expression[0] || str_starts_with($expression, 'self::')) {
                $expression = $nonMatchingExpression;
            } elseif (str_starts_with($expression, 'descendant::')) {
                $expression = 'descendant-or-self::'.substr($expression, 12);
            } elseif (preg_match('/^(ancestor|ancestor-or-self|attribute|following|following-sibling|namespace|parent|preceding|preceding-sibling)::/', $expression)) {
                // the fake root has no parent, preceding or following nodes and also no attributes (even no namespace attributes)
                $expression = $nonMatchingExpression;
            } elseif (!str_starts_with($expression, 'descendant-or-self::')) {
                $expression = 'self::'.$expression;
            }
            $expressions[] = $parenthesis.$expression;

            if ($i === $xpathLen) {
                return implode(' | ', $expressions);
            }

            $i += strspn($xpath, " \t\n\r\0\x0B", $i + 1);
            $startPosition = $i + 1;
        }

        return $xpath; // The XPath expression is invalid
    }

    /**
     * Creates a crawler for some subnodes.
     *
     * @param \Dom\Node|\Dom\Node[]|null $nodes
     */
    private function createSubCrawler(\Dom\Node|array|null $nodes): static
    {
        $crawler = new static($nodes, $this->uri, $this->baseHref);
        $crawler->document = $this->document;

        return $crawler;
    }
}
