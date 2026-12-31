<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Bridge\Twig\Extension;

use Symfony\Bridge\Twig\Node\RenderBlockNode;
use Symfony\Bridge\Twig\Node\SearchAndRenderBlockNode;
use Symfony\Bridge\Twig\TokenParser\FormThemeTokenParser;
use Symfony\Component\Form\ChoiceList\View\ChoiceGroupView;
use Symfony\Component\Form\ChoiceList\View\ChoiceView;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormRenderer;
use Symfony\Component\Form\FormView;
use Symfony\Contracts\Translation\TranslatableInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;
use Twig\Extension\AbstractExtension;
use Twig\TwigFilter;
use Twig\TwigFunction;
use Twig\TwigTest;

/**
 * FormExtension extends Twig with form capabilities.
 *
 * @author Fabien Potencier <fabien@symfony.com>
 * @author Bernhard Schussek <bschussek@gmail.com>
 */
final class FormExtension extends AbstractExtension
{
    public function __construct(
        private ?TranslatorInterface $translator = null,
    ) {
    }

    public function getTokenParsers(): array
    {
        return [
            // {% form_theme form "SomeBundle::widgets.twig" %}
            new FormThemeTokenParser(),
        ];
    }

    public function getFunctions(): array
    {
        return [
            new TwigFunction('form_widget', null, ['node_class' => SearchAndRenderBlockNode::class, 'is_safe' => ['html']]),
            new TwigFunction('form_errors', null, ['node_class' => SearchAndRenderBlockNode::class, 'is_safe' => ['html']]),
            new TwigFunction('form_label', null, ['node_class' => SearchAndRenderBlockNode::class, 'is_safe' => ['html']]),
            new TwigFunction('form_help', null, ['node_class' => SearchAndRenderBlockNode::class, 'is_safe' => ['html']]),
            new TwigFunction('form_row', null, ['node_class' => SearchAndRenderBlockNode::class, 'is_safe' => ['html']]),
            new TwigFunction('form_rest', null, ['node_class' => SearchAndRenderBlockNode::class, 'is_safe' => ['html']]),
            new TwigFunction('form', null, ['node_class' => RenderBlockNode::class, 'is_safe' => ['html']]),
            new TwigFunction('form_start', null, ['node_class' => RenderBlockNode::class, 'is_safe' => ['html']]),
            new TwigFunction('form_end', null, ['node_class' => RenderBlockNode::class, 'is_safe' => ['html']]),
            new TwigFunction('csrf_token', [FormRenderer::class, 'renderCsrfToken']),
            new TwigFunction('form_parent', 'Symfony\Bridge\Twig\Extension\twig_get_form_parent'),
            new TwigFunction('field_name', $this->getFieldName(...)),
            new TwigFunction('field_id', $this->getFieldId(...)),
            new TwigFunction('field_value', $this->getFieldValue(...)),
            new TwigFunction('field_label', $this->getFieldLabel(...)),
            new TwigFunction('field_help', $this->getFieldHelp(...)),
            new TwigFunction('field_errors', $this->getFieldErrors(...)),
            new TwigFunction('field_choices', $this->getFieldChoices(...)),
            new TwigFunction('field_attributes', $this->getFieldAttributes(...), ['needs_environment' => true, 'needs_context' => true]),
            new TwigFunction('form_flow_total_steps', $this->getFormFlowTotalSteps(...)),
            new TwigFunction('form_flow_steps', $this->getFormFlowSteps(...)),
            new TwigFunction('form_flow_step_index', $this->getFormFlowStepIndex(...)),
            new TwigFunction('form_flow_current_step', $this->getFormFlowCurrentStep(...)),
            new TwigFunction('form_flow_next_step', $this->getFormFlowNextStep(...)),
            new TwigFunction('form_flow_previous_step', $this->getFormFlowPreviousStep(...)),
            new TwigFunction('form_flow_first_step', $this->getFormFlowFirstStep(...)),
            new TwigFunction('form_flow_last_step', $this->getFormFlowLastStep(...)),
            new TwigFunction('form_flow_is_first_step', $this->isFormFlowFirstStep(...)),
            new TwigFunction('form_flow_is_last_step', $this->isFormFlowLastStep(...)),
            new TwigFunction('form_flow_can_move_next', $this->canFormFlowMoveNext(...)),
            new TwigFunction('form_flow_can_move_back', $this->canFormFlowMoveBack(...)),
            new TwigFunction('form_flow_stepper', null, ['node_class' => SearchAndRenderBlockNode::class, 'is_safe' => ['html']]),
        ];
    }

