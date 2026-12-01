<?php

namespace Symfony\Component\JsonStreamer\Tests\Fixtures\Model;

use Symfony\Component\JsonStreamer\Attribute\ValueTransformer;

class DummyWithCountedValueTransformersChild
{
    #[ValueTransformer(nativeToStream: [DummyWithCountedValueTransformers::class, 'toInt'])]
    public int $id = 1;
}
