<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\CssSelector\Parser;

use Symfony\Component\CssSelector\Exception\InternalErrorException;
use Symfony\Component\CssSelector\Exception\SyntaxErrorException;
use Symfony\Component\CssSelector\Node;
use Symfony\Component\CssSelector\Parser\Tokenizer\Tokenizer;

/**
 * CSS selector parser.
 *
 * This component is a port of the Python cssselect library,
 * which is copyright Ian Bicking, @see https://github.com/scrapy/cssselect.
 *
 * @author Jean-François Simon <jeanfrancois.simon@sensiolabs.com>
 *
 * @internal
 */
class Parser implements ParserInterface
{
    private const HAS_NESTING_LIMIT = 16;
    private const NESTING_LIMIT = 16;

    // PHP frees nested nodes recursively, so a selector with too many parts can overflow the C stack
    private const MAX_PARTS = 512;

    private Tokenizer $tokenizer;
    private int $hasNestingDepth = 0;
    private int $nestingDepth = 0;
    private int $parts = 0;

    public function __construct(?Tokenizer $tokenizer = null)
    {
        $this->tokenizer = $tokenizer ?? new Tokenizer();
    }

    public function parse(string $source): array
    {
        $reader = new Reader($source);
        $stream = $this->tokenizer->tokenize($reader);

        return $this->parseSelectorList($stream);
    }

    /**
     * Parses the arguments for ":nth-child()" and friends.
     *
     * @param Token[] $tokens
     *
     * @throws SyntaxErrorException
     */
    public static function parseSeries(array $tokens): array
    {
        foreach ($tokens as $token) {
            if ($token->isString()) {
                throw SyntaxErrorException::stringAsFunctionArgument();
            }
        }

        $joined = strtolower(trim(implode('', \array_map(static fn (Token $token) => $token->getValue(), $tokens))));

        $int = static function ($string) {
            if (!is_numeric($string)) {
                throw SyntaxErrorException::stringAsFunctionArgument();
            }

            return (int) $string;
        };

        switch (true) {
            case 'odd' === $joined:
                return [2, 1];
            case 'even' === $joined:
                return [2, 0];
            case 'n' === $joined:
                return [1, 0];
            case !str_contains($joined, 'n'):
                return [0, $int($joined)];
        }

        $split = explode('n', $joined);
        $first = $split[0] ?? null;

        return [
            '' !== $first ? ('-' === $first || '+' === $first ? $int($first.'1') : $int($first)) : 1,
            isset($split[1]) && $split[1] ? $int($split[1]) : 0,
        ];
    }

    private function parseSelectorList(TokenStream $stream, bool $isArgument = false): array
    {
        $stream->skipWhitespace();
        $selectors = [];

        while (true) {
            if ($isArgument && $stream->getPeek()->isDelimiter([')'])) {
                break;
            }

            if (!$isArgument) {
                $this->parts = 0;
            }

            $selectors[] = $this->parserSelectorNode($stream, $isArgument);

            if ($stream->getPeek()->isDelimiter([','])) {
                $stream->getNext();
                $stream->skipWhitespace();
            } else {
                break;
            }
        }

        return $selectors;
    }

    private function parserSelectorNode(TokenStream $stream, bool $isArgument = false, bool $insideRelativeSelector = false): Node\SelectorNode
    {
        [$result, $pseudoElement] = $this->parseSimpleSelector($stream, $isArgument, $insideRelativeSelector);

        while (true) {
            $stream->skipWhitespace();
            $peek = $stream->getPeek();

            if (
                $peek->isFileEnd()
                || $peek->isDelimiter([','])
                || ($isArgument && $peek->isDelimiter([')']))
            ) {
                break;
            }

            if (null !== $pseudoElement) {
                throw SyntaxErrorException::pseudoElementFound($pseudoElement, 'not at the end of a selector');
            }

            if ($peek->isDelimiter(['+', '>', '~'])) {
                $combinator = $stream->getNext()->getValue();
                $stream->skipWhitespace();
            } else {
                $combinator = ' ';
            }

            $this->countPart();
            [$nextSelector, $pseudoElement] = $this->parseSimpleSelector($stream, $isArgument, $insideRelativeSelector);
            $result = new Node\CombinedSelectorNode($result, $combinator, $nextSelector);
        }

        return new Node\SelectorNode($result, $pseudoElement);
    }

