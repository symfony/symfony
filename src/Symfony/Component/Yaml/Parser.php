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
 * Parser parses YAML strings to convert them to PHP values.
 *
 * @author Fabien Potencier <fabien@symfony.com>
 *
 * @final
 */
class Parser
{
    public const TAG_PATTERN = '(?P<tag>![\w!.\/:-]+)';
    public const BLOCK_SCALAR_HEADER_PATTERN = '(?P<separator>\||>)(?P<modifiers>\+|\-|\d+|\+\d+|\-\d+|\d+\+|\d+\-)?(?P<comments>[ \t]+#.*)?';
    public const REFERENCE_PATTERN = '#^&(?P<ref>[^ ]++) *+(?P<value>.*)#';
    public const DEFAULT_MAX_NESTING_LEVEL = 128;
    public const DEFAULT_MAX_ALIASES_FOR_COLLECTIONS = 128;

    // nested blocks that have more bytes, or a longer run of empty or comment lines, are read in place instead of being copied at each nesting level
    private const MAX_COPIED_BYTES = 8192;
    private const MAX_COPIED_EMPTY_LINES = 8;

    private ?string $filename = null;
    private int $offset = 0;
    private int $numberOfParsedLines = 0;
    private ?int $totalNumberOfLines = null;
    private array $lines = [];
    private int $currentLineNb = -1;
    private string $currentLine = '';
    private array $refs = [];
    private array $skippedLineNumbers = [];
    private array $locallySkippedLineNumbers = [];
    private array $refsBeingParsed = [];
    private ?string $blockAnchor = null;
    private ?ParserState $state = null;
    private ?array $nextLineNumbers = null;
    private int $linesOffset = 0;
    private int $linesIndentation = 0;
    private ?array $linesIndentations = null;
    private array $replacedLines = [];

    public function __construct(int $maxNestingLevel = self::DEFAULT_MAX_NESTING_LEVEL, int $maxAliasesForCollections = self::DEFAULT_MAX_ALIASES_FOR_COLLECTIONS)
    {
        if ($maxNestingLevel < 1) {
            throw new \InvalidArgumentException('The maximum nesting depth must be greater than 0.');
        }

        if ($maxAliasesForCollections < 0) {
            throw new \InvalidArgumentException('The maximum number of collection aliases must be greater than or equal to 0.');
        }

        $this->getState()->maxNestingLevel = $maxNestingLevel;
        $this->getState()->maxAliasesForCollections = $maxAliasesForCollections;
    }

    /**
     * Parses a YAML file into a PHP value.
     *
     * @param string                     $filename The path to the YAML file to be parsed
     * @param int-mask-of<Yaml::PARSE_*> $flags    A bit field of Yaml::PARSE_* constants to customize the YAML parser behavior
     *
     * @throws ParseException If the file could not be read or the YAML is not valid
     */
    public function parseFile(string $filename, int $flags = 0): mixed
    {
        if (!is_file($filename)) {
            throw new ParseException(\sprintf('File "%s" does not exist.', $filename));
        }

        if (!is_readable($filename)) {
            throw new ParseException(\sprintf('File "%s" cannot be read.', $filename));
        }

        $this->filename = $filename;

        try {
            return $this->parse(file_get_contents($filename), $flags);
        } finally {
            $this->filename = null;
        }
    }

    /**
     * Parses a YAML string to a PHP value.
     *
     * @param string                     $value A YAML string
     * @param int-mask-of<Yaml::PARSE_*> $flags A bit field of Yaml::PARSE_* constants to customize the YAML parser behavior
     *
     * @throws ParseException If the YAML is not valid
     */
    public function parse(string $value, int $flags = 0): mixed
    {
        if (false === preg_match('//u', $value)) {
            throw new ParseException('The YAML value does not appear to be valid UTF-8.', -1, null, $this->filename);
        }

        $this->refs = [];
        $state = $this->getState();
        $state->reset();
        $state->aliasesEnabled = 0 === (Yaml::PARSE_EXCEPTION_ON_ALIAS & $flags);
        $state->maxAliasedNodeCount = min(\PHP_INT_MAX, $state->maxAliasesForCollections * \strlen($value));

        try {
            $data = $this->doParse($value, $flags);
        } finally {
            $this->refsBeingParsed = [];
            $this->offset = 0;
            $this->lines = [];
            $this->currentLine = '';
            $this->numberOfParsedLines = 0;
            $this->refs = [];
            $this->skippedLineNumbers = [];
            $this->locallySkippedLineNumbers = [];
            $this->totalNumberOfLines = null;
            $this->nextLineNumbers = null;
            $state->reset();
        }

        return $data;
    }

    private function getState(): ParserState
    {
        return $this->state ??= new ParserState();
    }

