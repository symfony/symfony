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

use Symfony\Component\Yaml\Exception\DumpException;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Tag\TaggedValue;

/**
 * Inline implements a YAML parser/dumper for the YAML inline syntax.
 *
 * @author Fabien Potencier <fabien@symfony.com>
 *
 * @internal
 */
class Inline
{
    public const REGEX_QUOTED_STRING = '(?:"([^"\\\\]*+(?:\\\\.[^"\\\\]*+)*+)"|\'([^\']*+(?:\'\'[^\']*+)*+)\')';

    private const POSITIVE_INFINITY_WITH_SIGN = ['+.inf', '+.Inf', '+.INF'];

    public static int $parsedLineNumber = -1;
    public static ?string $parsedFilename = null;

    private static bool $exceptionOnInvalidType = false;
    private static bool $objectSupport = false;
    private static bool $objectForMap = false;
    private static bool $constantSupport = false;

    public static function initialize(int $flags, ?int $parsedLineNumber = null, ?string $parsedFilename = null): void
    {
        self::$exceptionOnInvalidType = (bool) (Yaml::PARSE_EXCEPTION_ON_INVALID_TYPE & $flags);
        self::$objectSupport = (bool) (Yaml::PARSE_OBJECT & $flags);
        self::$objectForMap = (bool) (Yaml::PARSE_OBJECT_FOR_MAP & $flags);
        self::$constantSupport = (bool) (Yaml::PARSE_CONSTANT & $flags);
        self::$parsedFilename = $parsedFilename;

        if (null !== $parsedLineNumber) {
            self::$parsedLineNumber = $parsedLineNumber;
        }
    }

    /**
     * Converts a YAML string to a PHP value.
     *
     * @param int   $flags      A bit field of Yaml::PARSE_* constants to customize the YAML parser behavior
     * @param array $references Mapping of variable names to values
     *
     * @throws ParseException
     */
    public static function parse(string $value, int $flags = 0, array &$references = [], ?ParserState $state = null): mixed
    {
        self::initialize($flags);
        $state ??= new ParserState();

        $value = trim($value);

        if ('' === $value) {
            return '';
        }

        $i = 0;
        $isQuoted = null;
        $tag = self::parseTag($value, $i, $flags);

        // a tag without value, possibly followed by a comment
        if (null !== $tag && '' !== $tag && (!isset($value[$i]) || '#' === $value[$i])) {
            if (str_starts_with($tag, 'php/')) {
                throw new ParseException(\sprintf('Missing value for tag "%s".', $tag), self::$parsedLineNumber + 1, $value, self::$parsedFilename);
            }

            return new TaggedValue($tag, '');
        }

        switch ($value[$i]) {
            case '[':
                $result = self::parseSequence($state, $value, $flags, $i, $references);
                ++$i;
                break;
            case '{':
                $result = self::parseMapping($state, $value, $flags, $i, $references);
                ++$i;
                break;
            default:
                $result = self::parseScalar($value, $flags, null, $i, true, $references, $isQuoted, $state);
        }

        // some comments are allowed at the end
        if ($i < \strlen($value) && '' !== preg_replace('/\s*#.*$/A', '', substr($value, $i))) {
            throw new ParseException(\sprintf('Unexpected characters near "%s".', substr($value, $i)), self::$parsedLineNumber + 1, $value, self::$parsedFilename);
        }

        if (null !== $tag && '' !== $tag) {
            return new TaggedValue($tag, $result);
        }

        return $result;
    }

    /**
     * Dumps a given PHP variable to a YAML string.
     *
     * @param mixed $value The PHP variable to convert
     * @param int   $flags A bit field of Yaml::DUMP_* constants to customize the dumped YAML string
     *
     * @throws DumpException When trying to dump PHP resource
     */
    public static function dump(mixed $value, int $flags = 0, bool $rootLevel = false): string
    {
        if (\is_string($value) && !($flags & Yaml::DUMP_FORCE_DOUBLE_QUOTES_ON_VALUES) && preg_match('/\A[a-zA-Z_][a-zA-Z0-9_.-]*+\z/', $value)) {
            return Escaper::requiresSingleQuoting($value) ? Escaper::escapeWithSingleQuotes($value) : $value;
        }

        switch (true) {
            case \is_resource($value):
                if (Yaml::DUMP_EXCEPTION_ON_INVALID_TYPE & $flags) {
                    throw new DumpException(\sprintf('Unable to dump PHP resources in a YAML file ("%s").', get_resource_type($value)));
                }

                return self::dumpNull($flags);
            case $value instanceof \DateTimeInterface:
                return $value->format(match (true) {
                    !$length = \strlen(rtrim($value->format('u'), '0')) => 'c',
                    $length < 4 => 'Y-m-d\TH:i:s.vP',
                    default => 'Y-m-d\TH:i:s.uP',
                });
            case $value instanceof \UnitEnum:
                return \sprintf('!php/enum %s::%s', $value::class, $value->name);
            case \is_object($value):
                if ($value instanceof TaggedValue) {
                    return '!'.$value->getTag().' '.self::dump($value->getValue(), $flags);
                }

                if (Yaml::DUMP_OBJECT & $flags) {
                    return '!php/object '.self::dump(serialize($value));
                }

                if (Yaml::DUMP_OBJECT_AS_MAP & $flags && ($value instanceof \stdClass || $value instanceof \ArrayObject)) {
                    return self::dumpHashArray($value, $flags);
                }

                if (Yaml::DUMP_EXCEPTION_ON_INVALID_TYPE & $flags) {
                    throw new DumpException('Object support when dumping a YAML file has been disabled.');
                }

                return self::dumpNull($flags);
            case \is_array($value):
                return self::dumpArray($value, $flags);
            case null === $value:
                return self::dumpNull($flags, $rootLevel);
            case true === $value:
                return 'true';
            case false === $value:
                return 'false';
            case \is_int($value):
                return $value;
            case \is_float($value) && is_nan($value):
                return '.NaN';
            case is_numeric($value) && false === strpbrk($value, "\f\n\r\t\v"):
                $locale = setlocale(\LC_NUMERIC, 0);
                if (false !== $locale) {
                    setlocale(\LC_NUMERIC, 'C');
                }
                if (\is_float($value)) {
                    $repr = var_export($value, true);
                    if (is_infinite($value)) {
                        $repr = str_ireplace('INF', '.Inf', $repr);
                    }
                } else {
                    $repr = \is_string($value) ? "'$value'" : (string) $value;
                }
                if (false !== $locale) {
                    setlocale(\LC_NUMERIC, $locale);
                }

                return $repr;
            case '' == $value:
                return "''";
            case self::isBinaryString($value):
                return '!!binary '.base64_encode($value);
            case Escaper::requiresDoubleQuoting($value):
            case Yaml::DUMP_FORCE_DOUBLE_QUOTES_ON_VALUES & $flags:
                return Escaper::escapeWithDoubleQuotes($value);
            case \in_array($value, self::POSITIVE_INFINITY_WITH_SIGN, true):
            case Escaper::requiresSingleQuoting($value):
                $singleQuoted = Escaper::escapeWithSingleQuotes($value);
                if (!str_contains($value, "'")) {
                    return $singleQuoted;
                }
                // Attempt double-quoting the string instead to see if it's more efficient.
                $doubleQuoted = Escaper::escapeWithDoubleQuotes($value);

                return \strlen($doubleQuoted) < \strlen($singleQuoted) ? $doubleQuoted : $singleQuoted;
            case !str_contains('0123456789+-', $value[0]):
                return $value;
            case Parser::preg_match('{^(?:[+-]?[0-9][0-9_]*+(?:\.[0-9_]++)?|[+-]?0o[0-7_]++|0x[0-9a-fA-F_]++)$}', $value):
            case Parser::preg_match(self::getTimestampRegex(), $value):
                return Escaper::escapeWithSingleQuotes($value);
            default:
                return $value;
        }
    }

