<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\JsonPath;

use Psr\Container\ContainerInterface;
use Symfony\Component\JsonPath\Exception\InvalidArgumentException;
use Symfony\Component\JsonPath\Exception\InvalidJsonPathException;
use Symfony\Component\JsonPath\Exception\InvalidJsonStringInputException;
use Symfony\Component\JsonPath\Exception\JsonCrawlerException;
use Symfony\Component\JsonPath\Tokenizer\JsonPathToken;
use Symfony\Component\JsonPath\Tokenizer\JsonPathTokenizer;
use Symfony\Component\JsonPath\Tokenizer\TokenType;
use Symfony\Component\JsonStreamer\Exception\UnexpectedValueException;
use Symfony\Component\JsonStreamer\Read\Splitter;
use Symfony\Contracts\Service\ServiceProviderInterface;

/**
 * Crawls a JSON document using a JSON Path as described in the RFC 9535.
 *
 * @see https://datatracker.ietf.org/doc/html/rfc9535
 *
 * @author Alexandre Daubois <alex.daubois@gmail.com>
 */
final class JsonCrawler implements JsonCrawlerInterface
{
    private const REGEX_BACKTRACK_LIMIT = 10000;
    private const REGEX_WORK_BUDGET = 300_000_000;
    private const REGEX_WORK_PER_CALL = 1000;
    private const REGEX_WORK_PER_BYTE = 16;
    private const REGEX_WORK_ESCALATION = 8;

    private const NODE_BUDGET = 100_000;
    private const NODE_BUDGET_PER_VALUE = 32;
    private const QUERY_BYTES_PER_NODE = 4;
    private const NODES_PER_ARRAY_COPY = 8;

    private const MAX_QUERY_LENGTH = 100_000;
    private const MAX_FILTER_EXPRESSION_LENGTH = 10000;
    private const MAX_FILTER_EXPRESSION_DEPTH = 100;
    private const MAX_PARSED_FILTER_EXPRESSIONS = 64;

    /**
     * Comparison operators and their corresponding lengths.
     */
    private const COMPARISON_OPERATORS = [
        '!=' => 2,
        '==' => 2,
        '>=' => 2,
        '<=' => 2,
        '>' => 1,
        '<' => 1,
    ];

    private int $regexBudget = self::REGEX_WORK_BUDGET;

    /**
     * How many more nodes the current find() call may visit, see self::chargeNodeBudget().
     */
    private int $nodeBudget = self::NODE_BUDGET;

    /**
     * The data decoded by the current find() call whose values do not count in $nodeBudget yet.
     *
     * @var list<mixed>
     */
    private array $uncountedData = [];

    private string $query = '';

    /**
     * Filter expressions parsed so far, so that a filter applied to many nodes is parsed once.
     *
     * @var array<string, array>
     */
    private array $parsedFilterExpressions = [];

    /**
     * The whole input, decoded at most once per find() call and wrapped in a list to tell a null document apart.
     *
     * @var list<mixed>
     */
    private array $document = [];

    /**
     * The first node and the number of nodes each absolute query of a filter selects, or the error it raised,
     * computed once per find() call since they do not depend on the node being filtered.
     *
     * @var array<string, array{mixed, int}|JsonCrawlerException>
     */
    private array $absoluteQueries = [];

    /**
     * The tokens of the queries relative to the node being filtered, computed once per find() call.
     *
     * @var array<string, JsonPathToken[]>
     */
    private array $relativeQueries = [];

    /**
     * @var array<array-key, string|int|false> A single quoted name, an index or false for other selectors
     */
    private array $selectors = [];

    /**
     * The results of the filter operands that do not refer to the node being filtered, computed once per find() call.
     *
     * @var array<string, bool>
     */
    private array $operandResults = [];

    /**
     * The values of the parts of filter operands that do not refer to the node being filtered, computed once per
     * find() call, except arrays.
     *
     * @var array<string, mixed>
     */
    private array $scalarResults = [];

    /**
     * The lengths of the strings and objects passed to length(), and the regular expressions of match() and search()
     * once transformed, by value, so that a node visited several times does not cost its size each time.
     *
     * @var array{lengths: array<int|string, int>, sizes: array<int, int>, match: array<string, string>, search: array<string, string>, invalid: array<string, true>}
     */
    private array $valueResults = ['lengths' => [], 'sizes' => [], 'match' => [], 'search' => [], 'invalid' => []];

    /**
     * @param resource|string                                                                        $raw
     * @param ContainerInterface|ServiceProviderInterface<callable(mixed ...$arguments): mixed>|null $functionsProvider
     * @param array<string, array{arity?: int|null, return_type?: FunctionReturnType|null}>          $functionsMetadata
     */
    public function __construct(
        private readonly mixed $raw,
        private readonly ?ContainerInterface $functionsProvider = null,
        private readonly array $functionsMetadata = [],
    ) {
        if (!\is_string($raw) && !\is_resource($raw)) {
            throw new InvalidArgumentException(\sprintf('Expected string or resource, got "%s".', get_debug_type($raw)));
        }
    }

    public function find(string|JsonPath $query): array
    {
        $this->regexBudget = self::REGEX_WORK_BUDGET;
        $this->nodeBudget = self::NODE_BUDGET;

        if (\strlen($this->query = (string) $query) > self::MAX_QUERY_LENGTH) {
            throw new JsonCrawlerException($this->query, \sprintf('the query is longer than %d bytes', self::MAX_QUERY_LENGTH));
        }

        try {
            return $this->normalizeStorage($this->evaluate(\is_string($query) ? new JsonPath($query) : $query));
        } finally {
            $this->document = $this->absoluteQueries = $this->relativeQueries = $this->selectors = $this->uncountedData = $this->operandResults = $this->scalarResults = [];
            $this->valueResults = ['lengths' => [], 'sizes' => [], 'match' => [], 'search' => [], 'invalid' => []];

            if (self::MAX_PARSED_FILTER_EXPRESSIONS < \count($this->parsedFilterExpressions)) {
                $this->parsedFilterExpressions = [];
            }
        }
    }