    private function doParse(string|array $value, int $flags): mixed
    {
        $this->currentLineNb = -1;
        $this->currentLine = '';

        if (\is_array($value)) {
            $this->readBlock($value);
            $hasContentOnStartMarkerLine = false;
            $value = fn () => implode("\n", $this->getLines());
        } else {
            $value = $this->cleanup($value, $hasContentOnStartMarkerLine);
            $this->lines = explode("\n", $value);
            $this->numberOfParsedLines = \count($this->lines);

            // copying the empty lines at each nesting level is cheap when there are few lines or few levels
            if (null === $this->totalNumberOfLines && $this->numberOfParsedLines * $this->getState()->maxNestingLevel > self::MAX_COPIED_EMPTY_LINES * self::DEFAULT_MAX_NESTING_LEVEL ** 2) {
                $this->indexLines();
            }
        }

        $this->locallySkippedLineNumbers = [];
        // nested parsers inherit the total number of lines from their parent
        $isRootNode = null === $this->totalNumberOfLines;
        $this->totalNumberOfLines ??= $this->offset + $this->numberOfParsedLines;

        if (!$this->moveToNextLine()) {
            return null;
        }

        $data = [];
        $context = null;
        $allowOverwrite = false;

        while ($this->isCurrentLineEmpty()) {
            if (!$this->moveToNextLine()) {
                return null;
            }
        }

        if ($isRootNode && self::preg_match('/^(?:'.self::TAG_PATTERN.'[ \t]+)?'.self::BLOCK_SCALAR_HEADER_PATTERN.'$/', rtrim($this->currentLine)) && ($this->isNextLineIndented() || !preg_grep('/^ *+[^ #]/', \array_slice($this->lines, $this->currentLineNb + 1)))) {
            return $this->parseRootBlockScalar($flags);
        }

        // the root collection can be indented, and a collection can be more indented than the anchor on the line before it
        if (' ' === $this->currentLine[0] && (null !== $this->blockAnchor || $isRootNode && $this->startsBlockCollection(ltrim($this->currentLine, ' ')))) {
            $this->currentLineNb = -1;
            $this->currentLine = '';

            $data = $this->parseBlock($this->getRealCurrentLineNb() + 1, $this->getNextEmbedBlock(), $flags);

            while ($this->moveToNextLine()) {
                if (!$this->isCurrentLineEmpty()) {
                    throw new ParseException('Unable to parse.', $this->getRealCurrentLineNb() + 1, $this->currentLine, $this->filename);
                }
            }

            return $data;
        }

        // Resolves the tag and returns if end of the document
        if (null !== $tag = $this->getLineTag($this->currentLine, $flags, false)) {
            do {
                if (!$this->moveToNextLine()) {
                    return new TaggedValue($tag, '');
                }
            } while ($this->isCurrentLineEmpty());
        }

        do {
            if ($this->isCurrentLineEmpty() || (' ' === $this->currentLine[0] && '' === trim($this->currentLine, " \t"))) {
                continue;
            }

            // tab?
            if ("\t" === $this->currentLine[0]) {
                throw new ParseException('A YAML file cannot contain tabs as indentation.', $this->getRealCurrentLineNb() + 1, $this->currentLine, $this->filename);
            }

            Inline::initialize($flags, $this->getRealCurrentLineNb(), $this->filename);

            $isRef = $mergeNode = false;
            $nodeCount = $this->getState()->nodeCount;
            if ('-' === $this->currentLine[0] && self::preg_match('#^\-((?P<leadspaces>\s+)(?P<value>.+))?$#', rtrim($this->currentLine), $values)) {
                if ($context && 'mapping' == $context) {
                    throw new ParseException('You cannot define a sequence item when in a mapping.', $this->getRealCurrentLineNb() + 1, $this->currentLine, $this->filename);
                }
                $context = 'sequence';

                if ($hasContentOnStartMarkerLine && 0 === $this->currentLineNb) {
                    throw new ParseException('A block collection cannot start on the line of the document start marker (---).', $this->getRealCurrentLineNb() + 1, $this->currentLine, $this->filename);
                }

                if (isset($values['value']) && '!' === $values['value'][0]) {
                    $values['value'] = $this->moveAnchorBeforeTag($values['value']);
                }

                if (isset($values['value']) && '&' === $values['value'][0] && self::preg_match(self::REFERENCE_PATTERN, $values['value'], $matches)) {
                    $isRef = $matches['ref'];
                    $this->refsBeingParsed[] = $isRef;
                    $values['value'] = $matches['value'];
                }

                if (isset($values['value'][1]) && '?' === $values['value'][0] && ' ' === $values['value'][1]) {
                    throw new ParseException('Complex mappings are not supported.', $this->getRealCurrentLineNb() + 1, $this->currentLine);
                }

                // array
                if (isset($values['value']) && str_starts_with(ltrim($values['value'], ' '), '-')) {
                    // Inline first child
                    $currentLineNumber = $this->getRealCurrentLineNb();

                    $sequenceIndentation = \strlen($values['leadspaces']) + 1;
                    $sequenceYaml = substr($this->currentLine, $sequenceIndentation);
                    $embedBlock = $this->getNextEmbedBlock($sequenceIndentation, true);

                    // keep trailing empty lines, they can be part of a block scalar
                    if ($currentLineNumber !== $this->getRealCurrentLineNb()) {
                        $sequenceYaml = $this->prependLine($sequenceYaml, $embedBlock);
                    }

                    $data[] = $this->parseBlock($currentLineNumber, $sequenceYaml, $flags);
                } elseif (!isset($values['value']) || '' == trim($values['value'], ' ') || str_starts_with(ltrim($values['value'], ' '), '#')) {
                    $data[] = $this->parseBlock($this->getRealCurrentLineNb() + 1, $this->getNextEmbedBlock(null, true) ?? '', $flags);
                } elseif (null !== $subTag = $this->getLineTag(ltrim($values['value'], ' '), $flags)) {
                    $data[] = new TaggedValue(
                        $subTag,
                        $this->parseBlock($this->getRealCurrentLineNb() + 1, $this->getNextEmbedBlock(null, true), $flags)
                    );
                } elseif (self::preg_match('/^(?:'.self::TAG_PATTERN.'[ \t]+)?'.self::BLOCK_SCALAR_HEADER_PATTERN.'$/', $values['value'])) {
                    $data[] = $this->parseValue($values['value'], $flags, $context);
                } else {
                    if (
                        isset($values['leadspaces'])
                        && (
                            // a tagged quoted string that is not a mapping key can span several lines, like an untagged one
                            ('!' === $values['value'][0] && !self::preg_match('/^![^ \t]*+[ \t]++(?=["\'])(?!'.Inline::REGEX_QUOTED_STRING.' *+:(?:[ \t]|$))/', $values['value']))
                            || self::preg_match('#^(?P<key>'.Inline::REGEX_QUOTED_STRING.'|[^ \'"\{\[](?:[^ :]++| ++(?!:(?:\s|$))|:(?!\s|$))*+) *+\:(\s++(?P<value>(?:\s*+\S)++))?\s*+$#', $this->trimTag($values['value']), $matches)
                        )
                    ) {
                        $currentLineNumber = $this->getRealCurrentLineNb();

                        $block = $values['value'];
                        if ($this->isNextLineIndented() || $this->isNextLineInScalar($block)) {
                            $block = $this->prependLine($block, $this->getNextEmbedBlock($this->getCurrentLineIndentation() + \strlen($values['leadspaces']) + 1));
                        }

                        $data[] = $this->parseBlock($currentLineNumber, $block, $flags);
                    } else {
                        $data[] = $this->parseValue($values['value'], $flags, $context);
                    }
                }
                if (false !== $isRef) {
                    $this->refs[$isRef] = end($data);
                    $this->getState()->anchorNodeCounts[$isRef] = $this->getState()->nodeCount - $nodeCount;
                    array_pop($this->refsBeingParsed);
                }
            } elseif (
                self::preg_match('#^(?P<key>(?:![^\s]++\s++)?(?:'.Inline::REGEX_QUOTED_STRING.'|[^ \'"\[\{!](?:[^ :]++| ++(?!:(?:[ \t]|$))|:(?![ \t]|$))*+)|![^\s]++(?= +\:)) *+\:(( |\t)++(?P<value>.+))?$#', rtrim($this->currentLine), $values)
                && (!str_contains($values['key'], ' #') || \in_array($values['key'][0], ['"', "'"], true))
            ) {
                if ($context && 'sequence' == $context) {
                    throw new ParseException('You cannot define a mapping item when in a sequence.', $this->getRealCurrentLineNb() + 1, $this->currentLine, $this->filename);
                }
                $context = 'mapping';

                if ($hasContentOnStartMarkerLine && 0 === $this->currentLineNb) {
                    throw new ParseException('A block collection cannot start on the line of the document start marker (---).', $this->getRealCurrentLineNb() + 1, $this->currentLine, $this->filename);
                }

                if (isset($values['value'][0]) && '!' === $values['value'][0]) {
                    $values['value'] = $this->moveAnchorBeforeTag($values['value']);
                }

                try {
                    $key = str_starts_with($values['key'], '*') ? $this->parseValue($values['key'], $flags, $context) : Inline::parseScalar($values['key'], Inline::PARSE_DATETIME_AS_STRING & $flags);
                } catch (ParseException $e) {
                    $e->setParsedLine($this->getRealCurrentLineNb() + 1);
                    $e->setSnippet($this->currentLine);

                    throw $e;
                }

                if (!\is_string($key) && !\is_int($key)) {
                    throw new ParseException((is_numeric($key) ? 'Numeric' : 'Non-string').' keys are not supported. Quote your evaluable mapping keys instead.', $this->getRealCurrentLineNb() + 1, $this->currentLine);
                }

                if (Yaml::PARSE_OBJECT_FOR_MAP & $flags && \is_string($key) && str_starts_with($key, "\0")) {
                    throw new ParseException('Mapping keys starting with a NUL byte are not supported with the "Yaml::PARSE_OBJECT_FOR_MAP" flag.', $this->getRealCurrentLineNb() + 1, $this->currentLine, $this->filename);
                }

                // Convert float keys to strings, to avoid being converted to integers by PHP
                if (\is_float($key)) {
                    $key = (string) $key;
                }

                // Only a plain (unquoted) "<<" key is a merge key
                $isMergeKey = '<<' === rtrim($values['key']);

                if ($isMergeKey && (!isset($values['value']) || '&' !== $values['value'][0] || !self::preg_match('#^&(?P<ref>[^ ]+)#', $values['value'], $refMatches))) {
                    $mergeNode = true;
                    $allowOverwrite = true;
                    if (isset($values['value'][0]) && '*' === $values['value'][0]) {
                        $refName = substr(rtrim($values['value']), 1);

                        // remove comments
                        if (self::preg_match('/(?<![ \t])[ \t]++#/', $refName, $match, \PREG_OFFSET_CAPTURE)) {
                            $refName = substr($refName, 0, $match[0][1]);
                        }

                        if (!\array_key_exists($refName, $this->refs)) {
                            if (false !== $pos = array_search($refName, $this->refsBeingParsed, true)) {
                                throw new ParseException(\sprintf('Circular reference [%s] detected for reference "%s".', implode(', ', array_merge(\array_slice($this->refsBeingParsed, $pos), [$refName])), $refName), $this->getRealCurrentLineNb() + 1, $this->currentLine, $this->filename);
                            }

                            throw new ParseException(\sprintf('Reference "%s" does not exist.', $refName), $this->getRealCurrentLineNb() + 1, $this->currentLine, $this->filename);
                        }

                        $refValue = $this->refs[$refName];

                        $this->getState()->countAlias($refName, $refValue, $this->getRealCurrentLineNb() + 1, $this->currentLine, $this->filename);

                        if (Yaml::PARSE_OBJECT_FOR_MAP & $flags && $refValue instanceof \stdClass) {
                            $refValue = (array) $refValue;
                        }

                        if (!\is_array($refValue)) {
                            throw new ParseException('YAML merge keys used with a scalar value instead of an array.', $this->getRealCurrentLineNb() + 1, $this->currentLine, $this->filename);
                        }

                        $data += $refValue; // array union
                    } else {
                        $currentLineNumber = $this->getRealCurrentLineNb();

                        if (isset($values['value']) && '' !== $values['value']) {
                            $value = $values['value'];
                        } else {
                            $value = $this->getNextEmbedBlock();
                        }

                        // a flow collection can span several lines
                        if (isset($values['value'][0]) && ('{' === $value[0] || '[' === $value[0])) {
                            $parsed = $this->parseValue($value, $flags, $context);
                        } else {
                            $parsed = $this->parseBlock($currentLineNumber + 1, $value, $flags);
                        }

                        if (\is_array($value)) {
                            $block = $value;
                            $value = fn () => $this->getBlockText($block);
                        }

                        if (Yaml::PARSE_OBJECT_FOR_MAP & $flags && $parsed instanceof \stdClass) {
                            $parsed = (array) $parsed;
                        }

                        if (!\is_array($parsed)) {
                            throw new ParseException('YAML merge keys used with a scalar value instead of an array.', $this->getRealCurrentLineNb() + 1, $this->currentLine, $this->filename);
                        }

                        if (self::preg_match('/^(?:[ \t]*+(?:&[^ \t\n]++(?<!:)[ \t]*+)?+(?:#.*+)?\n)*+[ \t]*+(?:(?:&[^ \t\n]++(?<!:)[ \t]++)?+\[|-(?:\s|$))/', $value instanceof \Closure ? $this->getBlockText($block, true) : $value)) {
                            // If the value associated with the merge key is a sequence, then this sequence is expected to contain mapping nodes
                            // and each of these nodes is merged in turn according to its order in the sequence. Keys in mapping nodes earlier
                            // in the sequence override keys specified in later mapping nodes.
                            foreach ($parsed as $parsedItem) {
                                if (Yaml::PARSE_OBJECT_FOR_MAP & $flags && $parsedItem instanceof \stdClass) {
                                    $parsedItem = (array) $parsedItem;
                                }

                                if (!\is_array($parsedItem)) {
                                    throw new ParseException('Merge items must be arrays.', $this->getRealCurrentLineNb() + 1, \is_scalar($parsedItem) ? $parsedItem : null, $this->filename);
                                }

                                $data += $parsedItem; // array union
                            }
                        } else {
                            // If the value associated with the key is a single mapping node, each of its key/value pairs is inserted into the
                            // current mapping, unless the key already exists in it.
                            $data += $parsed; // array union
                        }
                    }
                } elseif (!$isMergeKey && isset($values['value']) && '&' === $values['value'][0] && self::preg_match(self::REFERENCE_PATTERN, $values['value'], $matches)) {
                    $isRef = $matches['ref'];
                    $this->refsBeingParsed[] = $isRef;
                    $values['value'] = $matches['value'];
                }

                $subTag = null;
                if ($mergeNode) {
                    // Merge keys
                } elseif (!isset($values['value']) || '' === $values['value'] || str_starts_with($values['value'], '#') || (null !== $subTag = $this->getLineTag($values['value'], $flags)) || $isMergeKey) {
                    // hash
                    // if next line is less indented or equal, then it means that the current value is null
                    if (!$this->isNextLineIndented() && !$this->isNextLineUnIndentedCollection()) {
                        // Spec: Keys MUST be unique; first one wins.
                        // But overwriting is allowed when a merge node is used in current block.
                        if ($allowOverwrite || !isset($data[$key])) {
                            if (!$allowOverwrite && \array_key_exists($key, $data)) {
                                throw new ParseException(\sprintf('Duplicate key "%s" detected.', $key), $this->getRealCurrentLineNb() + 1, $this->currentLine);
                            }

                            if (null !== $subTag) {
                                $data[$key] = new TaggedValue($subTag, '');
                            } else {
                                $data[$key] = null;
                            }
                        } else {
                            throw new ParseException(\sprintf('Duplicate key "%s" detected.', $key), $this->getRealCurrentLineNb() + 1, $this->currentLine);
                        }
                    } else {
                        // remember the parsed line number here in case we need it to provide some contexts in error messages below
                        $realCurrentLineNbKey = $this->getRealCurrentLineNb();
                        $value = $this->parseBlock($this->getRealCurrentLineNb() + 1, $this->getNextEmbedBlock(), $flags);
                        if ($isMergeKey) {
                            $this->refs[$refMatches['ref']] = $value;
                            $this->getState()->anchorNodeCounts[$refMatches['ref']] = $this->getState()->nodeCount - $nodeCount;

                            if (Yaml::PARSE_OBJECT_FOR_MAP & $flags && $value instanceof \stdClass) {
                                $value = (array) $value;
                            }

                            if (!\is_array($value)) {
                                throw new ParseException('YAML merge keys used with a scalar value instead of an array.', $realCurrentLineNbKey + 1, $this->currentLine, $this->filename);
                            }

                            $data += $value;
                        } elseif ($allowOverwrite || !isset($data[$key])) {
                            if (!$allowOverwrite && \array_key_exists($key, $data)) {
                                throw new ParseException(\sprintf('Duplicate key "%s" detected.', $key), $this->getRealCurrentLineNb() + 1, $this->currentLine);
                            }

                            // Spec: Keys MUST be unique; first one wins.
                            // But overwriting is allowed when a merge node is used in current block.
                            if (null !== $subTag) {
                                $data[$key] = new TaggedValue($subTag, $value);
                            } else {
                                $data[$key] = $value;
                            }
                        } else {
                            throw new ParseException(\sprintf('Duplicate key "%s" detected.', $key), $realCurrentLineNbKey + 1, $this->currentLine);
                        }
                    }
                } else {
                    $value = $this->parseValue(rtrim($values['value']), $flags, $context);
                    // Spec: Keys MUST be unique; first one wins.
                    // But overwriting is allowed when a merge node is used in current block.
                    if ($allowOverwrite || !isset($data[$key])) {
                        if (!$allowOverwrite && \array_key_exists($key, $data)) {
                            throw new ParseException(\sprintf('Duplicate key "%s" detected.', $key), $this->getRealCurrentLineNb() + 1, $this->currentLine);
                        }

                        $data[$key] = $value;
                    } else {
                        throw new ParseException(\sprintf('Duplicate key "%s" detected.', $key), $this->getRealCurrentLineNb() + 1, $this->currentLine);
                    }
                }
                if (false !== $isRef) {
                    $this->refs[$isRef] = $data[$key];
                    $this->getState()->anchorNodeCounts[$isRef] = $this->getState()->nodeCount - $nodeCount;
                    array_pop($this->refsBeingParsed);
                }
            } elseif ('"' === $this->currentLine[0] || "'" === $this->currentLine[0]) {
                if (null !== $context) {
                    throw new ParseException('Unable to parse.', $this->getRealCurrentLineNb() + 1, $this->currentLine, $this->filename);
                }

                try {
                    $cursor = 0;
                    $value = Inline::parse($this->lexInlineQuotedString($cursor), $flags, $this->refs, $this->state);

                    do {
                        if ('' !== preg_replace('/\s*(#.*)?$/A', '', $rest = substr($this->currentLine, $cursor))) {
                            throw new ParseException(\sprintf('Unexpected characters near "%s".', $rest));
                        }

                        $cursor = 0;
                    } while ($this->moveToNextLine());

                    return null !== $tag ? new TaggedValue($tag, $value) : $value;
                } catch (ParseException $e) {
                    $e->setParsedLine($this->getRealCurrentLineNb() + 1);
                    $e->setSnippet($this->currentLine);

                    throw $e;
                }
            } elseif ('{' === $this->currentLine[0]) {
                if (null !== $context) {
                    throw new ParseException('Unable to parse.', $this->getRealCurrentLineNb() + 1, $this->currentLine, $this->filename);
                }

                try {
                    $parsedMapping = Inline::parse($this->lexInlineMapping(), $flags, $this->refs, $this->state);

                    while ($this->moveToNextLine()) {
                        if (!$this->isCurrentLineEmpty()) {
                            throw new ParseException('Unable to parse.', $this->getRealCurrentLineNb() + 1, $this->currentLine, $this->filename);
                        }
                    }

                    return null !== $tag ? new TaggedValue($tag, $parsedMapping) : $parsedMapping;
                } catch (ParseException $e) {
                    $e->setParsedLine($this->getRealCurrentLineNb() + 1);
                    $e->setSnippet($this->currentLine);

                    throw $e;
                }
            } elseif ('[' === $this->currentLine[0]) {
                if (null !== $context) {
                    throw new ParseException('Unable to parse.', $this->getRealCurrentLineNb() + 1, $this->currentLine, $this->filename);
                }

                try {
                    $parsedSequence = Inline::parse($this->lexInlineSequence(), $flags, $this->refs, $this->state);

                    while ($this->moveToNextLine()) {
                        if (!$this->isCurrentLineEmpty()) {
                            throw new ParseException('Unable to parse.', $this->getRealCurrentLineNb() + 1, $this->currentLine, $this->filename);
                        }
                    }

                    return null !== $tag ? new TaggedValue($tag, $parsedSequence) : $parsedSequence;
                } catch (ParseException $e) {
                    $e->setParsedLine($this->getRealCurrentLineNb() + 1);
                    $e->setSnippet($this->currentLine);

                    throw $e;
                }
            } else {
                if (isset($this->currentLine[1]) && '?' === $this->currentLine[0] && ' ' === $this->currentLine[1]) {
                    throw new ParseException('Complex mappings are not supported.', $this->getRealCurrentLineNb() + 1, $this->currentLine);
                }

                if ($value instanceof \Closure) {
                    $value = $value();
                }

                // 1-liner optionally followed by newline(s)
                if (\is_string($value) && $this->getLine(0) === trim($value)) {
                    try {
                        $value = Inline::parse($this->getLine(0), $flags, $this->refs, $this->state);
                    } catch (ParseException $e) {
                        $e->setParsedLine($this->getRealCurrentLineNb() + 1);
                        $e->setSnippet($this->currentLine);

                        throw $e;
                    }

                    return $value;
                }

                // try to parse the value as a multi-line string as a last resort
                if (0 === $this->currentLineNb) {
                    $previousLineWasNewline = false;
                    $previousLineWasTerminatedWithBackslash = false;
                    $value = '';

                    foreach ($this->getLines() as $line) {
                        $trimmedLine = trim($line);
                        if ('#' === ($trimmedLine[0] ?? '')) {
                            continue;
                        }
                        // at offset 0, an indented line can continue the string, but neither start it nor be a mapping key
                        if (0 === $this->offset && isset($line[0]) && ' ' === $line[0] && ('' === $value || str_ends_with($trimmedLine, ':'))) {
                            throw new ParseException('Unable to parse.', $this->getRealCurrentLineNb() + 1, $this->currentLine, $this->filename);
                        }

                        if ($this->containsMappingIndicator($line)) {
                            throw new ParseException('Mapping values are not allowed in multi-line blocks.', $this->getRealCurrentLineNb() + 1, $this->currentLine, $this->filename);
                        }

                        if ('' === $trimmedLine) {
                            $value .= "\n";
                        } elseif (!$previousLineWasNewline && !$previousLineWasTerminatedWithBackslash) {
                            $value .= ' ';
                        }

                        if ('' !== $trimmedLine && str_ends_with($line, '\\')) {
                            $value .= ltrim(substr($line, 0, -1));
                        } elseif ('' !== $trimmedLine) {
                            $value .= $trimmedLine;
                        }

                        if ('' === $trimmedLine) {
                            $previousLineWasNewline = true;
                            $previousLineWasTerminatedWithBackslash = false;
                        } elseif (str_ends_with($line, '\\')) {
                            $previousLineWasNewline = false;
                            $previousLineWasTerminatedWithBackslash = true;
                        } else {
                            $previousLineWasNewline = false;
                            $previousLineWasTerminatedWithBackslash = false;
                        }
                    }

                    try {
                        return Inline::parse(trim($value), $flags, $this->refs, $this->state);
                    } catch (ParseException) {
                        // fall-through to the ParseException thrown below
                    }
                }

                throw new ParseException('Unable to parse.', $this->getRealCurrentLineNb() + 1, $this->currentLine, $this->filename);
            }
        } while ($this->moveToNextLine());

        $this->getState()->nodeCount += \count($data);

        if (null !== $tag) {
            $data = new TaggedValue($tag, $data);
        }

        if (Yaml::PARSE_OBJECT_FOR_MAP & $flags && 'mapping' === $context && !\is_object($data)) {
            $object = new \stdClass();

            foreach ($data as $key => $value) {
                $object->$key = $value;
            }

            $data = $object;
        }

        return $data ?: null;
    }