    /**
     * @return list<array{0: string, 1: Node\SelectorNode}>
     *
     * @throws SyntaxErrorException
     * @throws InternalErrorException
     */
    private function parseRelativeSelector(TokenStream $stream): array
    {
        if ($this->hasNestingDepth >= self::HAS_NESTING_LIMIT) {
            throw SyntaxErrorException::nestedHas();
        }

        ++$this->hasNestingDepth;

        try {
            $arguments = [];
            while (true) {
                $stream->skipWhitespace();
                $peek = $stream->getPeek();

                if ($peek->isDelimiter(['+', '>', '~'])) {
                    $combinator = $stream->getNext()->getValue();
                    $stream->skipWhitespace();
                    $peek = $stream->getPeek();
                } else {
                    $combinator = ' ';
                }

                if ($peek->isString() || $peek->isNumber()) {
                    throw SyntaxErrorException::unexpectedToken('an argument', $stream->getNext());
                }

                $selector = $this->parserSelectorNode($stream, true, true);

                if (null !== $pseudoElement = $selector->getPseudoElement()) {
                    throw SyntaxErrorException::pseudoElementFound($pseudoElement, 'inside :has()');
                }

                $arguments[] = [$combinator, $selector];

                if ($stream->getPeek()->isDelimiter([','])) {
                    $stream->getNext();
                    continue;
                }

                break;
            }

            $next = $stream->getNext();
            if (!$next->isDelimiter([')'])) {
                throw SyntaxErrorException::unexpectedToken('")"', $next);
            }

            return $arguments;
        } finally {
            --$this->hasNestingDepth;
        }
    }

