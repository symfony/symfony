<?php

/**
 * @param array<int, Symfony\Component\JsonStreamer\Tests\Fixtures\Model\ClassicDummy> $data
 */
return static function (mixed $data, \Psr\Container\ContainerInterface $transformers, array $options): \Traversable {
    try {
        $isList1 = !\is_array($collection1 = $data) || \array_is_list($collection1);
        yield $isList1 ? '[' : '{';
        $prefix1 = '';
        foreach ($collection1 as $key1 => $value1) {
            $key1 = $isList1 ? '' : '"'.(is_int($key1) ? $key1 : \substr(\json_encode($key1, \JSON_THROW_ON_ERROR | \JSON_PRESERVE_ZERO_FRACTION | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE), 1, -1)).'":';
            $prefix2 = '';
            yield "{$prefix1}{$key1}{{$prefix2}\"id\":";
            yield \json_encode($value1->id, \JSON_THROW_ON_ERROR | \JSON_PRESERVE_ZERO_FRACTION | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE, 510);
            $prefix2 = ',';
            yield "{$prefix2}\"name\":";
            yield \json_encode($value1->name, \JSON_THROW_ON_ERROR | \JSON_PRESERVE_ZERO_FRACTION | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE, 510);
            yield "}";
            $prefix1 = ',';
        }
        yield $isList1 ? ']' : '}';
    } catch (\JsonException $e) {
        throw new \Symfony\Component\JsonStreamer\Exception\NotEncodableValueException('Cannot encode "array<int, Symfony\\Component\\JsonStreamer\\Tests\\Fixtures\\Model\\ClassicDummy>" to JSON: '.$e->getMessage(), 0, $e);
    }
};
