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

        foreach ($data as &$value) {
            $flattened = [];
            $this->flatten($value, $flattened, $keySeparator, '', $escapeFormulas);
            $value = $flattened;
        }
        unset($value);

        if ($headers && !array_is_list($headers)) {
            // Associative HEADERS_KEY: keys are the CSV column labels, values are the paths into the
            // flattened row. Only the listed columns are emitted, in the listed order, and no extra
            // column is appended.
            foreach ($data as &$value) {
                $remapped = [];
                foreach ($headers as $label => $path) {
                    $remapped[$label] = $value[$path] ?? '';
                }
                $value = $remapped;
            }
            unset($value);
            $headers = array_keys($headers);
        } else {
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

            $headers = array_fill_keys($headers, '');
            foreach ($data as $row) {
                fputcsv($handle, array_replace($headers, $row), $delimiter, $enclosure, '', $endOfLine);
            }
        } finally {
            restore_error_handler();
        }

        rewind($handle);
        $value = stream_get_contents($handle);
        fclose($handle);

        if ($outputBom) {
            if (!preg_match('//u', $value)) {
                throw new UnexpectedValueException('You are trying to add a UTF-8 BOM to a non UTF-8 text.');
            }

            $value = self::UTF8_BOM.$value;
        }

        return $value;
    }

    public function supportsEncoding(string $format): bool
    {
        return self::FORMAT === $format;
    }

    public function decode(string $data, string $format, array $context = []): mixed
    {
        $handle = fopen('php://temp', 'r+');
        if (\strlen($data) !== @fwrite($handle, $data)) {
            throw new NotEncodableValueException('Failed to write CSV data to the temporary stream.');
        }
        rewind($handle);

        if (str_starts_with($data, self::UTF8_BOM)) {
            fseek($handle, \strlen(self::UTF8_BOM));
        }

        $headers = null;
        $nbHeaders = 0;
        $headerCount = [];
        $parentPaths = [];
        $result = [];
        $levelBudget = self::MAX_LEVELS_PER_BYTE * \strlen($data);
        $arrayBudget = self::MAX_ARRAYS_PER_BYTE * \strlen($data);

        [$delimiter, $enclosure, $keySeparator, $userHeaders, , , $asCollection] = $this->getCsvOptions($context);
        $noHeaders = $context[self::NO_HEADERS_KEY] ?? $this->defaultContext[self::NO_HEADERS_KEY];

        foreach ($this->readRows($handle, $delimiter, $enclosure) as $cols) {
            $nbCols = \count($cols);

            if (null === $headers || ($noHeaders && $nbCols > $nbHeaders)) {
                $nbHeaders = $nbCols;

                if ($noHeaders) {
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

                    continue;
                }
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

                    if ('' === $headerName) {
                        $headerName = $i;
                    }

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

            $result[] = $item;
        }
        fclose($handle);

        if ($asCollection) {
            return $result;
        }

        if (!$result || isset($result[1])) {
            return $result;
        }

        // If there is only one data line in the document, return it (the line), the result is not considered as a collection
        return $result[0];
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
        $asCollection = $context[self::AS_COLLECTION_KEY] ?? $this->defaultContext[self::AS_COLLECTION_KEY];

        if (!\is_array($headers)) {
            throw new InvalidArgumentException(\sprintf('The "%s" context variable must be an array or null, given "%s".', self::HEADERS_KEY, get_debug_type($headers)));
        }

        return [$delimiter, $enclosure, $keySeparator, $headers, $escapeFormulas, $outputBom, $asCollection];
    }

    /**
     * @return string[]
     */
    private function extractHeaders(iterable $data): array
    {
        $headers = [];
        $flippedHeaders = [];

        foreach ($data as $row) {
            $previousHeader = null;

            foreach ($row as $header => $_) {
                if (isset($flippedHeaders[$header])) {
                    $previousHeader = $header;
                    continue;
                }

                if (null === $previousHeader) {
                    $n = \count($headers);
                } else {
                    $n = $flippedHeaders[$previousHeader] + 1;

                    for ($j = \count($headers); $j > $n; --$j) {
                        ++$flippedHeaders[$headers[$j] = $headers[$j - 1]];
                    }
                }

                $headers[$n] = $header;
                $flippedHeaders[$header] = $n;
                $previousHeader = $header;
            }
        }

        return $headers;
    }

    /**
     * @param resource $handle
     */
    private function readRows($handle, string $delimiter, string $enclosure): \Generator
    {
        $emptyLines = 0;
        while ([null] === $cols = fgetcsv($handle, 0, $delimiter, $enclosure, '')) {
            ++$emptyLines;
        }

        // fgetcsv() returns [null] for an empty line: it is a record with an empty value in a single-column document, and carries no data otherwise
        $skipEmptyLines = false !== $cols && 1 < \count($cols);

        if (!$skipEmptyLines) {
            yield from array_fill(0, $emptyLines, [null]);
        }

        for (; false !== $cols; $cols = fgetcsv($handle, 0, $delimiter, $enclosure, '')) {
            if (!$skipEmptyLines || [null] !== $cols) {
                yield $cols;
            }
        }
    }
}
