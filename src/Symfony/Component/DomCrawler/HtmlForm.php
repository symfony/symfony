<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\DomCrawler;

use Symfony\Component\DomCrawler\Field\HtmlChoiceFormField;
use Symfony\Component\DomCrawler\Field\HtmlFormField;

/**
 * HtmlForm represents an HTML form.
 *
 * @author Fabien Potencier <fabien@symfony.com>
 *
 * @implements \ArrayAccess<string, HtmlFormField|array<HtmlFormField>>
 */
class HtmlForm extends HtmlLink implements \ArrayAccess
{
    private \Dom\Element $button;
    private HtmlFormFieldRegistry $fields;

    /**
     * @var \WeakMap<HtmlFormField, HtmlFormField>
     */
    private \WeakMap $previousFields;

    /**
     * @param string|null $currentUri The URI of the page where the form is embedded
     * @param string|null $method     The method to use for the link (if null, it defaults to the method defined by the form)
     * @param string|null $baseHref   The URI of the <base> used for relative links, but not for empty action
     *
     * @throws \LogicException if the node is not a button inside a form tag
     */
    public function __construct(
        \Dom\Element $node,
        ?string $currentUri = null,
        ?string $method = null,
        private ?string $baseHref = null,
    ) {
        parent::__construct($node, $currentUri, $method);

        $this->initialize();
    }

    /**
     * Gets the form node associated with this form.
     */
    public function getFormNode(): \Dom\Element
    {
        return $this->node;
    }

    /**
     * Sets the value of the fields.
     *
     * @param array $values An array of field values
     *
     * @return $this
     */
    public function setValues(array $values): static
    {
        foreach ($values as $name => $value) {
            $this->fields->set($name, $value);
        }

        return $this;
    }

    /**
     * Gets the field values.
     *
     * The returned array does not include file fields (@see getFiles).
     */
    public function getValues(): array
    {
        $values = [];
        foreach ($this->fields->all() as $name => $field) {
            // when several fields have the same name, the last one that has a value to submit wins
            for (; $field; $field = $this->previousFields[$field] ?? null) {
                if ($field->isDisabled() || $field instanceof Field\HtmlFileFormField || !$field->hasValue()) {
                    continue;
                }

                $values[$name] = $field instanceof HtmlChoiceFormField ? $field->getSubmittedValue() : $field->getValue();

                // Keep an empty selection as the fallback while looking for an earlier submitted value.
                if (!$field instanceof HtmlChoiceFormField || [] !== $values[$name]) {
                    break;
                }
            }
        }

        return $values;
    }

    /**
     * Gets the file field values.
     */
    public function getFiles(): array
    {
        if (!\in_array($this->getMethod(), ['POST', 'PUT', 'DELETE', 'PATCH'], true)) {
            return [];
        }

        $files = [];

        foreach ($this->fields->all() as $name => $field) {
            if ($field instanceof Field\HtmlFileFormField && !$field->isDisabled()) {
                $files[$name] = $field->getValue();
            }
        }

        return $files;
    }

    /**
     * Gets the field values as PHP.
     *
     * This method converts fields with the array notation
     * (like foo[bar] to arrays) like PHP does.
     */
    public function getPhpValues(): array
    {
        $fields = $this->getValues();
        $values = null;
        $offset = 0;
        foreach ($fields as $name => $value) {
            if (null === $values) {
                // Simple string fields already have their submitted form. PHP treats leading spaces and null bytes specially.
                if (\is_string($value) && \is_string($name) && '' !== $name && ' ' !== $name[0] && !str_contains($name, '[') && !str_contains($name, "\0")) {
                    ++$offset;
                    continue;
                }

                // Keep the preceding fields in order and expand the rest as usual.
                $values = $offset ? [\array_slice($fields, 0, $offset, true)] : [];
            }

            $qs = http_build_query([$name => $value], '', '&');
            if ($qs) {
                // parse_str() strips leading spaces and ignores names that start with a bracket
                parse_str($qs, $expandedValue);

                if (!$expandedValue) {
                    $values[] = [$name => $value];
                    continue;
                }

                $varName = substr($name, 0, strspn($name, ' ') + \strlen(key($expandedValue)));
                $values[] = [$varName => current($expandedValue)];
            }
        }

        if (null === $values) {
            return $fields;
        }

        unset($fields);

        return array_replace_recursive([], ...$values);
    }

