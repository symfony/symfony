<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Bridge\Twig\NodeVisitor;

use Symfony\Bridge\Twig\Node\SearchAndRenderBlockNode;
use Symfony\Bridge\Twig\Node\TransNode;
use Twig\Environment;
use Twig\Node\Expression\ArrayExpression;
use Twig\Node\Expression\Binary\ConcatBinary;
use Twig\Node\Expression\Binary\ElvisBinary;
use Twig\Node\Expression\Binary\NullCoalesceBinary;
use Twig\Node\Expression\ConstantExpression;
use Twig\Node\Expression\FilterExpression;
use Twig\Node\Expression\FunctionExpression;
use Twig\Node\Expression\Ternary\ConditionalTernary;
use Twig\Node\Node;
use Twig\NodeVisitor\NodeVisitorInterface;

/**
 * TranslationNodeVisitor extracts translation messages.
 *
 * @author Fabien Potencier <fabien@symfony.com>
 */
final class TranslationNodeVisitor implements NodeVisitorInterface
{
    public const UNDEFINED_DOMAIN = '_undefined';

    private const MAX_STRING_VALUES = 256;

    private bool $enabled = false;
    private array $messages = [];

    public function enable(): void
    {
        $this->enabled = true;
        $this->messages = [];
    }

    public function disable(): void
    {
        $this->enabled = false;
        $this->messages = [];
    }

    public function getMessages(): array
    {
        return $this->messages;
    }

    public function enterNode(Node $node, Environment $env): Node
    {
        if (!$this->enabled) {
            return $node;
        }

        if ($node instanceof FilterExpression && \in_array($filter = $this->getFilterName($node), ['trans', 'trans_html'], true)) {
            $domain = $this->getReadDomainFromArguments($node->getNode('arguments'), 'trans_html' === $filter ? 2 : 1);

            foreach ($this->getStringValues($node->getNode('node')) as $message) {
                $this->messages[] = [$message, $domain];
            }
        } elseif (
            $node instanceof FunctionExpression
            && 't' === $node->getAttribute('name')
        ) {
            $nodeArguments = $node->getNode('arguments');
            $domain = $this->getReadDomainFromArguments($nodeArguments, 2);

            foreach ($this->getStringValues($this->getArgument($nodeArguments, 'message', 0)) as $message) {
                $this->messages[] = [$message, $domain];
            }
        } elseif ($node instanceof TransNode) {
            // extract trans nodes, their message is trimmed when they are compiled
            $this->messages[] = [
                str_replace('%%', '%', trim($node->getNode('body')->getAttribute('data'))),
                $node->hasNode('domain') ? $this->getReadDomainFromNode($node->getNode('domain')) : null,
            ];
        } elseif ($node instanceof SearchAndRenderBlockNode) {
            array_push($this->messages, ...$this->getFormMessagesFromNode($node));
        }

        return $node;
    }

    public function leaveNode(Node $node, Environment $env): ?Node
    {
        return $node;
    }

    public function getPriority(): int
    {
        return 0;
    }

    private function getFilterName(FilterExpression $node): string
    {
        return $node->hasAttribute('twig_callable') ? $node->getAttribute('twig_callable')->getName() : $node->getNode('filter')->getAttribute('value');
    }

    private function getArgument(Node $arguments, string $name, int $index): ?Node
    {
        return match (true) {
            $arguments->hasNode($name) => $arguments->getNode($name),
            $arguments->hasNode($index) => $arguments->getNode($index),
            default => null,
        };
    }

    private function getReadDomainFromArguments(Node $arguments, int $index): ?string
    {
        return ($argument = $this->getArgument($arguments, 'domain', $index)) ? $this->getReadDomainFromNode($argument) : null;
    }

