<?php

declare(strict_types=1);

/**
 * @return list<float>
 */
return static function (mixed $stream, \Psr\Container\ContainerInterface $transformers, \Symfony\Component\JsonStreamer\Read\LazyInstantiator $instantiator, array $options): mixed {
    $providers['list<float>'] = static function ($stream, $offset, $length) use ($options, $transformers, $instantiator, &$providers) {
        $data = \Symfony\Component\JsonStreamer\Read\Splitter::decodeCollection($stream, $offset, $length, false);
        if (null === $data) {
            throw new \Symfony\Component\JsonStreamer\Exception\UnexpectedValueException(\sprintf('Unexpected "%s" value for "%s".', \get_debug_type($data), 'list<float>'));
        }
        $collection = [];
        foreach ($data as $k => $v) {
            $collection[$k] = (\is_int($value = $v) ? (float) $value : $value);
        }
        return $collection;
    };
    return $providers['list<float>']($stream, 0, null);
};
