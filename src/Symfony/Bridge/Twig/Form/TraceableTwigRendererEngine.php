<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Bridge\Twig\Form;

use Symfony\Component\Form\Extension\DataCollector\FormDataCollectorInterface;
use Symfony\Component\Form\FormRendererEngineInterface;
use Symfony\Component\Form\FormView;
use Symfony\Contracts\Service\ResetInterface;
use Twig\BlockChain;

/**
 * Records how each form block is resolved and passes it to the form data collector.
 *
 * @author Benjamin Georgeault <git@wedgesama.fr>
 */
final class TraceableTwigRendererEngine implements FormRendererEngineInterface, ResetInterface
{
    /** @var list<string>|null */
    private ?array $lookupHierarchy = null;

    /** @var list<array{view: FormView, suffix: string, hierarchy: list<string>, matched: list<array{block: string, template: string, path: ?string, line: ?int}>}> */
    private array $stack = [];

    public function __construct(
        private readonly FormRendererEngineInterface $engine,
        private readonly FormDataCollectorInterface $dataCollector,
    ) {
    }

    public function setTheme(FormView $view, mixed $themes, bool $useDefaultThemes = true): void
    {
        $this->engine->setTheme($view, $themes, $useDefaultThemes);
    }

    public function getResourceForBlockName(FormView $view, string $blockName): mixed
    {
        $this->lookupHierarchy = null;

        return $this->engine->getResourceForBlockName($view, $blockName);
    }

    public function getResourceForBlockNameHierarchy(FormView $view, array $blockNameHierarchy, int $hierarchyLevel): mixed
    {
        $this->lookupHierarchy = $blockNameHierarchy;

        return $this->engine->getResourceForBlockNameHierarchy($view, $blockNameHierarchy, $hierarchyLevel);
    }

    public function getResourceHierarchyLevel(FormView $view, array $blockNameHierarchy, int $hierarchyLevel): int|false
    {
        return $this->engine->getResourceHierarchyLevel($view, $blockNameHierarchy, $hierarchyLevel);
    }

    public function renderBlock(FormView $view, mixed $resource, string $blockName, array $variables = []): string
    {
        $hierarchy = $this->lookupHierarchy;
        $this->lookupHierarchy = null;

        if (!$resource instanceof BlockChain) {
            return $this->engine->renderBlock($view, $resource, $blockName, $variables);
        }

        if (null !== $hierarchy) {
            $suffix = substr($hierarchy[0], \strlen($view->vars['block_prefixes'][0]) + 1);
        } else {
            $suffix = $blockName;
            $hierarchy = [$blockName];
        }

        [$source, $line] = $resource->getBlockSource($blockName, $variables);
        $matched = ['block' => $blockName, 'template' => $source->getName(), 'path' => $source->getPath() ?: null, 'line' => $line];

        foreach ($this->stack as $i => $entry) {
            if ($entry['view'] === $view && $entry['suffix'] === $suffix) {
                // a block calling the same helper again resumes one level up the hierarchy, so it comes first in hierarchy order
                array_unshift($this->stack[$i]['matched'], $matched);

                return $this->engine->renderBlock($view, $resource, $blockName, $variables);
            }
        }

        $this->stack[] = ['view' => $view, 'suffix' => $suffix, 'hierarchy' => $hierarchy, 'matched' => [$matched]];

        try {
            $html = $this->engine->renderBlock($view, $resource, $blockName, $variables);
        } finally {
            $frame = array_pop($this->stack);
        }

        $this->dataCollector->collectRenderingTrace($view, ['blocks' => [$suffix => ['hierarchy' => $frame['hierarchy'], 'matched' => $frame['matched']]]]);

        return $html;
    }

    public function reset(): void
    {
        if ($this->engine instanceof ResetInterface) {
            $this->engine->reset();
        }

        $this->lookupHierarchy = null;
        $this->stack = [];
    }
}
