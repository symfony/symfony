<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\CssSelector\XPath;

/**
 * XPath expression translator interface.
 *
 * This component is a port of the Python cssselect library,
 * which is copyright Ian Bicking, @see https://github.com/SimonSapin/cssselect.
 *
 * @author Jean-François Simon <jeanfrancois.simon@sensiolabs.com>
 *
 * @internal
 */
class XPathExpr
{
    private $path;
    private $element;
    private $condition;
    private $nextConditions = [];

    public function __construct(string $path = '', string $element = '*', string $condition = '', bool $starPrefix = false)
    {
        $this->path = $path;
        $this->element = $element;
        $this->condition = $condition;

        if ($starPrefix) {
            $this->addStarPrefix();
        }
    }

    public function getElement(): string
    {
        return $this->element;
    }

    /**
     * @return $this
     */
    public function addCondition(string $condition): self
    {
        if ($this->nextConditions || $this->condition) {
            $this->nextConditions[] = ') and ('.$condition.')';
        } else {
            $this->condition = $condition;
        }

        return $this;
    }

    public function getCondition(): string
    {
        return str_repeat('(', \count($this->nextConditions)).$this->condition.implode('', $this->nextConditions);
    }

    /**
     * @return $this
     */
    public function addNameTest(): self
    {
        if ('*' !== $this->element) {
            $this->addCondition('name() = '.Translator::getXpathLiteral($this->element));
            $this->element = '*';
        }

        return $this;
    }

    /**
     * @return $this
     */
    public function addStarPrefix(): self
    {
        $this->path .= '*/';

        return $this;
    }

    /**
     * Joins another XPathExpr with a combiner.
     *
     * @return $this
     */
    public function join(string $combiner, self $expr): self
    {
        $condition = $this->getCondition();
        $this->path .= $this->element.('' === $condition ? '' : '['.$condition.']').$combiner;

        if ('*/' !== $expr->path) {
            $this->path .= $expr->path;
        }

        $this->element = $expr->element;
        $this->condition = $expr->condition;
        $this->nextConditions = $expr->nextConditions;

        return $this;
    }

    public function __toString(): string
    {
        $path = $this->path.$this->element;
        $condition = $this->getCondition();
        $condition = '' === $condition ? '' : '['.$condition.']';

        return $path.$condition;
    }
}
