<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\CssSelector\XPath\Extension;

use Symfony\Component\CssSelector\Exception\ExpressionErrorException;
use Symfony\Component\CssSelector\Node;
use Symfony\Component\CssSelector\XPath\Translator;
use Symfony\Component\CssSelector\XPath\XPathExpr;

/**
 * XPath expression translator node extension.
 *
 * This component is a port of the Python cssselect library,
 * which is copyright Ian Bicking, @see https://github.com/scrapy/cssselect.
 *
 * @author Jean-François Simon <jeanfrancois.simon@sensiolabs.com>
 *
 * @internal
 */
class NodeExtension extends AbstractExtension
{
    public const ELEMENT_NAME_IN_LOWER_CASE = 1;
    public const ATTRIBUTE_NAME_IN_LOWER_CASE = 2;
    public const ATTRIBUTE_VALUE_IN_LOWER_CASE = 4;

    private \WeakMap $elementNodes;

    public function __construct(
        private int $flags = 0,
    ) {
        $this->elementNodes = new \WeakMap();
    }

    /**
     * @return $this
     */
    public function setFlag(int $flag, bool $on): static
    {
        if ($on && !$this->hasFlag($flag)) {
            $this->flags += $flag;
        }

        if (!$on && $this->hasFlag($flag)) {
            $this->flags -= $flag;
        }

        return $this;
    }

    public function hasFlag(int $flag): bool
    {
        return (bool) ($this->flags & $flag);
    }

    public function getNodeTranslators(): array
    {
        return [
            'Selector' => $this->translateSelector(...),
            'CombinedSelector' => $this->translateCombinedSelector(...),
            'Negation' => $this->translateNegation(...),
            'Matching' => $this->translateMatching(...),
            'SpecificityAdjustment' => $this->translateSpecificityAdjustment(...),
            'Function' => $this->translateFunction(...),
            'Pseudo' => $this->translatePseudo(...),
            'Attribute' => $this->translateAttribute(...),
            'Class' => $this->translateClass(...),
            'Hash' => $this->translateHash(...),
            'Element' => $this->translateElement(...),
            'Relation' => $this->translateRelation(...),
        ];
    }

    public function translateSelector(Node\SelectorNode $node, Translator $translator): XPathExpr
    {
        return $translator->nodeToXPath($node->getTree());
    }

    public function translateCombinedSelector(Node\CombinedSelectorNode $node, Translator $translator): XPathExpr
    {
        return $translator->addCombination($node->getCombinator(), $node->getSelector(), $node->getSubSelector());
    }

    public function translateNegation(Node\NegationNode $node, Translator $translator): XPathExpr
    {
        $xpath = $translator->nodeToXPath($node->getSelector());
        $subSelector = $node->getSubSelector();
        $element = $this->hasUntypedOfType($subSelector) ? $this->getElementNode($node->getSelector()) : null;

        // without a type, *-of-type pseudo-classes refer to the siblings that have the type of the element
        if ($ofType = null !== $element?->getElement()) {
            $subSelector = $this->withElement($subSelector, $element);
        }

        $subXpath = $translator->nodeToXPath($subSelector);

        if (str_starts_with($subXpath, '*/')) {
            // position() and last() are relative to the step of the negated selector, which is not the step of the element
            $subXpath = new XPathExpr('', $subXpath->getElement(), XPathExpr::positionsToSiblings($subXpath->getCondition(), $subXpath->getElement()));
        }

        if ($ofType) {
            // the type is already tested on the element
            $subXpath = new XPathExpr('', '*', $subXpath->getCondition());
        }

        $subXpath->addNameTest();

        if ('' !== $subXpath->getCondition()) {
            return $xpath->addCondition(\sprintf('not(%s)', $subXpath->getCondition()));
        }

        return $xpath->addCondition('0');
    }

    public function translateMatching(Node\MatchingNode $node, Translator $translator): XPathExpr
    {
        return $this->translateMatchingOrSpecificityAdjustment($node->selector, $node->arguments, $translator);
    }