    /**
     * @param bool $wholeDocument Whether to evaluate the query on the whole decoded document instead of reading
     *                            the smallest part of a stream it needs
     */
    private function evaluate(JsonPath $query, bool $wholeDocument = false): array
    {
        try {
            $this->validateBrackets($tokens = JsonPathTokenizer::tokenize($query));

            if ($wholeDocument || !\is_resource($this->raw)) {
                return $this->evaluateTokensOnDecodedData($tokens, $this->getDocument());
            }

            if (!class_exists(Splitter::class)) {
                throw new \LogicException('The JsonStreamer package is required to evaluate a path against a resource. Try running "composer require symfony/json-streamer".');
            }

            try {
                $simplified = JsonPathUtils::findSmallestDeserializableStringAndPath($tokens, $this->raw);

                $tokens = $simplified['tokens'];
                $json = $simplified['json'];

                if (!$json) {
                    throw new \LogicException(); // fallback to reading the entire stream
                }
            } catch (\LogicException|UnexpectedValueException) {
                return $this->evaluateTokensOnDecodedData(JsonPathTokenizer::tokenize($query), $this->getDocument());
            }

            try {
                $data = json_decode($json, false, 512, \JSON_THROW_ON_ERROR);
            } catch (\JsonException) {
                // either the document is invalid, or JsonStreamer < 8.2 split an object as a list
                return $this->evaluateTokensOnDecodedData(JsonPathTokenizer::tokenize($query), $this->getDocument());
            }

            $this->uncountedData[] = $data;

            return $this->evaluateTokensOnDecodedData($tokens, $data);
        } catch (InvalidArgumentException $e) {
            throw $e;
        } catch (InvalidJsonPathException $e) {
            throw new JsonCrawlerException($query, rtrim($e->getMessage(), '.'), previous: $e);
        }
    }

    private function getDocument(): mixed
    {
        if ($this->document) {
            return $this->document[0];
        }

        if (\is_resource($json = $this->raw)) {
            if (0 !== ftell($this->raw)) {
                rewind($this->raw);
            }

            if (false === $json = stream_get_contents($this->raw)) {
                throw new \RuntimeException('Failed to read from resource stream.');
            }
        }

        try {
            $this->document = [json_decode($json, false, 512, \JSON_THROW_ON_ERROR)];
        } catch (\JsonException $e) {
            throw new InvalidJsonStringInputException($e->getMessage(), $e);
        }

        $this->uncountedData[] = $this->document[0];

        return $this->document[0];
    }

    /**
     * @return array{mixed, int} The first node the query selects, or null, and the number of nodes it selects
     */
    private function evaluateAbsoluteQuery(string $expr): array
    {
        if (isset($this->absoluteQueries[$expr])) {
            if ($this->absoluteQueries[$expr] instanceof JsonCrawlerException) {
                throw $this->absoluteQueries[$expr];
            }

            return $this->absoluteQueries[$expr];
        }

        try {
            $nodes = $this->evaluate(new JsonPath($expr), true);
        } catch (JsonCrawlerException $e) {
            throw $this->absoluteQueries[$expr] = $e;
        }

        return $this->absoluteQueries[$expr] = [$nodes[0] ?? null, \count($nodes)];
    }

    /**
     * @param string $expr A query starting with "@"
     */
    private function evaluateRelativeQuery(string $expr, mixed $context): array
    {
        if (!$this->isArrayOrObject($context)) {
            return [];
        }

        return $this->evaluateTokensOnDecodedData($this->tokenizeRelativeQuery($expr), $context);
    }

    /**
     * @return JsonPathToken[]
     */
    private function tokenizeRelativeQuery(string $expr): array
    {
        return $this->relativeQueries[$expr] ??= JsonPathTokenizer::tokenize(new JsonPath('$'.substr($expr, 1)));
    }

    /**
     * Counts the values in a decoded container and in its descendants, like count() does with COUNT_RECURSIVE.
     */
    private function countNestedValues(array|\stdClass $container): int
    {
        $count = 0;

        foreach ($container as $value) {
            $count += $this->isArrayOrObject($value) ? 1 + $this->countNestedValues($value) : 1;
        }

        return $count;
    }

    private function evaluateTokensOnDecodedData(array $tokens, mixed $data): array
    {
        $current = [$data];

        for ($i = 0, $n = \count($tokens); $i < $n; ++$i) {
            $token = $tokens[$i];
            $next = [];

            if (TokenType::Recursive === $token->type && TokenType::Name === ($tokens[$i + 1]->type ?? null) && '*' !== $tokens[$i + 1]->value) {
                // Select the member during descent instead of materializing every container.
                $name = $tokens[++$i]->value;
                // Charge one visit per container plus the name selector's cost, even on a miss.
                $cost = 1 + intdiv(\strlen($name), self::QUERY_BYTES_PER_NODE);
                foreach ($current as $value) {
                    $this->evaluateRecursive($value, $next, $name, $cost);
                }

                $current = $next;

                continue;
            }

            foreach ($current as $value) {
                array_push($next, ...$this->evaluateToken($token, $value));
            }

            $current = $next;
        }

        return $current;
    }

    private function evaluateToken(JsonPathToken $token, mixed $value): array
    {
        $nodes = match ($token->type) {
            TokenType::Name => $this->evaluateName($token->value, $value),
            TokenType::Bracket => $this->evaluateBracket($token->value, $value),
            TokenType::Recursive => $this->evaluateRecursive($value),
        };

        $this->chargeNodeBudget(\count($nodes) + intdiv(\strlen($token->value), self::QUERY_BYTES_PER_NODE));

        return $nodes;
    }

    private function evaluateName(string $name, mixed $value): array
    {
        if (!$this->isArrayOrObject($value)) {
            return [];
        }

        if ('*' === $name) {
            return array_values((array) $value);
        }

        return $this->getValueIfKeyExists($value, $name);
    }

    private static function parseSingleSelector(string $expr): string|int|false
    {
        if (preg_match('/^-?\d+$/', $expr)) {
            if (JsonPathUtils::hasLeadingZero($expr) || JsonPathUtils::isIntegerOverflow($expr) || '-0' === $expr) {
                throw new JsonCrawlerException($expr, 'invalid index selector');
            }

            return (int) $expr;
        }

        if (preg_match('/^([\'"])((?:(?!\1)[^\\\\]|\\\\.)*+)\1$/', $expr, $matches)) {
            return JsonPathUtils::unescapeString($matches[2], $matches[1]);
        }

        return false;
    }

