<?php

namespace Symfony\Component\JsonStreamer\Tests\Fixtures\Enum;

enum DummyJsonSerializableBackedEnum: string implements \JsonSerializable
{
    case ONE = 'one';

    public function jsonSerialize(): mixed
    {
        return 'serialized';
    }
}
