<?php

/**
 * @param Symfony\Component\JsonStreamer\Tests\Fixtures\Model\DummyWithNullableRepeatedDummies $data
 */
return static function (mixed $data, \Psr\Container\ContainerInterface $transformers, array $options): \Traversable {
    $generators['Symfony\\Component\\JsonStreamer\\Tests\\Fixtures\\Model\\ClassicDummy'] = static function ($data, $depth, &$buffer) use ($transformers, $options, &$generators) {
        if ($depth >= 512) {
            throw new \Symfony\Component\JsonStreamer\Exception\NotEncodableValueException('Maximum stack depth exceeded');
        }
        $buffer .= "{\"id\":".(\is_int($intValue = $data->id) ? (string) $intValue : \json_encode($intValue, \JSON_THROW_ON_ERROR | \JSON_PRESERVE_ZERO_FRACTION | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE, 511)).",\"name\":".\json_encode($data->name, \JSON_THROW_ON_ERROR | \JSON_PRESERVE_ZERO_FRACTION | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE, 511)."}";
        if (\strlen($buffer) >= 8192) {
            yield $buffer;
            $buffer = '';
        }
    };
    try {
        $buffer = "{";
        $property1 = $data->first;
        $prefix1 = '';
        if (null === $property1 && ($options['include_null_properties'] ?? false)) {
            $buffer .= "{$prefix1}\"first\":null";
            $prefix1 = ',';
        }
        if (null !== $property1) {
            $buffer .= "{$prefix1}\"first\":";
            yield from $generators['Symfony\\Component\\JsonStreamer\\Tests\\Fixtures\\Model\\ClassicDummy']($property1, 1, $buffer);
            $prefix1 = ',';
        }
        $property1 = $data->second;
        if (null === $property1 && ($options['include_null_properties'] ?? false)) {
            $buffer .= "{$prefix1}\"second\":null";
        }
        if (null !== $property1) {
            $buffer .= "{$prefix1}\"second\":";
            yield from $generators['Symfony\\Component\\JsonStreamer\\Tests\\Fixtures\\Model\\ClassicDummy']($property1, 1, $buffer);
        }
        $buffer .= "}";
        if ('' !== $buffer) {
            yield $buffer;
        }
    } catch (\JsonException $e) {
        throw new \Symfony\Component\JsonStreamer\Exception\NotEncodableValueException('Cannot encode "Symfony\\Component\\JsonStreamer\\Tests\\Fixtures\\Model\\DummyWithNullableRepeatedDummies" to JSON: '.$e->getMessage(), 0, $e);
    }
};