    private function parseBlock(int $offset, string|array $yaml, int $flags): mixed
    {
        $skippedLineNumbers = $this->skippedLineNumbers;

        foreach ($this->locallySkippedLineNumbers as $lineNumber) {
            if ($lineNumber < $offset) {
                continue;
            }

            $skippedLineNumbers[] = $lineNumber;
        }

        $parser = new self();
        $parser->offset = $offset;
        $parser->totalNumberOfLines = $this->totalNumberOfLines;
        $parser->skippedLineNumbers = $skippedLineNumbers;
        $parser->refs = &$this->refs;
        $parser->refsBeingParsed = $this->refsBeingParsed;
        $parser->state = $this->state;

        if (\is_array($yaml)) {
            $parser->lines = $this->lines;
            $parser->nextLineNumbers = $this->nextLineNumbers;
        }

        $this->getState()->enterNestingLevel($offset + 1, $this->currentLine, $this->filename);

        $nodeCount = $this->getState()->nodeCount;

        try {
            $data = $parser->doParse($yaml, $flags);
        } finally {
            $this->getState()->leaveNestingLevel();
        }

        if (null !== $parser->blockAnchor) {
            $this->refs[$parser->blockAnchor] = $data;
            $this->getState()->anchorNodeCounts[$parser->blockAnchor] = $this->getState()->nodeCount - $nodeCount;
        }

        return $data;
    }