    private function getReadDomainFromNode(Node $node): ?string
    {
        if ($node instanceof ConstantExpression) {
            return $node->getAttribute('value');
        }

        if (
            $node instanceof FunctionExpression
            && 'constant' === $node->getAttribute('name')
        ) {
            $nodeArguments = $node->getNode('arguments');
            if ($nodeArguments->getIterator()->current() instanceof ConstantExpression) {
                $constantName = $nodeArguments->getIterator()->current()->getAttribute('value');
                if (\defined($constantName)) {
                    $value = \constant($constantName);
                    if (\is_string($value)) {
                        return $value;
                    }
                }
            }
        }

        return self::UNDEFINED_DOMAIN;
    }

    private function getFormMessagesFromNode(SearchAndRenderBlockNode $node): array
    {
        $names = match ($node->getAttribute('name')) {
            'form_label', 'form_widget' => ['label'],
            'form_help' => ['help'],
            'form_row' => ['label', 'help'],
            default => [],
        };

        if (!$names) {
            return [];
        }

        $arguments = $node->getNode('arguments');
        $isFormLabel = 'form_label' === $node->getAttribute('name');
        $variablesIndex = $isFormLabel ? 2 : 1;
        $variables = [];

        if ($arguments->hasNode($variablesIndex) && ($variablesNode = $arguments->getNode($variablesIndex)) instanceof ArrayExpression) {
            foreach ($variablesNode->getKeyValuePairs() as $pair) {
                if ($pair['key'] instanceof ConstantExpression) {
                    $variables[$pair['key']->getAttribute('value')] = $pair['value'];
                }
            }
        }

        $messages = $isFormLabel && $arguments->hasNode(1) ? $this->getStringValues($arguments->getNode(1)) : [];

        // SearchAndRenderBlockNode keeps the "label" variable unless the label argument is a non-empty constant
        if ($messages && $arguments->getNode(1) instanceof ConstantExpression) {
            unset($variables['label']);
        }

        // without a "translation_domain" variable, the theme uses the option of the form, which is not known here
        $domain = null;

        if (isset($variables['translation_domain'])) {
            if ($variables['translation_domain'] instanceof ConstantExpression && false === $variables['translation_domain']->getAttribute('value')) {
                return [];
            }

            $domain = $this->getReadDomainFromNode($variables['translation_domain']);
        }

        foreach ($names as $name) {
            array_push($messages, ...$this->getStringValues($variables[$name] ?? null));
        }

        return \array_map(static fn (string $message) => [$message, $domain], $messages);
    }

    /**
     * @return list<string> The non-empty strings that the node can evaluate to, as far as they are known
     */
    private function getStringValues(?Node $node): array
    {
        return $node ? array_values(array_unique(array_filter($this->resolveStringValues($node), static fn (string $value) => '' !== $value))) : [];
    }

    /**
     * @return list<string>
     */
    private function resolveStringValues(Node $node): array
    {
        if ($node instanceof ConstantExpression) {
            return [(string) $node->getAttribute('value')];
        }

        if ($node instanceof ConcatBinary) {
            $rights = $this->resolveStringValues($node->getNode('right'));
            $values = [];

            foreach ($this->resolveStringValues($node->getNode('left')) as $left) {
                foreach ($rights as $right) {
                    if (self::MAX_STRING_VALUES <= \count($values)) {
                        return [];
                    }

                    $values[] = $left.$right;
                }
            }

            return $values;
        }

        if ($node instanceof ConditionalTernary || $node instanceof ElvisBinary || $node instanceof NullCoalesceBinary) {
            $nodes = [$node->getNode('left'), $node->getNode('right')];
        } elseif ($node instanceof FilterExpression && 'default' === $this->getFilterName($node)) {
            $nodes = [$node->getNode('node'), $this->getArgument($node->getNode('arguments'), 'default', 0)];
        } else {
            return [];
        }

        // each branch is a message on its own, so keep the known ones even when the other is dynamic
        return array_merge(...\array_map($this->resolveStringValues(...), array_filter($nodes)));
    }
}