    private function evaluateBracket(string $expr, mixed $value): array
    {
        if (!$this->isArrayOrObject($value)) {
            return [];
        }

        $this->chargeNodeBudget(\count((array) $value));

        if (str_contains($expr, ',') && (str_starts_with($trimmed = trim($expr), ',') || str_ends_with($trimmed, ','))) {
            throw new JsonCrawlerException($expr, 'Expression cannot have leading or trailing commas');
        }

        if ('*' === $expr = JsonPathUtils::normalizeWhitespace($expr)) {
            return array_values((array) $value);
        }

        $selector = str_starts_with($expr, '?') ? false : ($this->selectors[$expr] ??= self::parseSingleSelector($expr));
        if (\is_string($selector)) {
            return \is_array($value) ? [] : $this->getValueIfKeyExists($value, $selector);
        }

        if (\is_int($selector)) {
            if (!\is_array($value)) {
                return [];
            }

            $index = $selector < 0 ? \count($value) + $selector : $selector;

            return \array_key_exists($index, $value) ? [$value[$index]] : [];
        }

        // start and end index
        if (preg_match('/^-?\d+(?:\s*,\s*-?\d+)*$/', $expr)) {
            foreach (explode(',', $expr) as $exprPart) {
                if (JsonPathUtils::hasLeadingZero($exprPart = trim($exprPart)) || JsonPathUtils::isIntegerOverflow($exprPart) || '-0' === $exprPart) {
                    throw new JsonCrawlerException($expr, 'invalid index selector');
                }
            }

            // numeric indices only work on lists
            if (!\is_array($value)) {
                return [];
            }

            $result = [];
            foreach (explode(',', $expr) as $index) {
                $index = (int) trim($index);
                if ($index < 0) {
                    $index = \count($value) + $index;
                }
                if (\array_key_exists($index, $value)) {
                    $result[] = $value[$index];
                }
            }

            return $result;
        }

        if (preg_match('/^((?:-?\d++)?)\s*+:\s*+((?:-?\d++)?)(?:\s*+:\s*+((?:-?\d++)?))?$/', $expr, $matches)) {
            $startStr = trim($matches[1]);
            $endStr = trim($matches[2]);
            $stepStr = trim($matches[3] ?? '1');

            if (
                JsonPathUtils::hasLeadingZero($startStr)
                || JsonPathUtils::hasLeadingZero($endStr)
                || JsonPathUtils::hasLeadingZero($stepStr)
            ) {
                throw new JsonCrawlerException($expr, 'slice selector numbers cannot have leading zeros');
            }

            if ('-0' === $startStr || '-0' === $endStr || '-0' === $stepStr) {
                throw new JsonCrawlerException($expr, 'slice selector cannot contain negative zero');
            }

            if (
                JsonPathUtils::isIntegerOverflow($startStr)
                || JsonPathUtils::isIntegerOverflow($endStr)
                || JsonPathUtils::isIntegerOverflow($stepStr)
            ) {
                throw new JsonCrawlerException($expr, 'slice selector integer overflow');
            }

            if (!\is_array($value) || !array_is_list($value)) {
                return [];
            }

            $length = \count($value);
            $start = '' !== $startStr ? (int) $startStr : null;
            $end = '' !== $endStr ? (int) $endStr : null;
            $step = '' !== $stepStr ? (int) $stepStr : 1;

            if (0 === $step) {
                return [];
            }

            if (null === $start) {
                $start = $step > 0 ? 0 : $length - 1;
            } else {
                if ($start < 0) {
                    $start = $length + $start;
                }

                if (0 < $step && $start >= $length) {
                    return [];
                }

                $start = max(0 < $step ? 0 : -1, min($start, $length - 1));
            }

            if (null === $end) {
                $end = $step > 0 ? $length : -1;
            } else {
                if ($end < 0) {
                    $end = $length + $end;
                }
                if ($step > 0) {
                    $end = max(0, min($end, $length));
                } else {
                    $end = max(-1, min($end, $length - 1));
                }
            }

            $result = [];
            for ($i = $start; $step > 0 ? $i < $end : $i > $end; $i += $step) {
                if (\array_key_exists($i, $value)) {
                    $result[] = $value[$i];
                }
            }

            return $result;
        }

        // comma-separated expressions with at least one filter (e.g. "?@.a,?@.b", "?@.a,1", "1,?@.a=='b',1:")
        if (str_contains($expr, ',') && str_contains($expr, '?') && $this->isValidMixedBracketExpression($expr)) {
            $parts = JsonPathUtils::parseCommaSeparatedValues($expr);
            $result = [];
            foreach ($parts as $part) {
                $part = trim($part);

                if (preg_match('/^\?(.*)$/', $part, $matches)) {
                    array_push($result, ...$this->evaluateFilter($this->getParsedFilterExpression(trim($matches[1])), $value));

                    continue;
                }

                array_push($result, ...$this->evaluateBracket($part, $value));
            }

            return $result;
        }

        if (str_starts_with($expr, '?')) {
            return $this->evaluateFilter($this->prepareFilter($expr), $value);
        }

        // comma-separated values, e.g. `['key1', 'key2', 123]` or `[0, 1, 'key']`
        if (str_contains($expr, ',')) {
            $parts = JsonPathUtils::parseCommaSeparatedValues($expr);

            if (\in_array('', $parts, true)) {
                throw new JsonCrawlerException($expr, 'Expression cannot have empty selectors');
            }

            $result = [];

            foreach ($parts as $part) {
                $part = trim($part);

                if ('*' === $part) {
                    $this->chargeNodeBudget(\count((array) $value));
                    array_push($result, ...array_values((array) $value));
                } elseif (preg_match('/^([\'"])((?:(?!\1)[^\\\\]|\\\\.)*+)\1$/', $part, $matches)) {
                    $key = JsonPathUtils::unescapeString($matches[2], $matches[1]);

                    if ($value instanceof \stdClass) {
                        array_push($result, ...$this->getValueIfKeyExists($value, $key));
                    }
                } elseif (preg_match('/^-?\d+$/', $part)) {
                    if (JsonPathUtils::hasLeadingZero($part) || JsonPathUtils::isIntegerOverflow($part) || '-0' === $part) {
                        throw new JsonCrawlerException($part, 'invalid index selector');
                    }

                    if (!\is_array($value)) {
                        continue;
                    }

                    $index = (int) $part;
                    if ($index < 0) {
                        $index = \count($value) + $index;
                    }

                    if (\array_key_exists($index, $value)) {
                        $result[] = $value[$index];
                    }
                } elseif (str_starts_with($part, '?') || preg_match('/^(-?\d*+)\s*+:\s*+(-?\d*+)(?:\s*+:\s*+(-?\d*+))?$/', $part)) {
                    // slices, and filters listed next to an invalid selector
                    array_push($result, ...$this->evaluateBracket($part, $value));
                } else {
                    throw new InvalidJsonPathException(\sprintf('Unsupported bracket expression "%s".', $part));
                }
            }

            return $result;
        }

        throw new InvalidJsonPathException(\sprintf('Unsupported bracket expression "%s".', $expr));
    }

    private function prepareFilter(string $expr): array
    {
        $filterExpr = trim(substr($expr, 1));

        // is it a function call?
        if (preg_match('/^(\w+)\s*\([^()]*\)\s*([<>=!]+.*)?$/', $filterExpr)) {
            $filterExpr = "($filterExpr)";
        }

        $needsParentheses = true;
        if (null !== $unwrapped = self::unwrapParentheses($filterExpr)) {
            $needsParentheses = false;
            $filterExpr = $unwrapped;
        }

        if ('' === $filterExpr) {
            throw new JsonCrawlerException($expr, 'empty expressions are not allowed');
        }

        if ($needsParentheses && !str_starts_with($filterExpr, '(')) {
            $filterExpr = "($filterExpr)";
        }

        return $this->getParsedFilterExpression($filterExpr);
    }

    /**
     * @param array $expr An expression parsed by self::parseFilterExpression()
     */
    private function evaluateFilter(array $expr, mixed $value): array
    {
        if (!$this->isArrayOrObject($value)) {
            return [];
        }

        $result = [];
        foreach ($value as $item) {
            if ($this->evaluateFilterExpression($expr, $item)) {
                $result[] = $item;
            }
        }

        return $result;
    }

