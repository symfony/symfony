<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Serializer\Encoder;

use Symfony\Component\Serializer\Exception\InvalidArgumentException;
use Symfony\Component\Serializer\Exception\NotEncodableValueException;
use Symfony\Component\Serializer\Exception\UnexpectedValueException;

/**
 * Encodes CSV data.
 *
 * @author Kévin Dunglas <dunglas@gmail.com>
 * @author Oliver Hoff <oliver@hofff.com>
 */
class CsvEncoder implements EncoderInterface, DecoderInterface
{
    public const FORMAT = 'csv';
    public const DELIMITER_KEY = 'csv_delimiter';
    public const ENCLOSURE_KEY = 'csv_enclosure';
    public const KEY_SEPARATOR_KEY = 'csv_key_separator';

    /**
     * A list of column names (e.g. ['name', 'user.email']) used to order the columns when encoding,
     * any extra column being appended after them.
     *
     * When encoding, an associative array (e.g. ['Name' => 'name', 'Email' => 'user.email']) maps each
     * column label to the path it reads from the flattened row; only the listed columns are then emitted,
     * in the listed order.
     */
    public const HEADERS_KEY = 'csv_headers';
    public const ESCAPE_FORMULAS_KEY = 'csv_escape_formulas';
    public const AS_COLLECTION_KEY = 'as_collection';
    public const NO_HEADERS_KEY = 'no_headers';
    public const REJECT_DUPLICATE_HEADERS = 'csv_reject_duplicate_headers';
    public const END_OF_LINE = 'csv_end_of_line';
    public const OUTPUT_UTF8_BOM_KEY = 'output_utf8_bom';

    private const UTF8_BOM = "\xEF\xBB\xBF";

    // spreadsheets can skip a leading NUL byte, and read the full-width variants of =, +, - and @ as formulas
    private const FORMULAS_START_PATTERN = '/^(?:[=+\-@\t\r\n\0]|\xEF\xBC[\x9D\x8B\x8D\xA0])/';

    // PHP frees nested arrays recursively, so a deep enough header can overflow the C stack
    private const MAX_HEADER_DEPTH = 512;

    // Each row walks the levels of its headers again and creates their arrays, so both are bounded by the size of the data
    private const MAX_LEVELS_PER_BYTE = 16;
    private const MAX_ARRAYS_PER_BYTE = 4;

    private array $defaultContext = [
        self::DELIMITER_KEY => ',',
        self::ENCLOSURE_KEY => '"',
        self::END_OF_LINE => "\n",
        self::ESCAPE_FORMULAS_KEY => false,
        self::HEADERS_KEY => [],
        self::KEY_SEPARATOR_KEY => '.',
        self::NO_HEADERS_KEY => false,
        self::REJECT_DUPLICATE_HEADERS => false,
        self::AS_COLLECTION_KEY => true,
        self::OUTPUT_UTF8_BOM_KEY => false,
    ];

    public function __construct(array $defaultContext = [])
    {
        $this->defaultContext = array_merge($this->defaultContext, $defaultContext);
    }

