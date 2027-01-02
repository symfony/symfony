<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\JsonStreamer\DataModel\Read;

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
     * @param array<DataModelNodeInterface> $shape The nodes of the values of an array shape, by key, when they don't all have the same type
     */
    public function __construct(
        private CollectionType $type,
        private DataModelNodeInterface $item,
        private array $shape = [],
    ) {
    }

    public function getIdentifier(): string
    {
        return (string) $this->type;
    }

    public function getType(): CollectionType
    {
        return $this->type;
    }

    public function getItemNode(): DataModelNodeInterface
    {
        return $this->item;
    }

    /**
     * @return array<DataModelNodeInterface>
     */
    public function getShapeNodes(): array
    {
        return $this->shape;
    }
}
