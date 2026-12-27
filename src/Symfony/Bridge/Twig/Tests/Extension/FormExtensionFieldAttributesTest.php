<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Bridge\Twig\Tests\Extension;

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bridge\Twig\Extension\FormExtension;
use Symfony\Bridge\Twig\Extension\TranslationExtension;
use Symfony\Bridge\Twig\Form\TwigRendererEngine;
use Symfony\Bridge\Twig\Test\Traits\RuntimeLoaderProvider;
use Symfony\Bridge\Twig\Tests\Extension\Fixtures\StubTranslator;
use Symfony\Component\Form\Extension\Core\Type\ButtonType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\FormType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormRenderer;
use Symfony\Component\Form\FormView;
use Symfony\Component\Form\Test\FormIntegrationTestCase;
use Twig\Environment;
use Twig\Error\RuntimeError;
use Twig\Loader\ArrayLoader;
use Twig\Loader\ChainLoader;
use Twig\Loader\FilesystemLoader;

class FormExtensionFieldAttributesTest extends FormIntegrationTestCase
{
    use RuntimeLoaderProvider;

    #[DataProvider('provideBlocks')]
    public function testAttributesAreThoseOfTheBlock(string $call, string $type, array $expected)
    {
        $view = $this->factory->createNamed('name', $type, null, [
            'disabled' => true,
            'attr' => [
                'class' => 'a "b" & \'c\'',
                'data-entity' => '&amp;',
                'data-true' => true,
                'data-false' => false,
                'data-null' => null,
                'data-int' => 3,
                'placeholder' => 'Hint',
            ],
        ])->createView();

        $this->assertSame($expected + [
            'class' => 'a "b" & \'c\'',
            'data-entity' => '&amp;',
            'data-true' => 'data-true',
            'data-null' => '',
            'data-int' => '3',
            'placeholder' => '[trans]Hint[/trans]',
        ], $this->renderWidget($view, "{{ $call|json_encode|raw }}"));
    }

    public static function provideBlocks(): iterable
    {
        yield ['field_attributes(form)', TextType::class, ['id' => 'name', 'name' => 'name', 'disabled' => 'disabled', 'required' => 'required']];
        yield ["field_attributes(form, 'widget_container_attributes')", TextType::class, ['id' => 'name']];
        yield ["field_attributes(form, 'button_attributes')", ButtonType::class, ['id' => 'name', 'name' => 'name', 'disabled' => 'disabled']];
        yield ["field_attributes(form, 'attributes')", TextType::class, []];
    }

    public function testOverriddenBlocksAreRendered()
    {
        $view = $this->factory->createNamed('name', TextType::class)->createView();

        $this->assertSame(
            ['id' => 'custom-name', 'name' => 'name', 'required' => 'required', 'data-widget' => 'w', 'data-attributes' => 'data-attributes'],
            $this->renderWidget($view, '{{ field_attributes(form)|json_encode|raw }}', <<<'TWIG'
                {% use 'form_div_layout.html.twig' %}
                {% block widget_attributes %}{% set id = 'custom-' ~ id %}{% set attr = attr|merge({'data-widget': 'w'}) %}{{ parent() }}{% endblock %}
                {% block attributes %}{% set attr = attr|merge({'data-attributes': true}) %}{{ parent() }}{% endblock %}
                TWIG)
        );
    }

    public function testAttributesWrittenByHandInTheBlock()
    {
        $view = $this->factory->createNamed('name', TextType::class)->createView();

        $this->assertSame(
            ['id' => 'name', 'data-json' => '{"a": 1}', 'data-unquoted' => '3', 'autofocus' => '', 'x-on:click.prevent' => 'a = b > c', 'data-empty' => '', 'data-entities' => '<b> &amp; é', 'data-lines' => "a\r\nb\rc\r&#13;"],
            $this->renderWidget($view, "{{ field_attributes(form, 'custom_attributes')|json_encode|raw }}", <<<'TWIG'
                {% block custom_attributes %}
                    id="{{ id }}" data-json='{"a": 1}' data-unquoted=3 autofocus
                    x-on:click.prevent = "a = b > c" data-empty="" data-entities="&lt;b&gt; &amp;amp; &eacute;" id="ignored"
                    data-lines="{{ "a\r\nb"|e('html_attr') }}&#13;c&#X0d;&amp;#13;"
                {% endblock %}
                TWIG)
        );
    }

    public function testVariablesOfTheCallingBlockAreUsed()
    {
        $view = $this->factory->createNamed('name', TextType::class, null, [
            'attr' => ['class' => 'removed', 'data-kept' => 'k'],
            'label_attr' => ['class' => 'label'],
        ])->createView();

        $this->assertSame(
            [['id' => 'name', 'name' => 'name', 'data-kept' => 'k'], ['class' => 'label']],
            $this->renderWidget($view, <<<'TWIG'
                {%- set required = false -%}
                {%- set attr = attr|filter((value, name) => name != 'class') -%}
                [{{ field_attributes(form)|json_encode|raw }}, {% with {attr: label_attr} %}{{ field_attributes(form, 'attributes')|json_encode|raw }}{% endwith %}]
                TWIG)
        );
    }