    /**
     * Checks whether the given value should be dumped as a YAML mapping.
     */
    public static function isHash(array|\ArrayObject|\stdClass $value): bool
    {
        if ($value instanceof \stdClass || $value instanceof \ArrayObject) {
            return true;
        }

        $expectedKey = 0;

        foreach ($value as $key => $val) {
            if ($key !== $expectedKey++) {
                return true;
            }
        }

        return false;
    }

    /**
     * Dumps a PHP array to a YAML string.
     *
     * @param array $value The PHP array to dump
     * @param int   $flags A bit field of Yaml::DUMP_* constants to customize the dumped YAML string
     */
    private static function dumpArray(array $value, int $flags): string
    {
        // array
        if (($value || Yaml::DUMP_EMPTY_ARRAY_AS_SEQUENCE & $flags) && !self::isHash($value)) {
            $output = [];
            foreach ($value as $val) {
                $output[] = '' === ($dumped = self::dump($val, $flags)) ? 'null' : $dumped;
            }

            return \sprintf('[%s]', implode(', ', $output));
        }

        return self::dumpHashArray($value, $flags);
    }

    /**
     * Dumps hash array to a YAML string.
     *
     * @param array|\ArrayObject|\stdClass $value The hash array to dump
     * @param int                          $flags A bit field of Yaml::DUMP_* constants to customize the dumped YAML string
     */
    private static function dumpHashArray(array|\ArrayObject|\stdClass $value, int $flags): string
    {
        $output = [];
        $keyFlags = $flags & ~Yaml::DUMP_FORCE_DOUBLE_QUOTES_ON_VALUES;
        foreach ($value as $key => $val) {
            if (\is_int($key) && Yaml::DUMP_NUMERIC_KEY_AS_STRING & $flags) {
                $key = (string) $key;
            }

            $output[] = \sprintf('%s: %s', self::dump($key, $keyFlags), self::dump($val, $flags));
        }

        if (!$output) {
            return '{}';
        }

        return \sprintf('{ %s }', implode(', ', $output));
    }

    private static function dumpNull(int $flags, bool $rootLevel = false): string
    {
        if (Yaml::DUMP_NULL_AS_TILDE & $flags) {
            return '~';
        }

        if (Yaml::DUMP_NULL_AS_EMPTY & $flags && !$rootLevel) {
            return '';
        }

        return 'null';
    }

    /**
     * Parses a YAML scalar.
     *
     * @throws ParseException When malformed inline YAML string is parsed
     */
    public static function parseScalar(string $scalar, int $flags = 0, ?array $delimiters = null, int &$i = 0, bool $evaluate = true, array &$references = [], ?bool &$isQuoted = null, ?ParserState $state = null): mixed
    {
        $output = self::parseQuotedScalar($scalar, $i, $isQuoted);

        if (null !== $output) {
            if (null !== $delimiters) {
                $j = $i + strspn($scalar, " \n", $i);
                if (!isset($scalar[$j])) {
                    throw new ParseException(\sprintf('Unexpected end of line, expected one of "%s".', implode('', $delimiters)), self::$parsedLineNumber + 1, $scalar, self::$parsedFilename);
                }
                if (!\in_array($scalar[$j], $delimiters)) {
                    throw new ParseException(\sprintf('Unexpected characters (%s).', substr($scalar, $i)), self::$parsedLineNumber + 1, $scalar, self::$parsedFilename);
                }
            }
        } else {
            // "normal" string
            $isQuoted = false;

            // the quoted value of a built-in tag can contain delimiters and comment characters
            $quotedLength = $evaluate && '!' === $scalar[$i] && Parser::preg_match('/![^ \t\n\[\]{},]++[ \t]++'.self::REGEX_QUOTED_STRING.'/A', $scalar, $match, 0, $i) ? \strlen($match[0]) : 0;

            if (!$delimiters) {
                $output = substr($scalar, $i);
                $i += \strlen($output);

                // remove comments
                if (str_contains($output, '#') && Parser::preg_match('/(?<![ \t])[ \t]++#/', $output, $match, \PREG_OFFSET_CAPTURE, $quotedLength)) {
                    $output = substr($output, 0, $match[0][1]);
                }
            } elseif (\strlen($characters = implode('', $delimiters)) === \count($delimiters)) {
                // the scalar ends at the first delimiter, which must come before any new line
                $length = $quotedLength + strcspn($scalar, $characters."\n", $i + $quotedLength);

                if (!isset($scalar[$i + $length]) || !str_contains($characters, $scalar[$i + $length])) {
                    throw new ParseException(\sprintf('Malformed inline YAML string: "%s".', $scalar), self::$parsedLineNumber + 1, null, self::$parsedFilename);
                }

                $output = trim(substr($scalar, $i, $length));
                $i += $length;
            } elseif (Parser::preg_match('/(.*?)('.implode('|', $delimiters).')/A', $scalar, $match, 0, $i)) {
                $output = $match[1];
                $i += \strlen($output);
                $output = trim($output);
            } else {
                throw new ParseException(\sprintf('Malformed inline YAML string: "%s".', $scalar), self::$parsedLineNumber + 1, null, self::$parsedFilename);
            }

            // a non-quoted string cannot start with @ or ` (reserved) nor with a scalar indicator (| or >)
            if ($output && ('@' === $output[0] || '`' === $output[0] || '|' === $output[0] || '>' === $output[0] || '%' === $output[0])) {
                throw new ParseException(\sprintf('The reserved indicator "%s" cannot start a plain scalar; you need to quote the scalar.', $output[0]), self::$parsedLineNumber + 1, $output, self::$parsedFilename);
            }

            if ($evaluate) {
                $output = self::evaluateScalar($state, $output, $flags, $references, $isQuoted);
            }
        }

        return $output;
    }

