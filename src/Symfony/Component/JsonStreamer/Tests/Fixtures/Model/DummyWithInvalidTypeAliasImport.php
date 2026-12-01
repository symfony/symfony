<?php

namespace Symfony\Component\JsonStreamer\Tests\Fixtures\Model;

/**
 * @extends DummyWithGenerics<int>
 *
 * @phpstan-import-type Alias from NotAClass
 */
class DummyWithInvalidTypeAliasImport extends DummyWithGenerics
{
}