    /**
     * Returns the current line number (takes the offset into account).
     *
     * @internal
     */
    public function getRealCurrentLineNb(): int
    {
        $realCurrentLineNumber = $this->currentLineNb + $this->offset;

        foreach ($this->skippedLineNumbers as $skippedLineNumber) {
            if ($skippedLineNumber > $realCurrentLineNumber) {
                break;
            }

            ++$realCurrentLineNumber;
        }

        return $realCurrentLineNumber;
    }

    private function getCurrentLineIndentation(): int
    {
        return strspn($this->currentLine, ' ');
    }

    /**
     * Returns the next embed block of YAML.
     *
     * A long block, or a block that contains many empty or comment lines, is
     * returned as an array that describes the lines to read in place.
     *
     * @param int|null $indentation The indent level at which the block is to be read, or null for default
     * @param bool     $inSequence  True if the enclosing data structure is a sequence
     *
     * @throws ParseException When indentation problem are detected
     */
    private function getNextEmbedBlock(?int $indentation = null, bool $inSequence = false): string|array
    {
        $oldLineIndentation = $this->getCurrentLineIndentation();

        if (!$this->moveToNextLine()) {
            return '';
        }

        $nextContentLine = null;

        if (null === $indentation) {
            // empty and comment-like lines do not influence the indentation depth
            if (!$this->isCurrentLineEmpty()) {
                $newIndent = $this->getCurrentLineIndentation();
                $nextContentLine = substr($this->currentLine, $newIndent);
            } elseif (null !== $newIndent = $this->getNextContentLineIndentation($nextContentLine)) {
                $nextContentLine = substr($nextContentLine, $newIndent);
            }

            if (0 === $newIndent && !self::isUnIndentedCollectionItem($nextContentLine)) {
                while ($this->isCurrentLineEmpty()) {
                    $this->moveToNextLine();
                }

                throw new ParseException('Indentation problem.', $this->getRealCurrentLineNb() + 1, $this->currentLine, $this->filename);
            }
        } else {
            $newIndent = $indentation;
        }

        $data = [];

        if ($this->getCurrentLineIndentation() >= $newIndent) {
            $data[] = substr($this->currentLine, $newIndent ?? 0);
        } elseif ($this->isCurrentLineComment()) {
            $data[] = ltrim($this->currentLine, ' ');
        } elseif ($this->isCurrentLineEmpty()) {
            $data[] = $this->currentLine;
        } else {
            $this->moveToPreviousLine();

            return '';
        }

        $nextContentLine ??= $data[0];

        if ($inSequence && $oldLineIndentation === $newIndent && isset($nextContentLine[0]) && '-' === $nextContentLine[0]) {
            // the previous line contained a dash but no item content, this line is a sequence item with the same indentation
            // and therefore no nested list or mapping
            $this->moveToPreviousLine();

            return '';
        }

        $isItUnindentedCollection = $this->isStringUnIndentedCollectionItem();
        $isItComment = $this->isCurrentLineEmpty();
        $firstLineNumber = $this->currentLineNb;
        $inPlace = false;

        // the lines are read directly instead of through moveToNextLine() and the isCurrentLine*() helpers
        // because this loop runs for every line of every nested block
        $lastLineNb = $this->numberOfParsedLines - 1;

        while ($this->currentLineNb < $lastLineNb) {
            $line = null === $this->linesIndentations ? $this->lines[++$this->currentLineNb] : $this->getLine(++$this->currentLineNb);
            $indent = strspn($line, ' ');
            $firstChar = $line[$indent] ?? '';

            if ($isItComment && !$isItUnindentedCollection) {
                $isItUnindentedCollection = self::isUnIndentedCollectionItem($line);
                $isItComment = '' === $firstChar || '#' === $firstChar;
            }

            if (null !== $this->nextLineNumbers) {
                $lineNumber = $this->nextLineNumbers[$this->linesOffset + $this->currentLineNb];

                // when the block starts with comments, skip only them, so that the next line is checked above
                if (!$isItComment) {
                    $lineNumber = $this->nextLineNumbers[$lineNumber];
                }

                if (self::MAX_COPIED_EMPTY_LINES < ($lineNumber = min($lineNumber - $this->linesOffset, $this->numberOfParsedLines)) - $this->currentLineNb) {
                    // skip a long run of empty and comment lines, the block will be read in place instead of copying them
                    $inPlace = true;
                    $this->currentLineNb = $lineNumber - 1;

                    continue;
                }
            }

            if ($isItUnindentedCollection && '' !== $firstChar && '#' !== $firstChar && $newIndent === $indent && !self::isUnIndentedCollectionItem($line)) {
                --$this->currentLineNb;
                break;
            }

            if ('' === $firstChar || $indent >= $newIndent) {
                $data[] = substr($line, $newIndent ?? 0);
            } elseif ('#' === $firstChar) {
                $data[] = substr($line, $indent);
            } elseif (0 === $indent) {
                --$this->currentLineNb;

                break;
            } else {
                throw new ParseException('Indentation problem.', $this->getRealCurrentLineNb() + 1, $line, $this->filename);
            }
        }

        $this->currentLine = $this->getLine($this->currentLineNb);

        $block = implode("\n", $data);

        if ($inPlace || self::MAX_COPIED_BYTES < \strlen($block)) {
            return $this->createBlock($firstLineNumber, $this->currentLineNb, $newIndent ?? 0, $data[0]);
        }

        return $block;
    }

    /**
     * Returns a line of a nested block as getNextEmbedBlock() reads it.
     */
    private function getBlockLine(string $line, ?int $indentation): string
    {
        if ('' === trim($line, ' ') || \strlen($line) - \strlen(ltrim($line, ' ')) >= $indentation) {
            return (string) substr($line, $indentation ?? 0);
        }

        // a comment line that is less indented than the block cannot be part of a block scalar
        return ltrim($line, ' ');
    }

    /**
     * Describes the lines of a nested block, so that they are read in place.
     */
    private function createBlock(int $firstLineNumber, int $lastLineNumber, int $indentation, string $firstLine): array
    {
        $lines = [$firstLine];

        if ($firstLineNumber < $lastLineNumber && isset($this->replacedLines[$lastLineNumber])) {
            $lines[$lastLineNumber - $firstLineNumber] = $this->getBlockLine($this->replacedLines[$lastLineNumber], $indentation);
        }

        return [
            'offset' => $this->linesOffset + $firstLineNumber,
            'count' => $lastLineNumber - $firstLineNumber + 1,
            'indentation' => $this->linesIndentation + $indentation,
            'indentations' => array_merge($this->linesIndentations ?? [], [$indentation]),
            'lines' => $lines,
        ];
    }