    public function translateSpecificityAdjustment(Node\SpecificityAdjustmentNode $node, Translator $translator): XPathExpr
    {
        return $this->translateMatchingOrSpecificityAdjustment($node->selector, $node->arguments, $translator);
    }

    /**
     * @param array<Node\NodeInterface> $arguments
     */
    private function translateMatchingOrSpecificityAdjustment(Node\NodeInterface $selector, array $arguments, Translator $translator): XPathExpr
    {
        $xpath = $translator->nodeToXPath($selector);
        $element = $this->getElementNode($selector);

        $conditions = [];
        foreach ($arguments as $argument) {
            if ('' === $condition = $this->selectorCondition($argument, $translator, $element)) {
                return $xpath;
            }

            $conditions[] = $condition;
        }

        if (!$conditions) {
            return $xpath->addCondition('0');
        }

        return $xpath->addCondition(1 === \count($conditions) ? $conditions[0] : '('.implode(') or (', $conditions).')');
    }

    public function translateFunction(Node\FunctionNode $node, Translator $translator): XPathExpr
    {
        $xpath = $translator->nodeToXPath($node->getSelector());

        return $translator->addFunction($xpath, $node);
    }

    public function translatePseudo(Node\PseudoNode $node, Translator $translator): XPathExpr
    {
        $xpath = $translator->nodeToXPath($node->getSelector());

        return $translator->addPseudoClass($xpath, $node->getIdentifier());
    }

    public function translateAttribute(Node\AttributeNode $node, Translator $translator): XPathExpr
    {
        $name = $node->getAttribute();
        $safe = $this->isSafeName($name);

        if ($this->hasFlag(self::ATTRIBUTE_NAME_IN_LOWER_CASE)) {
            $name = strtolower($name);
        }

        if ($node->getNamespace()) {
            $name = \sprintf('%s:%s', $node->getNamespace(), $name);
            $safe = $safe && $this->isSafeName($node->getNamespace());
        }

        $attribute = $safe ? '@'.$name : \sprintf('attribute::*[name() = %s]', Translator::getXpathLiteral($name));
        $value = $node->getValue();
        $xpath = $translator->nodeToXPath($node->getSelector());

        if ($this->hasFlag(self::ATTRIBUTE_VALUE_IN_LOWER_CASE)) {
            $value = strtolower($value);
        }

        // translate() turns a missing attribute into an empty string, so keep the attribute when the value is empty
        if ($node->isCaseInsensitive() && '' !== $value) {
            $value = strtolower($value);
            $attribute = \sprintf("translate(%s, 'ABCDEFGHIJKLMNOPQRSTUVWXYZ', 'abcdefghijklmnopqrstuvwxyz')", $attribute);
        }

        return $translator->addAttributeMatching($xpath, $node->getOperator(), $attribute, $value);
    }

    public function translateClass(Node\ClassNode $node, Translator $translator): XPathExpr
    {
        $xpath = $translator->nodeToXPath($node->getSelector());

        return $translator->addAttributeMatching($xpath, '~=', '@class', $node->getName());
    }

    public function translateHash(Node\HashNode $node, Translator $translator): XPathExpr
    {
        $xpath = $translator->nodeToXPath($node->getSelector());

        return $translator->addAttributeMatching($xpath, '=', '@id', $node->getId());
    }

    public function translateElement(Node\ElementNode $node): XPathExpr
    {
        $element = $node->getElement();

        if ($element && $this->hasFlag(self::ELEMENT_NAME_IN_LOWER_CASE)) {
            $element = strtolower($element);
        }

        if ($element) {
            $safe = $this->isSafeName($element);
        } else {
            $element = '*';
            $safe = true;
        }

        if ($node->getNamespace()) {
            $element = \sprintf('%s:%s', $node->getNamespace(), $element);
            $safe = $safe && $this->isSafeName($node->getNamespace());
        }

        if (!$safe && '*' !== $element) {
            return new XPathExpr('', '*', 'name() = '.Translator::getXpathLiteral($element));
        }

        return new XPathExpr('', $element);
    }