    /**
     * Gets the file field values as PHP.
     *
     * This method converts fields with the array notation
     * (like foo[bar] to arrays) like PHP does.
     * The returned array is consistent with the array for field values
     * (@see getPhpValues), rather than uploaded files found in $_FILES.
     * For a compound file field foo[bar] it will create foo[bar][name],
     * instead of foo[name][bar] which would be found in $_FILES.
     */
    public function getPhpFiles(): array
    {
        $values = [];
        foreach ($this->getFiles() as $name => $value) {
            $qs = http_build_query([$name => $value], '', '&');
            if ($qs) {
                // parse_str() strips leading spaces and ignores names that start with a bracket
                parse_str($qs, $expandedValue);

                if (!$expandedValue) {
                    $values[] = [$name => $value];
                    continue;
                }

                $varName = substr($name, 0, strspn($name, ' ') + \strlen(key($expandedValue)));

                array_walk_recursive(
                    $expandedValue,
                    static function (&$value, $key) {
                        if (ctype_digit($value) && ('size' === $key || 'error' === $key)) {
                            $value = (int) $value;
                        }
                    }
                );

                reset($expandedValue);

                $values[] = [$varName => current($expandedValue)];
            }
        }

        return array_replace_recursive([], ...$values);
    }

    /**
     * Gets the URI of the form.
     *
     * The returned URI is not the same as the form "action" attribute.
     * This method merges the value if the method is GET to mimics
     * browser behavior.
     */
    public function getUri(): string
    {
        $uri = parent::getUri();

        if (!\in_array($this->getMethod(), ['POST', 'PUT', 'DELETE', 'PATCH'], true)) {
            $currentParameters = [];
            if ($query = parse_url($uri, \PHP_URL_QUERY)) {
                parse_str($query, $currentParameters);
            }

            $queryString = http_build_query(array_replace($currentParameters, $this->getValues()), '', '&');

            $base = substr($uri, 0, strcspn($uri, '?#'));
            $fragment = strstr($uri, '#') ?: '';
            $uri = $base.('' !== $queryString ? '?'.$queryString : '').$fragment;
        }

        return $uri;
    }

    /**
     * Gets the form method.
     *
     * If no method is defined in the form, GET is returned.
     */
    public function getMethod(): string
    {
        if (null !== $this->method) {
            return $this->method;
        }

        // If the form was created from a button rather than the form node, check for HTML5 method override
        if ($this->button !== $this->node && $this->button->getAttribute('formmethod')) {
            return strtoupper($this->button->getAttribute('formmethod'));
        }

        return strtoupper($this->node->getAttribute('method') ?: 'GET');
    }

    /**
     * Gets the form name.
     *
     * If no name is defined on the form, an empty string is returned.
     */
    public function getName(): string
    {
        return $this->node->getAttribute('name') ?? '';
    }

    /**
     * Returns true if the named field exists.
     */
    public function has(string $name): bool
    {
        return $this->fields->has($name);
    }

    /**
     * Removes a field from the form.
     */
    public function remove(string $name): void
    {
        $this->fields->remove($name);
    }

    /**
     * Gets a named field.
     *
     * @return HtmlFormField|HtmlFormField[]|HtmlFormField[][]
     *
     * @throws \InvalidArgumentException When field is not present in this form
     */
    public function get(string $name): HtmlFormField|array
    {
        return $this->fields->get($name);
    }

    /**
     * Sets a named field.
     */
    public function set(HtmlFormField $field): void
    {
        $this->fields->add($field);
    }

    /**
     * Gets all fields.
     *
     * @return HtmlFormField[]
     */
    public function all(): array
    {
        return $this->fields->all();
    }

    /**
     * Returns true if the named field exists.
     *
     * @param string $name The field name
     */
    public function offsetExists(mixed $name): bool
    {
        return $this->has($name);
    }

    /**
     * Gets the value of a field.
     *
     * @param string $name The field name
     *
     * @return HtmlFormField|HtmlFormField[]|HtmlFormField[][]
     *
     * @throws \InvalidArgumentException if the field does not exist
     */
    public function offsetGet(mixed $name): HtmlFormField|array
    {
        return $this->fields->get($name);
    }

    /**
     * Sets the value of a field.
     *
     * @param string       $name  The field name
     * @param string|array $value The value of the field
     *
     * @throws \InvalidArgumentException if the field does not exist
     */
    public function offsetSet(mixed $name, mixed $value): void
    {
        $this->fields->set($name, $value);
    }

    /**
     * Removes a field from the form.
     *
     * @param string $name The field name
     */
    public function offsetUnset(mixed $name): void
    {
        $this->fields->remove($name);
    }

    /**
     * Disables validation.
     *
     * @return $this
     */
    public function disableValidation(): static
    {
        foreach ($this->fields->all() as $field) {
            if ($field instanceof HtmlChoiceFormField) {
                $field->disableValidation();
            }
        }

        return $this;
    }

    protected function getRawUri(): string
    {
        // If the form was created from a button rather than the form node, check for HTML5 action overrides
        if ($this->button !== $this->node && $this->button->hasAttribute('formaction')) {
            return $this->button->getAttribute('formaction');
        }

        return $this->node->getAttribute('action') ?? '';
    }