    private function prependLine(string $line, string|array $block): string|array
    {
        if (\is_string($block)) {
            return $line."\n".$block;
        }

        $lines = [$line];

        foreach ($block['lines'] as $lineNumber => $replacedLine) {
            $lines[$lineNumber + 1] = $replacedLine;
        }

        --$block['offset'];
        ++$block['count'];
        $block['lines'] = $lines;

        return $block;
    }

    private function useBlock(array $block): void
    {
        $this->linesOffset = $block['offset'];
        $this->numberOfParsedLines = $block['count'];
        $this->linesIndentation = $block['indentation'];
        $this->linesIndentations = $block['indentations'];
        $this->replacedLines = $block['lines'];
    }

    /**
     * Reads a nested block in place, as cleanup() would have left it.
     */
    private function readBlock(array $block): void
    {
        $this->useBlock($block);

        // remove the YAML header, and the comments and empty lines before the content
        $hasYamlHeader = false;

        for ($lineNumber = 0; $lineNumber < $this->numberOfParsedLines - 1; ++$lineNumber) {
            if ($lineNumber < $nextLineNumber = min($this->getNextContentLineNumber($lineNumber), $this->numberOfParsedLines - 1)) {
                $lineNumber = $nextLineNumber - 1;

                continue;
            }

            $line = $this->getLine($lineNumber);

            if (!self::preg_match('/^[ \t]*+(?:#.*+)?+$/', $line) && ($hasYamlHeader || !$hasYamlHeader = (bool) self::preg_match('#^%YAML[: ][\d.]++#', $line))) {
                break;
            }
        }

        $this->skipLines($lineNumber);

        if ($this->getLine(0) === $line = $this->extractBlockAnchor($this->getLine(0))) {
            return;
        }

        $this->replacedLines[0] = $line;

        $lineNumber = 0;

        // remove the lines left without content
        while ($lineNumber < $this->numberOfParsedLines - 1 && self::preg_match('/^[ \t]*+(?:#.*+)?+$/', $this->getLine($lineNumber))) {
            $lineNumber = max($lineNumber + 1, min($this->getNextContentLineNumber($lineNumber), $this->numberOfParsedLines - 1));
        }

        $this->skipLines($lineNumber);
        $this->replacedLines[0] = $this->unindentScalar($this->getLine(0));
    }

    private function skipLines(int $count): void
    {
        if (0 === $count) {
            return;
        }

        $this->offset += $count;
        $this->linesOffset += $count;
        $this->numberOfParsedLines -= $count;
        $replacedLines = [];

        foreach ($this->replacedLines as $lineNumber => $line) {
            if ($lineNumber >= $count) {
                $replacedLines[$lineNumber - $count] = $line;
            }
        }

        $this->replacedLines = $replacedLines;
    }

    /**
     * Returns the text of a nested block, or only its first line that is neither empty, nor a comment, nor an anchor.
     */
    private function getBlockText(array $block, bool $firstContentLineOnly = false): string
    {
        $parser = new self();
        $parser->lines = $this->lines;
        $parser->nextLineNumbers = $this->nextLineNumbers;
        $parser->useBlock($block);

        if (!$firstContentLineOnly) {
            return implode("\n", $parser->getLines());
        }

        $lineNumber = 0;

        while ($lineNumber < $parser->numberOfParsedLines - 1) {
            $lineNumber = min($parser->getNextContentLineNumber($lineNumber), $parser->numberOfParsedLines - 1);

            if ($lineNumber === $parser->numberOfParsedLines - 1 || !self::preg_match('/^[ \t]*+(?:&[^ \t]++(?<!:)[ \t]*+)?+(?:#.*+)?$/', $parser->getLine($lineNumber))) {
                break;
            }

            ++$lineNumber;
        }

        return $parser->getLine($lineNumber);
    }

    /**
     * Indexes the blank and comment lines, so that nested blocks can skip them.
     *
     * A comment line points to the next line that is not a comment, any other line to the next content line.
     */
    private function indexLines(): void
    {
        $this->nextLineNumbers = array_fill(0, $this->numberOfParsedLines + 1, $this->numberOfParsedLines);
        $nextContentLineNumber = $nextNonCommentLineNumber = $this->numberOfParsedLines;

        for ($lineNumber = $this->numberOfParsedLines - 1; 0 <= $lineNumber; --$lineNumber) {
            $line = ltrim($this->lines[$lineNumber], ' ');

            if ('' === $line) {
                $this->nextLineNumbers[$lineNumber] = $nextContentLineNumber;
                $nextNonCommentLineNumber = $lineNumber;
            } elseif ('#' === $line[0]) {
                $this->nextLineNumbers[$lineNumber] = $nextNonCommentLineNumber;
            } else {
                $this->nextLineNumbers[$lineNumber] = $nextContentLineNumber = $nextNonCommentLineNumber = $lineNumber;
            }
        }
    }

    /**
     * Returns the number of the first line from the given one that is neither empty nor a comment.
     */
    private function getNextContentLineNumber(int $lineNumber): int
    {
        while ($lineNumber < $this->numberOfParsedLines) {
            if (null !== $this->nextLineNumbers && !isset($this->replacedLines[$lineNumber])) {
                $lineNumber = $this->nextLineNumbers[$this->nextLineNumbers[$this->linesOffset + $lineNumber]] - $this->linesOffset;

                if ($lineNumber >= $this->numberOfParsedLines) {
                    break;
                }
            }

            $line = ltrim($this->getLine($lineNumber), ' ');

            if ('' !== $line && '#' !== $line[0]) {
                return $lineNumber;
            }

            ++$lineNumber;
        }

        return $this->numberOfParsedLines;
    }

    private function getLine(int $lineNumber): string
    {
        if (null === $this->linesIndentations) {
            return $this->lines[$lineNumber];
        }

        if (isset($this->replacedLines[$lineNumber])) {
            return $this->replacedLines[$lineNumber];
        }

        $line = $this->lines[$this->linesOffset + $lineNumber];
        $indentation = strspn($line, ' ');

        if ($indentation >= $this->linesIndentation) {
            return substr($line, $this->linesIndentation);
        }

        if (!isset($line[$indentation])) {
            return '';
        }

        // a comment line that is less indented than the block cannot be part of a block scalar
        return substr($line, $indentation);
    }

    private function getLines(): array
    {
        if (null === $this->linesIndentations) {
            return $this->lines;
        }

        $lines = [];

        for ($lineNumber = 0; $lineNumber < $this->numberOfParsedLines; ++$lineNumber) {
            $lines[] = $this->getLine($lineNumber);
        }

        return $lines;
    }

    private function hasMoreLines(): bool
    {
        return $this->numberOfParsedLines - 1 > $this->currentLineNb;
    }

    /**
     * Moves the parser to the next line.
     */
    private function moveToNextLine(): bool
    {
        if ($this->currentLineNb >= $this->numberOfParsedLines - 1) {
            return false;
        }

        $this->currentLine = null === $this->linesIndentations ? $this->lines[++$this->currentLineNb] : $this->getLine(++$this->currentLineNb);

        return true;
    }

    /**
     * Moves the parser to the previous line.
     */
    private function moveToPreviousLine(): bool
    {
        if ($this->currentLineNb < 1) {
            return false;
        }

        $this->currentLine = null === $this->linesIndentations ? $this->lines[--$this->currentLineNb] : $this->getLine(--$this->currentLineNb);

        return true;
    }