    private function getParsedFilterExpression(string $expr): array
    {
        if (!isset($this->parsedFilterExpressions[$expr])) {
            $this->validateFilterExpression($expr);
            $this->parsedFilterExpressions[$expr] = $this->parseFilterExpression($expr);
        }

        return $this->parsedFilterExpressions[$expr];
    }

    /**
     * Splits a filter expression into a tree of logical operations, leaving the operands as they
     * are. Everything this does depends on the expression only, never on the node being filtered.
     */
    private function parseFilterExpression(string $expr, int $depth = 0): array
    {
        $expr = JsonPathUtils::normalizeWhitespace($expr);

        if ($depth > self::MAX_FILTER_EXPRESSION_DEPTH || \strlen($expr) > self::MAX_FILTER_EXPRESSION_LENGTH) {
            // reported when the node is reached, so that a branch that is never evaluated stays silent
            return ['type' => 'too-complex', 'operand' => $expr];
        }

        $expr = $this->stripWrappingParentheses($expr);

        // logical operators bind less tightly than the negation
        if ($logicalOp = $this->findRightmostLogicalOperator($expr)) {
            return [
                'type' => '||' === $logicalOp['operator'] ? 'or' : 'and',
                'left' => $this->parseFilterExpression(trim(substr($expr, 0, $logicalOp['position'])), $depth + 1),
                'right' => $this->parseFilterExpression(trim(substr($expr, $logicalOp['position'] + \strlen($logicalOp['operator']))), $depth + 1),
            ];
        }

        if (str_starts_with($expr, '!')) {
            return ['type' => 'not', 'operand' => $this->parseFilterExpression(trim(substr($expr, 1)), $depth + 1)];
        }

        foreach (self::COMPARISON_OPERATORS as $op => $_) {
            if (str_contains($expr, $op) && false !== $opPos = $this->findOperatorPosition($expr, $op)) {
                return ['type' => 'operand', 'operand' => $expr, 'operator' => $op, 'position' => $opPos];
            }
        }

        return ['type' => 'operand', 'operand' => $expr];
    }

    /**
     * @param array $expr An expression parsed by self::parseFilterExpression()
     */
    private function evaluateFilterExpression(array $expr, mixed $context): bool
    {
        $this->chargeNodeBudget(1);

        return match ($expr['type']) {
            'and' => $this->evaluateFilterExpression($expr['left'], $context) && $this->evaluateFilterExpression($expr['right'], $context),
            'or' => $this->evaluateFilterExpression($expr['left'], $context) || $this->evaluateFilterExpression($expr['right'], $context),
            'not' => !$this->evaluateFilterExpression($expr['operand'], $context),
            'too-complex' => throw new JsonCrawlerException($expr['operand'], 'filter expression is too long or too deeply nested'),
            default => str_contains($expr['operand'], '@')
                ? $this->evaluateFilterOperand($expr, $context)
                : ($this->operandResults[$expr['operand']] ??= $this->evaluateFilterOperand($expr, $context)),
        };
    }

    private function evaluateFilterOperand(array $operand, mixed $context): bool
    {
        $expr = $operand['operand'];
        $this->chargeNodeBudget(1 + intdiv(\strlen($expr), self::QUERY_BYTES_PER_NODE));

        if (isset($operand['operator'])) {
            $op = $operand['operator'];
            $left = trim(substr($expr, 0, $operand['position']));
            $leftValue = $this->evaluateScalar($left, $context);
            $right = trim(substr($expr, $operand['position'] + self::COMPARISON_OPERATORS[$op]));

            // a value equals itself, however large it is
            if ($left === $right && ('==' === $op || '!=' === $op)) {
                return '==' === $op;
            }

            return $this->compare($leftValue, $this->evaluateScalar($right, $context), $op);
        }

        if ('@' === $expr || '$' === $expr) {
            return true;
        }

        if (str_starts_with($expr, '$')) {
            try {
                return 0 < $this->evaluateAbsoluteQuery($expr)[1];
            } catch (JsonCrawlerException $e) {
                if (0 > $this->regexBudget || 0 > $this->nodeBudget) {
                    throw $e;
                }

                return false;
            }
        }

        if (str_starts_with($expr, '@')) {
            return (bool) $this->evaluateRelativeQuery($expr, $context);
        }

        // function calls
        if (preg_match('/^(\w++)\s*+\((.*)\)$/', $expr, $matches)) {
            $functionName = trim($matches[1]);
            if (!isset(JsonPathTokenizer::RFC9535_FUNCTION_ARITY[$functionName]) && !$this->functionsProvider?->has($functionName)) {
                throw new JsonCrawlerException($expr, \sprintf('invalid function "%s"', $functionName));
            }

            $this->validateFunctionTestReturnType($expr);

            $functionResult = $this->evaluateFunction($functionName, $matches[2], $context);

            return is_numeric($functionResult) ? $functionResult > 0 : (bool) $functionResult;
        }

        return false;
    }

    /**
     * Removes the outer parentheses as long as they wrap the whole expression,
     * e.g. `((@.a == 1))` becomes `@.a == 1` while `(@.a == 1) && (@.b == 2)` is left untouched.
     */
    private function stripWrappingParentheses(string $expr): string
    {
        while (null !== $unwrapped = self::unwrapParentheses($expr)) {
            $expr = $unwrapped;
        }

        return $expr;
    }

    private function findRightmostLogicalOperator(string $expr): ?array
    {
        $expr = JsonPathUtils::maskStringLiterals($expr);
        $rightmostPos = -1;
        $rightmostOp = null;
        $depth = 0;
        $exprLen = \strlen($expr);

        for ($i = 0; $i < $exprLen; ++$i) {
            $char = $expr[$i];

            if ('(' === $char || '[' === $char) {
                ++$depth;
            } elseif (')' === $char || ']' === $char) {
                --$depth;
            } elseif (0 === $depth && '||' === substr($expr, $i, 2)) {
                $rightmostPos = $i;
                $rightmostOp = '||';
                ++$i;
            }
        }

        if (!$rightmostOp) {
            $depth = 0;
            for ($i = 0; $i < $exprLen; ++$i) {
                $char = $expr[$i];

                if ('(' === $char || '[' === $char) {
                    ++$depth;
                } elseif (')' === $char || ']' === $char) {
                    --$depth;
                } elseif (0 === $depth && '&&' === substr($expr, $i, 2)) {
                    $rightmostPos = $i;
                    $rightmostOp = '&&';
                    ++$i;
                }
            }
        }

        return $rightmostOp ? ['operator' => $rightmostOp, 'position' => $rightmostPos] : null;
    }

