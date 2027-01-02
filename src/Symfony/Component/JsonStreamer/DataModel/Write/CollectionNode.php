<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\JsonStreamer\DataModel\Write;

use Symfony\Component\TypeInfo\Type\CollectionType;

/**
 * Represents a collection in the data model graph representation.
 *
 * @author Mathias Arlaud <mathias.arlaud@gmail.com>
 *
 * @internal
 */
final class CollectionNode implements DataModelNodeInterface
{
    /**
     * @param array<DataModelNodeInterface> $shape The nodes of the values of an array shape, by key, for the ones that the item node cannot tell apart
     */
    public function __construct(
        private string $accessor,
        private CollectionType $type,
        private DataModelNodeInterface $item,
        private DataModelNodeInterface $key,
        private array $shape = [],
    ) {
    }

    public function withAccessor(string $accessor): self
    {
        return new self($accessor, $this->type, $this->item, $this->key, $this->shape);
    }

    public function getIdentifier(): string
    {
        return (string) $this->getType();
    }

    public function getAccessor(): string
    {
        return $this->accessor;
    }

    public function getType(): CollectionType
    {
        return $this->type;
    }

    public function getItemNode(): DataModelNodeInterface
    {
        return $this->item;
    }

    public function getKeyNode(): DataModelNodeInterface
    {
        return $this->key;
    }

    /**
     * @return array<DataModelNodeInterface>
     */
    public function getShapeNodes(): array
    {
        return $this->shape;
    }
}
