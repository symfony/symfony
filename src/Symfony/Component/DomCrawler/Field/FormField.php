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

use Symfony\Component\DomCrawler\Crawler;

/**
 * FormField is the abstract class for all form fields.
 *
 * @author Fabien Potencier <fabien@symfony.com>
 */
abstract class FormField
{
    protected string $name;
    protected string|array|null $value = null;
    protected \DOMDocument $document;
    protected \DOMXPath $xpath {
        &get {
            $this->xpath ??= new \DOMXPath($this->node->ownerDocument);

            return $this->xpath;
        }
    }
    protected bool $disabled = false;

    /**
     * @param \DOMElement $node The node associated with this field
     */
    public function __construct(
        protected \DOMElement $node,
    ) {
        $this->name = $node->getAttribute('name');

        $this->initialize();
    }

    /**
     * Returns the label tag associated to the field or null if none.
     */
    public function getLabel(): ?\DOMElement
    {
        $xpath = new \DOMXPath($this->node->ownerDocument);

        if ($this->node->hasAttribute('id')) {
            $labels = $xpath->query(\sprintf('descendant::label[@for=%s]', Crawler::xpathLiteral($this->node->getAttribute('id'))), null, false);
            if ($labels->length > 0) {
                return $labels->item(0);
            }
        }

        $labels = $xpath->query('ancestor::label[1]', $this->node, false);

        return $labels->length > 0 ? $labels->item(0) : null;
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
     * Check if the current field is disabled.
     */
    public function isDisabled(): bool
    {
        return $this->node->hasAttribute('disabled') || $this->isInDisabledFieldset($this->node);
    }

    /**
     * Checks if the node is inside a disabled fieldset, outside of that fieldset's first legend.
     *
     * @internal
     */
    protected function isInDisabledFieldset(\DOMElement $node): bool
    {
        $child = $node;
        while (($parent = $child->parentNode) instanceof \DOMElement) {
            if ('fieldset' === $parent->nodeName && $parent->hasAttribute('disabled') && $child !== $this->getFirstLegend($parent)) {
                return true;
            }

            $child = $parent;
        }

        return false;
    }

    /**
     * Initializes the form field.
     */
    abstract protected function initialize(): void;

    private function getFirstLegend(\DOMElement $fieldset): ?\DOMElement
    {
        foreach ($fieldset->childNodes as $child) {
            if ($child instanceof \DOMElement && 'legend' === $child->nodeName) {
                return $child;
            }
        }

        return null;
    }
}
