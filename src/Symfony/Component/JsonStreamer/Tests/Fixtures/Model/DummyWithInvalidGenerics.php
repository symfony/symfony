<?php

namespace Symfony\Component\JsonStreamer\Tests\Fixtures\Model;

class DummyWithInvalidGenerics
{
    /** @var ClassicDummy<int> */
    public ClassicDummy $dummy;
}