    #[DataProvider('provideCallsWithoutTheVariablesOfTheBlock')]
    public function testVariablesPassedToTheHelperAreUsedWithoutThoseOfTheBlock(string $call)
    {
        $view = $this->factory->createNamed('name', TextType::class, null, ['attr' => ['class' => 'field']])->createView();
        $environment = $this->createEnvironment([
            'theme.html.twig' => "{% macro attributes(form) %}{{ include('attributes.html.twig') }}{% endmacro %}{% block text_widget %}[$call, {{ form_widget(form) }}]{% endblock %}{% block form_widget %}$call{% endblock %}",
            'attributes.html.twig' => '{{ field_attributes(form)|json_encode|raw }}',
        ]);
        $renderer = $environment->getRuntime(FormRenderer::class);
        $renderer->setTheme($view, ['theme.html.twig']);

        $attributes = ['id' => 'name', 'name' => 'name', 'class' => 'passed'];

        $this->assertSame([$attributes, $attributes], json_decode($renderer->searchAndRenderBlock($view, 'widget', ['required' => false, 'attr' => ['class' => 'passed']]), true));
    }

    public static function provideCallsWithoutTheVariablesOfTheBlock(): iterable
    {
        yield 'macro' => ['{{ _self.attributes(form) }}'];
        yield 'include tag' => ["{% include 'attributes.html.twig' with {form: form} only %}"];
        yield 'include function' => ["{{ include('attributes.html.twig', {form: form}, false) }}"];
    }

    #[DataProvider('provideRows')]
    public function testAttributesAddedByTheRow(string $layout, string $type, array $options = [])
    {
        $view = $this->factory->createNamed('name', $type, null, $options + [
            'attr' => ['data-field' => 'f'],
            'help' => 'Help',
        ])->createView();
        $environment = $this->createEnvironment(['theme.html.twig' => '{% block _name_widget %}{{ field_attributes(form)|json_encode|raw }}{% endblock %}'], $layout);
        $renderer = $environment->getRuntime(FormRenderer::class);
        $renderer->setTheme($view, ['theme.html.twig']);

        $this->assertStringContainsString('"data-field":"f","aria-describedby":"name_help"', $renderer->searchAndRenderBlock($view, 'row'));
    }

    public static function provideRows(): iterable
    {
        yield ['form_div_layout.html.twig', TextType::class];
        yield ['tailwind_2_layout.html.twig', CheckboxType::class];
        yield ['daisyui_5_layout.html.twig', CheckboxType::class];
        yield ['bootstrap_4_horizontal_layout.html.twig', ChoiceType::class, ['expanded' => true]];
        yield ['bootstrap_5_horizontal_layout.html.twig', ChoiceType::class, ['expanded' => true]];
    }

    public function testAttributesOfAFieldThatReplacesTheOneOfTheBlock()
    {
        $view = $this->factory->createNamedBuilder('form', FormType::class, null, ['attr' => ['class' => 'form']])
            ->add('name', TextType::class, ['attr' => ['class' => 'name']])
            ->getForm()
            ->createView();

        $this->assertSame(
            ['id' => 'form_name', 'name' => 'form[name]', 'required' => 'required', 'class' => 'name'],
            $this->renderWidget($view, '{% with {form: form.name} %}{{ field_attributes(form)|json_encode|raw }}{% endwith %}')
        );
    }

    public function testAttributesOfAnotherField()
    {
        $view = $this->factory->createNamedBuilder('form')
            ->add('first', TextType::class, ['attr' => ['class' => 'first']])
            ->add('second', TextType::class, ['attr' => ['class' => 'second']])
            ->getForm()
            ->createView();

        $this->assertSame(
            ['id' => 'form_second', 'name' => 'form[second]', 'required' => 'required', 'class' => 'second'],
            $this->renderWidget($view['first'], '{{ field_attributes(form.parent.second)|json_encode|raw }}')
        );
    }

    public function testAttributesOutsideOfAFormTheme()
    {
        $view = $this->factory->createNamedBuilder('form')->add('name', TextType::class)->getForm()->createView();
        $environment = $this->createEnvironment(['page.html.twig' => '{{ field_attributes(form.name)|json_encode|raw }}']);

        $this->assertSame(
            ['id' => 'form_name', 'name' => 'form[name]', 'required' => 'required'],
            json_decode($environment->render('page.html.twig', ['form' => $view, 'id' => 'page', 'attr' => ['class' => 'page']]), true)
        );
        $this->assertFalse($view['name']->isRendered());
    }

    public function testMissingBlock()
    {
        $view = $this->factory->createNamed('name', TextType::class)->createView();

        $this->expectException(RuntimeError::class);
        $this->expectExceptionMessage('No block "missing" found while rendering the form.');

        $this->renderWidget($view, "{{ field_attributes(form, 'missing')|json_encode|raw }}");
    }

    private function renderWidget(FormView $view, string $widget, string $theme = ''): array
    {
        $environment = $this->createEnvironment(['theme.html.twig' => $theme."{% block form_widget %}$widget{% endblock %}{% block button_widget %}$widget{% endblock %}"]);
        $renderer = $environment->getRuntime(FormRenderer::class);
        $renderer->setTheme($view, ['theme.html.twig']);

        return json_decode($renderer->searchAndRenderBlock($view, 'widget'), true);
    }

    private function createEnvironment(array $templates, string $layout = 'form_div_layout.html.twig'): Environment
    {
        $environment = new Environment(new ChainLoader([
            new ArrayLoader($templates),
            new FilesystemLoader(__DIR__.'/../../Resources/views/Form'),
        ]), ['strict_variables' => true]);
        $environment->addExtension(new TranslationExtension(new StubTranslator()));
        $environment->addExtension(new FormExtension());
        $this->registerTwigRuntimeLoader($environment, new FormRenderer(new TwigRendererEngine([$layout], $environment)));

        return $environment;
    }
}