    public function encode(mixed $data, string $format, array $context = []): string
    {
        $handle = fopen('php://temp,', 'w+');

        if (!is_iterable($data)) {
            $data = [[$data]];
        } elseif (!$data) {
            $data = [[]];
        } else {
            if ($data instanceof \Traversable) {
                // Generators can only be iterated once — convert to array to allow multiple traversals
                $iterator = $data;
                $data = [];
                foreach ($iterator as $key => $value) {
                    // "yield from" can restart the numbering of the rows
                    if (\is_int($key) && \array_key_exists($key, $data) && array_is_list($data)) {
                        $data[] = $value;
                    } else {
                        $data[$key] = $value;
                    }
                }
            }
            // Sequential arrays of arrays are considered as collections
            $i = 0;
            foreach ($data as $key => $value) {
                if ($i !== $key || !\is_array($value)) {
                    $data = [$data];
                    break;
                }

                ++$i;
            }
        }

        [$delimiter, $enclosure, $keySeparator, $headers, $escapeFormulas, $outputBom] = $this->getCsvOptions($context);

        if ($outputBom) {
            fwrite($handle, self::UTF8_BOM);
        }

        $firstRowToFlatten = 0;
        if (!$escapeFormulas) {
            foreach ($data as $row) {
                foreach ($row as $cell) {
                    if (is_iterable($cell) || \is_bool($cell)) {
                        break 2;
                    }
                }
                ++$firstRowToFlatten;
            }
        }

        $paths = null;
        if ($headers && !array_is_list($headers)) {
            // Associative HEADERS_KEY: keys are the CSV column labels, values are the paths into the
            // flattened row. Only the listed columns are emitted, in the listed order, and no extra
            // column is appended.
            $paths = $headers;
            $headers = array_keys($headers);
        } else {
            for ($i = $firstRowToFlatten, $count = \count($data); $i < $count; ++$i) {
                $flattened = [];
                $this->flatten($data[$i], $flattened, $keySeparator, '', $escapeFormulas);
                $data[$i] = $flattened;
            }

            $headers = array_unique(array_merge(array_values($headers), $this->extractHeaders($data)));
        }
        $endOfLine = $context[self::END_OF_LINE] ?? $this->defaultContext[self::END_OF_LINE];

        if (!($context[self::NO_HEADERS_KEY] ?? $this->defaultContext[self::NO_HEADERS_KEY])) {
            $headerRow = $headers;
            if ($escapeFormulas) {
                foreach ($headerRow as $i => $header) {
                    if (preg_match(self::FORMULAS_START_PATTERN, (string) $header)) {
                        $headerRow[$i] = "'".$header;
                    }
                }
            }
        }

        // fputcsv() can return a positive byte count even when only part of the row was written.
        set_error_handler(static fn ($type, $message) => throw new NotEncodableValueException($message), \E_NOTICE | \E_WARNING);
        try {
            if (isset($headerRow)) {
                fputcsv($handle, $headerRow, $delimiter, $enclosure, '', $endOfLine);
            }

            if (null !== $paths) {
                foreach ($data as $i => $row) {
                    if ($i >= $firstRowToFlatten) {
                        $flattened = [];
                        $this->flatten($row, $flattened, $keySeparator, '', $escapeFormulas);
                        $row = $flattened;
                    }

                    $values = [];
                    foreach ($paths as $path) {
                        $values[] = $row[$path] ?? '';
                    }
                    fputcsv($handle, $values, $delimiter, $enclosure, '', $endOfLine);
                }
            } else {
                $headers = array_fill_keys($headers, '');
                foreach ($data as $row) {
                    fputcsv($handle, array_replace($headers, $row), $delimiter, $enclosure, '', $endOfLine);
                }
            }
        } finally {
            restore_error_handler();
        }

        rewind($handle);
        $value = stream_get_contents($handle);
        fclose($handle);

        if ($outputBom && !preg_match('//u', $value)) {
            throw new UnexpectedValueException('You are trying to add a UTF-8 BOM to a non UTF-8 text.');
        }

        return $value;
    }

    public function supportsEncoding(string $format): bool
    {
        return self::FORMAT === $format;
    }

    public function decode(string $data, string $format, array $context = []): mixed
    {
        $result = iterator_to_array($this->decodeIterable($data, $context), false);

        if (!($context[self::AS_COLLECTION_KEY] ?? $this->defaultContext[self::AS_COLLECTION_KEY]) && 1 === \count($result)) {
            return $result[0];
        }

        return $result;
    }