    /**
     * Parses a YAML quoted scalar.
     *
     * @throws ParseException When malformed inline YAML string is parsed
     */
    private static function parseQuotedScalar(string $scalar, int &$i = 0, ?bool &$isQuoted = null): ?string
    {
        if (!\in_array($scalar[$i] ?? '', ['"', "'"], true)) {
            $isQuoted = false;

            return null;
        }

        if (!Parser::preg_match('/'.self::REGEX_QUOTED_STRING.'/A', $scalar, $match, 0, $i)) {
            throw new ParseException(\sprintf('Malformed inline YAML string: "%s".', substr($scalar, $i)), self::$parsedLineNumber + 1, $scalar, self::$parsedFilename);
        }

        $output = substr($match[0], 1, -1);

        $unescaper = new Unescaper();
        if ('"' === $scalar[$i]) {
            $output = $unescaper->unescapeDoubleQuotedString($output);
        } else {
            $output = $unescaper->unescapeSingleQuotedString($output);
        }

        $i += \strlen($match[0]);
        $isQuoted = true;

        return $output;
    }

    /**
     * Parses a YAML sequence.
     *
     * @throws ParseException When malformed inline YAML string is parsed
     */
    private static function parseSequence(ParserState $state, string $sequence, int $flags, int &$i = 0, array &$references = []): array
    {
        $state->enterNestingLevel(self::$parsedLineNumber + 1, null, self::$parsedFilename);

        $output = [];
        $len = \strlen($sequence);
        ++$i;

        try {
            // [foo, bar, ...]
            $lastToken = null;
            while ($i < $len) {
                if (']' === $sequence[$i]) {
                    $state->nodeCount += \count($output);

                    return $output;
                }
                if (',' === $sequence[$i] || ' ' === $sequence[$i]) {
                    if (',' === $sequence[$i] && (null === $lastToken || 'separator' === $lastToken)) {
                        $output[] = null;
                    } elseif (',' === $sequence[$i]) {
                        $lastToken = 'separator';
                    }

                    ++$i;

                    continue;
                }

                $tag = self::parseTag($sequence, $i, $flags);
                $anchorRef = self::parseAnchor($sequence, $i);
                if (null !== $anchorRef && null === $tag) {
                    $tag = self::parseTag($sequence, $i, $flags);
                }

                if (null !== $anchorRef && (!isset($sequence[$i]) || ',' === $sequence[$i] || ']' === $sequence[$i])) {
                    $value = null;
                    $references[$anchorRef] = $value;
                    $state->anchorNodeCounts[$anchorRef] = 0;
                    if (null !== $tag && '' !== $tag) {
                        $value = new TaggedValue($tag, $value);
                    }
                    $output[] = $value;
                    $lastToken = 'value';
                    continue;
                }

                if (!isset($sequence[$i])) {
                    break;
                }

                $nodeCount = $state->nodeCount;

                switch ($sequence[$i]) {
                    case '[':
                        // nested sequence
                        $value = self::parseSequence($state, $sequence, $flags, $i, $references);
                        break;
                    case '{':
                        // nested mapping
                        $value = self::parseMapping($state, $sequence, $flags, $i, $references);
                        break;
                    default:
                        if (null === $tag) {
                            // a !php/const or !php/enum key of an embedded mapping is evaluated by parseMapping()
                            $evaluate = !Parser::preg_match('/!php\/(?:const|enum) [^ ,\]]+?(?<!:): +[^ ,\]]/A', substr($sequence, $i, strcspn($sequence, ',]', $i)));
                        } else {
                            $evaluate = self::shouldEvaluateTaggedScalar($tag, $sequence[$i]);
                        }

                        $offset = $i;
                        $quoted = '"' === $sequence[$i] || "'" === $sequence[$i];
                        $value = self::parseScalar($sequence, $flags, $quoted ? [',', ']', ':'] : [',', ']'], $i, $evaluate, $references, $isQuoted, $state);

                        if ($quoted && ':' === $sequence[$i + strspn($sequence, ' ', $i)]) {
                            // embedded mapping with a quoted key
                            $i = self::findEmbeddedMappingEnd($sequence, $offset);
                            $pos = 0;
                            $value = self::parseMapping($state, '{'.substr($sequence, $offset, $i - $offset).'}', $flags, $pos, $references);
                        }

                        // the value can be an array if a reference has been resolved to an array var
                        if (\is_string($value) && !$isQuoted && str_contains($value, ': ') && str_contains(substr($sequence, $offset, $i - $offset), ': ')) {
                            // embedded mapping, whose value can be a collection that spans several scalars
                            $value = '{'.$value;

                            if ($i < $end = self::findEmbeddedMappingEnd($sequence, $offset)) {
                                $value .= substr($sequence, $i, $end - $i);
                                $i = $end;
                            }

                            $value .= '}';
                            $pos = 0;
                            $value = self::parseMapping($state, $value, $flags, $pos, $references);
                        }

                        --$i;
                }

                if (null !== $anchorRef) {
                    $references[$anchorRef] = $value;
                    $state->anchorNodeCounts[$anchorRef] = $state->nodeCount - $nodeCount;
                }

                if (null !== $tag && '' !== $tag) {
                    $value = new TaggedValue($tag, $value);
                }

                $output[] = $value;

                $lastToken = 'value';
                ++$i;
            }

            throw new ParseException(\sprintf('Malformed inline YAML string: "%s".', $sequence), self::$parsedLineNumber + 1, null, self::$parsedFilename);
        } finally {
            $state->leaveNestingLevel();
        }
    }

