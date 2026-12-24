<?php

namespace Symfony\Component\JsonStreamer\Tests\Fixtures\Model;

use Symfony\Component\JsonStreamer\Attribute\StreamedName;

class CamelCaseDummy
{
    public string $firstName;

    #[StreamedName('ownerId')]
    public int $owner;
}
