<?php

namespace Symfony\Component\JsonStreamer\Tests\Fixtures\Model;

class DummyWithArrayShape
{
    /**
     * @var array{dummy: DummyWithNameAttributes, self: self|null}
     */
    public array $shape = [];
}