    /**
     * Returns the offset of the "," or "]" that ends the embedded mapping starting at $i.
     *
     * Tokens are split the same way as in Parser::lexInlineStructure().
     */
    private static function findEmbeddedMappingEnd(string $sequence, int $i): int
    {
        $closingTags = [];
        $len = \strlen($sequence);
        $start = $i;

        while ($i < $len) {
            switch ($sequence[$i]) {
                case '[':
                    $closingTags[] = ']';
                    $start = ++$i;
                    break;
                case '{':
                    $closingTags[] = '}';
                    $start = ++$i;
                    break;
                case ',':
                    if (!$closingTags) {
                        return $i;
                    }
                    $start = ++$i;
                    break;
                case ']':
                case '}':
                    if ($sequence[$i] !== array_pop($closingTags)) {
                        return $i;
                    }
                    $start = ++$i;
                    break;
                case '"':
                case "'":
                case '&':
                case '*':
                    // a plain scalar can contain quotes, anchors and aliases, so the tokens are split again from $start, 100 per call to stay below pcre.backtrack_limit
                    for ($end = $i, $i = $start; $i <= $end && $i < $len; $start = $i) {
                        if (preg_match('/(?:[ \t:]++|"[^"\\\\]*+(?:\\\\.[^"\\\\]*+)*+"|\'[^\']*+\'|[&*][^ \t,\[\]{}]*+|[^ \t:"\'&*,\[\]{}][^:,\[\]{}]*+){1,100}+/As', $sequence, $match, 0, $i)) {
                            $i += \strlen($match[0]);
                            continue;
                        }

                        // an unterminated quoted string, or a PCRE error
                        switch ($sequence[$i]) {
                            case ' ':
                            case "\t":
                            case ':':
                                ++$i;
                                break;
                            case '"':
                            case "'":
                                $quotation = $sequence[$i];
                                while (++$i < $len && $quotation !== $sequence[$i]) {
                                    if ('\\' === $sequence[$i] && '"' === $quotation) {
                                        ++$i;
                                    }
                                }
                                ++$i;
                                break;
                            case '&':
                            case '*':
                                $i += 1 + strcspn($sequence, " \t,[]{}", $i + 1);
                                break;
                            default:
                                $i += strcspn($sequence, ',:[]{}', $i);
                        }
                    }
                    break;
                default:
                    // spaces, colons and plain scalars
                    $i += strcspn($sequence, ',[]{}"\'&*', $i);
            }
        }

        return $len;
    }

