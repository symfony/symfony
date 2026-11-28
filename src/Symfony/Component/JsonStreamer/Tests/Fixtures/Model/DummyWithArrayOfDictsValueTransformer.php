<?php

namespace Symfony\Component\JsonStreamer\Tests\Fixtures\Model;

use Symfony\Component\JsonStreamer\Attribute\ValueTransformer;

class DummyWithArrayOfDictsValueTransformer
{
    public static int $calls = 0;

    #[ValueTransformer(nativeToStream: [self::class, 'toArrayOfDicts'])]
    public int $id = 1;

    /**
     * @return array<array<string, mixed>>
     */
    public static function toArrayOfDicts(int $id): array
    {
        ++self::$calls;

        return [['0' => $id]];
    }
}
