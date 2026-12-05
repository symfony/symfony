<?php

declare(strict_types=1);

/**
 * @return list<float>
 */
return static function (mixed $stream, \Psr\Container\ContainerInterface $valueTransformers, \Symfony\Component\JsonStreamer\Read\LazyInstantiator $instantiator, array $options): mixed {
    $providers['list<float>'] = static function ($stream, $offset, $length) use ($options, $valueTransformers, $instantiator, &$providers) {
        $data = \Symfony\Component\JsonStreamer\Read\Splitter::splitList($stream, $offset, $length);
        if (null === $data) {
            throw new \Symfony\Component\JsonStreamer\Exception\UnexpectedValueException(\sprintf('Unexpected "%s" value for "%s".', \get_debug_type($data), 'list<float>'));
        }
        $iterable = static function ($stream, $data) use ($options, $valueTransformers, $instantiator, &$providers) {
            foreach ($data as $k => $v) {
                yield $k => (\is_int($value = \Symfony\Component\JsonStreamer\Read\Decoder::decodeStream($stream, $v[0], $v[1])) ? (float) $value : $value);
            }
        };
        return \iterator_to_array($iterable($stream, $data));
    };
    return $providers['list<float>']($stream, 0, null);
};
