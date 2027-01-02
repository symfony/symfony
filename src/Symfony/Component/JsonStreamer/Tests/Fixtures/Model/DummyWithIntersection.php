<?php

namespace Symfony\Component\JsonStreamer\Tests\Fixtures\Model;

class DummyWithIntersection
{
    /**
     * @var \Traversable<int, ClassicDummy>
     *
     * @phpstan-var (\ArrayObject&\Traversable<int, ClassicDummy>)|null
     */
    public ?iterable $dummies = null;
}