    /**
     * Parses a YAML mapping.
     *
     * @throws ParseException When malformed inline YAML string is parsed
     */
    private static function parseMapping(ParserState $state, string $mapping, int $flags, int &$i = 0, array &$references = []): array|\stdClass
    {
        $state->enterNestingLevel(self::$parsedLineNumber + 1, null, self::$parsedFilename);

        $output = [];
        $len = \strlen($mapping);
        ++$i;
        $allowOverwrite = false;

        try {
            // {foo: bar, bar:foo, ...}
            while ($i < $len) {
                switch ($mapping[$i]) {
                    case ' ':
                    case ',':
                    case "\n":
                        ++$i;
                        continue 2;
                    case '}':
                        $state->nodeCount += \count($output);

                        if (self::$objectForMap) {
                            return (object) $output;
                        }

                        return $output;
                }

                // key
                $keyAnchor = self::parseAnchor($mapping, $i);

                if (!isset($mapping[$i])) {
                    break;
                }

                if (Parser::preg_match('/\?[ \t]|[\[{]/A', $mapping, $match, 0, $i)) {
                    throw new ParseException('Complex mappings are not supported.', self::$parsedLineNumber + 1, $mapping);
                }

                $offsetBeforeKeyParsing = $i;
                $isKeyQuoted = \in_array($mapping[$i], ['"', "'"], true);
                $keyDelimiters = $isKeyQuoted || Parser::preg_match('#!php/(const|enum) #A', $mapping, $match, 0, $i) ? [':', ' '] : [':'];
                $key = self::parseScalar($mapping, $flags, $keyDelimiters, $i, false);

                if ($offsetBeforeKeyParsing === $i) {
                    throw new ParseException('Missing mapping key.', self::$parsedLineNumber + 1, $mapping);
                }

                if (!$isKeyQuoted && str_contains($key, ',')) {
                    throw new ParseException(\sprintf('Malformed inline YAML string: "%s".', $mapping), self::$parsedLineNumber + 1, null, self::$parsedFilename);
                }

                $isKeyEvaluated = !$isKeyQuoted && ('!php/const' === $key || '!php/enum' === $key || str_starts_with($key, '*') || str_starts_with($key, '!!binary '));

                if ($isKeyEvaluated) {
                    if (str_starts_with($key, '!php/')) {
                        $key .= ' '.self::parseScalar($mapping, $flags, ['(?<!:):(?!:)'], $i, false);
                    }

                    $key = self::evaluateScalar($state, $key, $flags, $references);

                    if (!\is_string($key) && !\is_int($key)) {
                        throw new ParseException((is_numeric($key) ? 'Numeric' : 'Non-string').' keys are not supported. Quote your evaluable mapping keys instead.', self::$parsedLineNumber + 1, $mapping);
                    }
                }

                if (self::$objectForMap && \is_string($key) && str_starts_with($key, "\0")) {
                    throw new ParseException('Mapping keys starting with a NUL byte are not supported with the "Yaml::PARSE_OBJECT_FOR_MAP" flag.', self::$parsedLineNumber + 1, $mapping);
                }

                if (false === $i = strpos($mapping, ':', $i)) {
                    break;
                }

                if (!$isKeyQuoted && !$isKeyEvaluated) {
                    $evaluatedKey = self::evaluateScalar($state, $key, $flags, $references);

                    if ('' !== $key && $evaluatedKey !== $key && (!\is_string($evaluatedKey) || '!' === $key[0]) && !\is_int($evaluatedKey)) {
                        throw new ParseException('Implicit casting of incompatible mapping keys to strings is not supported. Quote your evaluable mapping keys instead.', self::$parsedLineNumber + 1, $mapping);
                    }
                }

                if (!$isKeyQuoted && (!isset($mapping[$i + 1]) || !\in_array($mapping[$i + 1], [' ', ',', '[', ']', '{', '}', "\n"], true))) {
                    throw new ParseException('Colons must be followed by a space or an indication character (i.e. " ", ",", "[", "]", "{", "}").', self::$parsedLineNumber + 1, $mapping);
                }

                if (null !== $keyAnchor) {
                    $references[$keyAnchor] = $key;
                    $state->anchorNodeCounts[$keyAnchor] = 0;
                }

                $isMergeKey = !$isKeyQuoted && !$isKeyEvaluated && '<<' === $key;

                if ($isMergeKey) {
                    $allowOverwrite = true;
                }

                ++$i;

                while ($i < $len) {
                    if (' ' === $mapping[$i] || "\n" === $mapping[$i]) {
                        ++$i;

                        continue;
                    }

                    $tag = self::parseTag($mapping, $i, $flags);
                    $anchorRef = self::parseAnchor($mapping, $i);
                    if (null !== $anchorRef && null === $tag) {
                        $tag = self::parseTag($mapping, $i, $flags);
                    }

                    if (null !== $anchorRef && (!isset($mapping[$i]) || \in_array($mapping[$i], [',', '}', "\n"], true))) {
                        $value = null;
                        $references[$anchorRef] = $value;
                        $state->anchorNodeCounts[$anchorRef] = 0;
                        if (!$isMergeKey) {
                            if ($allowOverwrite || !isset($output[$key])) {
                                $output[$key] = null !== $tag && '' !== $tag ? new TaggedValue($tag, $value) : $value;
                            } elseif (isset($output[$key])) {
                                throw new ParseException(\sprintf('Duplicate key "%s" detected.', $key), self::$parsedLineNumber + 1, $mapping);
                            }
                        }
                        continue 2;
                    }

                    if (!isset($mapping[$i])) {
                        break;
                    }

                    $nodeCount = $state->nodeCount;

                    switch ($mapping[$i]) {
                        case '[':
                            // nested sequence
                            $value = self::parseSequence($state, $mapping, $flags, $i, $references);
                            if (null !== $anchorRef) {
                                $references[$anchorRef] = $value;
                                $state->anchorNodeCounts[$anchorRef] = $state->nodeCount - $nodeCount;
                            }
                            // Spec: Keys MUST be unique; first one wins.
                            // Parser cannot abort this mapping earlier, since lines
                            // are processed sequentially.
                            // But overwriting is allowed when a merge node is used in current block.
                            if ($isMergeKey) {
                                foreach ($value as $parsedValue) {
                                    if (self::$objectForMap && $parsedValue instanceof \stdClass) {
                                        $parsedValue = (array) $parsedValue;
                                    }

                                    if (!\is_array($parsedValue)) {
                                        throw new ParseException('Merge items must be arrays.', self::$parsedLineNumber + 1, $mapping);
                                    }

                                    $output += $parsedValue;
                                }
                            } elseif ($allowOverwrite || !isset($output[$key])) {
                                if (null !== $tag && '' !== $tag) {
                                    $output[$key] = new TaggedValue($tag, $value);
                                } else {
                                    $output[$key] = $value;
                                }
                            } elseif (isset($output[$key])) {
                                throw new ParseException(\sprintf('Duplicate key "%s" detected.', $key), self::$parsedLineNumber + 1, $mapping);
                            }
                            break;
                        case '{':
                            // nested mapping
                            $value = self::parseMapping($state, $mapping, $flags, $i, $references);
                            if (null !== $anchorRef) {
                                $references[$anchorRef] = $value;
                                $state->anchorNodeCounts[$anchorRef] = $state->nodeCount - $nodeCount;
                            }
                            // Spec: Keys MUST be unique; first one wins.
                            // Parser cannot abort this mapping earlier, since lines
                            // are processed sequentially.
                            // But overwriting is allowed when a merge node is used in current block.
                            if ($isMergeKey) {
                                $output += (array) $value;
                            } elseif ($allowOverwrite || !isset($output[$key])) {
                                if (null !== $tag && '' !== $tag) {
                                    $output[$key] = new TaggedValue($tag, $value);
                                } else {
                                    $output[$key] = $value;
                                }
                            } elseif (isset($output[$key])) {
                                throw new ParseException(\sprintf('Duplicate key "%s" detected.', $key), self::$parsedLineNumber + 1, $mapping);
                            }
                            break;
                        default:
                            $evaluate = null === $tag || self::shouldEvaluateTaggedScalar($tag, $mapping[$i]);
                            $value = self::parseScalar($mapping, $flags, [',', '}', "\n"], $i, $evaluate, $references, $isValueQuoted, $state);
                            if (null !== $anchorRef) {
                                $references[$anchorRef] = $value;
                                $state->anchorNodeCounts[$anchorRef] = $state->nodeCount - $nodeCount;
                            }
                            // Spec: Keys MUST be unique; first one wins.
                            // Parser cannot abort this mapping earlier, since lines
                            // are processed sequentially.
                            // But overwriting is allowed when a merge node is used in current block.
                            if ($isMergeKey) {
                                if (self::$objectForMap && $value instanceof \stdClass) {
                                    $value = (array) $value;
                                }

                                if (!\is_array($value)) {
                                    throw new ParseException('YAML merge keys used with a scalar value instead of an array.', self::$parsedLineNumber + 1, $mapping);
                                }

                                $output += $value;
                            } elseif ($allowOverwrite || !isset($output[$key])) {
                                if (null !== $tag && '' !== $tag) {
                                    $output[$key] = new TaggedValue($tag, $value);
                                } else {
                                    $output[$key] = $value;
                                }
                            } elseif (isset($output[$key])) {
                                throw new ParseException(\sprintf('Duplicate key "%s" detected.', $key), self::$parsedLineNumber + 1, $mapping);
                            }
                            --$i;
                    }
                    ++$i;

                    continue 2;
                }
            }

            throw new ParseException(\sprintf('Malformed inline YAML string: "%s".', $mapping), self::$parsedLineNumber + 1, null, self::$parsedFilename);
        } finally {
            $state->leaveNestingLevel();
        }
    }

