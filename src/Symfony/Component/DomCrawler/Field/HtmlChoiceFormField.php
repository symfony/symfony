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
 * HtmlChoiceFormField represents a choice form field.
 *
 * It is constructed from an HTML select tag, or an HTML checkbox, or radio inputs.
 *
 * @author Fabien Potencier <fabien@symfony.com>
 */
class HtmlChoiceFormField extends HtmlFormField
{
    private string $type;
    private bool $multiple;

    /**
     * @var list<array{value: string, text: string, disabled: bool}>
     */
    private array $options;

    private ?int $selectedOption = null;
    private array $selectedOptions = [];
    private bool $validationDisabled = false;
    private ?int $checkedRadio = null;

    /**
     * Returns true if the field should be included in the submitted values.
     */
    public function hasValue(): bool
    {
        return null !== $this->value;
    }

    /**
     * Checks if the field, or the option it has selected, is disabled.
     */
    public function isDisabled(): bool
    {
        // each radio of a group can be disabled, so look at the checked one only
        if ('radio' === $this->type) {
            return null !== $this->checkedRadio && $this->options[$this->checkedRadio]['disabled'];
        }

        return parent::isDisabled() || null !== $this->selectedOption && $this->options[$this->selectedOption]['disabled'];
    }

    /**
     * Sets the value of the field.
     */
    public function select(string|array|bool $value): void
    {
        $this->setValue($value);
    }

    /**
     * Selects an option by its visible text content.
     *
     * The match is case-sensitive and performed after collapsing ASCII
     * whitespace sequences in both the input and the option text. The
     * `label` attribute of <option> elements is not honored; only the
     * textual content is considered.
     *
     * When several options share the same text, the first one wins.
     * Disabled options remain selectable, mirroring select().
     *
     * For `<select multiple>`, an array of texts can be passed to select
     * several options at once.
     *
     * @throws \LogicException           When the field is not a select
     * @throws \InvalidArgumentException When no option matches the given text
     */
    public function selectByText(string|array $text): void
    {
        if ('select' !== $this->type) {
            throw new \LogicException(\sprintf('You cannot call selectByText() on "%s" as it is not a select (%s).', $this->name, $this->type));
        }

        $texts = (array) $text;
        $values = [];
        $selectedOptions = [];
        $selectedOption = null;
        foreach ($texts as $needle) {
            $selectedOptions[] = $selectedOption = $this->resolveTextToOption($needle);
            $values[] = $this->options[$selectedOption]['value'];
        }

        $this->setValue(\is_array($text) ? $values : $values[0]);

        if ($this->multiple) {
            $this->selectedOptions = $selectedOptions;
        } else {
            $this->selectedOption = $selectedOption;
        }
    }

    /**
     * Ticks a checkbox.
     *
     * @throws \LogicException When the type provided is not correct
     */
    public function tick(): void
    {
        if ('checkbox' !== $this->type) {
            throw new \LogicException(\sprintf('You cannot tick "%s" as it is not a checkbox (%s).', $this->name, $this->type));
        }

        $this->setValue(true);
    }

    /**
     * Unticks a checkbox.
     *
     * @throws \LogicException When the type provided is not correct
     */
    public function untick(): void
    {
        if ('checkbox' !== $this->type) {
            throw new \LogicException(\sprintf('You cannot untick "%s" as it is not a checkbox (%s).', $this->name, $this->type));
        }

        $this->setValue(false);
    }

    /**
     * Sets the value of the field.
     *
     * @throws \InvalidArgumentException When value type provided is not correct
     */
    public function setValue(string|array|bool|null $value): void
    {
        if ('checkbox' === $this->type && false === $value) {
            // uncheck
            $this->value = null;
        } elseif ('checkbox' === $this->type && true === $value) {
            // check
            $this->value = $this->options[0]['value'];
        } else {
            if (\is_array($value)) {
                if (!$this->multiple) {
                    throw new \InvalidArgumentException(\sprintf('The value for "%s" cannot be an array.', $this->name));
                }

                foreach ($value as $v) {
                    if (!$this->containsOption($v)) {
                        throw new \InvalidArgumentException(\sprintf('Input "%s" cannot take "%s" as a value (possible values: "%s").', $this->name, $v, implode('", "', array_column($this->options, 'value'))));
                    }
                }
            } elseif (!$this->containsOption($value)) {
                throw new \InvalidArgumentException(\sprintf('Input "%s" cannot take "%s" as a value (possible values: "%s").', $this->name, $value, implode('", "', array_column($this->options, 'value'))));
            }

            if ($this->multiple) {
                $value = (array) $value;
            }

            if (\is_array($value)) {
                $this->value = $value;
                $this->selectedOptions = [];
                foreach ($value as $key => $v) {
                    if (null !== $i = $this->findOption($v, $this->selectedOptions)) {
                        $this->selectedOptions[$key] = $i;
                    }
                }
            } else {
                parent::setValue($value);

                if ('radio' === $this->type) {
                    $this->checkRadio($this->value);
                } elseif ('select' === $this->type) {
                    $this->selectedOption = $this->findOption($this->value);
                }
            }
        }
    }