    /**
     * Sets the node for the form.
     *
     * Expects a 'submit' button and finds the corresponding form element, or the form element itself.
     *
     * @throws \LogicException If given node is not a button or input or does not have a form ancestor
     */
    protected function setNode(\Dom\Element $node): void
    {
        $this->button = $node;
        if ('button' === $node->localName || ('input' === $node->localName && \in_array(strtolower($node->getAttribute('type') ?? ''), ['submit', 'button', 'image'], true))) {
            if ($node->isConnected && $node->hasAttribute('form')) {
                $formId = $node->getAttribute('form');
                $node = $node->ownerDocument->getElementById($formId);
                if ('form' !== $node?->localName) {
                    throw new \LogicException(\sprintf('The selected node has an invalid form attribute (%s).', $formId));
                }
            } elseif (null === $node = $node->closest('form')) {
                throw new \LogicException('The selected node does not have a form ancestor.');
            }
        } elseif ('form' !== $node->localName) {
            throw new \LogicException(\sprintf('Unable to submit on a "%s" tag.', $node->localName));
        }

        $this->node = $node;
    }

    /**
     * Adds the submit button and the fields of the form.
     */
    private function initialize(): void
    {
        $this->fields = new HtmlFormFieldRegistry();
        $this->previousFields = new \WeakMap();
        $button = null;

        if ('input' === $this->button->localName && 'image' === strtolower($this->button->getAttribute('type') ?? '')) {
            $name = $this->button->getAttribute('name');
            $prefix = '' === ($name ?? '') ? '' : $name.'.';

            foreach (['x', 'y'] as $axis) {
                $this->button->setAttribute('name', $prefix.$axis);
                $field = new Field\HtmlInputFormField($this->button);
                $field->setValue('0');
                $this->set($field);
            }

            if (null === $name) {
                $this->button->removeAttribute('name');
            } else {
                $this->button->setAttribute('name', $name);
            }
        } elseif ('form' !== $this->button->localName && '' !== ($this->button->getAttribute('name') ?? '')) {
            $button = new Field\HtmlInputFormField($this->button);
            $this->set($button);
        }

        foreach ($this->getFieldNodes() as $node) {
            if ($node === $this->button && $button && !str_contains($button->getName(), '[]') && !$button->isDisabled()) {
                // A preceding field may have overwritten the button registered first.
                $this->set($button);
            } else {
                $this->addField($node);
            }
        }

        if ($this->baseHref && '' !== $this->getRawUri()) {
            $this->currentUri = $this->baseHref;
        }
    }

    /**
     * Yields the elements whose form owner is this form, in tree order.
     *
     * @see https://html.spec.whatwg.org/multipage/form-control-infrastructure.html#association-of-controls-and-forms
     *
     * @return \Generator<\Dom\Element>
     */
    private function getFieldNodes(): \Generator
    {
        $document = $this->node->ownerDocument;
        $isConnected = $this->node->isConnected;
        $id = $this->node->getAttribute('id') ?? '';

        // the "form" attribute refers to the first element that has the given id, and it is ignored outside of a document
        $canBeReferenced = $this->node === $document->getElementById($id);

        foreach (($canBeReferenced ? $document : $this->node)->querySelectorAll('button, input, select, textarea') as $node) {
            $isReference = $isConnected && $node->hasAttribute('form');

            if ($isReference && (!$canBeReferenced || $id !== $node->getAttribute('form'))) {
                continue;
            }

            $form = null;
            for ($ancestor = $node->parentElement; $ancestor; $ancestor = $ancestor->parentElement) {
                if ('datalist' === $ancestor->localName) {
                    continue 2;
                }
                if ('form' === $ancestor->localName) {
                    $form ??= $ancestor;
                }
            }

            if ($isReference || $this->node === $form) {
                yield $node;
            }
        }
    }

    private function addField(\Dom\Element $node): void
    {
        if ('' === $name = $node->getAttribute('name') ?? '') {
            return;
        }

        if ('select' === $node->localName) {
            $this->setField(new HtmlChoiceFormField($node));

            return;
        }

        if ('textarea' === $node->localName) {
            $this->setField(new Field\HtmlTextareaFormField($node));

            return;
        }

        if ('input' !== $node->localName) {
            return;
        }

        switch (strtolower($node->getAttribute('type') ?? '')) {
            case 'checkbox':
                $this->setField(new HtmlChoiceFormField($node));
                break;
            case 'radio':
                // fields that are not radios can have the same name
                if ($this->has($name) && ($field = $this->get($name)) instanceof HtmlChoiceFormField) {
                    $field->addChoice($node);
                } else {
                    $this->setField(new HtmlChoiceFormField($node));
                }
                break;
            case 'file':
                $this->setField(new Field\HtmlFileFormField($node));
                break;
            case 'submit':
            case 'button':
            case 'image':
            case 'reset':
                break;
            default:
                $this->setField(new Field\HtmlInputFormField($node));
        }
    }

    private function setField(HtmlFormField $field): void
    {
        $name = $field->getName();

        if (!str_contains($name, '[]') && $this->has($name) && ($previous = $this->get($name)) instanceof HtmlFormField) {
            $this->previousFields[$field] = $previous;
        }

        $this->set($field);
    }
}
