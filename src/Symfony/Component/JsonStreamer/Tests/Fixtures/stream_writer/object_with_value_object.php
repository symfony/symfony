<?php

/**
 * @param Symfony\Component\JsonStreamer\Tests\Fixtures\Model\DummyWithDateTimes $data
 */
return static function (mixed $data, \Psr\Container\ContainerInterface $transformers, array $options): \Traversable {
    try {
        $prefix1 = '';
        $property1 = $data->interface;
        yield "{{$prefix1}\"interface\":";
        yield \json_encode($transformers->get('DateTimeInterface')->transform($property1, $options), \JSON_THROW_ON_ERROR | \JSON_PRESERVE_ZERO_FRACTION | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE, 511);
        $prefix1 = ',';
        $property1 = $data->immutable;
        yield "{$prefix1}\"immutable\":";
        yield \json_encode($transformers->get('DateTimeInterface')->transform($property1, $options), \JSON_THROW_ON_ERROR | \JSON_PRESERVE_ZERO_FRACTION | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE, 511);
        $property1 = $data->union;
        yield "{$prefix1}\"union\":";
        if ($property1 instanceof \DateTimeImmutable) {
            yield \json_encode($transformers->get('DateTimeInterface')->transform($property1, $options), \JSON_THROW_ON_ERROR | \JSON_PRESERVE_ZERO_FRACTION | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE, 511);
        } elseif (\is_int($property1)) {
            yield \json_encode($property1, \JSON_THROW_ON_ERROR | \JSON_PRESERVE_ZERO_FRACTION | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE, 511);
        } else {
            throw new \Symfony\Component\JsonStreamer\Exception\UnexpectedValueException(\sprintf('Unexpected "%s" value.', \get_debug_type($property1)));
        }
        yield "}";
    } catch (\JsonException $e) {
        throw new \Symfony\Component\JsonStreamer\Exception\NotEncodableValueException('Cannot encode "Symfony\\Component\\JsonStreamer\\Tests\\Fixtures\\Model\\DummyWithDateTimes" to JSON: '.$e->getMessage(), 0, $e);
    }
};