    /**
     * Adds a choice to the current ones.
     *
     * @throws \LogicException When choice provided is neither multiple, radio nor select,
     *                         or when the node tag does not match the field type
     */
    public function addChoice(\Dom\Element $node): void
    {
        if (!$this->multiple && !\in_array($this->type, ['radio', 'select'], true)) {
            throw new \LogicException(\sprintf('Unable to add a choice for "%s" as it is neither multiple, a radio button nor a select field (type is "%s").', $this->name, $this->type));
        }

        $expectedTag = 'select' === $this->type ? 'option' : 'input';
        if ($expectedTag !== $node->localName) {
            throw new \LogicException(\sprintf('Unable to add a choice for "%s": expected an "%s" tag, got "%s".', $this->name, $expectedTag, $node->localName));
        }

        $option = $this->buildOptionValue($node);
        $this->options[] = $option;

        if ($node->hasAttribute('select' === $this->type ? 'selected' : 'checked')) {
            if ($this->multiple) {
                $this->value[] = $option['value'];
                $this->selectedOptions[array_key_last($this->value)] = array_key_last($this->options);
            } else {
                $this->value = $option['value'];
                if ('radio' === $this->type) {
                    $this->checkedRadio = array_key_last($this->options);
                } else {
                    $this->selectedOption = array_key_last($this->options);
                }
            }
        }
    }

    /**
     * Returns the value to submit, without the values of the selected options that are disabled.
     *
     * @internal
     */
    public function getSubmittedValue(): string|array|null
    {
        $value = $this->getValue();

        if (!$this->multiple) {
            return $value;
        }

        $isList = array_is_list($value);
        foreach ($this->selectedOptions as $key => $i) {
            if ($this->options[$i]['disabled']) {
                unset($value[$key]);
            }
        }

        return $isList ? array_values($value) : $value;
    }

    /**
     * Returns the type of the choice field (radio, select, or checkbox).
     */
    public function getType(): string
    {
        return $this->type;
    }

    /**
     * Returns true if the field accepts multiple values.
     */
    public function isMultiple(): bool
    {
        return $this->multiple;
    }

    /**
     * Disables the internal validation of the field.
     *
     * @return $this
     */
    public function disableValidation(): static
    {
        $this->validationDisabled = true;

        return $this;
    }

    /**
     * Initializes the form field.
     *
     * @throws \LogicException When node type is incorrect
     */
    protected function initialize(): void
    {
        if ('input' !== $this->node->localName && 'select' !== $this->node->localName) {
            throw new \LogicException(\sprintf('An HtmlChoiceFormField can only be created from an input or select tag (%s given).', $this->node->localName));
        }

        $this->value = $this->selectedOption = $this->checkedRadio = null;
        $this->options = $this->selectedOptions = [];
        $this->multiple = false;

        if ('input' === $this->node->localName) {
            $this->type = strtolower($this->node->getAttribute('type') ?? '');

            if ('checkbox' !== $this->type && 'radio' !== $this->type) {
                throw new \LogicException(\sprintf('An HtmlChoiceFormField can only be created from an input tag with a type of checkbox or radio (given type is "%s").', $this->node->getAttribute('type')));
            }

            $this->options[] = $option = $this->buildOptionValue($this->node);

            if ($this->node->hasAttribute('checked')) {
                $this->value = $option['value'];
                $this->checkedRadio = 'radio' === $this->type ? 0 : null;
            }

            return;
        }

        $this->type = 'select';

        if ($this->multiple = $this->node->hasAttribute('multiple')) {
            $this->value = [];
            if (str_ends_with($this->name, '[]')) {
                $this->name = substr($this->name, 0, -2);
            }
        }

        foreach ($this->node->querySelectorAll('option') as $i => $node) {
            $this->options[] = $option = $this->buildOptionValue($node);

            if (!$node->hasAttribute('selected')) {
                continue;
            }

            if ($this->multiple) {
                $this->value[] = $option['value'];
                $this->selectedOptions[] = $i;
            } else {
                $this->value = $option['value'];
                $this->selectedOption = $i;
            }
        }

        if ($this->multiple || !$this->options || null !== $this->selectedOption) {
            return;
        }

        if (preg_match('/^[\t\n\f\r ]*\+?([0-9]+)/', $this->node->getAttribute('size') ?? '', $matches) && 1 < $matches[1]) {
            return;
        }

        // when no option of a simple select box is selected, the first enabled one is
        $this->selectedOption = 0;

        foreach ($this->options as $i => $option) {
            if (!$option['disabled']) {
                $this->selectedOption = $i;

                break;
            }
        }

        $this->value = $this->options[$this->selectedOption]['value'];
    }

