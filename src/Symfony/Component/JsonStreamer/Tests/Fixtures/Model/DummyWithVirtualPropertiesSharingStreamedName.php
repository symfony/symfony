<?php

namespace Symfony\Component\JsonStreamer\Tests\Fixtures\Model;

use Symfony\Component\JsonStreamer\Attribute\StreamedName;

class DummyWithVirtualPropertiesSharingStreamedName
{
    public string $name = 'Alice';

    #[StreamedName('displayName')]
    public string $upperName { get => strtoupper($this->name); }

    #[StreamedName('displayName')]
    public string $writeOnlyName { set (string $value) { $this->name = $value; } }
}