    /**
     * Evaluates scalars and replaces magic values.
     *
     * @throws ParseException when object parsing support was disabled and the parser detected a PHP object or when a reference could not be resolved
     */
    private static function evaluateScalar(?ParserState $state, string $scalar, int $flags, array &$references = [], bool &$isQuotedString = false): mixed
    {
        $isQuotedString = false;
        $scalar = trim($scalar);

        if (str_starts_with($scalar, '*')) {
            $value = substr($scalar, 1);

            // remove comments
            if (Parser::preg_match('/(?<![ \t])[ \t]++#/', $value, $match, \PREG_OFFSET_CAPTURE)) {
                $value = substr($value, 0, $match[0][1]);
            }

            // an unquoted *
            if ('' === $value) {
                throw new ParseException('A reference must contain at least one character.', self::$parsedLineNumber + 1, $value, self::$parsedFilename);
            }

            if (!\array_key_exists($value, $references)) {
                throw new ParseException(\sprintf('Reference "%s" does not exist.', $value), self::$parsedLineNumber + 1, $value, self::$parsedFilename);
            }

            ($state ?? new ParserState())->countAlias($value, $references[$value], self::$parsedLineNumber + 1, null, self::$parsedFilename);

            return $references[$value];
        }

        $scalarLower = strtolower($scalar);

        switch (true) {
            case 'null' === $scalarLower:
            case '' === $scalar:
            case '~' === $scalar:
                return null;
            case 'true' === $scalarLower:
                return true;
            case 'false' === $scalarLower:
                return false;
            case '!' === $scalar[0]:
                // a tag can be separated from its value by several spaces or tabs
                $scalar = preg_replace('/^(![^ \t]*+)[ \t]++/', '$1 ', $scalar);

                switch (true) {
                    case '!!str' === $scalar:
                    case '!!binary' === $scalar:
                        return '';
                    case str_starts_with($scalar, '!!str '):
                        $s = substr($scalar, 6);
                        $i = 0;
                        $parsed = self::parseQuotedScalar($s, $i, $isQuotedString);

                        if (null !== $parsed && isset($s[$i])) {
                            throw new ParseException(\sprintf('Unexpected characters near "%s".', substr($s, $i)), self::$parsedLineNumber + 1, $scalar, self::$parsedFilename);
                        }

                        return $parsed ?? $s;
                    case str_starts_with($scalar, '! '):
                        return substr($scalar, 2);
                    case str_starts_with($scalar, '!php/object'):
                        if (self::$objectSupport) {
                            if (!isset($scalar[12])) {
                                throw new ParseException('Missing value for tag "!php/object".', self::$parsedLineNumber + 1, $scalar, self::$parsedFilename);
                            }

                            $i = 12;
                            $serialized = self::parseScalar($scalar, 0, null, $i);

                            if (isset($scalar[$i])) {
                                throw new ParseException(\sprintf('Unexpected characters near "%s".', substr($scalar, $i)), self::$parsedLineNumber + 1, $scalar, self::$parsedFilename);
                            }

                            if (!\is_scalar($serialized ?? '') && !$serialized instanceof \Stringable) {
                                throw new ParseException(\sprintf('The "!php/object" tag only supports a string value, got "%s".', get_debug_type($serialized)), self::$parsedLineNumber + 1, $scalar, self::$parsedFilename);
                            }

                            return unserialize((string) $serialized, ['allowed_classes' => true]);
                        }

                        if (self::$exceptionOnInvalidType) {
                            throw new ParseException('Object support when parsing a YAML file has been disabled.', self::$parsedLineNumber + 1, $scalar, self::$parsedFilename);
                        }

                        return null;
                    case str_starts_with($scalar, '!php/const'):
                        if (self::$constantSupport) {
                            if (!isset($scalar[11])) {
                                throw new ParseException('Missing value for tag "!php/const".', self::$parsedLineNumber + 1, $scalar, self::$parsedFilename);
                            }

                            $i = 11;
                            $const = self::parseScalar($scalar, 0, null, $i, false);

                            if (isset($scalar[$i])) {
                                throw new ParseException(\sprintf('Unexpected characters near "%s".', substr($scalar, $i)), self::$parsedLineNumber + 1, $scalar, self::$parsedFilename);
                            }

                            if (!\is_scalar($const ?? '') && !$const instanceof \Stringable) {
                                throw new ParseException(\sprintf('The "!php/const" tag only supports a string value, got "%s".', get_debug_type($const)), self::$parsedLineNumber + 1, $scalar, self::$parsedFilename);
                            }

                            $const = (string) $const;

                            if (\defined($const)) {
                                return \constant($const);
                            }

                            throw new ParseException(\sprintf('The constant "%s" is not defined.', $const), self::$parsedLineNumber + 1, $scalar, self::$parsedFilename);
                        }
                        if (self::$exceptionOnInvalidType) {
                            throw new ParseException(\sprintf('The string "%s" could not be parsed as a constant. Did you forget to pass the "Yaml::PARSE_CONSTANT" flag to the parser?', $scalar), self::$parsedLineNumber + 1, $scalar, self::$parsedFilename);
                        }

                        return null;
                    case str_starts_with($scalar, '!php/enum'):
                        if (self::$constantSupport) {
                            if (!isset($scalar[11])) {
                                throw new ParseException('Missing value for tag "!php/enum".', self::$parsedLineNumber + 1, $scalar, self::$parsedFilename);
                            }

                            $i = 10;
                            $enumName = self::parseScalar($scalar, 0, null, $i, false);

                            if (isset($scalar[$i])) {
                                throw new ParseException(\sprintf('Unexpected characters near "%s".', substr($scalar, $i)), self::$parsedLineNumber + 1, $scalar, self::$parsedFilename);
                            }

                            if (!\is_scalar($enumName ?? '') && !$enumName instanceof \Stringable) {
                                throw new ParseException(\sprintf('The "!php/enum" tag only supports a string value, got "%s".', get_debug_type($enumName)), self::$parsedLineNumber + 1, $scalar, self::$parsedFilename);
                            }

                            $enumName = (string) $enumName;
                            $useName = str_contains($enumName, '::');
                            $enum = $useName ? strstr($enumName, '::', true) : $enumName;

                            if (!enum_exists($enum)) {
                                throw new ParseException(\sprintf('The enum "%s" is not defined.', $enum), self::$parsedLineNumber + 1, $scalar, self::$parsedFilename);
                            }
                            if (!$useName) {
                                return $enum::cases();
                            }
                            if ($useValue = str_ends_with($enumName, '->value')) {
                                $enumName = substr($enumName, 0, -7);
                            }

                            if (!\defined($enumName)) {
                                throw new ParseException(\sprintf('The string "%s" is not the name of a valid enum.', $enumName), self::$parsedLineNumber + 1, $scalar, self::$parsedFilename);
                            }

                            $value = \constant($enumName);

                            if (!$useValue) {
                                return $value;
                            }
                            if (!$value instanceof \BackedEnum) {
                                throw new ParseException(\sprintf('The enum "%s" defines no value next to its name.', $enumName), self::$parsedLineNumber + 1, $scalar, self::$parsedFilename);
                            }

                            return $value->value;
                        }
                        if (self::$exceptionOnInvalidType) {
                            throw new ParseException(\sprintf('The string "%s" could not be parsed as an enum. Did you forget to pass the "Yaml::PARSE_CONSTANT" flag to the parser?', $scalar), self::$parsedLineNumber + 1, $scalar, self::$parsedFilename);
                        }

                        return null;
                    case '!!null' === $scalar:
                        return null;
                    case str_starts_with($scalar, '!!null '):
                        return self::resolveTaggedNull(self::parseTaggedValue($scalar, 7));
                    case str_starts_with($scalar, '!!bool '):
                        return self::resolveTaggedBool(self::parseTaggedValue($scalar, 7));
                    case str_starts_with($scalar, '!!int '):
                        return self::resolveTaggedInt(self::parseTaggedValue($scalar, 6));
                    case str_starts_with($scalar, '!!float '):
                        return self::resolveTaggedFloat(self::parseTaggedValue($scalar, 8));
                    case str_starts_with($scalar, '!!binary '):
                        return self::evaluateBinaryScalar(substr($scalar, 9));
                }

                throw new ParseException(\sprintf('The string "%s" could not be parsed as it uses an unsupported built-in tag.', $scalar), self::$parsedLineNumber, $scalar, self::$parsedFilename);
            case preg_match('/^(?:\+|-)?0o(?P<value>[0-7_]++)$/', $scalar, $matches):
                $value = str_replace('_', '', $matches['value']);

                if ('-' === $scalar[0]) {
                    return -octdec($value);
                }

                return octdec($value);
            case \in_array($scalar[0], ['+', '-', '.'], true) || is_numeric($scalar[0]):
                if (Parser::preg_match('{^[+-]?[0-9][0-9_]*+$}', $scalar)) {
                    $scalar = str_replace('_', '', $scalar);

                    if ('+' === $scalar[0]) {
                        $scalar = substr($scalar, 1);
                    }
                }

                switch (true) {
                    case ctype_digit($scalar):
                    case '-' === $scalar[0] && ctype_digit(substr($scalar, 1)):
                        if ($scalar < \PHP_INT_MIN || \PHP_INT_MAX < $scalar) {
                            return $scalar;
                        }

                        $cast = (int) $scalar;

                        return ($scalar === (string) $cast) ? $cast : $scalar;
                    case is_numeric($scalar):
                    case Parser::preg_match(self::getHexRegex(), $scalar):
                        $scalar = str_replace('_', '', $scalar);

                        return '0x' === $scalar[0].$scalar[1] ? hexdec($scalar) : (float) $scalar;
                    case '.inf' === $scalarLower:
                    case \in_array($scalar, self::POSITIVE_INFINITY_WITH_SIGN, true):
                        return -log(0);
                    case '.nan' === $scalarLower:
                        return \NAN;
                    case '-.inf' === $scalarLower:
                        return log(0);
                    case Parser::preg_match('/^(-|\+)?[0-9][0-9_]*+(\.[0-9_]++)?$/', $scalar):
                        return (float) str_replace('_', '', $scalar);
                    case Parser::preg_match(self::getTimestampRegex(), $scalar):
                        if (Yaml::PARSE_DATETIME_AS_STRING & $flags) {
                            return $scalar;
                        }

                        try {
                            // When no timezone is provided in the parsed date, YAML spec says we must assume UTC.
                            $time = new \DateTimeImmutable($scalar, new \DateTimeZone('UTC'));
                        } catch (\Exception $e) {
                            // Some dates accepted by the regex are not valid dates.
                            throw new ParseException(\sprintf('The date "%s" could not be parsed as it is an invalid date.', $scalar), self::$parsedLineNumber + 1, $scalar, self::$parsedFilename, $e);
                        }

                        if (Yaml::PARSE_DATETIME & $flags) {
                            return $time;
                        }

                        if ('' !== rtrim($time->format('u'), '0')) {
                            return $time->format('U') + $time->format('u') / 1e6;
                        }

                        try {
                            if (false !== $scalar = $time->getTimestamp()) {
                                return $scalar;
                            }
                        } catch (\DateRangeError|\ValueError) {
                            // no-op
                        }

                        return $time->format('U');
                }
        }

        return (string) $scalar;
    }