    /**
     * Strips and collapses ASCII whitespace, the same way HtmlCrawler::text() does.
     */
    private static function normalizeWhitespace(string $string): string
    {
        return trim(preg_replace("/(?:[ \n\r\t\x0C]{2,}+|[\n\r\t\x0C])/", ' ', $string), " \n\r\t\x0C");
    }

    private function resolveTextToOption(string $text): int
    {
        $needle = self::normalizeWhitespace($text);
        foreach ($this->options as $i => $option) {
            if ($option['text'] === $needle) {
                return $i;
            }
        }

        throw new \InvalidArgumentException(\sprintf('Input "%s" has no option with text "%s" (possible texts: "%s").', $this->name, $text, implode('", "', array_column($this->options, 'text'))));
    }

    /**
     * Returns the value, the normalized text content and the disabled flag of an option.
     *
     * @return array{value: string, text: string, disabled: bool}
     */
    private function buildOptionValue(\Dom\Element $node): array
    {
        if ('option' !== $node->localName) {
            return ['value' => $node->getAttribute('value') ?? 'on', 'text' => '', 'disabled' => $node->hasAttribute('disabled') || $this->isInDisabledFieldset($node)];
        }

        $content = $node;

        // the text of an option doesn't include the content of its scripts
        if ($node->firstElementChild) {
            $content = $node->cloneNode(true);

            foreach ($content->querySelectorAll('script') as $script) {
                $script->remove();
            }
        }

        $text = self::normalizeWhitespace($content->textContent);
        $group = $node->parentNode;
        $isGroupDisabled = $group instanceof \Dom\Element && 'optgroup' === $group->localName && $group->hasAttribute('disabled');

        return ['value' => $node->getAttribute('value') ?? $text, 'text' => $text, 'disabled' => $isGroupDisabled || $node->hasAttribute('disabled')];
    }

    /**
     * Checks whether given value is in the existing options.
     */
    private function containsOption(string $optionValue): bool
    {
        if ($this->validationDisabled) {
            return true;
        }

        foreach ($this->options as $option) {
            if ($option['value'] == $optionValue) {
                return true;
            }
        }

        return false;
    }

    private function findOption(string $value, array $selected = []): ?int
    {
        $fallback = null;
        foreach ($this->options as $i => $option) {
            if ($option['value'] != $value || \in_array($i, $selected, true)) {
                continue;
            }

            if ($option['value'] === $value) {
                return $i;
            }

            $fallback ??= $i;
        }

        return $fallback;
    }

    /**
     * Checks the first enabled radio with the given value, or the first one with that value if all are disabled.
     */
    private function checkRadio(string $value): void
    {
        $this->checkedRadio = $fallback = null;

        foreach ($this->options as $i => $option) {
            if ($option['value'] === $value) {
                $this->checkedRadio ??= $i;

                if (!$option['disabled']) {
                    $this->checkedRadio = $i;

                    return;
                }
            } elseif ($option['value'] == $value && (null === $fallback || $this->options[$fallback]['disabled'])) {
                $fallback = $i;
            }
        }

        $this->checkedRadio ??= $fallback;
    }
}
