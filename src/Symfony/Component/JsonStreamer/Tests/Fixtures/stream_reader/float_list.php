<?php

declare(strict_types=1);

/**
 * @return list<float>
 */
return static function (string|\Stringable $string, \Psr\Container\ContainerInterface $transformers, array $options): mixed {
    $providers['list<float>'] = static function ($data) use ($options, $transformers, &$providers) {
        if (!\is_array($data)) {
            throw new \Symfony\Component\JsonStreamer\Exception\UnexpectedValueException(\sprintf('Unexpected "%s" value for "%s".', \get_debug_type($data), 'list<float>'));
        }
        $collection = [];
        foreach ($data as $k => $v) {
            $collection[$k] = (\is_int($value = $v) ? (float) $value : $value);
        }
        return $collection;
    };
    return $providers['list<float>'](\Symfony\Component\JsonStreamer\Read\Decoder::decodeString((string) $string));
};
