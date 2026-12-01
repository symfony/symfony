<?php

namespace Symfony\Component\JsonStreamer\Tests\Fixtures\Model;

use Symfony\Component\JsonStreamer\Attribute\ValueTransformer;

class DummyWithTypedValueTransformers
{
    #[ValueTransformer(streamToNative: 'strtoupper')]
    public string $name = '';

    #[ValueTransformer(streamToNative: [self::class, 'toString'])]
    public string $id = '';

    #[ValueTransformer(streamToNative: [self::class, 'fromNullableFloat'])]
    public float $ratio = 0.0;

    #[ValueTransformer(streamToNative: [self::class, 'fromIntOrString'])]
    public string $code = '';

    #[ValueTransformer(streamToNative: [self::class, 'fromFalse'])]
    public string $flag = '';

    #[ValueTransformer(streamToNative: [self::class, 'fromNullableInt'])]
    public int $count = 0;

    #[ValueTransformer(streamToNative: [self::class, 'fromReference'])]
    public string $reference = '';

    public static function toString(int $value): string
    {
        return (string) $value;
    }

    public static function fromNullableFloat(?float $value): float
    {
        return $value ?? 0.0;
    }

    public static function fromIntOrString(int|string $value): string
    {
        return (string) $value;
    }

    public static function fromFalse(false $value): string
    {
        return 'false';
    }

    public static function fromNullableInt(?int $value): int
    {
        return $value ?? -1;
    }

    public static function fromReference(?string &$value): string
    {
        return (string) $value;
    }
}
