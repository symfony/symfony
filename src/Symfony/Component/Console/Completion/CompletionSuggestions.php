<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Console\Completion;

use Symfony\Component\Console\Input\InputOption;

/**
 * Stores all completion suggestions for the current input.
 *
 * @author Wouter de Jong <wouter@wouterj.nl>
 */
final class CompletionSuggestions
{
    private array $valueSuggestions = [];
    private array $optionSuggestions = [];
    private ?string $pathSuggestion = null;
    private array $pathExtensions = [];

    /**
     * Add a suggested value for an input option or argument.
     *
     * @return $this
     */
    public function suggestValue(string|Suggestion $value): static
    {
        $this->valueSuggestions[] = !$value instanceof Suggestion ? new Suggestion($value) : $value;

        return $this;
    }

    /**
     * Add multiple suggested values at once for an input option or argument.
     *
     * @param list<string|Suggestion> $values
     *
     * @return $this
     */
    public function suggestValues(array $values): static
    {
        foreach ($values as $value) {
            $this->suggestValue($value);
        }

        return $this;
    }

    /**
     * Add a suggestion for an input option name.
     *
     * @return $this
     */
    public function suggestOption(InputOption $option): static
    {
        if (!$option->isHidden()) {
            $this->optionSuggestions[] = $option;
        }

        return $this;
    }

    /**
     * Add multiple suggestions for input option names at once.
     *
     * @param InputOption[] $options
     *
     * @return $this
     */
    public function suggestOptions(array $options): static
    {
        foreach ($options as $option) {
            $this->suggestOption($option);
        }

        return $this;
    }

    /**
     * Lets the shell complete file system paths, in addition to the suggested values.
     *
     * Pass suffix patterns such as "*.twig" or "*.html.twig" to filter files.
     * Directories are always suggested. Other patterns keep all paths available.
     * Completion API version 2 suggests all paths and version 1 ignores path suggestions.
     *
     * @return $this
     */
    public function suggestPaths(string ...$patterns): static
    {
        if ('paths' === $this->pathSuggestion && !$this->pathExtensions) {
            return $this;
        }

        $this->pathSuggestion = 'paths';
        $extensions = [];
        foreach ($patterns as $pattern) {
            // Only literal suffixes can be passed to the native completion of every shell.
            if (!preg_match('/^\*\.([a-zA-Z0-9][a-zA-Z0-9_.+-]*)$/D', $pattern, $match)) {
                $this->pathExtensions = [];

                return $this;
            }
            $extensions[] = $match[1];
        }
        $this->pathExtensions = $extensions ? array_values(array_unique(array_merge($this->pathExtensions, $extensions))) : [];

        return $this;
    }

    /**
     * Lets the shell complete directory paths, in addition to the suggested values.
     *
     * Completion scripts installed by older versions of Symfony ignore it.
     *
     * @return $this
     */
    public function suggestDirectories(): static
    {
        $this->pathSuggestion ??= 'directories';

        return $this;
    }

    /**
     * @return InputOption[]
     */
    public function getOptionSuggestions(): array
    {
        return $this->optionSuggestions;
    }

    /**
     * @return Suggestion[]
     */
    public function getValueSuggestions(): array
    {
        return $this->valueSuggestions;
    }

    /**
     * Returns the kind of paths the shell should complete, if any.
     *
     * @return 'paths'|'directories'|null
     */
    public function getPathSuggestion(): ?string
    {
        return $this->pathSuggestion;
    }

    /**
     * @return list<string> The file extensions to suggest, or an empty list for unrestricted paths
     */
    public function getPathExtensions(): array
    {
        return $this->pathExtensions;
    }
}
