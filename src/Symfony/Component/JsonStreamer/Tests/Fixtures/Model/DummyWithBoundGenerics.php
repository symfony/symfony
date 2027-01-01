<?php

namespace Symfony\Component\JsonStreamer\Tests\Fixtures\Model;

/**
 * @template T of ClassicDummy
 */
class DummyWithBoundGenerics
{
    /**
     * @var list<T>
     */
    public array $dummies = [];
}