    /**
     * Yields one row at a time, even when the "as_collection" option is false.
     *
     * A stream is read from its current position and left open.
     *
     * @param string|resource $data CSV data or a seekable stream
     *
     * @return \Generator<int, array>
     */
    public function decodeIterable(mixed $data, array $context = []): \Generator
    {
        $headers = null;
        $nbHeaders = 0;
        $headerCount = [];
        $parentPaths = [];
        $flat = false;
        [$delimiter, $enclosure, $keySeparator, $userHeaders] = $this->getCsvOptions($context);
        $noHeaders = $context[self::NO_HEADERS_KEY] ?? $this->defaultContext[self::NO_HEADERS_KEY];

        if (\is_string($data)) {
            $handle = fopen('php://temp', 'r+');
            $size = \strlen($data);
            if ($size !== @fwrite($handle, $data)) {
                throw new NotEncodableValueException('Failed to write CSV data to the temporary stream.');
            }
            $start = str_starts_with($data, self::UTF8_BOM) ? \strlen(self::UTF8_BOM) : 0;
        } elseif (\is_resource($data) && 'stream' === get_resource_type($data) && stream_get_meta_data($data)['seekable']) {
            $handle = $data;
            $start = ftell($handle);
            if (false === $start || 0 !== fseek($handle, 0, \SEEK_END) || false === ($end = ftell($handle)) || 0 !== fseek($handle, $start)) {
                throw new NotEncodableValueException('Cannot determine the size of the CSV stream.');
            }

            $size = $end - $start;
            if (self::UTF8_BOM === fread($handle, \strlen(self::UTF8_BOM))) {
                $start += \strlen(self::UTF8_BOM);
            }
        } else {
            throw new InvalidArgumentException('Expected CSV data as a string or a seekable stream.');
        }

        $levelBudget = self::MAX_LEVELS_PER_BYTE * $size;
        $arrayBudget = self::MAX_ARRAYS_PER_BYTE * $size;
        fseek($handle, $start);

        // A blank line is an empty field in a single-column document. The first non-empty row determines the width.
        $leadingEmptyLines = false;
        while ([null] === $cols = fgetcsv($handle, 0, $delimiter, $enclosure, '')) {
            $leadingEmptyLines = true;
        }

        $skipEmptyLines = false !== $cols && 1 < \count($cols);
        if ($leadingEmptyLines && !$skipEmptyLines) {
            fseek($handle, $start);
            $cols = fgetcsv($handle, 0, $delimiter, $enclosure, '');
        }

        for (; false !== $cols; $cols = fgetcsv($handle, 0, $delimiter, $enclosure, '')) {
            if ($skipEmptyLines && [null] === $cols) {
                continue;
            }

            $nbCols = \count($cols);

            if (null === $headers || ($noHeaders && $nbCols > $nbHeaders)) {
                $nbHeaders = $nbCols;

                if ($noHeaders) {
                    if ($flat) {
                        // the headers of the previous rows were flattened, the ones added now can be nested
                        $headers = array_map(static fn ($header): array => [$header], $headers);
                    }

                    for ($i = \count($headerCount); $i < $nbCols; ++$i) {
                        if (isset($userHeaders[$i])) {
                            $header = explode($keySeparator, $userHeaders[$i]);
                            $headers[] = $header;
                            $headerCount[] = \count($header);
                        } else {
                            $headers[] = [$i];
                            $headerCount[] = 1;
                        }
                    }
                } else {
                    $names = [];
                    foreach ($cols as $col) {
                        $header = explode($keySeparator, $col ?? '', self::MAX_HEADER_DEPTH + 1);
                        if (\count($header) > self::MAX_HEADER_DEPTH) {
                            throw new NotEncodableValueException(\sprintf('CSV headers cannot be nested more than %d levels deep.', self::MAX_HEADER_DEPTH));
                        }
                        foreach ($header as $j => $name) {
                            // equal names share one string, so that comparing long names takes no time when reading the rows
                            $header[$j] = $names[$name] ??= $name;
                        }
                        $headers[] = $header;
                        $headerCount[] = \count($header);
                    }
                }

                $flat = 1 === max($headerCount);
                foreach ($headers as $i => $header) {
                    if ($flat) {
                        $headers[$i] = '' === $header[0] ? $i : $header[0];
                        continue;
                    }

                    foreach ($header as $j => $segment) {
                        if ('' === $segment) {
                            $headers[$i][$j] = $i;
                        }
                    }
                }

                if ($context[self::REJECT_DUPLICATE_HEADERS] ?? $this->defaultContext[self::REJECT_DUPLICATE_HEADERS]) {
                    $seen = [];
                    foreach ($headers as $header) {
                        $name = $flat ? $header : implode($keySeparator, $header);
                        if (isset($seen[$name])) {
                            throw new NotEncodableValueException(\sprintf('Duplicate CSV header "%s".', $name));
                        }

                        $seen[$name] = true;
                    }
                    unset($seen);
                }

                if (!$noHeaders) {
                    continue;
                }
            }

            if ($flat) {
                $count = $nbCols < $nbHeaders ? $nbCols : $nbHeaders;
                if (0 > $levelBudget -= $count) {
                    throw new NotEncodableValueException('CSV headers are nested too deeply for the size of the data.');
                }

                yield array_combine($nbCols < $nbHeaders ? \array_slice($headers, 0, $count) : $headers, $nbCols > $nbHeaders ? \array_slice($cols, 0, $count) : $cols);
                continue;
            }

            $item = $emptyParents = [];
            for ($i = 0; ($i < $nbCols) && ($i < $nbHeaders); ++$i) {
                $depth = $headerCount[$i];
                if (0 > $levelBudget -= $depth) {
                    throw new NotEncodableValueException('CSV headers are nested too deeply for the size of the data.');
                }

                $arr = &$item;
                for ($j = 0; $j < $depth; ++$j) {
                    $headerName = $headers[$i][$j];

                    $isLeaf = $j === $depth - 1;
                    if (isset($arr[$headerName]) && $isLeaf === \is_array($arr[$headerName])) {
                        if ('' !== ($isLeaf ? $cols[$i] : $arr[$headerName])) {
                            throw new NotEncodableValueException(\sprintf('CSV header "%s" cannot be both a value and a nested array.', $headerName));
                        }

                        // the encoder writes both columns when the value is null in some rows and nested in others
                        $parentPaths[$i] ??= implode($keySeparator, \array_slice($headers[$i], 0, $j + 1));
                        $emptyParents[$parentPaths[$i]] = &$arr[$headerName];

                        if ($isLeaf) {
                            continue;
                        }
                    }

                    if ($isLeaf) {
                        $arr[$headerName] = $cols[$i];

                        continue;
                    }

                    if (!\is_array($arr[$headerName] ?? null)) {
                        if (0 > --$arrayBudget) {
                            throw new NotEncodableValueException('CSV headers are nested too deeply for the size of the data.');
                        }

                        $arr[$headerName] = [];
                    }

                    $arr = &$arr[$headerName];
                }
            }

            foreach ($emptyParents as &$parent) {
                $isEmpty = true;
                array_walk_recursive($parent, static function ($value) use (&$isEmpty) { $isEmpty = $isEmpty && '' === $value; });

                if ($isEmpty) {
                    $parent = '';
                }
            }
            unset($parent);

            yield $item;
        }
    }