    private function evaluateScalar(string $expr, mixed $context): mixed
    {
        if (str_contains($expr, '@')) {
            return $this->computeScalar($expr, $context);
        }

        if (\array_key_exists($expr, $this->scalarResults)) {
            return $this->scalarResults[$expr];
        }

        if (!\is_array($value = $this->computeScalar($expr, $context))) {
            $this->scalarResults[$expr] = $value;
        }

        return $value;
    }

    private function computeScalar(string $expr, mixed $context): mixed
    {
        $expr = JsonPathUtils::normalizeWhitespace($expr);
        $this->chargeNodeBudget(intdiv(\strlen($expr), self::QUERY_BYTES_PER_NODE));

        if (JsonPathUtils::isJsonNumber($expr)) {
            // decoded like the document, so that an integer beyond PHP_INT_MAX becomes a float instead of being capped
            return json_decode($expr);
        }

        // only validate tokens that look like standalone numbers
        if (preg_match('/^[\d+\-.eE]+$/', $expr) && preg_match('/\d/', $expr)) {
            throw new JsonCrawlerException($expr, \sprintf('Invalid number format "%s"', $expr));
        }

        if ('@' === $expr) {
            return $context;
        }

        if ('true' === $expr) {
            return true;
        }

        if ('false' === $expr) {
            return false;
        }

        if ('null' === $expr) {
            return null;
        }

        // string literals
        if (preg_match('/^([\'"])(.*)\1$/', $expr, $matches)) {
            return JsonPathUtils::unescapeString($matches[2], $matches[1]);
        }

        // absolute path references
        if (str_starts_with($expr, '$')) {
            [$node, $nodelistSize] = $this->evaluateAbsoluteQuery($expr);

            return $nodelistSize ? $node : Nothing::Nothing;
        }

        // current node references
        if (str_starts_with($expr, '@')) {
            $results = $this->evaluateRelativeQuery($expr, $context);

            return $results ? $results[0] : Nothing::Nothing;
        }

        // function calls
        if (preg_match('/^(\w++)\((.*)\)$/', $expr, $matches)) {
            $functionName = trim($matches[1]);
            if (!isset(JsonPathTokenizer::RFC9535_FUNCTION_ARITY[$functionName]) && !$this->functionsProvider?->has($functionName)) {
                throw new JsonCrawlerException($expr, \sprintf('invalid function "%s"', $functionName));
            }

            return $this->evaluateFunction($functionName, $matches[2], $context);
        }

        return null;
    }

    private function evaluateFunction(string $name, string $args, mixed $context): mixed
    {
        $argStrings = '' !== ($args = trim($args)) ? JsonPathUtils::parseCommaSeparatedValues($args) : [];
        $expectedArgCount = JsonPathTokenizer::RFC9535_FUNCTION_ARITY[$name] ?? $this->functionsMetadata[$name]['arity'] ?? null;

        if (null !== $expectedArgCount && \count($argStrings) !== $expectedArgCount) {
            throw new JsonCrawlerException($args, \sprintf('the JsonPath function "%s" requires exactly %d argument(s)', $name, $expectedArgCount));
        }

        if (\in_array('', $argStrings, true)) {
            throw new JsonCrawlerException($args, \sprintf('the JsonPath function "%s" cannot have an empty argument', $name));
        }

        // Parse and evaluate arguments
        $argList = [];
        $nodelistSizes = [];
        foreach ($argStrings as $arg) {
            $arg = trim($arg);
            if (str_starts_with($arg, '$')) { // special handling for absolute paths
                [$argList[], $nodelistSizes[]] = $this->evaluateAbsoluteQuery($arg);
            } elseif (!str_starts_with($arg, '@')) { // special handling for @ to track nodelist size
                $argList[] = $this->evaluateScalar($arg, $context);
                $nodelistSizes[] = 1;
            } elseif ('@' === $arg) {
                $argList[] = $context;
                $nodelistSizes[] = 1;
            } else {
                $results = $this->evaluateRelativeQuery($arg, $context);
                $argList[] = $results[0] ?? null;
                $nodelistSizes[] = \count($results);
            }
        }

        $value = $argList[0] ?? null;
        $nodelistSize = $nodelistSizes[0] ?? 0;

        if ($nodelistSize > 1 && \in_array($name, JsonPathTokenizer::SINGULAR_ARGUMENT_FUNCTIONS, true)) {
            throw new JsonCrawlerException($args, \sprintf('non-singular query is not allowed as argument to "%s" function', $name));
        }

        if ($this->functionsProvider?->has($name)) {
            try {
                return $this->functionsProvider->get($name)(...$argList);
            } catch (\Exception $e) {
                throw new InvalidJsonPathException(\sprintf('An error occurred while executing the custom JsonPath function "%s": ', $name).$e->getMessage(), null, $e);
            }
        }

        return match ($name) {
            'length' => match (true) {
                \is_string($value) => $this->valueResults['lengths'][$value] ??= mb_strlen($value),
                \is_array($value) => \count($value),
                $value instanceof \stdClass => $this->valueResults['sizes'][spl_object_id($value)] ??= \count(get_object_vars($value)),
                default => Nothing::Nothing,
            },
            'count' => $nodelistSize,
            'match' => match (true) {
                \is_string($value) && \is_string($argList[1] ?? null) => $this->safeRegexMatch($this->valueResults['match'][$argList[1]] ??= \sprintf('/\A(?:%s)\z/u', $this->transformJsonPathRegex($argList[1])), $value, $argList[1]),
                default => false,
            },
            'search' => match (true) {
                \is_string($value) && \is_string($argList[1] ?? null) => $this->safeRegexMatch($this->valueResults['search'][$argList[1]] ??= "/{$this->transformJsonPathRegex($argList[1])}/u", $value, $argList[1]),
                default => false,
            },
            'value' => 1 === $nodelistSize ? $value : Nothing::Nothing,
            default => null,
        };
    }

    private function evaluateRecursive(mixed $value, array &$result = [], ?string $name = null, int $cost = 0): array
    {
        if (!$this->isArrayOrObject($value)) {
            return $result;
        }

        $this->chargeNodeBudget(\count((array) $value) + $cost);
        if (null === $name) {
            $result[] = $value;
        } elseif ($value instanceof \stdClass && property_exists($value, $name)) {
            $result[] = $value->$name;
            $this->chargeNodeBudget(1);
        } elseif (\is_array($value) && \array_key_exists($name, $value)) {
            $result[] = $value[$name];
            $this->chargeNodeBudget(1);
        }

        foreach ($value as $item) {
            if (\is_array($item) || $item instanceof \stdClass) {
                $this->evaluateRecursive($item, $result, $name, $cost);
            }
        }

        return $result;
    }

    private function compare(mixed $left, mixed $right, string $operator): bool
    {
        return match ($operator) {
            '==' => $this->compareEquality($left, $right),
            '!=' => !$this->compareEquality($left, $right),
            '<' => $this->compareLessThan($left, $right),
            '>' => $this->compareLessThan($right, $left),
            '<=' => $this->compareLessThan($left, $right) || $this->compareEquality($left, $right),
            '>=' => $this->compareLessThan($right, $left) || $this->compareEquality($left, $right),
            default => false,
        };
    }