    private static function parseAnchor(string $value, int &$i): ?string
    {
        if (!isset($value[$i]) || '&' !== $value[$i]) {
            return null;
        }

        if (!Parser::preg_match('/&(?P<ref>[^ \t,\[\]\{\}\n]++)\s*+/A', $value, $matches, 0, $i)) {
            return null;
        }

        $i += \strlen($matches[0]);

        return $matches['ref'];
    }

    private static function parseTag(string $value, int &$i, int $flags): ?string
    {
        if (!isset($value[$i]) || '!' !== $value[$i]) {
            return null;
        }

        $tagLength = strcspn($value, " \t\n[]{},", $i + 1);
        $tag = substr($value, $i + 1, $tagLength);

        $nextOffset = $i + $tagLength + 1;
        $nextOffset += strspn($value, " \t", $nextOffset);

        if ('' === $tag && (!isset($value[$nextOffset]) || \in_array($value[$nextOffset], [']', '}', ','], true))) {
            throw new ParseException('Using the unquoted scalar value "!" is not supported. You must quote it.', self::$parsedLineNumber + 1, $value, self::$parsedFilename);
        }

        // Is followed by a scalar and is a built-in tag
        if ('' !== $tag && (!isset($value[$nextOffset]) || !\in_array($value[$nextOffset], ['[', '{'], true)) && ('!' === $tag[0] || \in_array($tag, ['str', 'php/const', 'php/enum', 'php/object'], true))) {
            // Manage in {@link self::evaluateScalar()}
            return null;
        }

        $i = $nextOffset;

        // Built-in tags
        if ('' !== $tag && '!' === $tag[0]) {
            throw new ParseException(\sprintf('The built-in tag "!%s" is not implemented.', $tag), self::$parsedLineNumber + 1, $value, self::$parsedFilename);
        }

        if ('' === $tag || Yaml::PARSE_CUSTOM_TAGS & $flags) {
            return $tag;
        }

        throw new ParseException(\sprintf('Tags support is not enabled. Enable the "Yaml::PARSE_CUSTOM_TAGS" flag to use "!%s".', $tag), self::$parsedLineNumber + 1, $value, self::$parsedFilename);
    }