    public function getFilters(): array
    {
        return [
            new TwigFilter('humanize', [FormRenderer::class, 'humanize']),
            new TwigFilter('form_encode_currency', [FormRenderer::class, 'encodeCurrency'], ['is_safe' => ['html'], 'needs_environment' => true]),
        ];
    }

    public function getTests(): array
    {
        return [
            new TwigTest('selectedchoice', 'Symfony\Bridge\Twig\Extension\twig_is_selected_choice'),
            new TwigTest('rootform', 'Symfony\Bridge\Twig\Extension\twig_is_root_form'),
        ];
    }

    public function getFieldName(FormView $view): string
    {
        $view->setRendered();

        return $view->vars['full_name'];
    }

    public function getFieldId(FormView $view): string
    {
        return $view->vars['id'];
    }

    public function getFieldValue(FormView $view): string|array
    {
        return $view->vars['value'];
    }

    public function getFieldLabel(FormView $view): ?string
    {
        if (false === $label = $view->vars['label']) {
            return null;
        }

        if (!$label && $labelFormat = $view->vars['label_format']) {
            $label = str_replace(['%id%', '%name%'], [$view->vars['id'], $view->vars['name']], $labelFormat);
        } elseif (!$label) {
            $label = ucfirst(strtolower(trim(preg_replace(['/([A-Z])/', '/[_\s]+/'], ['_$1', ' '], $view->vars['name']))));
        }

        return $this->createFieldTranslation(
            $label,
            $view->vars['label_translation_parameters'] ?: [],
            $view->vars['translation_domain']
        );
    }

    public function getFieldHelp(FormView $view): ?string
    {
        return $this->createFieldTranslation(
            $view->vars['help'],
            $view->vars['help_translation_parameters'] ?: [],
            $view->vars['translation_domain']
        );
    }

    /**
     * @return string[]
     */
    public function getFieldErrors(FormView $view): iterable
    {
        /** @var FormError $error */
        foreach ($view->vars['errors'] as $error) {
            yield $error->getMessage();
        }
    }

    /**
     * @return string[]|string[][]
     */
    public function getFieldChoices(FormView $view): iterable
    {
        if (!($view->vars['duplicate_preferred_choices'] ?? true)) {
            yield from $this->createFieldChoicesList($view->vars['preferred_choices'], $view->vars['choice_translation_domain']);
        }

        yield from $this->createFieldChoicesList($view->vars['choices'], $view->vars['choice_translation_domain']);
    }

    /**
     * @param string $blockName A block of the form theme that prints nothing but attributes
     *
     * @return array<string, string> The unescaped values of the attributes, indexed by name
     */
    public function getFieldAttributes(Environment $env, array $context, FormView $view, string $blockName = 'widget_attributes'): array
    {
        $renderer = $env->getRuntime(FormRenderer::class);
        $engine = $renderer->getEngine();

        // In a form theme, the context holds the variables of the view, with the changes made by the blocks.
        // The renderer would put back the attributes that these blocks removed from "attr", so use the engine.
        if ($view->vars['unique_block_prefix'] === ($context['unique_block_prefix'] ?? null) && $resource = $engine->getResourceForBlockName($view, $blockName)) {
            $html = $engine->renderBlock($view, $resource, $blockName, $context);
        } else {
            $html = $renderer->renderBlock($view, $blockName);
        }

        preg_match_all('~([^\s/>=]+)(?:\s*=\s*(?|"([^"]*)"|\'([^\']*)\'|([^\s>]+)))?~', $html, $matches, \PREG_SET_ORDER);

        $attributes = [];
        foreach ($matches as $match) {
            // Unlike browsers, html_entity_decode() ignores the references to a carriage return
            $value = preg_replace('/&#(?:0*13|x0*d);/i', "\r", $match[2] ?? '');

            // As in browsers, the first attribute wins when a name is repeated
            $attributes[$match[1]] ??= html_entity_decode($value, \ENT_QUOTES | \ENT_HTML5, $env->getCharset());
        }

        return $attributes;
    }

