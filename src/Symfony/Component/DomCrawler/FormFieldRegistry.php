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

use Symfony\Component\DomCrawler\Field\FileFormField;
use Symfony\Component\DomCrawler\Field\FormField;

/**
 * This is an internal class that must not be used directly.
 *
 * @internal
 */
class FormFieldRegistry
{
    private array $fields = [];
    private string $base = '';

    /**
     * Adds a field to the registry.
     */
    public function add(FormField $field): void
    {
        $segments = $this->getSegments($field->getName());

        $target = &$this->fields;
        while ($segments) {
            if (!\is_array($target)) {
                $target = [];
            }
            $path = array_shift($segments);
            if ('' === $path) {
                $target = &$target[];
            } else {
                $target = &$target[$path];
            }
        }
        $target = $field;
    }

    /**
     * Removes a field based on the fully qualified name and its children from the registry.
     */
    public function remove(string $name): void
    {
        $segments = $this->getSegments($name);
        $target = &$this->fields;
        while (\count($segments) > 1) {
            $path = array_shift($segments);
            if (!\is_array($target) || !\array_key_exists($path, $target)) {
                return;
            }
            $target = &$target[$path];
        }
        if (\is_array($target)) {
            unset($target[array_shift($segments)]);
        }
    }

    /**
     * Returns the value of the field based on the fully qualified name and its children.
     *
     * @return FormField|FormField[]|FormField[][]
     *
     * @throws \InvalidArgumentException if the field does not exist
     */
    public function &get(string $name): FormField|array
    {
        $segments = $this->getSegments($name);
        $target = &$this->fields;
        foreach ($segments as $path) {
            if (\is_array($target) && !\array_key_exists($path, $target) && $file = $this->createNextFile($target, $path)) {
                $target[$path] = $file;
            }
            if (!\is_array($target) || !\array_key_exists($path, $target)) {
                $unreachable = $path;

                break;
            }
            $target = &$target[$path];
        }

        if (isset($unreachable)) {
            unset($segments);

            throw new \InvalidArgumentException(\sprintf('Unreachable field "%s".', $unreachable));
        }

        return $target;
    }

    /**
     * Tests whether the form has the given field based on the fully qualified name.
     */
    public function has(string $name): bool
    {
        $target = $this->fields;
        foreach ($this->getSegments($name) as $path) {
            if (!\is_array($target) || !\array_key_exists($path, $target)) {
                return false;
            }
            $target = $target[$path];
        }

        return true;
    }

    /**
     * Set the value of a field based on the fully qualified name and its children.
     *
     * @throws \InvalidArgumentException if the field does not exist
     */
    public function set(string $name, mixed $value): void
    {
        $target = &$this->get($name);
        if ((!\is_array($value) && $target instanceof FormField) || $target instanceof Field\ChoiceFormField) {
            $target->setValue($value);
        } elseif (\is_array($value)) {
            $registry = new static();
            $registry->base = $name;
            $registry->fields = $value;
            foreach ($registry->all() as $k => $v) {
                $this->set($k, $v);
            }
        } else {
            throw new \InvalidArgumentException(\sprintf('Cannot set value on a compound field "%s".', $name));
        }
    }

    /**
     * Returns the list of field with their value.
     *
     * @return FormField[] The list of fields as [string] Fully qualified name => (mixed) value)
     */
    public function all(): array
    {
        return $this->walk($this->fields, $this->base);
    }

    /**
     * Transforms a PHP array in a list of fully qualified name / value.
     */
    private function walk(array $array, ?string $base = '', array &$output = []): array
    {
        foreach ($array as $k => $v) {
            $path = '' !== (string) $base ? \sprintf('%s[%s]', $base, $k) : $k;
            if (\is_array($v)) {
                $this->walk($v, $path, $output);
            } else {
                $output[$path] = $v;
            }
        }

        return $output;
    }

    /**
     * Splits a field name into segments as PHP does.
     *
     *     getSegments('base[foo][3][]') = ['base', 'foo', '3', ''];
     *
     * @return string[]
     */
    private function getSegments(string $name): array
    {
        if (!str_contains($name, '[')) {
            return [$name];
        }

        // like PHP, ignore what follows the brackets, and only split names that have a closing one
        if (!preg_match('/^([^[]++)((?:\[[^]]*+\])++)/', $name, $m)) {
            return [$name];
        }

        return [$m[1], ...explode('][', substr($m[2], 1, -1))];
    }

    /**
     * Creates the field of one more file when the last field is an input that accepts several ones.
     */
    private function createNextFile(array $fields, string $path): ?FileFormField
    {
        $last = array_key_last($fields);

        if (!\is_int($last) || $path !== (string) ($last + 1) || !$fields[$last] instanceof FileFormField || !$fields[$last]->isMultiple()) {
            return null;
        }

        $file = clone $fields[$last];
        $file->setValue(null);

        return $file;
    }
}
