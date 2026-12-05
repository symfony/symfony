<?php

declare(strict_types=1);

/**
 * @return float
 */
return static function (mixed $stream, \Psr\Container\ContainerInterface $valueTransformers, \Symfony\Component\JsonStreamer\Read\LazyInstantiator $instantiator, array $options): mixed {
    return (\is_int($value = (\Symfony\Component\JsonStreamer\Read\Decoder::decodeStream($stream, 0, null) ?? throw new \Symfony\Component\JsonStreamer\Exception\UnexpectedValueException('Unexpected "null" value for "float".'))) ? (float) $value : $value);
};