    public function translateRelation(Node\RelationNode $node, Translator $translator): XPathExpr
    {
        $arguments = $node->getArguments();
        if (1 === \count($arguments)) {
            [$combinator, $subSelector] = $arguments[0];

            return $translator->addRelativeCombination($combinator, $node->getSelector(), $subSelector);
        }

        $conditions = [];
        foreach ($arguments as [$combinator, $subSelector]) {
            $relativeXpath = (string) $translator->addRelativeCombination($combinator, new Node\ElementNode(), $subSelector);
            $conditions[] = substr($relativeXpath, 2, -1);
        }

        $xpath = $translator->nodeToXPath($node->getSelector());
        $xpath->addCondition('('.implode(') or (', $conditions).')');

        return $xpath;
    }

    public function getName(): string
    {
        return 'node';
    }

    private function hasUntypedOfType(Node\NodeInterface $node): bool
    {
        $ofType = false;

        while ($node instanceof Node\FunctionNode || $node instanceof Node\PseudoNode || $node instanceof Node\ClassNode || $node instanceof Node\HashNode || $node instanceof Node\AttributeNode || $node instanceof Node\NegationNode || $node instanceof Node\MatchingNode || $node instanceof Node\SpecificityAdjustmentNode || $node instanceof Node\RelationNode) {
            if ($node instanceof Node\FunctionNode && str_ends_with($node->getName(), '-of-type') || $node instanceof Node\PseudoNode && str_ends_with($node->getIdentifier(), '-of-type')) {
                $ofType = true;
            } elseif ($node instanceof Node\NegationNode) {
                $ofType = $ofType || $this->hasUntypedOfType($node->getSubSelector());
            } elseif ($node instanceof Node\MatchingNode || $node instanceof Node\SpecificityAdjustmentNode) {
                foreach ($node->arguments as $argument) {
                    $argument = $argument instanceof Node\SelectorNode ? $argument->getTree() : $argument;

                    // only the subject of the selector is the element
                    while ($argument instanceof Node\CombinedSelectorNode) {
                        $argument = $argument->getSubSelector();
                    }

                    $ofType = $ofType || $this->hasUntypedOfType($argument);
                }

                $node = $node->selector;

                continue;
            }

            $node = $node->getSelector();
        }

        return $ofType && $node instanceof Node\ElementNode && null === $node->getElement() && null === $node->getNamespace();
    }

    private function getElementNode(Node\NodeInterface $node): ?Node\ElementNode
    {
        $nodes = [];

        while ($node instanceof Node\NegationNode || $node instanceof Node\FunctionNode || $node instanceof Node\PseudoNode || $node instanceof Node\ClassNode || $node instanceof Node\HashNode || $node instanceof Node\AttributeNode || $node instanceof Node\MatchingNode || $node instanceof Node\SpecificityAdjustmentNode || $node instanceof Node\RelationNode) {
            if (isset($this->elementNodes[$node])) {
                $node = $this->elementNodes[$node];
                break;
            }

            $nodes[] = $node;
            $node = $node instanceof Node\MatchingNode || $node instanceof Node\SpecificityAdjustmentNode ? $node->selector : $node->getSelector();
        }

        // remember where each node leads, so that long chains are walked only once
        foreach ($nodes as $n) {
            $this->elementNodes[$n] = $node;
        }

        return $node instanceof Node\ElementNode ? $node : null;
    }

