<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Form\Tests\Fixtures\ConstructorMapping;

class ReadonlyWithOptionalArguments
{
    public function __construct(
        public readonly string $reference = '',
        private \ArrayObject $tags = new \ArrayObject(),
        private string $name = '',
    ) {
    }

    public function getTags(): array
    {
        return $this->tags->getArrayCopy();
    }

    public function addTag(string $tag): void
    {
        $this->tags[] = $tag;
    }

    public function removeTag(string $tag): void
    {
        $this->tags->exchangeArray(array_values(array_diff($this->getTags(), [$tag])));
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function setName(string $name): void
    {
        $this->name = strtoupper($name);
    }
}
