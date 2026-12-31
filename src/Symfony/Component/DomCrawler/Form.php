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

use Symfony\Component\DomCrawler\Field\ChoiceFormField;
use Symfony\Component\DomCrawler\Field\FormField;

/**
 * Form represents an HTML form.
 *
 * @author Fabien Potencier <fabien@symfony.com>
 */
class Form extends Link implements \ArrayAccess
{
    private \DOMElement $button;
    private FormFieldRegistry $fields;

    /**
     * @var \WeakMap<FormField, FormField>
     */
    private \WeakMap $previousFields;

    /**
     * @param \DOMElement $node       A \DOMElement instance
     * @param string|null $currentUri The URI of the page where the form is embedded
     * @param string|null $method     The method to use for the link (if null, it defaults to the method defined by the form)
     * @param string|null $baseHref   The URI of the <base> used for relative links, but not for empty action
     *
     * @throws \LogicException if the node is not a button inside a form tag
     */
    public function __construct(
        \DOMElement $node,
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
    public function getFormNode(): \DOMElement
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
                if ($field->isDisabled() || $field instanceof Field\FileFormField || !$field->hasValue()) {
                    continue;
                }

                $values[$name] = $field instanceof ChoiceFormField ? $field->getSubmittedValue() : $field->getValue();

                // Keep an empty selection as the fallback while looking for an earlier submitted value.
                if (!$field instanceof ChoiceFormField || [] !== $values[$name]) {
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
            if ($field instanceof Field\FileFormField && !$field->isDisabled()) {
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

    protected function getRawUri(): string
    {
        // If the form was created from a button rather than the form node, check for HTML5 action overrides
        if ($this->button !== $this->node && $this->button->hasAttribute('formaction')) {
            return $this->button->getAttribute('formaction');
        }

        return $this->node->getAttribute('action');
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

        return $this->node->getAttribute('method') ? strtoupper($this->node->getAttribute('method')) : 'GET';
    }

    /**
     * Gets the form name.
     *
     * If no name is defined on the form, an empty string is returned.
     */
    public function getName(): string
    {
        return $this->node->getAttribute('name');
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
     * @return FormField|FormField[]|FormField[][]
     *
     * @throws \InvalidArgumentException When field is not present in this form
     */
    public function get(string $name): FormField|array
    {
        return $this->fields->get($name);
    }

    /**
     * Sets a named field.
     */
    public function set(FormField $field): void
    {
        $this->fields->add($field);
    }

    /**
     * Gets all fields.
     *
     * @return FormField[]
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
     * @return FormField|FormField[]|FormField[][]
     *
     * @throws \InvalidArgumentException if the field does not exist
     */
    public function offsetGet(mixed $name): FormField|array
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
            if ($field instanceof ChoiceFormField) {
                $field->disableValidation();
            }
        }

        return $this;
    }

    /**
     * Sets the node for the form.
     *
     * Expects a 'submit' button \DOMElement and finds the corresponding form element, or the form element itself.
     *
     * @throws \LogicException If given node is not a button or input or does not have a form ancestor
     */
    protected function setNode(\DOMElement $node): void
    {
        $this->button = $node;
        if ('button' === $node->nodeName || ('input' === $node->nodeName && \in_array(strtolower($node->getAttribute('type')), ['submit', 'button', 'image'], true))) {
            if ($node->hasAttribute('form')) {
                // if the node has the HTML5-compliant 'form' attribute, use it
                $formId = $node->getAttribute('form');
                $form = self::findElementById($node->ownerDocument, $formId);
                if ('form' !== $form?->nodeName) {
                    throw new \LogicException(\sprintf('The selected node has an invalid form attribute (%s).', $formId));
                }
                $this->node = $form;

                return;
            }
            // we loop until we find a form ancestor
            do {
                if (null === $node = $node->parentNode) {
                    throw new \LogicException('The selected node does not have a form ancestor.');
                }
            } while ('form' !== $node->nodeName);
        } elseif ('form' !== $node->nodeName) {
            throw new \LogicException(\sprintf('Unable to submit on a "%s" tag.', $node->nodeName));
        }

        $this->node = $node;
    }

    /**
     * Adds form elements related to this form.
     *
     * Creates an internal copy of the submitted 'button' element and
     * the form node or the entire document depending on whether we need
     * to find non-descendant elements through HTML5 'form' attribute.
     */
    private function initialize(): void
    {
        $this->fields = new FormFieldRegistry();
        $this->previousFields = new \WeakMap();

        $xpath = new \DOMXPath($this->node->ownerDocument);

        if ('input' === $this->button->nodeName && 'image' === strtolower($this->button->getAttribute('type'))) {
            $name = $this->button->hasAttribute('name') ? $this->button->getAttribute('name') : null;
            $prefix = null === $name || '' === $name ? '' : $name.'.';

            foreach (['x', 'y'] as $axis) {
                $this->button->setAttribute('name', $prefix.$axis);
                $field = new Field\InputFormField($this->button);
                $field->setValue('0');
                $this->set($field);
            }

            if (null === $name) {
                $this->button->removeAttribute('name');
            } else {
                $this->button->setAttribute('name', $name);
            }
        } elseif ('form' !== $this->button->nodeName && '' !== $this->button->getAttribute('name')) {
            $button = new Field\InputFormField($this->button);
            $this->set($button);
        }

        $root = $this->node;
        while (null !== $root->parentNode) {
            $root = $root->parentNode;
        }

        // find form elements corresponding to the current form
        if (!$root instanceof \DOMDocument) {
            // the HTML5 form attribute is ignored outside of a document, so the elements of a detached form are its descendants
            $fieldNodes = $xpath->query('( descendant::input | descendant::button | descendant::textarea | descendant::select )[not(ancestor::datalist) and (not(ancestor::template) or ancestor::turbo-stream)]', $this->node, false);
        } elseif ($this->node === self::findElementById($this->node->ownerDocument, $this->node->getAttribute('id'))) {
            // corresponding elements are either descendants or have a matching HTML5 form attribute
            $formId = Crawler::xpathLiteral($this->node->getAttribute('id'));

            $fieldNodes = $xpath->query(\sprintf('( /descendant::input[@form=%s] | /descendant::button[@form=%1$s] | /descendant::textarea[@form=%1$s] | /descendant::select[@form=%1$s] | descendant::input[not(@form)] | descendant::button[not(@form)] | descendant::textarea[not(@form)] | descendant::select[not(@form)] )[not(ancestor::datalist) and (not(ancestor::template) or ancestor::turbo-stream)]', $formId), $this->node, false);
        } else {
            // do the xpath query with $this->node as the context node, to only find descendant elements
            // however, descendant elements with form attribute are not part of this form
            $fieldNodes = $xpath->query('( descendant::input[not(@form)] | descendant::button[not(@form)] | descendant::textarea[not(@form)] | descendant::select[not(@form)] )[not(ancestor::datalist) and (not(ancestor::template) or ancestor::turbo-stream)]', $this->node, false);
        }

        foreach ($fieldNodes as $node) {
            if ($node === $this->button && isset($button) && !str_contains($button->getName(), '[]') && !$button->isDisabled()) {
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

    private function addField(\DOMElement $node): void
    {
        if (!$node->hasAttribute('name') || '' === $name = $node->getAttribute('name')) {
            return;
        }

        $nodeName = $node->nodeName;
        if ('select' == $nodeName || 'input' == $nodeName && 'checkbox' == strtolower($node->getAttribute('type'))) {
            $this->setField(new ChoiceFormField($node));
        } elseif ('input' == $nodeName && 'radio' == strtolower($node->getAttribute('type'))) {
            // there may be other fields with the same name that are no choice
            // fields already registered (see https://github.com/symfony/symfony/issues/11689)
            if ($this->has($name) && ($field = $this->get($name)) instanceof ChoiceFormField) {
                $field->addChoice($node);
            } else {
                $this->setField(new ChoiceFormField($node));
            }
        } elseif ('input' == $nodeName && 'file' == strtolower($node->getAttribute('type'))) {
            $this->setField(new Field\FileFormField($node));
        } elseif ('input' == $nodeName && !\in_array(strtolower($node->getAttribute('type')), ['submit', 'button', 'image', 'reset'], true)) {
            $this->setField(new Field\InputFormField($node));
        } elseif ('textarea' == $nodeName) {
            $this->setField(new Field\TextareaFormField($node));
        }
    }

    private function setField(FormField $field): void
    {
        $name = $field->getName();

        if (!str_contains($name, '[]') && $this->has($name) && ($previous = $this->get($name)) instanceof FormField) {
            $this->previousFields[$field] = $previous;
        }

        $this->set($field);
    }

    /**
     * Finds the element that HTML5 form attributes with the given value refer to.
     *
     * This is the first element that has the id, even when it is not a form.
     */
    private static function findElementById(\DOMDocument $document, string $id): ?\DOMElement
    {
        if ('' === $id) {
            return null;
        }

        return (new \DOMXPath($document))->query(\sprintf('/descendant::*[@id=%s][not(ancestor::template) or ancestor::turbo-stream][1]', Crawler::xpathLiteral($id)), null, false)->item(0);
    }
}