    /**
     * Parses next simple node (hash, class, pseudo, negation).
     *
     * @throws SyntaxErrorException
     * @throws InternalErrorException
     */
    private function parseSimpleSelector(TokenStream $stream, bool $isArgument = false, bool $insideRelativeSelector = false): array
    {
        $stream->skipWhitespace();

        $selectorStart = \count($stream->getUsed());
        $result = $this->parseElementNode($stream);
        $pseudoElement = null;

        while (true) {
            $peek = $stream->getPeek();
            if ($peek->isWhitespace()
                || $peek->isFileEnd()
                || $peek->isDelimiter([',', '+', '>', '~'])
                || ($isArgument && $peek->isDelimiter([')']))
            ) {
                break;
            }

            if (null !== $pseudoElement) {
                throw SyntaxErrorException::pseudoElementFound($pseudoElement, 'not at the end of a selector');
            }

            $this->countPart();

            if ($peek->isHash()) {
                $result = new Node\HashNode($result, $stream->getNext()->getValue());
            } elseif ($peek->isDelimiter(['.'])) {
                $stream->getNext();
                $result = new Node\ClassNode($result, $stream->getNextIdentifier());
            } elseif ($peek->isDelimiter(['['])) {
                $stream->getNext();
                $result = $this->parseAttributeNode($result, $stream);
            } elseif ($peek->isDelimiter([':'])) {
                $stream->getNext();

                if ($stream->getPeek()->isDelimiter([':'])) {
                    $stream->getNext();
                    $pseudoElement = $stream->getNextIdentifier();

                    continue;
                }

                $identifier = $stream->getNextIdentifier();
                if (\in_array(strtolower($identifier), ['first-line', 'first-letter', 'before', 'after'], true)) {
                    // Special case: CSS 2.1 pseudo-elements can have a single ':'.
                    // Any new pseudo-element must have two.
                    $pseudoElement = $identifier;

                    continue;
                }

                if (!$stream->getPeek()->isDelimiter(['('])) {
                    $result = new Node\PseudoNode($result, $identifier);
                    if ($result->getSelector() instanceof Node\ElementNode && 'Pseudo[Element[*]:scope]' === $result->__toString()) {
                        $used = \count($stream->getUsed());
                        $prevSeparators = [','];
                        if ($insideRelativeSelector) {
                            $prevSeparators = [',', '(', '>', '+', '~'];
                        }
                        if (!(2 === $used
                           || 3 === $used && $stream->getUsed()[0]->isWhiteSpace()
                           || $used >= 3 && $stream->getUsed()[$used - 3]->isDelimiter($prevSeparators)
                           || $used >= 4
                                && $stream->getUsed()[$used - 3]->isWhiteSpace()
                                && $stream->getUsed()[$used - 4]->isDelimiter($prevSeparators)
                        )) {
                            throw SyntaxErrorException::notAtTheStartOfASelector('scope');
                        }
                    }
                    continue;
                }

                $stream->getNext();
                $stream->skipWhitespace();

                if ('not' === strtolower($identifier)) {
                    $result = new Node\NegationNode($result, $this->parseNegatedSelectorList($stream));
                } elseif ('is' === strtolower($identifier)) {
                    $selectors = $this->parseNestedSelectorList($stream, 'is');

                    $next = $stream->getNext();
                    if (!$next->isDelimiter([')'])) {
                        throw SyntaxErrorException::unexpectedToken('")"', $next);
                    }

                    $result = new Node\MatchingNode($result, $selectors);
                } elseif ('where' === strtolower($identifier)) {
                    $selectors = $this->parseNestedSelectorList($stream, 'where');

                    $next = $stream->getNext();
                    if (!$next->isDelimiter([')'])) {
                        throw SyntaxErrorException::unexpectedToken('")"', $next);
                    }

                    $result = new Node\SpecificityAdjustmentNode($result, $selectors);
                } elseif ('has' === strtolower($identifier)) {
                    $result = new Node\RelationNode($result, $this->parseRelativeSelector($stream));
                } else {
                    $arguments = [];
                    $next = null;

                    while (true) {
                        $stream->skipWhitespace();
                        $next = $stream->getNext();

                        if ($next->isIdentifier()
                            || $next->isString()
                            || $next->isNumber()
                            || $next->isDelimiter(['+', '-'])
                        ) {
                            $arguments[] = $next;
                        } elseif ($next->isDelimiter([')'])) {
                            break;
                        } else {
                            throw SyntaxErrorException::unexpectedToken('an argument', $next);
                        }
                    }

                    if (!$arguments) {
                        throw SyntaxErrorException::unexpectedToken('at least one argument', $next);
                    }

                    $result = new Node\FunctionNode($result, $identifier, $arguments);
                }
            } else {
                throw SyntaxErrorException::unexpectedToken('selector', $peek);
            }
        }

        if (\count($stream->getUsed()) === $selectorStart) {
            throw SyntaxErrorException::unexpectedToken('selector', $stream->getPeek());
        }

        return [$result, $pseudoElement];
    }

    /**
     * @return Node\SelectorNode[]
     *
     * @throws SyntaxErrorException
     */
    private function parseNestedSelectorList(TokenStream $stream, string $identifier): array
    {
        if ($this->nestingDepth >= self::NESTING_LIMIT) {
            throw new SyntaxErrorException(\sprintf('Got too deeply nested :%s().', $identifier));
        }

        ++$this->nestingDepth;

        try {
            $selectors = $this->parseSelectorList($stream, true);
        } finally {
            --$this->nestingDepth;
        }

        // pseudo-elements are invalid in :is() and :where(), whose forgiving selector list ignores them
        return array_values(array_filter($selectors, static fn (Node\SelectorNode $selector) => null === $selector->getPseudoElement()));
    }