    /**
     * Parses a YAML value.
     *
     * @param string $value   A YAML value
     * @param int    $flags   A bit field of Yaml::PARSE_* constants to customize the YAML parser behavior
     * @param string $context The parser context (either sequence or mapping)
     *
     * @throws ParseException When reference does not exist
     */
    private function parseValue(string $value, int $flags, string $context): mixed
    {
        if (str_starts_with($value, '*')) {
            $value = substr($value, 1);

            // remove comments
            if (self::preg_match('/(?<![ \t])[ \t]++#/', $value, $match, \PREG_OFFSET_CAPTURE)) {
                $value = substr($value, 0, $match[0][1]);
            }

            if (!\array_key_exists($value, $this->refs)) {
                if (false !== $pos = array_search($value, $this->refsBeingParsed, true)) {
                    throw new ParseException(\sprintf('Circular reference [%s] detected for reference "%s".', implode(', ', array_merge(\array_slice($this->refsBeingParsed, $pos), [$value])), $value), $this->getRealCurrentLineNb() + 1, $this->currentLine, $this->filename);
                }

                throw new ParseException(\sprintf('Reference "%s" does not exist.', $value), $this->getRealCurrentLineNb() + 1, $this->currentLine, $this->filename);
            }

            $this->getState()->countAlias($value, $this->refs[$value], $this->getRealCurrentLineNb() + 1, $this->currentLine, $this->filename);

            return $this->refs[$value];
        }

        if (\in_array($value[0], ['!', '|', '>'], true) && self::preg_match('/^(?:'.self::TAG_PATTERN.'[ \t]+)?'.self::BLOCK_SCALAR_HEADER_PATTERN.'$/', $value, $matches)) {
            $this->checkBlockScalarTag($matches['tag'], $flags);
            $modifiers = $matches['modifiers'] ?? '';

            return $this->resolveBlockScalarTag($matches['tag'], $this->parseBlockScalar($matches['separator'], preg_replace('#\d+#', '', $modifiers), abs((int) $modifiers)));
        }

        try {
            if ('' !== $value && '{' === $value[0]) {
                $cursor = \strlen(rtrim($this->currentLine)) - \strlen(rtrim($value));

                return Inline::parse($this->lexInlineMapping($cursor), $flags, $this->refs, $this->state);
            } elseif ('' !== $value && '[' === $value[0]) {
                $cursor = \strlen(rtrim($this->currentLine)) - \strlen(rtrim($value));

                return Inline::parse($this->lexInlineSequence($cursor), $flags, $this->refs, $this->state);
            }

            // a tagged quoted string can span several lines, like an untagged one
            $tag = '';
            if ('!' === ($value[0] ?? '')) {
                $tagLength = strcspn($value, " \t");
                $tagLength += strspn($value, " \t", $tagLength);

                if (\in_array($value[$tagLength] ?? '', ['"', "'"], true)) {
                    $tag = substr($value, 0, $tagLength);
                }
            }

            switch ($value[\strlen($tag)] ?? '') {
                case '"':
                case "'":
                    $cursor = \strlen(rtrim($this->currentLine)) - \strlen(rtrim($value)) + \strlen($tag);
                    $parsedValue = Inline::parse($tag.$this->lexInlineQuotedString($cursor), $flags, $this->refs, $this->state);

                    if (isset($this->currentLine[$cursor]) && '' !== preg_replace('/\s*(#.*)?$/A', '', substr($this->currentLine, $cursor))) {
                        throw new ParseException(\sprintf('Unexpected characters near "%s".', substr($this->currentLine, $cursor)));
                    }

                    return $parsedValue;
                default:
                    $lines = [];
                    $emptyLines = 0;

                    while ($this->moveToNextLine()) {
                        // empty lines only belong to the string when it continues on a following indented line
                        if ('' === $this->currentLine) {
                            ++$emptyLines;

                            continue;
                        }

                        // unquoted strings end before the first unindented line
                        if (0 === $this->getCurrentLineIndentation()) {
                            $this->moveToPreviousLine();

                            break;
                        }

                        if ($this->isCurrentLineComment()) {
                            if ($emptyLines > 0) {
                                $this->moveToPreviousLine();
                            }

                            break;
                        }

                        if ('mapping' === $context && $this->containsMappingIndicator($this->currentLine)) {
                            throw new ParseException('A colon cannot be used in an unquoted mapping value.', $this->getRealCurrentLineNb() + 1, $this->currentLine, $this->filename);
                        }

                        for (; $emptyLines > 0; --$emptyLines) {
                            $lines[] = '';
                        }

                        $lines[] = trim($this->currentLine);
                    }

                    // trailing empty lines are not part of the string
                    for (; $emptyLines > 0; --$emptyLines) {
                        $this->moveToPreviousLine();
                    }

                    for ($i = 0, $linesCount = \count($lines), $previousLineBlank = false; $i < $linesCount; ++$i) {
                        if ('' === $lines[$i]) {
                            $value .= "\n";
                            $previousLineBlank = true;
                        } elseif ($previousLineBlank) {
                            $value .= $lines[$i];
                            $previousLineBlank = false;
                        } else {
                            $value .= ' '.$lines[$i];
                            $previousLineBlank = false;
                        }
                    }

                    Inline::$parsedLineNumber = $this->getRealCurrentLineNb();

                    $parsedValue = Inline::parse($value, $flags, $this->refs, $this->state);

                    if ('mapping' === $context && \is_string($parsedValue) && '"' !== $value[0] && "'" !== $value[0] && '[' !== $value[0] && '{' !== $value[0] && '!' !== $value[0] && str_contains($parsedValue, ': ')) {
                        throw new ParseException('A colon cannot be used in an unquoted mapping value.', $this->getRealCurrentLineNb() + 1, $value, $this->filename);
                    }

                    return $parsedValue;
            }
        } catch (ParseException $e) {
            $e->setParsedLine($this->getRealCurrentLineNb() + 1);
            $e->setSnippet($this->currentLine);

            throw $e;
        }
    }

    /**
     * Returns whether a line of a multi-line unquoted scalar contains a colon followed by a space, outside of its comment.
     */
    private function containsMappingIndicator(string $line): bool
    {
        return false !== ($colon = strpos($line, ': ')) && !self::preg_match('/[ \t]#/', substr($line, 0, $colon));
    }

    /**
     * Parses a block scalar.
     *
     * @param string $style       The style indicator that was used to begin this block scalar (| or >)
     * @param string $chomping    The chomping indicator that was used to begin this block scalar (+ or -)
     * @param int    $indentation The indentation indicator that was used to begin this block scalar
     */
    private function parseBlockScalar(string $style, string $chomping = '', int $indentation = 0): string
    {
        $notEOF = $this->moveToNextLine();
        if (!$notEOF) {
            return '';
        }

        $isCurrentLineBlank = $this->isCurrentLineBlank();
        $blockLines = [];

        // leading blank lines are consumed before determining indentation
        while ($notEOF && $isCurrentLineBlank && (!$indentation || \strlen($this->currentLine) <= $indentation)) {
            // newline only if not EOF
            if ($notEOF = $this->moveToNextLine()) {
                $blockLines[] = '';
                $isCurrentLineBlank = $this->isCurrentLineBlank();
            }
        }

        // determine indentation if not specified
        if (0 === $indentation) {
            $currentLineLength = \strlen($this->currentLine);

            for ($i = 0; $i < $currentLineLength && ' ' === $this->currentLine[$i]; ++$i) {
                ++$indentation;
            }
        }

        if (!$notEOF || !$indentation || strspn($this->currentLine, ' ') < $indentation) {
            if ($notEOF) {
                $this->moveToPreviousLine();
            } elseif (!$this->isCurrentLineLastLineInDocument()) {
                $blockLines[] = '';
            }

            // without content, the line breaks of the empty lines are only kept with the "+" chomping indicator
            return '+' === $chomping ? str_repeat("\n", \count($blockLines)) : '';
        }

        $pattern = \sprintf('/^ {%d}(.*)$/', $indentation);

        while (
            $notEOF && (
                $isCurrentLineBlank
                || self::preg_match($pattern, $this->currentLine, $matches)
            )
        ) {
            if ($isCurrentLineBlank && \strlen($this->currentLine) > $indentation) {
                $blockLines[] = substr($this->currentLine, $indentation);
            } elseif ($isCurrentLineBlank) {
                $blockLines[] = '';
            } else {
                $blockLines[] = $matches[1];
            }

            // newline only if not EOF
            if ($notEOF = $this->moveToNextLine()) {
                $isCurrentLineBlank = $this->isCurrentLineBlank();
            }
        }

        if ($notEOF) {
            $blockLines[] = '';
            $this->moveToPreviousLine();
        } elseif (!$this->isCurrentLineLastLineInDocument()) {
            $blockLines[] = '';
        }

        // folded style
        if ('>' === $style) {
            $text = '';
            $previousLineIndented = null;
            $previousLineBlank = false;

            for ($i = 0, $blockLinesCount = \count($blockLines); $i < $blockLinesCount; ++$i) {
                if ('' === $blockLines[$i]) {
                    $text .= "\n";
                    $previousLineBlank = true;
                } elseif (' ' === $blockLines[$i][0] || "\t" === $blockLines[$i][0]) {
                    $text .= (null === $previousLineIndented ? '' : "\n").$blockLines[$i];
                    $previousLineIndented = true;
                    $previousLineBlank = false;
                } elseif ($previousLineIndented) {
                    $text .= "\n".$blockLines[$i];
                    $previousLineIndented = false;
                    $previousLineBlank = false;
                } elseif ($previousLineBlank || 0 === $i) {
                    $text .= $blockLines[$i];
                    $previousLineIndented = false;
                    $previousLineBlank = false;
                } else {
                    $text .= ' '.$blockLines[$i];
                    $previousLineIndented = false;
                    $previousLineBlank = false;
                }
            }
        } else {
            $text = implode("\n", $blockLines);
        }

        // deal with trailing newlines
        if ('' === $chomping && str_ends_with($text, "\n")) {
            $text = rtrim($text, "\n")."\n";
        } elseif ('-' === $chomping) {
            $text = rtrim($text, "\n");
        }

        return $text;
    }

    /**
     * Parses a block scalar, optionally tagged, that is the root node of the document.
     */
    private function parseRootBlockScalar(int $flags): mixed
    {
        Inline::initialize($flags, $this->getRealCurrentLineNb(), $this->filename);
        $data = $this->parseValue(rtrim($this->currentLine), $flags, '');

        while ($this->moveToNextLine()) {
            if (!$this->isCurrentLineEmpty()) {
                throw new ParseException('Unable to parse.', $this->getRealCurrentLineNb() + 1, $this->currentLine, $this->filename);
            }
        }

        return $data;
    }

