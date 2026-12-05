<?php

declare(strict_types=1);

/**
 * @return float
 */
return static function (string|\Stringable $string, \Psr\Container\ContainerInterface $valueTransformers, \Symfony\Component\JsonStreamer\Read\Instantiator $instantiator, array $options): mixed {
    return (\is_int($value = (\Symfony\Component\JsonStreamer\Read\Decoder::decodeString((string) $string) ?? throw new \Symfony\Component\JsonStreamer\Exception\UnexpectedValueException('Unexpected "null" value for "float".'))) ? (float) $value : $value);
};
