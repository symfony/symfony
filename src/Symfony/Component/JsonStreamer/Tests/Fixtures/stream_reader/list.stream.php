<?php

declare(strict_types=1);

/**
 * @return list<mixed>
 */
return static function (mixed $stream, \Psr\Container\ContainerInterface $transformers, \Symfony\Component\JsonStreamer\Read\LazyInstantiator $instantiator, array $options): mixed {
    $providers['list<mixed>'] = static function ($stream, $offset, $length) use ($options, $transformers, $instantiator, &$providers) {
        $data = \Symfony\Component\JsonStreamer\Read\Splitter::decodeCollection($stream, $offset, $length, false);
        if (null === $data) {
            throw new \Symfony\Component\JsonStreamer\Exception\UnexpectedValueException(\sprintf('Unexpected "%s" value for "%s".', \get_debug_type($data), 'list<mixed>'));
        }
        $collection = [];
        foreach ($data as $k => $v) {
            $collection[$k] = $v;
        }
        return $collection;
    };
    return $providers['list<mixed>']($stream, 0, null);
};