    private function checkBlockScalarTag(string $tag, int $flags): void
    {
        if ('' !== $tag && '!' !== $tag[1] && !(Yaml::PARSE_CUSTOM_TAGS & $flags)) {
            throw new ParseException(\sprintf('Tags support is not enabled. Enable the "Yaml::PARSE_CUSTOM_TAGS" flag to use "%s".', $tag), $this->getRealCurrentLineNb() + 1, $this->currentLine, $this->filename);
        }
    }

    private function resolveBlockScalarTag(string $tag, string $data): mixed
    {
        if ('' !== $tag && '!' !== $tag) {
            return '!' === $tag[1] ? Inline::evaluateTaggedScalar($tag, $data) : new TaggedValue(substr($tag, 1), $data);
        }

        return $data;
    }

    /**
     * Returns true if the next line is indented.
     */
    private function isNextLineIndented(): bool
    {
        return null !== ($indent = $this->getNextContentLineIndentation()) && $indent > $this->getCurrentLineIndentation();
    }

    /**
     * Returns the indentation of the next line that is not empty or a comment, or null if there is none.
     *
     * @param-out string|null $line The next line that is not empty or a comment
     */
    private function getNextContentLineIndentation(?string &$line = null): ?int
    {
        for ($i = $this->currentLineNb + 1; $i < $this->numberOfParsedLines; ++$i) {
            $line = $this->getLine($i);
            $indent = strspn($line, ' ');
            $firstChar = $line[$indent] ?? '';

            if ('' !== $firstChar && '#' !== $firstChar) {
                return $indent;
            }
        }

        $line = null;

        return null;
    }

    private function isCurrentLineEmpty(): bool
    {
        $firstChar = $this->currentLine[strspn($this->currentLine, ' ')] ?? '';

        return '' === $firstChar || '#' === $firstChar;
    }

    private function isCurrentLineBlank(): bool
    {
        return strspn($this->currentLine, ' ') === \strlen($this->currentLine);
    }

    private function isCurrentLineComment(): bool
    {
        return '#' === ($this->currentLine[strspn($this->currentLine, ' ')] ?? '');
    }

    private function isCurrentLineLastLineInDocument(): bool
    {
        return ($this->offset + $this->currentLineNb) >= ($this->totalNumberOfLines - 1);
    }

    private function cleanup(string $value, ?bool &$hasContentOnStartMarkerLine = null): string
    {
        $hasContentOnStartMarkerLine = false;

        $value = str_replace(["\r\n", "\r"], "\n", $value);

        // remove the byte order mark (BOM) at the start of the stream, not at the start of a nested block
        if (null === $this->totalNumberOfLines && str_starts_with($value, "\u{FEFF}")) {
            $value = substr($value, 3);
        }

        // remove the YAML header, and the comments and empty lines before the content
        $value = $this->removeLeadingLines('#^(?:[ \t]*+(?:\#[^\n]*+)?+\n)*+(?:%YAML[: ][\d.]++[^\n]*+\n(?:[ \t]*+(?:\#[^\n]*+)?+\n)*+)?+#', $value);

        // document markers and the properties of the root node are only found at the top level, not in nested blocks
        if (null !== $this->totalNumberOfLines) {
            $firstLine = substr($value, 0, strcspn($value, "\n"));

            if ($firstLine === $line = $this->extractBlockAnchor($firstLine)) {
                return $value;
            }

            // remove the lines left without content
            $value = $this->removeLeadingLines('#^(?:[ \t]*+(?:\#[^\n]*+)?+\n)++#', $line.substr($value, \strlen($firstLine)));
            $firstLine = substr($value, 0, strcspn($value, "\n"));

            return $this->unindentScalar($firstLine).substr($value, \strlen($firstLine));
        }

        // remove start of the document marker (---), with the YAML 1.0 directives or the node properties that can follow it alone, as they were always ignored
        $value = preg_replace('#^---(?:[ \t]++(?:%[^\n]*+|(?:[!&][^ \t\n]*+[ \t]*+)++(?=(?:\#[^\n]*+)?+(?:\n|\z)))?+|(?=\n)|\z)#', '', $value, -1, $count);

        // remove the anchor of the root node, as nothing can refer to it
        $value = preg_replace('#^((?:![^! \t\n][^ \t\n]*+[ \t]++)?+)&[^ \t\n]++(?:[ \t]++|(?=\n)|\z)#', '$1', $value);

        // remove the lines left without content
        $offset = $this->offset;
        $value = $this->removeLeadingLines('#^(?:[ \t]*+(?:\#[^\n]*+)?+\n)++#', $value);
        $hasContentOnStartMarkerLine = 1 === $count && $offset === $this->offset;

        // remove end of the document marker (...), which can only be followed by comments
        $value = preg_replace('#^\.\.\.(?:[ \t]++(?:\#[^\n]*+)?+)?+(?:\n[ \t]*+(?:\#[^\n]*+)?+)*+\z#m', '', $value);

        if (self::preg_match('#^(?:---|\.\.\.)(?:[ \t][^\n]*+)?+$#m', $value, $matches, \PREG_OFFSET_CAPTURE)) {
            throw new ParseException('Multiple documents are not supported.', $this->offset + substr_count($value, "\n", 0, $matches[0][1]) + 1, $matches[0][0], $this->filename);
        }

        return $value;
    }

    /**
     * Tells whether the next line belongs to a block scalar whose header ends the given value, or to a quoted string that is not closed.
     *
     * Unlike isNextLineIndented(), empty and comment-like lines are not skipped, as they can be part of the scalar.
     */
    private function isNextLineInScalar(string $value): bool
    {
        if ($this->currentLineNb + 1 >= $this->numberOfParsedLines) {
            return false;
        }

        if (!self::preg_match('/:[ \t]+(?:'.self::TAG_PATTERN.'[ \t]+)?'.self::BLOCK_SCALAR_HEADER_PATTERN.'$/', $value)
            && !self::preg_match('/:[ \t]+(?:[!&][^ \t]++[ \t]++){0,2}+(?:"[^"\\\\]*+(?:\\\\.[^"\\\\]*+)*+\\\\?|\'[^\']*+(?:\'\'[^\']*+)*+)$/', $value)
        ) {
            return false;
        }

        $nextLine = $this->getLine($this->currentLineNb + 1);

        return '' === trim($nextLine, ' ') || strspn($nextLine, ' ') > $this->getCurrentLineIndentation();
    }

    /**
     * Turns "!tag &anchor value" into "&anchor !tag value", as both orders are allowed.
     *
     * Built-in tags are left alone: "!!str &foo" is the "&foo" string, as in flow collections.
     */
    private function moveAnchorBeforeTag(string $value): string
    {
        if (str_starts_with($value, '!!')) {
            return $value;
        }

        return preg_replace('#^'.self::TAG_PATTERN.' ++(&[^ ]++)#', '$2 $1', $value);
    }

    /**
     * Removes the anchor of a nested block from its first line, and remembers it.
     *
     * The line is left alone when the anchor belongs to the first key of a mapping.
     */
    private function extractBlockAnchor(string $line): string
    {
        if (!str_contains($line, '&') || !self::preg_match('#^(?P<tag>(?:![^! \t][^ \t]*+[ \t]++)?+)&(?P<ref>[^ \t]++)(?<!:)(?:[ \t]++(?P<value>.*+))?+$#', $line, $matches)) {
            return $line;
        }

        $value = $matches['value'] ?? '';

        // block scalars are only supported on the line of the key or of the dash
        if ($this->startsBlockCollection($value) || self::preg_match('/^(?:'.self::TAG_PATTERN.'[ \t]++)?+'.self::BLOCK_SCALAR_HEADER_PATTERN.'$/', $value)) {
            return $line;
        }

        $this->refsBeingParsed[] = $this->blockAnchor = $matches['ref'];

        return '' === $value ? rtrim($matches['tag']) : $matches['tag'].$value;
    }

    /**
     * Tells whether a line starts with a sequence item or a mapping key.
     */
    private function startsBlockCollection(string $line): bool
    {
        $keyCharacters = '(?:[^ \t:]++|[ \t]++(?!\#|:(?:[ \t]|$))|:(?![ \t]|$))*+';

        return 1 === self::preg_match('#^(?:-(?:[ \t]|$)|(?:'.Inline::REGEX_QUOTED_STRING.$keyCharacters.'|[\[\{](?:.*[\]\}])?+(?!.*,)'.$keyCharacters.'|(?![\'"\[\{\#])'.$keyCharacters.')[ \t]*+:(?:[ \t]|$))#', $line);
    }

    /**
     * Removes the indentation of a line that follows the anchor of a nested block, unless it starts a collection.
     */
    private function unindentScalar(string $line): string
    {
        $content = ltrim($line, ' ');

        return '' === $content || '!' === $content[0] || $this->startsBlockCollection($content) ? $line : $content;
    }

    private function removeLeadingLines(string $pattern, string $value): string
    {
        $trimmedValue = preg_replace($pattern, '', $value);

        // items have been removed, update the offset
        $this->offset += substr_count($value, "\n") - substr_count($trimmedValue, "\n");

        return $trimmedValue;
    }

    private function isNextLineUnIndentedCollection(): bool
    {
        return $this->getCurrentLineIndentation() === $this->getNextContentLineIndentation($line)
            && self::isUnIndentedCollectionItem($line);
    }

    private function isStringUnIndentedCollectionItem(): bool
    {
        return self::isUnIndentedCollectionItem($this->currentLine);
    }