    private function compareEquality(mixed $left, mixed $right): bool
    {
        $leftIsNothing = Nothing::Nothing === $left;
        $rightIsNothing = Nothing::Nothing === $right;

        if ($leftIsNothing && $rightIsNothing) {
            return true;
        }

        if ($leftIsNothing || $rightIsNothing) {
            return false;
        }

        if ((\is_int($left) || \is_float($left)) && (\is_int($right) || \is_float($right))) {
            return $left == $right;
        }

        if (\is_string($left) && \is_string($right) || \is_bool($left) && \is_bool($right)) {
            return $left === $right;
        }

        if (null === $left && null === $right) {
            return true;
        }

        // arrays must have equal length and equal corresponding elements
        if (\is_array($left) && \is_array($right)) {
            return $this->compareArraysDeep($left, $right);
        }

        // objects must have identical names and equal corresponding values
        if ($left instanceof \stdClass && $right instanceof \stdClass) {
            return $this->compareObjectsDeep($left, $right);
        }

        // different types are not equal
        return false;
    }

    private function compareArraysDeep(array $left, array $right): bool
    {
        $leftIsList = array_is_list($left);
        $rightIsList = array_is_list($right);
        $leftCount = \count($left);

        if ($leftIsList !== $rightIsList || $leftCount !== \count($right)) {
            return false;
        }

        $this->chargeNodeBudget($leftCount);

        foreach ($left as $key => $value) {
            if (!\array_key_exists($key, $right) || !$this->compareEquality($value, $right[$key])) {
                return false;
            }
        }

        return true;
    }

    private function compareObjectsDeep(\stdClass $left, \stdClass $right): bool
    {
        foreach ($left as $key => $value) {
            $this->chargeNodeBudget(1);

            if (!property_exists($right, $key) || !$this->compareEquality($value, $right->$key)) {
                return false;
            }
        }

        foreach ($right as $key => $value) {
            if (!property_exists($left, $key)) {
                return false;
            }
        }

        return true;
    }

    private function compareLessThan(mixed $left, mixed $right): bool
    {
        if ((\is_int($left) || \is_float($left)) && (\is_int($right) || \is_float($right))) {
            return $left < $right;
        }

        if (\is_string($left) && \is_string($right)) {
            return 0 > strcmp($left, $right);
        }

        return false;
    }

    /**
     * A singular query is made of a leading "@" or "$" followed by name and index selectors only.
     * As the operand of a comparison, it cannot have blank space inside its brackets.
     *
     * @see https://www.rfc-editor.org/rfc/rfc9535.html#name-comparisons
     */
    private function isSingularQuery(string $expr, bool $isOperand = false): bool
    {
        $expr = trim($expr);
        $length = \strlen($expr);

        if (!$length || ('@' !== $expr[0] && '$' !== $expr[0])) {
            return false;
        }

        $i = 1;
        while ($i < $length) {
            if (' ' === $expr[$i] || "\t" === $expr[$i] || "\n" === $expr[$i] || "\r" === $expr[$i]) {
                ++$i;
                continue;
            }

            if ('.' === $expr[$i]) {
                if ('.' === ($expr[$i + 1] ?? '')) {
                    return false;
                }

                $start = ++$i;
                while ($i < $length && !\in_array($expr[$i], ['.', '[', ' ', "\t", "\n", "\r"], true)) {
                    ++$i;
                }

                if (!preg_match('/^[A-Za-z_\x{80}-\x{10FFFF}][A-Za-z0-9_\x{80}-\x{10FFFF}]*+$/u', substr($expr, $start, $i - $start))) {
                    return false;
                }

                continue;
            }

            if ('[' !== $expr[$i]) {
                return false;
            }

            $start = ++$i;
            $quote = null;
            while ($i < $length) {
                $char = $expr[$i];

                if (null !== $quote) {
                    if ('\\' === $char) {
                        ++$i;
                    } elseif ($char === $quote) {
                        $quote = null;
                    }
                } elseif ('"' === $char || "'" === $char) {
                    $quote = $char;
                } elseif (']' === $char) {
                    break;
                }

                ++$i;
            }

            if ($i >= $length) {
                return false;
            }

            $selector = substr($expr, $start, $i - $start);
            $isOperand || $selector = trim($selector);
            ++$i;

            if (!preg_match('/^-?+\d++$/D', $selector)
                && !preg_match('/^\'(?:[^\'\\\\]|\\\\.)*+\'$/sD', $selector)
                && !preg_match('/^"(?:[^"\\\\]|\\\\.)*+"$/sD', $selector)
            ) {
                return false;
            }
        }

        return true;
    }

    private function findOperatorPosition(string $expr, string $op): int|false
    {
        $expr = JsonPathUtils::maskStringLiterals($expr);
        $bracketDepth = 0;
        $parenthesisDepth = 0;
        $length = \strlen($expr);
        $opLength = \strlen($op);

        for ($i = 0; $i <= $length - $opLength; ++$i) {
            $char = $expr[$i];

            if ('[' === $char) {
                ++$bracketDepth;
            } elseif (']' === $char) {
                --$bracketDepth;
            } elseif ('(' === $char) {
                ++$parenthesisDepth;
            } elseif (')' === $char) {
                --$parenthesisDepth;
            } elseif (!$bracketDepth && !$parenthesisDepth && substr($expr, $i, $opLength) === $op) {
                return $i;
            }
        }

        return false;
    }