    public function supportsDecoding(string $format): bool
    {
        return self::FORMAT === $format;
    }

    /**
     * Flattens an array and generates keys including the path.
     */
    private function flatten(iterable $array, array &$result, string $keySeparator, string $parentKey = '', bool $escapeFormulas = false): void
    {
        foreach ($array as $key => $value) {
            if (is_iterable($value)) {
                $this->flatten($value, $result, $keySeparator, $parentKey.$key.$keySeparator, $escapeFormulas);
            } else {
                $column = $parentKey.$key;
                if (\array_key_exists($column, $result)) {
                    throw new NotEncodableValueException(\sprintf('Multiple values map to the CSV column "%s".', $column));
                }

                if ($escapeFormulas && preg_match(self::FORMULAS_START_PATTERN, (string) $value)) {
                    $result[$column] = "'".$value;
                } else {
                    // Ensures an actual value is used when dealing with true and false
                    $result[$column] = false === $value ? 0 : (true === $value ? 1 : $value);
                }
            }
        }
    }

    private function getCsvOptions(array $context): array
    {
        $delimiter = $context[self::DELIMITER_KEY] ?? $this->defaultContext[self::DELIMITER_KEY];
        $enclosure = $context[self::ENCLOSURE_KEY] ?? $this->defaultContext[self::ENCLOSURE_KEY];
        $keySeparator = $context[self::KEY_SEPARATOR_KEY] ?? $this->defaultContext[self::KEY_SEPARATOR_KEY];
        $headers = $context[self::HEADERS_KEY] ?? $this->defaultContext[self::HEADERS_KEY];
        $escapeFormulas = $context[self::ESCAPE_FORMULAS_KEY] ?? $this->defaultContext[self::ESCAPE_FORMULAS_KEY];
        $outputBom = $context[self::OUTPUT_UTF8_BOM_KEY] ?? $this->defaultContext[self::OUTPUT_UTF8_BOM_KEY];

        if (!\is_array($headers)) {
            throw new InvalidArgumentException(\sprintf('The "%s" context variable must be an array or null, given "%s".', self::HEADERS_KEY, get_debug_type($headers)));
        }

        return [$delimiter, $enclosure, $keySeparator, $headers, $escapeFormulas, $outputBom];
    }

    /**
     * @return string[]
     */
    private function extractHeaders(iterable $data): array
    {
        // Maps each header to the one that follows it, or to false for the last one
        $next = [];
        $last = null;
        $inserted = false;

        foreach ($data as $row) {
            $previous = null;

            foreach ($row as $header => $_) {
                if (isset($next[$header])) {
                    $previous = $header;
                    continue;
                }

                if (null === $previous || $previous === $last) {
                    if (null !== $last) {
                        $next[$last] = $header;
                    }
                    $next[$header] = false;
                    $last = $header;
                } else {
                    $next[$header] = $next[$previous];
                    $next[$previous] = $header;
                    $inserted = true;
                }

                $previous = $header;
            }
        }

        if (!$inserted) {
            return array_keys($next);
        }

        $headers = [];
        for ($header = array_key_first($next); false !== $header; $header = $next[$header]) {
            $headers[] = $header;
        }

        return $headers;
    }
}
