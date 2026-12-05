<?php

declare(strict_types=1);

/**
 * @return Symfony\Component\JsonStreamer\Tests\Fixtures\Enum\DummyBackedEnum|float
 */
return static function (string|\Stringable $string, \Psr\Container\ContainerInterface $valueTransformers, \Symfony\Component\JsonStreamer\Read\Instantiator $instantiator, array $options): mixed {
    $providers['Symfony\\Component\\JsonStreamer\\Tests\\Fixtures\\Enum\\DummyBackedEnum'] = static function ($data) {
        $data = ($data ?? throw new \Symfony\Component\JsonStreamer\Exception\UnexpectedValueException('Unexpected "null" value for "Symfony\\Component\\JsonStreamer\\Tests\\Fixtures\\Enum\\DummyBackedEnum".'));
        try {
            $value = \Symfony\Component\JsonStreamer\Tests\Fixtures\Enum\DummyBackedEnum::tryFrom($data);
        } catch (\TypeError) {
            throw new \Symfony\Component\JsonStreamer\Exception\UnexpectedValueException(\sprintf('Unexpected "%s" value for "%s".', \get_debug_type($data), 'Symfony\\Component\\JsonStreamer\\Tests\\Fixtures\\Enum\\DummyBackedEnum'));
        }
        return $value ?? throw new \Symfony\Component\JsonStreamer\Exception\UnexpectedValueException(\sprintf('"%s" is not a valid backing value for "%s".', $data, 'Symfony\\Component\\JsonStreamer\\Tests\\Fixtures\\Enum\\DummyBackedEnum'));
    };
    $providers['Symfony\\Component\\JsonStreamer\\Tests\\Fixtures\\Enum\\DummyBackedEnum|float'] = static function ($data) use ($options, $valueTransformers, $instantiator, &$providers) {
        if (\is_int($data) && null !== $value = \Symfony\Component\JsonStreamer\Tests\Fixtures\Enum\DummyBackedEnum::tryFrom($data)) {
            return $value;
        }
        if (\is_float($data) || \is_int($data)) {
            return (float) $data;
        }
        throw new \Symfony\Component\JsonStreamer\Exception\UnexpectedValueException(\sprintf('Unexpected "%s" value for "%s".', \get_debug_type($data), 'Symfony\\Component\\JsonStreamer\\Tests\\Fixtures\\Enum\\DummyBackedEnum|float'));
    };
    return $providers['Symfony\\Component\\JsonStreamer\\Tests\\Fixtures\\Enum\\DummyBackedEnum|float'](\Symfony\Component\JsonStreamer\Read\Decoder::decodeString((string) $string));
};