    /**
     * @throws SyntaxErrorException
     * @throws InternalErrorException
     */
    private function parseNegatedSelectorList(TokenStream $stream): Node\NodeInterface
    {
        if ($this->nestingDepth >= self::NESTING_LIMIT) {
            throw SyntaxErrorException::nestedNot();
        }

        ++$this->nestingDepth;

        try {
            $selectors = [];
            do {
                $selectors[] = $selector = $this->parserSelectorNode($stream, true);

                if (null !== $pseudoElement = $selector->getPseudoElement()) {
                    throw SyntaxErrorException::pseudoElementFound($pseudoElement, 'inside :not()');
                }

                $next = $stream->getNext();
            } while ($next->isDelimiter([',']));
        } finally {
            --$this->nestingDepth;
        }

        if (!$next->isDelimiter([')'])) {
            throw SyntaxErrorException::unexpectedToken('")"', $next);
        }

        if (1 === \count($selectors) && !$selector->getTree() instanceof Node\CombinedSelectorNode) {
            return $selector->getTree();
        }

        // :not(a, b) is the same as :not(:is(a, b)), also for the specificity
        return new Node\MatchingNode(new Node\ElementNode(), $selectors);
    }

    private function parseElementNode(TokenStream $stream): Node\ElementNode
    {
        $peek = $stream->getPeek();

        if ($peek->isIdentifier() || $peek->isDelimiter(['*'])) {
            $this->countPart();

            if ($peek->isIdentifier()) {
                $namespace = $stream->getNext()->getValue();
            } else {
                $stream->getNext();
                $namespace = null;
            }

            if ($stream->getPeek()->isDelimiter(['|'])) {
                $stream->getNext();
                $element = $stream->getNextIdentifierOrStar();
            } else {
                $element = $namespace;
                $namespace = null;
            }
        } else {
            $element = $namespace = null;
        }

        return new Node\ElementNode($namespace, $element);
    }

    private function parseAttributeNode(Node\NodeInterface $selector, TokenStream $stream): Node\AttributeNode
    {
        $stream->skipWhitespace();
        $attribute = $stream->getNextIdentifierOrStar();

        if (null === $attribute && !$stream->getPeek()->isDelimiter(['|'])) {
            throw SyntaxErrorException::unexpectedToken('"|"', $stream->getPeek());
        }

        if ($stream->getPeek()->isDelimiter(['|'])) {
            $stream->getNext();

            if ($stream->getPeek()->isDelimiter(['='])) {
                $namespace = null;
                $stream->getNext();
                $operator = '|=';
            } else {
                $namespace = $attribute;
                $attribute = $stream->getNextIdentifier();
                $operator = null;
            }
        } else {
            $namespace = $operator = null;
        }

        if (null === $operator) {
            $stream->skipWhitespace();
            $next = $stream->getNext();

            if ($next->isDelimiter([']'])) {
                return new Node\AttributeNode($selector, $namespace, $attribute, 'exists', null);
            } elseif ($next->isDelimiter(['='])) {
                $operator = '=';
            } elseif ($next->isDelimiter(['^', '$', '*', '~', '|', '!'])
                && $stream->getPeek()->isDelimiter(['='])
            ) {
                $operator = $next->getValue().'=';
                $stream->getNext();
            } else {
                throw SyntaxErrorException::unexpectedToken('operator', $next);
            }
        }

        $stream->skipWhitespace();
        $value = $stream->getNext();

        if ($value->isNumber()) {
            // if the value is a number, it's casted into a string
            $value = new Token(Token::TYPE_STRING, (string) $value->getValue(), $value->getPosition());
        }

        if (!($value->isIdentifier() || $value->isString())) {
            throw SyntaxErrorException::unexpectedToken('string or identifier', $value);
        }

        $stream->skipWhitespace();
        $next = $stream->getNext();
        $caseInsensitive = false;

        if ($next->isIdentifier() && \in_array($flag = strtolower($next->getValue()), ['i', 's'], true)) {
            $caseInsensitive = 'i' === $flag;
            $stream->skipWhitespace();
            $next = $stream->getNext();
        }

        if (!$next->isDelimiter([']'])) {
            throw SyntaxErrorException::unexpectedToken('"]"', $next);
        }

        return new Node\AttributeNode($selector, $namespace, $attribute, $operator, $value->getValue(), $caseInsensitive);
    }

    private function countPart(): void
    {
        if (++$this->parts > self::MAX_PARTS) {
            throw new SyntaxErrorException(\sprintf('CSS selectors cannot have more than %d simple selectors and combinators.', self::MAX_PARTS));
        }
    }
}