    private function validateFilterExpression(string $expr, int $depth = 0): void
    {
        $expr = trim($expr);

        if ($depth > self::MAX_FILTER_EXPRESSION_DEPTH || \strlen($expr) > self::MAX_FILTER_EXPRESSION_LENGTH) {
            throw new JsonCrawlerException($expr, 'filter expression is too long or too deeply nested');
        }

        if ('' === $inner = $this->stripWrappingParentheses($expr)) {
            throw new JsonCrawlerException($expr, 'empty expressions are not allowed');
        }

        $expr = $inner;

        if ($logicalOp = $this->findRightmostLogicalOperator($expr)) {
            $left = trim(substr($expr, 0, $logicalOp['position']));
            $right = trim(substr($expr, $logicalOp['position'] + \strlen($logicalOp['operator'])));

            if ('' === $left || '' === $right) {
                throw new JsonCrawlerException($expr, 'empty expressions are not allowed');
            }

            $this->validateFilterExpression($left, $depth + 1);
            $this->validateFilterExpression($right, $depth + 1);

            return;
        }

        if (str_starts_with($expr, '!') && !str_starts_with($expr, '!=')) {
            $operand = trim(substr($expr, 1));

            if ('' === $operand) {
                throw new JsonCrawlerException($expr, 'empty expressions are not allowed');
            }

            if (str_starts_with($operand, '!')) {
                throw new JsonCrawlerException($expr, 'logical NOT operator cannot be repeated');
            }

            $this->validateFilterExpression($operand, $depth + 1);

            foreach (array_keys(self::COMPARISON_OPERATORS) as $op) {
                if (false !== $this->findOperatorPosition($operand, $op)) {
                    throw new JsonCrawlerException($expr, 'logical NOT operator cannot apply to a comparison');
                }
            }

            return;
        }

        foreach (self::COMPARISON_OPERATORS as $op => $len) {
            if (str_contains($expr, $op)) {
                if (false === $opPos = $this->findOperatorPosition($expr, $op)) {
                    continue;
                }

                $left = trim(substr($expr, 0, $opPos));
                $right = trim(substr($expr, $opPos + $len));

                if ('' === $left || '' === $right) {
                    throw new JsonCrawlerException($expr, 'comparison operand is missing');
                }

                if (str_starts_with($left, '(') || str_starts_with($right, '(')) {
                    throw new JsonCrawlerException($expr, 'parenthesized expression is not comparable');
                }

                foreach (self::COMPARISON_OPERATORS as $chainedOp => $_) {
                    if (false !== $this->findOperatorPosition($left, $chainedOp) || false !== $this->findOperatorPosition($right, $chainedOp)) {
                        throw new JsonCrawlerException($expr, 'comparison operator cannot be chained');
                    }
                }

                if (!$this->isComparable($left) || !$this->isComparable($right)) {
                    throw new JsonCrawlerException($expr, 'operand is not comparable');
                }

                foreach ([$left, $right] as $operand) {
                    if ((str_starts_with($operand, '@') || str_starts_with($operand, '$')) && !$this->isSingularQuery($operand, true)) {
                        throw new JsonCrawlerException($operand, 'non-singular query is not comparable');
                    }

                    if (preg_match('/^(?:match|search)\(/', $operand)) {
                        throw new JsonCrawlerException($operand, 'the result of match() and search() is not comparable');
                    }

                    $this->validateOperand($operand);
                }

                $this->validateFunctionReturnType($left);
                $this->validateFunctionReturnType($right);

                return;
            }
        }

        $this->validateOperand($expr);
        $this->validateFunctionTestReturnType($expr);

        if (!str_starts_with($expr, '@') && !str_starts_with($expr, '$') && !preg_match('/^(?!(?:length|count|value)\()\w+\(.*\)$/s', $expr)) {
            throw new JsonCrawlerException($expr, 'literals and function results must be compared');
        }
    }

    /**
     * @see https://www.rfc-editor.org/rfc/rfc9535.html#name-filter-selector
     */
    private function isComparable(string $operand): bool
    {
        return JsonPathUtils::isJsonNumber($operand)
            || \in_array($operand, ['true', 'false', 'null'], true)
            || preg_match('/^(?:\'(?:[^\'\\\\]|\\\\.)*+\'|"(?:[^"\\\\]|\\\\.)*+"|[@$].*|[a-z][a-z\d_]*\(.*\))$/s', $operand);
    }

    private function validateOperand(string $expr): void
    {
        $expr = trim($expr);
        $this->chargeNodeBudget(1 + intdiv(\strlen($expr), self::QUERY_BYTES_PER_NODE));

        if (str_starts_with($expr, '@') || str_starts_with($expr, '$')) {
            $this->validateBrackets('@' === $expr[0] ? $this->tokenizeRelativeQuery($expr) : JsonPathTokenizer::tokenize(new JsonPath($expr)));

            return;
        }

        // is there a function call?
        if (!preg_match('/^(\w+)\((.*)\)$/', $expr, $matches)) {
            return;
        }

        if (!isset(JsonPathTokenizer::RFC9535_FUNCTION_ARITY[$functionName = $matches[1]]) && !$this->functionsProvider?->has($functionName)) {
            throw new JsonCrawlerException($expr, \sprintf('invalid function "%s"', $functionName));
        }

        foreach (JsonPathUtils::parseCommaSeparatedValues($matches[2]) as $arg) {
            if (\in_array($functionName, JsonPathTokenizer::SINGULAR_ARGUMENT_FUNCTIONS, true) && (str_starts_with($arg, '@') || str_starts_with($arg, '$')) && !$this->isSingularQuery($arg)) {
                throw new JsonCrawlerException($arg, \sprintf('non-singular query is not allowed as argument to "%s" function', $functionName));
            }

            $this->validateOperand($arg);
        }
    }

    /**
     * @param JsonPathToken[] $tokens
     */
    private function validateBrackets(array $tokens): void
    {
        // RFC 9535 requires the selectors to be checked whatever the value they would be applied to
        foreach ($tokens as $token) {
            if (TokenType::Bracket === $token->type) {
                $this->evaluateBracket($token->value, []);
            }
        }
    }

    private function validateFunctionReturnType(string $expr): void
    {
        if (!preg_match('/^(\w+)\s*\(/', trim($expr), $matches)) {
            return;
        }

        $functionName = $matches[1];
        $returnType = $this->functionsMetadata[$functionName]['return_type'] ?? null;

        if (null === $returnType || FunctionReturnType::Value === $returnType) {
            return;
        }

        throw new JsonCrawlerException($expr, \sprintf('the result of the custom JsonPath function "%s" (%s) cannot be used in comparisons', $functionName, $returnType->name.'Type'));
    }

    private function validateFunctionTestReturnType(string $expr): void
    {
        if (!preg_match('/^(\w+)\s*\(/', trim($expr), $matches)) {
            return;
        }

        $functionName = $matches[1];
        $returnType = $this->functionsMetadata[$functionName]['return_type'] ?? null;

        if (FunctionReturnType::Value !== $returnType) {
            return;
        }

        throw new JsonCrawlerException($expr, \sprintf('the result of the custom JsonPath function "%s" (%s) cannot be used in test expressions', $functionName, $returnType->name.'Type'));
    }

