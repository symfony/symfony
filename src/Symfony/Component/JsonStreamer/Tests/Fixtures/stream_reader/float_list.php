<?php

declare(strict_types=1);

/**
 * @return list<float>
 */
return static function (string|\Stringable $string, \Psr\Container\ContainerInterface $valueTransformers, \Symfony\Component\JsonStreamer\Read\Instantiator $instantiator, array $options): mixed {
    $providers['list<float>'] = static function ($data) use ($options, $valueTransformers, $instantiator, &$providers) {
        if (!\is_array($data)) {
            throw new \Symfony\Component\JsonStreamer\Exception\UnexpectedValueException(\sprintf('Unexpected "%s" value for "%s".', \get_debug_type($data), 'list<float>'));
        }
        $iterable = static function ($data) use ($options, $valueTransformers, $instantiator, &$providers) {
            foreach ($data as $k => $v) {
                yield $k => (\is_int($value = $v) ? (float) $value : $value);
            }
        };
        return \iterator_to_array($iterable($data));
    };
    return $providers['list<float>'](\Symfony\Component\JsonStreamer\Read\Decoder::decodeString((string) $string));
};
