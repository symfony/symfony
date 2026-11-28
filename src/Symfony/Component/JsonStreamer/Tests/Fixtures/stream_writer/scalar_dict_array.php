<?php

/**
 * @param array<int|string, array<string, int>> $data
 */
return static function (mixed $data, \Psr\Container\ContainerInterface $transformers, array $options): \Traversable {
    try {
        if (\is_array($collection1 = $data) && \array_is_list($collection1)) {
            yield "[";
            $prefix1 = '';
            foreach ($collection1 as $value1) {
                yield "{$prefix1}";
                yield \json_encode($value1, \JSON_THROW_ON_ERROR | \JSON_PRESERVE_ZERO_FRACTION | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_FORCE_OBJECT, 511);
                $prefix1 = ',';
            }
            yield "]";
        } else {
            yield "{";
            $prefix1 = '';
            foreach ($collection1 as $key1 => $value1) {
                $key1 = is_int($key1) ? $key1 : \substr(\json_encode($key1, \JSON_THROW_ON_ERROR | \JSON_PRESERVE_ZERO_FRACTION | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE), 1, -1);
                yield "{$prefix1}\"{$key1}\":";
                yield \json_encode($value1, \JSON_THROW_ON_ERROR | \JSON_PRESERVE_ZERO_FRACTION | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_FORCE_OBJECT, 511);
                $prefix1 = ',';
            }
            yield "}";
        }
    } catch (\JsonException $e) {
        throw new \Symfony\Component\JsonStreamer\Exception\NotEncodableValueException('Cannot encode "array<int|string, array<string, int>>" to JSON: '.$e->getMessage(), 0, $e);
    }
};
