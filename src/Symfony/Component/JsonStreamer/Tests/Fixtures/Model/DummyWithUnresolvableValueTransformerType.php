<?php

namespace Symfony\Component\JsonStreamer\Tests\Fixtures\Model;

use Symfony\Component\JsonStreamer\Attribute\ValueTransformer;

class DummyWithUnresolvableValueTransformerType
{
    #[ValueTransformer(nativeToStream: [self::class, 'transform'], streamToNative: [self::class, 'reverseTransform'])]
    public int $value = 1;

    /**
     * @return NotAClass
     */
    public static function transform(int $value): mixed
    {
        return $value;
    }

    /**
     * @param NotAClass $value
     */
    public static function reverseTransform(mixed $value): int
    {
        return 1;
    }
}