    private function withElement(Node\NodeInterface $node, Node\ElementNode $element): Node\NodeInterface
    {
        return match (true) {
            $node instanceof Node\FunctionNode => new Node\FunctionNode($this->withElement($node->getSelector(), $element), $node->getName(), $node->getArguments()),
            $node instanceof Node\PseudoNode => new Node\PseudoNode($this->withElement($node->getSelector(), $element), $node->getIdentifier()),
            $node instanceof Node\ClassNode => new Node\ClassNode($this->withElement($node->getSelector(), $element), $node->getName()),
            $node instanceof Node\HashNode => new Node\HashNode($this->withElement($node->getSelector(), $element), $node->getId()),
            $node instanceof Node\AttributeNode => new Node\AttributeNode($this->withElement($node->getSelector(), $element), $node->getNamespace(), $node->getAttribute(), $node->getOperator(), $node->getValue(), $node->isCaseInsensitive()),
            $node instanceof Node\NegationNode => new Node\NegationNode($this->withElement($node->getSelector(), $element), $node->getSubSelector()),
            $node instanceof Node\MatchingNode => new Node\MatchingNode($this->withElement($node->selector, $element), $node->arguments),
            $node instanceof Node\SpecificityAdjustmentNode => new Node\SpecificityAdjustmentNode($this->withElement($node->selector, $element), $node->arguments),
            $node instanceof Node\RelationNode => new Node\RelationNode($this->withElement($node->getSelector(), $element), $node->getArguments()),
            default => $element,
        };
    }

    private function isSafeName(string $name): bool
    {
        return 0 < preg_match('~^[a-zA-Z_][a-zA-Z0-9_.-]*$~', $name);
    }

    /**
     * Returns the condition for the context node to match the selector, using reverse axes for its combinators.
     */
    private function selectorCondition(Node\NodeInterface $node, Translator $translator, ?Node\ElementNode $element = null): string
    {
        if ($node instanceof Node\SelectorNode) {
            $node = $node->getTree();
        }

        if ($node instanceof Node\CombinedSelectorNode) {
            return $this->combinedSelectorCondition($node, $translator, $element);
        }

        // without a type, *-of-type pseudo-classes refer to the siblings that have the type of the element
        if ($ofType = null !== $element?->getElement() && $this->hasUntypedOfType($node)) {
            $node = $this->withElement($node, $element);
        }

        $xpath = $translator->nodeToXPath($node);

        if (str_starts_with($xpath, '*/')) {
            $xpath = new XPathExpr('', $xpath->getElement(), XPathExpr::positionsToSiblings($xpath->getCondition(), $xpath->getElement()));
        }

        if ($ofType) {
            // the type is already tested on the element
            $xpath = new XPathExpr('', '*', $xpath->getCondition());
        }

        return $xpath->addNameTest()->getCondition();
    }

    /**
     * Builds the nested conditions of the steps from the outside in, so that long chains of combinators take linear time.
     */
    private function combinedSelectorCondition(Node\CombinedSelectorNode $node, Translator $translator, ?Node\ElementNode $element): string
    {
        for ($steps = []; $node instanceof Node\CombinedSelectorNode; $node = $node->getSelector()) {
            $steps[] = $node;
        }

        $condition = $this->selectorCondition($node, $translator);
        $conditions = [];

        for ($i = \count($steps) - 1; 0 <= $i; --$i) {
            $conditions[$i] = $this->selectorCondition($steps[$i]->getSubSelector(), $translator, $i ? null : $element);
        }

        $opening = $closing = [];

        foreach ($steps as $i => $step) {
            $predicate = isset($steps[$i + 1]) || '' !== $condition;

            // a predicate on a sibling axis is evaluated on every sibling unless [1] is the last one
            [$open, $close] = match ($step->getCombinator()) {
                '>' => $predicate ? ['parent::*[', ']'] : ['parent::*', ''],
                ' ' => $predicate ? ['ancestor::*[', ']'] : ['ancestor::*', ''],
                '+' => $predicate ? ['preceding-sibling::*[1]/self::*[', ']'] : ['preceding-sibling::*[1]', ''],
                '~' => $predicate ? ['preceding-sibling::*[', '][1]'] : ['preceding-sibling::*[1]', ''],
                default => throw new ExpressionErrorException(\sprintf('Combiner "%s" not supported.', $step->getCombinator())),
            };

            if ('' !== $conditions[$i]) {
                $open = '('.$conditions[$i].') and ('.$open;
                $close .= ')';
            }

            $opening[] = $open;
            $closing[] = $close;
        }

        return implode('', $opening).$condition.implode('', array_reverse($closing));
    }
}
