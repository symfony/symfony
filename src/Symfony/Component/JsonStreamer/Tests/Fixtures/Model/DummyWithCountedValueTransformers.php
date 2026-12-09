<?php

namespace Symfony\Component\JsonStreamer\Tests\Fixtures\Model;

use Symfony\Component\JsonStreamer\Attribute\ValueTransformer;

class DummyWithCountedValueTransformers
{
    public static int $calls = 0;

    #[ValueTransformer(nativeToStream: [self::class, 'toNullableInt'])]
    public int $nullable = 1;

    #[ValueTransformer(nativeToStream: [self::class, 'toObject'])]
    public int $object = 1;

    #[ValueTransformer(nativeToStream: [self::class, 'toUnion'])]
    public int $union = 1;

    #[ValueTransformer(nativeToStream: [self::class, 'toChild'])]
    public int $child = 1;

    #[ValueTransformer(nativeToStream: [self::class, 'toIterable'])]
    public int $iterable = 1;

    public static function toNullableInt(int $value): ?int
    {
        ++self::$calls;

        return $value;
    }

    public static function toObject(int $value): ClassicDummy
    {
        ++self::$calls;

        return new ClassicDummy();
    }

    public static function toUnion(int $value): int|DummyWithNameAttributes
    {
        ++self::$calls;

        return $value;
    }

    public static function toChild(int $value): DummyWithCountedValueTransformersChild
    {
        ++self::$calls;

        return new DummyWithCountedValueTransformersChild();
    }

    /**
     * @return iterable<int>
     */
    public static function toIterable(int $value): iterable
    {
        ++self::$calls;

        return [$value];
    }

    public static function toInt(int $value): int
    {
        ++self::$calls;

        return $value;
    }
}
