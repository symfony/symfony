<?php

/**
 * @param Symfony\Component\JsonStreamer\Tests\Fixtures\Model\DummyWithUnionProperties $data
 */
return static function (mixed $data, \Psr\Container\ContainerInterface $transformers, array $options): \Traversable {
    try {
        $buffer = "{";
        $property1 = $data->value;
        $prefix1 = '';
        if (null === $property1 && ($options['include_null_properties'] ?? false)) {
            $buffer .= "{$prefix1}\"value\":null";
        }
        if (null !== $property1) {
            $buffer .= "{$prefix1}\"value\":".\json_encode($property1, \JSON_THROW_ON_ERROR | \JSON_PRESERVE_ZERO_FRACTION | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE, 511);
        }
        $buffer .= "}";
        if ('' !== $buffer) {
            yield $buffer;
        }
    } catch (\JsonException $e) {
        throw new \Symfony\Component\JsonStreamer\Exception\NotEncodableValueException('Cannot encode "Symfony\\Component\\JsonStreamer\\Tests\\Fixtures\\Model\\DummyWithUnionProperties" to JSON: '.$e->getMessage(), 0, $e);
    }
};