    public static function evaluateBinaryScalar(string $scalar): string
    {
        $parsedBinaryData = preg_replace('/\s/', '', $scalar);

        if (\in_array($parsedBinaryData[0] ?? '', ['"', "'"], true)) {
            $quotedBinaryData = $parsedBinaryData;
            $i = 0;
            $parsedBinaryData = self::parseQuotedScalar($quotedBinaryData, $i);

            if (isset($quotedBinaryData[$i])) {
                throw new ParseException(\sprintf('Unexpected characters near "%s".', substr($quotedBinaryData, $i)), self::$parsedLineNumber + 1, $scalar, self::$parsedFilename);
            }
        }

        if ('' === $parsedBinaryData) {
            return '';
        }

        if (0 !== (\strlen($parsedBinaryData) % 4)) {
            throw new ParseException(\sprintf('The normalized base64 encoded data (data without whitespace characters) length must be a multiple of four (%d bytes given).', \strlen($parsedBinaryData)), self::$parsedLineNumber + 1, $scalar, self::$parsedFilename);
        }

        if (!Parser::preg_match('#^[A-Z0-9+/]+={0,2}$#i', $parsedBinaryData)) {
            throw new ParseException(\sprintf('The base64 encoded data (%s) contains invalid characters.', $parsedBinaryData), self::$parsedLineNumber + 1, $scalar, self::$parsedFilename);
        }

        return base64_decode($parsedBinaryData, true);
    }

    /**
     * Resolves a scalar tagged with a built-in tag, such as the content of a tagged block scalar.
     */
    public static function evaluateTaggedScalar(string $tag, string $value): mixed
    {
        return match ($tag) {
            '!!str' => $value,
            '!!binary' => self::evaluateBinaryScalar($value),
            '!!null' => self::resolveTaggedNull($value),
            '!!bool' => self::resolveTaggedBool($value),
            '!!int' => self::resolveTaggedInt($value),
            '!!float' => self::resolveTaggedFloat($value),
            default => throw new ParseException(\sprintf('The built-in tag "%s" is not implemented.', $tag), self::$parsedLineNumber + 1, $value, self::$parsedFilename),
        };
    }

    private static function isBinaryString(string $value): bool
    {
        return !preg_match('//u', $value) || preg_match('/[^\x00\x07-\x0d\x1B\x20-\xff]/', $value);
    }

    /**
     * Gets a regex that matches a YAML date.
     *
     * @see http://www.yaml.org/spec/1.2/spec.html#id2761573
     */
    private static function getTimestampRegex(): string
    {
        return <<<EOF
                    ~^
                    (?P<year>[0-9][0-9][0-9][0-9])
                    -(?P<month>[0-9][0-9]?)
                    -(?P<day>[0-9][0-9]?)
                    (?:(?:[Tt]|[ \t]+)
                    (?P<hour>[0-9][0-9]?)
                    :(?P<minute>[0-9][0-9])
                    :(?P<second>[0-9][0-9])
                    (?:\.(?P<fraction>[0-9]*+))?
                    (?:[ \t]*(?P<tz>Z|(?P<tz_sign>[-+])(?P<tz_hour>[0-9][0-9]?)
                    (?::(?P<tz_minute>[0-9][0-9]))?))?)?
                    $~x
            EOF;
    }

    /**
     * Gets a regex that matches a YAML number in hexadecimal notation.
     */
    private static function getHexRegex(): string
    {
        return '~^0x[0-9a-fA-F_]++$~';
    }

    /**
     * Strips a built-in tag and unquotes the value it applies to.
     *
     * A tag applies to the content of the scalar, so "!!int 1" and "!!int \"1\"" both give the integer 1.
     *
     * @throws ParseException When anything follows the closing quote
     */
    private static function parseTaggedValue(string $scalar, int $offset): string
    {
        $value = substr($scalar, $offset);
        $i = 0;

        if (null === $unquoted = self::parseQuotedScalar($value, $i)) {
            return $value;
        }

        if ($i !== \strlen($value)) {
            throw new ParseException(\sprintf('Unexpected characters near "%s".', substr($value, $i)), self::$parsedLineNumber + 1, $scalar, self::$parsedFilename);
        }

        return $unquoted;
    }

    /**
     * @see https://yaml.org/spec/1.2.2/#10211-null
     */
    private static function resolveTaggedNull(string $value): null
    {
        if (\in_array($value, ['', '~', 'null', 'Null', 'NULL'], true)) {
            return null;
        }

        throw self::createInvalidTagValueException('!!null', $value);
    }

    /**
     * @see https://yaml.org/spec/1.2.2/#10212-boolean
     */
    private static function resolveTaggedBool(string $value): bool
    {
        return match ($value) {
            'true', 'True', 'TRUE' => true,
            'false', 'False', 'FALSE' => false,
            default => throw self::createInvalidTagValueException('!!bool', $value),
        };
    }

    /**
     * @see https://yaml.org/spec/1.2.2/#10213-integer
     */
    private static function resolveTaggedInt(string $value): int
    {
        if (Parser::preg_match('~^0o[0-7]++$~', $value)) {
            $int = octdec(substr($value, 2));
        } elseif (Parser::preg_match('~^0x[0-9a-fA-F]++$~', $value)) {
            $int = hexdec(substr($value, 2));
        } elseif (Parser::preg_match('~^[+-]?[0-9]++$~', $value)) {
            $int = $value < \PHP_INT_MIN || \PHP_INT_MAX < $value ? \INF : (int) $value;
        } else {
            throw self::createInvalidTagValueException('!!int', $value);
        }

        // octdec() and hexdec() return a float when the value overflows
        if (!\is_int($int)) {
            throw new ParseException(\sprintf('The integer "%s" is out of range.', $value), self::$parsedLineNumber + 1, $value, self::$parsedFilename);
        }

        return $int;
    }

    /**
     * @see https://yaml.org/spec/1.2.2/#10214-floating-point
     */
    private static function resolveTaggedFloat(string $value): float
    {
        if (Parser::preg_match('~^[+-]?(?:\.[0-9]++|[0-9]++(?:\.[0-9]*+)?)(?:[eE][+-]?[0-9]++)?$~', $value)) {
            return (float) $value;
        }

        return match ($value) {
            '.inf', '.Inf', '.INF', '+.inf', '+.Inf', '+.INF' => \INF,
            '-.inf', '-.Inf', '-.INF' => -\INF,
            '.nan', '.NaN', '.NAN' => \NAN,
            default => throw self::createInvalidTagValueException('!!float', $value),
        };
    }

    private static function createInvalidTagValueException(string $tag, string $value): ParseException
    {
        return new ParseException(\sprintf('The value "%s" is not a valid "%s" value.', $value, $tag), self::$parsedLineNumber + 1, $value, self::$parsedFilename);
    }

    private static function shouldEvaluateTaggedScalar(string $tag, string $firstChar): bool
    {
        // A tag without a value holds an empty string. Do not resolve a second tag or an alias.
        return '' !== $tag && !\in_array($firstChar, [',', ']', '}', "\n", '!', '*'], true);
    }
}