    public function getFormFlowTotalSteps(FormView $view): ?int
    {
        return ($view->vars['cursor'] ?? null)?->getTotalSteps();
    }

    public function getFormFlowSteps(FormView $view): ?array
    {
        return ($view->vars['cursor'] ?? null)?->getSteps();
    }

    public function getFormFlowCurrentStep(FormView $view): ?string
    {
        return ($view->vars['cursor'] ?? null)?->getCurrentStep();
    }

    public function getFormFlowStepIndex(FormView $view): ?int
    {
        return ($view->vars['cursor'] ?? null)?->getStepIndex();
    }

    public function getFormFlowNextStep(FormView $view): ?string
    {
        return ($view->vars['cursor'] ?? null)?->getNextStep();
    }

    public function getFormFlowPreviousStep(FormView $view): ?string
    {
        return ($view->vars['cursor'] ?? null)?->getPreviousStep();
    }

    public function getFormFlowFirstStep(FormView $view): ?string
    {
        return ($view->vars['cursor'] ?? null)?->getFirstStep();
    }

    public function getFormFlowLastStep(FormView $view): ?string
    {
        return ($view->vars['cursor'] ?? null)?->getLastStep();
    }

    public function isFormFlowFirstStep(FormView $view): bool
    {
        return ($view->vars['cursor'] ?? null)?->isFirstStep() ?? false;
    }

    public function isFormFlowLastStep(FormView $view): bool
    {
        return ($view->vars['cursor'] ?? null)?->isLastStep() ?? false;
    }

    public function canFormFlowMoveBack(FormView $view): bool
    {
        return ($view->vars['cursor'] ?? null)?->canMoveBack() ?? false;
    }

    public function canFormFlowMoveNext(FormView $view): bool
    {
        return ($view->vars['cursor'] ?? null)?->canMoveNext() ?? false;
    }

    private function createFieldChoicesList(iterable $choices, string|false|null $translationDomain): iterable
    {
        foreach ($choices as $choice) {
            if ($choice instanceof ChoiceGroupView) {
                $translatableLabel = $this->createFieldTranslation($choice->label, [], $translationDomain);
                yield $translatableLabel => $this->createFieldChoicesList($choice, $translationDomain);

                continue;
            }

            /** @var ChoiceView $choice */
            $translatableLabel = $this->createFieldTranslation($choice->label, $choice->labelTranslationParameters, $translationDomain);
            yield $translatableLabel => $choice->value;
        }
    }

    private function createFieldTranslation(TranslatableInterface|string|null $value, array $parameters, string|false|null $domain): ?string
    {
        if (!$this->translator || !$value || false === $domain) {
            return null !== $value ? (string) $value : null;
        }
        if ($value instanceof TranslatableInterface) {
            return $value->trans($this->translator);
        }

        return $this->translator->trans($value, $parameters, $domain);
    }
}

/**
 * Returns whether a choice is selected for a given form value.
 *
 * This is a function and not callable due to performance reasons.
 *
 * @see ChoiceView::isSelected()
 */
function twig_is_selected_choice(ChoiceView $choice, string|array|null $selectedValue): bool
{
    if (\is_array($selectedValue)) {
        return \in_array($choice->value, $selectedValue, true);
    }

    return $choice->value === $selectedValue;
}

/**
 * @internal
 */
function twig_is_root_form(FormView $formView): bool
{
    return null === $formView->parent;
}

/**
 * @internal
 */
function twig_get_form_parent(FormView $formView): ?FormView
{
    return $formView->parent;
}