    private static function isUnIndentedCollectionItem(string $line): bool
    {
        return '-' === rtrim($line) || str_starts_with($line, '- ');
    }

    /**
     * A local wrapper for "preg_match" which will throw a ParseException if there
     * is an internal error in the PCRE engine.
     *
     * This avoids us needing to check for "false" every time PCRE is used
     * in the YAML engine
     *
     * @throws ParseException on a PCRE internal error
     *
     * @internal
     */
    public static function preg_match(string $pattern, string $subject, ?array &$matches = null, int $flags = 0, int $offset = 0): int
    {
        if (false === $ret = preg_match($pattern, $subject, $matches, $flags, $offset)) {
            throw new ParseException(preg_last_error_msg());
        }

        return $ret;
    }

    /**
     * Trim the tag on top of the value.
     *
     * Prevent values such as "!foo {quz: bar}" to be considered as
     * a mapping block.
     */
    private function trimTag(string $value): string
    {
        if ('!' === $value[0]) {
            return ltrim(substr($value, 1, strcspn($value, " \r\n", 1)), ' ');
        }

        return $value;
    }

    private function getLineTag(string $value, int $flags, bool $nextLineCheck = true): ?string
    {
        if ('' === $value || '!' !== $value[0] || 1 !== self::preg_match('/^'.self::TAG_PATTERN.'(?: ++(?:#.*+)?+)?+$/', $value, $matches)) {
            return null;
        }

        // unlike a sequence item, the value of a mapping key can also be a sequence that is not indented
        if ($nextLineCheck && !$this->isNextLineIndented() && ($this->isStringUnIndentedCollectionItem() || !$this->isNextLineUnIndentedCollection())) {
            return null;
        }

        $tag = substr($matches['tag'], 1);

        // Built-in tags
        if ($tag && '!' === $tag[0]) {
            // "!!str" and "!!binary" can be resolved as inline scalars when they don't apply to a nested block
            if (!$nextLineCheck && \in_array($tag, ['!str', '!binary'], true) && !$this->isNextLineIndented()) {
                return null;
            }

            throw new ParseException(\sprintf('The built-in tag "!%s" is not implemented.', $tag), $this->getRealCurrentLineNb() + 1, $value, $this->filename);
        }

        if (Yaml::PARSE_CUSTOM_TAGS & $flags) {
            return $tag;
        }

        throw new ParseException(\sprintf('Tags support is not enabled. You must use the flag "Yaml::PARSE_CUSTOM_TAGS" to use "%s".', $matches['tag']), $this->getRealCurrentLineNb() + 1, $value, $this->filename);
    }

    private function lexInlineQuotedString(int &$cursor = 0): string
    {
        $quotation = $this->currentLine[$cursor];
        $value = $quotation;
        ++$cursor;

        $previousLineWasNewline = true;
        $previousLineWasTerminatedWithBackslash = false;
        $lineNumber = 0;

        do {
            if (++$lineNumber > 1) {
                $cursor += strspn($this->currentLine, " \t", $cursor);
            }

            if ($isBlankLine = '' === trim($this->currentLine, " \t")) {
                $value .= "\n";
            } elseif (!$previousLineWasNewline && !$previousLineWasTerminatedWithBackslash) {
                $value .= ' ';
            }

            $line = '';
            $escapedLength = 0;

            for (; \strlen($this->currentLine) > $cursor; ++$cursor) {
                switch ($this->currentLine[$cursor]) {
                    case '\\':
                        if ("'" === $quotation) {
                            $line .= '\\';
                        } elseif (isset($this->currentLine[++$cursor])) {
                            $line .= '\\'.$this->currentLine[$cursor];
                            $escapedLength = \strlen($line);
                        }

                        break;
                    case $quotation:
                        ++$cursor;

                        if ("'" === $quotation && isset($this->currentLine[$cursor]) && "'" === $this->currentLine[$cursor]) {
                            $line .= "''";
                            break;
                        }

                        return $value.$line.$quotation;
                    default:
                        $length = strcspn($this->currentLine, '\\'.$quotation, $cursor);
                        $line .= substr($this->currentLine, $cursor, $length);
                        $cursor += $length - 1;
                }
            }

            if ($isBlankLine) {
                $previousLineWasNewline = true;
                $previousLineWasTerminatedWithBackslash = false;
            } elseif ('"' === $quotation && 1 === (\strlen($this->currentLine) - \strlen(rtrim($this->currentLine, '\\'))) % 2) {
                $previousLineWasNewline = false;
                $previousLineWasTerminatedWithBackslash = true;
            } else {
                $previousLineWasNewline = false;
                $previousLineWasTerminatedWithBackslash = false;

                // trailing white space is removed when the line is folded, unless it is escaped
                $line = substr($line, 0, $escapedLength).rtrim(substr($line, $escapedLength), " \t");
            }

            $value .= $line;

            if ($this->hasMoreLines()) {
                $cursor = 0;
            }
        } while ($this->moveToNextLine());

        throw new ParseException('Unterminated quoted string. If it spans multiple lines, its continuation lines must be indented at least as deeply as where it starts.');
    }

    private function lexUnquotedString(int &$cursor): string
    {
        $offset = $cursor;

        while ($cursor < \strlen($this->currentLine)) {
            if (\in_array($this->currentLine[$cursor], ['[', ']', '{', '}', ',', ':'], true)) {
                break;
            }

            if (\in_array($this->currentLine[$cursor], [' ', "\t"], true) && '#' === ($this->currentLine[$cursor + 1] ?? '')) {
                break;
            }

            ++$cursor;
        }

        if ($cursor === $offset) {
            throw new ParseException('Malformed unquoted YAML string.');
        }

        return substr($this->currentLine, $offset, $cursor - $offset);
    }

    private function lexInlineAnchorOrAlias(int &$cursor): string
    {
        $offset = $cursor;
        ++$cursor;

        while ($cursor < \strlen($this->currentLine) && !\in_array($this->currentLine[$cursor], [' ', "\t", ',', '[', ']', '{', '}'], true)) {
            ++$cursor;
        }

        return substr($this->currentLine, $offset, $cursor - $offset);
    }

    private function lexInlineMapping(int &$cursor = 0, bool $consumeUntilEol = true): string
    {
        return $this->lexInlineStructure($cursor, '}', $consumeUntilEol);
    }

    private function lexInlineSequence(int &$cursor = 0, bool $consumeUntilEol = true): string
    {
        return $this->lexInlineStructure($cursor, ']', $consumeUntilEol);
    }

    private function lexInlineStructure(int &$cursor, string $closingTag, bool $consumeUntilEol = true): string
    {
        $state = $this->getState();
        $state->enterNestingLevel($this->getRealCurrentLineNb() + 1, $this->currentLine, $this->filename);

        try {
            return $this->doLexInlineStructure($cursor, $closingTag, $consumeUntilEol);
        } finally {
            $state->leaveNestingLevel();
        }
    }

    private function doLexInlineStructure(int &$cursor, string $closingTag, bool $consumeUntilEol = true): string
    {
        $value = $this->currentLine[$cursor];
        ++$cursor;

        do {
            $this->consumeWhitespaces($cursor);

            while (isset($this->currentLine[$cursor])) {
                switch ($this->currentLine[$cursor]) {
                    case '"':
                    case "'":
                        $value .= $this->lexInlineQuotedString($cursor);
                        break;
                    case ':':
                    case ',':
                        $value .= $this->currentLine[$cursor];
                        ++$cursor;
                        break;
                    case '{':
                        $value .= $this->lexInlineMapping($cursor, false);
                        break;
                    case '[':
                        $value .= $this->lexInlineSequence($cursor, false);
                        break;
                    case '&':
                    case '*':
                    case '!':
                        $value .= $this->lexInlineAnchorOrAlias($cursor);
                        break;
                    case $closingTag:
                        $value .= $this->currentLine[$cursor];
                        ++$cursor;

                        if ($consumeUntilEol && isset($this->currentLine[$cursor]) && ($whitespaces = strspn($this->currentLine, " \t", $cursor) + $cursor) < \strlen($this->currentLine) && '#' !== $this->currentLine[$whitespaces]) {
                            throw new ParseException(\sprintf('Unexpected token "%s".', trim(substr($this->currentLine, $cursor))));
                        }

                        return $value;
                    case '#':
                        break 2;
                    default:
                        $value .= $this->lexUnquotedString($cursor);
                }

                if ($this->consumeWhitespaces($cursor)) {
                    $value .= ' ';
                }
            }

            if ($this->hasMoreLines()) {
                $cursor = 0;
            }
        } while ($this->moveToNextLine());

        throw new ParseException('Malformed inline YAML string.');
    }

    private function consumeWhitespaces(int &$cursor): bool
    {
        $whitespacesConsumed = 0;

        do {
            $whitespaceOnlyTokenLength = strspn($this->currentLine, " \t", $cursor);
            $whitespacesConsumed += $whitespaceOnlyTokenLength;
            $cursor += $whitespaceOnlyTokenLength;

            if (isset($this->currentLine[$cursor])) {
                return 0 < $whitespacesConsumed;
            }

            if ($this->hasMoreLines()) {
                $cursor = 0;
            }
        } while ($this->moveToNextLine());

        return 0 < $whitespacesConsumed;
    }
}
