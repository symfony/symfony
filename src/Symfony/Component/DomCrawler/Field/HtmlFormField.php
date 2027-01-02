<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\DomCrawler\Field;

/**
 * HtmlFormField is the abstract class for all form fields of an HtmlForm.
 *
 * @author Fabien Potencier <fabien@symfony.com>
 */
abstract class HtmlFormField
{
    protected string $name;
    protected string|array|null $value = null;

    /**
     * @param \Dom\Element $node The node associated with this field
     */
    public function __construct(
        protected \Dom\Element $node,
    ) {
        $this->name = $node->getAttribute('name') ?? '';

        $this->initialize();
    }

    /**
     * Returns the label tag associated to the field or null if none.
     */
    public function getLabel(): ?\Dom\Element
    {
        if ('' !== $id = $this->node->getAttribute('id') ?? '') {
            foreach ($this->node->ownerDocument->querySelectorAll('label[for]') as $label) {
                if ($id === $label->getAttribute('for')) {
                    return $label;
                }
            }
        }

        return $this->node->closest('label');
    }

    /**
     * Returns the name of the field.
     */
    public function getName(): string
    {
        return $this->name;
    }

    /**
     * Gets the value of the field.
     */
    public function getValue(): string|array|null
    {
        return $this->value;
    }

    /**
     * Sets the value of the field.
     */
    public function setValue(?string $value): void
    {
        $this->value = $value ?? '';
    }

    /**
     * Returns true if the field should be included in the submitted values.
     */
    public function hasValue(): bool
    {
        return true;
    }

    /**
     * Checks if the field is disabled.
     */
    public function isDisabled(): bool
    {
        return $this->node->hasAttribute('disabled') || $this->isInDisabledFieldset($this->node);
    }

    /**
     * Initializes the form field.
     */
    abstract protected function initialize(): void;

    /**
     * Checks if the node is inside a disabled fieldset, outside of that fieldset's first legend.
     *
     * @internal
     */
    protected function isInDisabledFieldset(\Dom\Element $node): bool
    {
        while ($parent = $node->parentElement) {
            if ('fieldset' === $parent->localName && $parent->hasAttribute('disabled') && $node !== $this->getFirstLegend($parent)) {
                return true;
            }

            $node = $parent;
        }

        return false;
    }

    private function getFirstLegend(\Dom\Element $fieldset): ?\Dom\Element
    {
        for ($child = $fieldset->firstElementChild; $child; $child = $child->nextElementSibling) {
            if ('legend' === $child->localName) {
                return $child;
            }
        }

        return null;
    }
}
