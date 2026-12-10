<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Config\Definition\Builder;

use Symfony\Component\Config\Definition\StringNode;

/**
 * This class provides a fluent interface for defining a node.
 *
 * @template TParent of NodeParentInterface|null = null
 *
 * @extends ScalarNodeDefinition<TParent>
 *
 * @author Raffaele Carelle <raffaele.carelle@gmail.com>
 */
class StringNodeDefinition extends ScalarNodeDefinition
{
    /**
     * @param TParent $parent
     */
    public function __construct(?string $name, ?NodeParentInterface $parent = null)
    {
        parent::__construct($name, $parent);

        $this->nullEquivalent = '';
    }

    /**
     * @return $this
     */
    public function defaultValue(mixed $value): static
    {
        // a value given to treatNullLike() wins over the one derived from the default
        if ('' === $this->nullEquivalent || null === $this->nullEquivalent) {
            $this->nullEquivalent = null === $value ? null : '';
        }

        return parent::defaultValue($value);
    }

    protected function instantiateNode(): StringNode
    {
        return new StringNode($this->name, $this->parent, $this->pathSeparator);
    }
}
