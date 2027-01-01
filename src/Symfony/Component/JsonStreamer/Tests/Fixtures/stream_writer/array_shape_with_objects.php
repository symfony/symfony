<?php

/**
 * @param array{'dummy': Symfony\Component\JsonStreamer\Tests\Fixtures\Model\ClassicDummy, 'extra': mixed, 'otherDummy': Symfony\Component\JsonStreamer\Tests\Fixtures\Model\DummyWithNameAttributes} $data
 */
return static function (mixed $data, \Psr\Container\ContainerInterface $transformers, array $options): \Traversable {
    try {
        $buffer = "{";
        $prefix1 = '';
        foreach ($data as $key1 => $value1) {
            $shapeKey1 = $key1;
            $key1 = is_int($key1) ? $key1 : \substr(\json_encode($key1, \JSON_THROW_ON_ERROR | \JSON_PRESERVE_ZERO_FRACTION | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE), 1, -1);
            $buffer .= "{$prefix1}\"{$key1}\":";
            if ('dummy' === $shapeKey1 && ($value1 instanceof \Symfony\Component\JsonStreamer\Tests\Fixtures\Model\ClassicDummy)) {
                $buffer .= "{\"id\":".(\is_int($intValue = $value1->id) ? (string) $intValue : \json_encode($intValue, \JSON_THROW_ON_ERROR | \JSON_PRESERVE_ZERO_FRACTION | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE, 510)).",\"name\":".\json_encode($value1->name, \JSON_THROW_ON_ERROR | \JSON_PRESERVE_ZERO_FRACTION | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE, 510)."}";
            } elseif ('otherDummy' === $shapeKey1 && ($value1 instanceof \Symfony\Component\JsonStreamer\Tests\Fixtures\Model\DummyWithNameAttributes)) {
                $buffer .= "{\"@id\":".(\is_int($intValue = $value1->id) ? (string) $intValue : \json_encode($intValue, \JSON_THROW_ON_ERROR | \JSON_PRESERVE_ZERO_FRACTION | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE, 510)).",\"name\":".\json_encode($value1->name, \JSON_THROW_ON_ERROR | \JSON_PRESERVE_ZERO_FRACTION | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE, 510)."}";
            } else {
                $buffer .= \json_encode($value1, \JSON_THROW_ON_ERROR | \JSON_PRESERVE_ZERO_FRACTION | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE, 511);
            }
            $prefix1 = ',';
            if (\strlen($buffer) >= 8192) {
                yield $buffer;
                $buffer = '';
            }
        }
        $buffer .= "}";
        if ('' !== $buffer) {
            yield $buffer;
        }
    } catch (\JsonException $e) {
        throw new \Symfony\Component\JsonStreamer\Exception\NotEncodableValueException('Cannot encode "array{\'dummy\': Symfony\\Component\\JsonStreamer\\Tests\\Fixtures\\Model\\ClassicDummy, \'extra\': mixed, \'otherDummy\': Symfony\\Component\\JsonStreamer\\Tests\\Fixtures\\Model\\DummyWithNameAttributes}" to JSON: '.$e->getMessage(), 0, $e);
    }
};