    /**
     * Matches a pattern taken from the query, spending a bounded amount of backtracking.
     *
     * PCRE gives up after "pcre.backtrack_limit" steps, but it restarts counting at every position it
     * attempts a match from, so that setting bounds the cost of one position, not the cost of one call:
     * a pattern that stays just under the limit still costs one full limit per byte of the subject. The
     * limit is therefore derived from the work the call may do, that work is taken from a budget shared
     * by every regex a single find() evaluates, and a pattern that needs more gets more while the budget
     * can pay for it. Once it cannot, the budget is marked as spent and the crawl fails, even from inside
     * an existence test. A match that could not be decided is not a "no match".
     */
    private function safeRegexMatch(string $pattern, string $subject, string $regex): bool
    {
        if (isset($this->valueResults['invalid'][$pattern])) {
            return false;
        }

        $startingPositions = 1 + \strlen($subject);
        $limit = min(self::REGEX_BACKTRACK_LIMIT, intdiv(self::REGEX_WORK_PER_CALL + self::REGEX_WORK_PER_BYTE * \strlen($subject), $startingPositions));

        while (($work = $limit * $startingPositions) <= $this->regexBudget) {
            $this->regexBudget -= $work;
            $previousLimit = ini_set('pcre.backtrack_limit', $limit);

            try {
                $result = @preg_match($pattern, $subject);
            } finally {
                if (false !== $previousLimit) {
                    ini_set('pcre.backtrack_limit', $previousLimit);
                }
            }

            if (false !== $result || \PREG_BACKTRACK_LIMIT_ERROR !== preg_last_error()) {
                if (false === $result && \PREG_INTERNAL_ERROR === preg_last_error()) {
                    // a pattern that does not compile is not compiled again for each node
                    $this->valueResults['invalid'][$pattern] = true;
                }

                return (bool) $result;
            }

            if (self::REGEX_BACKTRACK_LIMIT === $limit) {
                break;
            }

            $limit = min(self::REGEX_BACKTRACK_LIMIT, $limit * self::REGEX_WORK_ESCALATION);
        }

        $this->regexBudget = -1;

        throw new JsonCrawlerException($regex, 'the regular expression needs more backtracking than allowed');
    }

    /**
     * Takes nodes from the budget of the current find() call.
     *
     * RFC 9535 keeps duplicates in node lists, so that segments selecting the descendants or several children of
     * each node, like chained recursive descents, multiply the nodes to visit. The nodes selected count, as do the
     * children looked at or converted to arrays and the length of the segments, filter operands and their parts,
     * and regular expressions, which are parsed again for each node.
     * The budget starts at a floor and, once that is spent, grows with the number of values decoded by the call,
     * which are counted only then.
     */
    private function chargeNodeBudget(int $nodes): void
    {
        if (0 <= $this->nodeBudget -= $nodes) {
            return;
        }

        foreach ($this->uncountedData as $data) {
            $this->nodeBudget += self::NODE_BUDGET_PER_VALUE * ($this->isArrayOrObject($data) ? $this->countNestedValues($data) : 1);
        }
        $this->uncountedData = [];

        if (0 > $this->nodeBudget) {
            throw new JsonCrawlerException($this->query, 'the query visits more nodes than allowed');
        }
    }

    /**
     * Transforms JSONPath regex patterns to comply with RFC 9485.
     *
     * @see https://www.rfc-editor.org/rfc/rfc9485.html#name-pcre-re2-and-ruby-regexps
     */
    private function transformJsonPathRegex(string $pattern): string
    {
        $this->chargeNodeBudget(intdiv(\strlen($pattern), self::QUERY_BYTES_PER_NODE));

        $result = '';
        $inCharClass = false;
        $i = -1;

        while (null !== $char = $pattern[++$i] ?? null) {
            switch ($char) {
                case '\\': $char .= $pattern[++$i] ?? '';
                    break;
                case '[': $inCharClass = true;
                    break;
                case ']': $inCharClass = false;
                    break;
                case '.': $inCharClass || $char = '[^\r\n]';
                    break;
                case '^':
                case '$': $inCharClass || $char = '\\'.$char; // I-Regexp has no anchors
                    break;
                case '/': $char = '\/';
                    break;
            }

            $result .= $char;
        }

        return $result;
    }

    private static function unwrapParentheses(string $expr): ?string
    {
        if (!str_starts_with($expr, '(') || !str_ends_with($expr, ')')) {
            return null;
        }

        $masked = JsonPathUtils::maskStringLiterals($expr);
        $depth = 0;
        $i = -1;

        while (null !== $char = $masked[++$i] ?? null) {
            if ('(' === $char) {
                ++$depth;
            } elseif (')' === $char && 0 === --$depth && isset($masked[$i + 1])) {
                return null;
            }
        }

        return trim(substr($expr, 1, -1));
    }

    private function isArrayOrObject(mixed $value): bool
    {
        return \is_array($value) || $value instanceof \stdClass;
    }

    /**
     * Converts the objects a node holds to arrays, sharing the conversion of the objects, and of the arrays that hold
     * them, between the nodes that hold them. As the document is a tree, the first object an array holds and the depth
     * of this object tell which array of the document it is.
     *
     * @param array<int, array>             $normalized  The objects converted so far, by id
     * @param array<int, array<int, array>> $lists       The arrays of the document converted so far, by the id of the first object they hold and its depth
     * @param array{int, int}|null          $firstObject The id of the first object $data holds and its depth, if any, as an array holding none is not copied
     * @param bool                          $shared      Whether $data is an array of the document
     */
    private function normalizeStorage(\stdClass|array $data, array &$normalized = [], array &$lists = [], ?array &$firstObject = null, bool $shared = false): array
    {
        $result = (array) $data;
        $firstObject = null;
        $this->chargeNodeBudget(\count($result));

        foreach ($result as $key => $value) {
            if ($value instanceof \stdClass) {
                $value = $normalized[$id = spl_object_id($value)] ??= $this->normalizeStorage($value, $normalized, $lists);
                $valueFirstObject = [$id, 0];
            } elseif ($value && \is_array($value)) {
                $value = $this->normalizeStorage($value, $normalized, $lists, $valueFirstObject, true);
            } else {
                continue;
            }

            if (null === $valueFirstObject) {
                continue;
            }

            if (null === $firstObject) {
                $firstObject = [$valueFirstObject[0], 1 + $valueFirstObject[1]];

                if ($shared && isset($lists[$firstObject[0]][$firstObject[1]])) {
                    return $lists[$firstObject[0]][$firstObject[1]];
                }

                // a copy takes the room of 8 values at least
                $this->chargeNodeBudget(self::NODES_PER_ARRAY_COPY);
            }

            $result[$key] = $value;
        }

        if ($shared && null !== $firstObject) {
            $lists[$firstObject[0]][$firstObject[1]] = $result;
        }

        return $result;
    }

    private function isValidMixedBracketExpression(string $expr): bool
    {
        $parts = JsonPathUtils::parseCommaSeparatedValues($expr);
        $hasFilter = false;
        $validMixed = true;

        foreach ($parts as $part) {
            $part = trim($part);
            if ('' === $part) {
                throw new JsonCrawlerException($expr, 'Expression cannot have empty selectors');
            }

            if (preg_match('/^\?/', $part)) {
                $hasFilter = true;
            } elseif (!preg_match('/^(\*|-?\d+|-?\d*\s*:\s*-?\d*(?:\s*:\s*-?\d*)?|[\'"].*[\'"])$/', $part)) { // is it a valid non-filter selector (index, wildcard, slice)?
                $validMixed = false;
                break;
            }
        }

        return $hasFilter && $validMixed && 1 < \count($parts);
    }

    private function getValueIfKeyExists(mixed $value, string $key): array
    {
        if ($value instanceof \stdClass) {
            return property_exists($value, $key) ? [$value->$key] : [];
        }

        return \is_array($value) && \array_key_exists($key, $value) ? [$value[$key]] : [];
    }
}
