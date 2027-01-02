<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Yaml;

use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Tag\TaggedValue;

/**
 * @internal
 */
final class ParserState
{
    public $maxNestingLevel = Parser::DEFAULT_MAX_NESTING_LEVEL;
    public $currentNestingLevel = 0;
    public $maxAliasesForCollections = Parser::DEFAULT_MAX_ALIASES_FOR_COLLECTIONS;
    public $collectionAliasCount = 0;
    public $aliasesEnabled = true;
    public $maxAliasedNodeCount = \PHP_INT_MAX;
    public $aliasedNodeCount = 0;
    public $nodeCount = 0;
    public $anchorNodeCounts = [];

    public function reset(): void
    {
        $this->currentNestingLevel = 0;
        $this->collectionAliasCount = 0;
        $this->aliasesEnabled = true;
        $this->maxAliasedNodeCount = \PHP_INT_MAX;
        $this->aliasedNodeCount = 0;
        $this->nodeCount = 0;
        $this->anchorNodeCounts = [];
    }

    public function enterNestingLevel(int $line, ?string $snippet, ?string $filename): void
    {
        if (++$this->currentNestingLevel > $this->maxNestingLevel) {
            --$this->currentNestingLevel;

            throw new ParseException(sprintf('Maximum nesting depth of %d exceeded.', $this->maxNestingLevel), $line, $snippet, $filename);
        }
    }

    public function leaveNestingLevel(): void
    {
        if ($this->currentNestingLevel > 0) {
            --$this->currentNestingLevel;
        }
    }

    /**
     * @param mixed $refValue
     */
    public function countAlias(string $name, $refValue, int $line, ?string $snippet, ?string $filename): void
    {
        if (!$this->aliasesEnabled) {
            throw new ParseException('Aliases are disabled.', $line, $snippet, $filename);
        }

        while ($refValue instanceof TaggedValue) {
            $refValue = $refValue->getValue();
        }

        if (\is_string($refValue)) {
            $nodeCount = \strlen($refValue);
        } elseif (\is_array($refValue) || $refValue instanceof \stdClass) {
            if (++$this->collectionAliasCount > $this->maxAliasesForCollections) {
                throw new ParseException(sprintf('Maximum number of collection aliases (%d) exceeded. This limit can be increased via the Parser constructor.', $this->maxAliasesForCollections), $line, $snippet, $filename);
            }

            $nodeCount = $this->anchorNodeCounts[$name] ?? 0;
            $this->nodeCount += $nodeCount;
        } else {
            return;
        }

        // an alias shares the content of its anchor, but the code that walks or dumps the parsed value reads this content once per alias
        if (($this->aliasedNodeCount += $nodeCount) > $this->maxAliasedNodeCount) {
            throw new ParseException(sprintf('Maximum size of the content repeated by aliases (%d) exceeded. This limit can be increased via the Parser constructor.', $this->maxAliasedNodeCount), $line, $snippet, $filename);
        }
    }

    /**
     * Counts the items of a collection, and the length of its keys and strings.
     */
    public function countNodes(array $nodes): void
    {
        $this->nodeCount += \count($nodes);

        foreach ($nodes as $key => $node) {
            if (\is_string($key)) {
                $this->nodeCount += \strlen($key);
            }

            while ($node instanceof TaggedValue) {
                $node = $node->getValue();
            }

            if (\is_string($node)) {
                $this->nodeCount += \strlen($node);
            }
        }
    }
}
