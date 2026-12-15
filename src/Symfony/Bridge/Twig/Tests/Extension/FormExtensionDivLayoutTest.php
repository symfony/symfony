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
use Symfony\Bridge\Twig\Tests\Extension\Fixtures\StubTranslator;
use Symfony\Component\Form\ChoiceList\View\ChoiceView;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormRenderer;
use Symfony\Component\Form\FormView;
use Symfony\Component\Security\Csrf\CsrfTokenManager;
use Symfony\Component\Translation\TranslatableMessage;
use Twig\Environment;
use Twig\Extra\Html\HtmlExtension;
use Twig\Loader\ArrayLoader;
use Twig\Loader\ChainLoader;
use Twig\Loader\FilesystemLoader;

class FormExtensionDivLayoutTest extends AbstractDivLayoutTestCase
{
    public function testThemeBlockInheritanceUsingUse()
    {
        $view = $this->factory
            ->createNamed('name', 'Symfony\Component\Form\Extension\Core\Type\EmailType')
            ->createView()
        ;

        $this->setTheme($view, ['theme_use.html.twig']);

        $this->assertMatchesXpath(
            $this->renderWidget($view),
            '/input[@type="email"][@rel="theme"]'
        );
    }

    public function testThemeBlockInheritanceUsingExtend()
    {
        $view = $this->factory
            ->createNamed('name', 'Symfony\Component\Form\Extension\Core\Type\EmailType')
            ->createView()
        ;

        $this->setTheme($view, ['theme_extends.html.twig']);

        $this->assertMatchesXpath(
            $this->renderWidget($view),
            '/input[@type="email"][@rel="theme"]'
        );
    }

    public function testThemeBlockInheritanceUsingDynamicExtend()
    {
        $view = $this->factory
            ->createNamed('name', 'Symfony\Component\Form\Extension\Core\Type\EmailType')
            ->createView()
        ;

        $this->renderer->setTheme($view, ['page_dynamic_extends.html.twig']);
        $this->assertMatchesXpath(
            $this->renderer->searchAndRenderBlock($view, 'row'),
            '/div/label[text()="child"]'
        );
    }

    public static function isSelectedChoiceProvider(): array
    {
        return [
            [true, '0', '0'],
            [true, '1', '1'],
            [true, '', ''],
            [true, '1.23', '1.23'],
            [true, 'foo', 'foo'],
            [true, 'foo10', 'foo10'],
            [true, 'foo', [1, 'foo', 'foo10']],

            [false, 10, [1, 'foo', 'foo10']],
            [false, 0, [1, 'foo', 'foo10']],
        ];
    }

    #[DataProvider('isSelectedChoiceProvider')]
    public function testIsChoiceSelected($expected, $choice, $value)
    {
        $choice = new ChoiceView($choice, $choice, $choice.' label');

        $this->assertSame($expected, \Symfony\Bridge\Twig\Extension\twig_is_selected_choice($choice, $value));
    }

    public function testStartTagHasNoActionAttributeWhenActionIsEmpty()
    {
        $form = $this->factory->create('Symfony\Component\Form\Extension\Core\Type\FormType', null, [
            'method' => 'get',
            'action' => '',
        ]);

        $html = $this->renderStart($form->createView());

        $this->assertSame('<form name="form" method="get">', $html);
    }

    public function testStartTagHasActionAttributeWhenActionIsZero()
    {
        $form = $this->factory->create('Symfony\Component\Form\Extension\Core\Type\FormType', null, [
            'method' => 'get',
            'action' => '0',
        ]);

        $html = $this->renderStart($form->createView());

        $this->assertSame('<form name="form" method="get" action="0">', $html);
    }

    public static function isRootFormProvider(): array
    {
        return [
            [true, new FormView()],
            [false, new FormView(new FormView())],
        ];
    }

    #[DataProvider('isRootFormProvider')]
    public function testIsRootForm($expected, FormView $formView)
    {
        $this->assertSame($expected, \Symfony\Bridge\Twig\Extension\twig_is_root_form($formView));
    }

    public function testMoneyWidgetInIso()
    {
        $environment = new Environment(new FilesystemLoader([
            __DIR__.'/../../Resources/views/Form',
            __DIR__.'/Fixtures/templates/form',
        ]), ['strict_variables' => true]);
        $environment->addExtension(new TranslationExtension(new StubTranslator()));
        $environment->addExtension(new FormExtension());
        $environment->setCharset('ISO-8859-1');

        $rendererEngine = new TwigRendererEngine([
            'form_div_layout.html.twig',
            'custom_widgets.html.twig',
        ], $environment);
        $this->renderer = new FormRenderer($rendererEngine, new CsrfTokenManager());
        $this->registerTwigRuntimeLoader($environment, $this->renderer);

        $view = $this->factory
            ->createNamed('name', 'Symfony\Component\Form\Extension\Core\Type\MoneyType')
            ->createView()
        ;

        $this->assertSame('&euro; <input type="text" id="name" name="name" required="required" inputmode="decimal" />', $this->renderWidget($view));
    }

    public function testHelpAttr()
    {
        $form = $this->factory->createNamed('name', 'Symfony\Component\Form\Extension\Core\Type\TextType', null, [
            'help' => 'Help text test!',
            'help_attr' => [
                'class' => 'class-test',
            ],
        ]);
        $view = $form->createView();
        $html = $this->renderHelp($view);

        $this->assertMatchesXpath($html,
            '/div
    [@id="name_help"]
    [@class="class-test help-text"]
    [.="[trans]Help text test![/trans]"]
'
        );
    }

    public function testExpandedChoiceHelpIsRenderedAndDescribesTheChoice()
    {
        if (new \ReflectionClass(ChoiceView::class)->getConstructor()->getNumberOfParameters() < 6) {
            $this->markTestSkipped('The "choice_help" option requires symfony/form 8.2+');
        }

        $form = $this->factory->createNamed('name', 'Symfony\Component\Form\Extension\Core\Type\ChoiceType', null, [
            'choices' => ['Apple' => 'a', 'Banana' => 'b'],
            'choice_help' => ['Apple' => 'A fruit', 'Banana' => 'Yellow'],
            'expanded' => true,
        ]);

        $this->assertWidgetMatchesXpath($form->createView(), [],
            '/div
    [
        ./input[@type="radio"][@id="name_0"][@aria-describedby="name_0_help"]
        /following-sibling::label[@for="name_0"]
        /following-sibling::div[@id="name_0_help"][.="[trans]A fruit[/trans]"]
        /following-sibling::input[@type="radio"][@id="name_1"][@aria-describedby="name_1_help"]
        /following-sibling::label[@for="name_1"]
        /following-sibling::div[@id="name_1_help"][.="[trans]Yellow[/trans]"]
    ]
'
        );
    }

    public function testExpandedChoiceWithoutHelpRendersNoHelpElement()
    {
        if (new \ReflectionClass(ChoiceView::class)->getConstructor()->getNumberOfParameters() < 6) {
            $this->markTestSkipped('The "choice_help" option requires symfony/form 8.2+');
        }

        $form = $this->factory->createNamed('name', 'Symfony\Component\Form\Extension\Core\Type\ChoiceType', null, [
            'choices' => ['Apple' => 'a'],
            'choice_help' => ['Banana' => 'Yellow'],
            'expanded' => true,
        ]);

        $html = $this->renderWidget($form->createView());

        $this->assertMatchesXpath($html, '//div[@id="name_0_help"]', 0);
        $this->assertMatchesXpath($html, '//input[@aria-describedby]', 0);
    }

    public function testCollapsedChoiceHelpIsNotRenderedButStaysOnTheView()
    {
        if (new \ReflectionClass(ChoiceView::class)->getConstructor()->getNumberOfParameters() < 6) {
            $this->markTestSkipped('The "choice_help" option requires symfony/form 8.2+');
        }

        $form = $this->factory->createNamed('name', 'Symfony\Component\Form\Extension\Core\Type\ChoiceType', null, [
            'choices' => ['Apple' => 'a'],
            'choice_help' => ['Apple' => 'A fruit'],
        ]);

        $view = $form->createView();

        $this->assertMatchesXpath($this->renderWidget($view), '//div[@class="help-text"]', 0);
        $this->assertSame('A fruit', $view->vars['choices'][0]->help);
    }

    public function testHelpHtmlDefaultIsFalse()
    {
        $form = $this->factory->createNamed('name', 'Symfony\Component\Form\Extension\Core\Type\TextType', null, [
            'help' => 'Help <b>text</b> test!',
        ]);

        $view = $form->createView();
        $html = $this->renderHelp($view);

        $this->assertMatchesXpath($html,
            '/div
    [@id="name_help"]
    [@class="help-text"]
    [.="[trans]Help <b>text</b> test![/trans]"]
'
        );

        $this->assertMatchesXpath($html,
            '/div
    [@id="name_help"]
    [@class="help-text"]
    /b
    [.="text"]
', 0
        );
    }

    public function testHelpHtmlIsFalse()
    {
        $form = $this->factory->createNamed('name', 'Symfony\Component\Form\Extension\Core\Type\TextType', null, [
            'help' => 'Help <b>text</b> test!',
            'help_html' => false,
        ]);

        $view = $form->createView();
        $html = $this->renderHelp($view);

        $this->assertMatchesXpath($html,
            '/div
    [@id="name_help"]
    [@class="help-text"]
    [.="[trans]Help <b>text</b> test![/trans]"]
'
        );

        $this->assertMatchesXpath($html,
            '/div
    [@id="name_help"]
    [@class="help-text"]
    /b
    [.="text"]
', 0
        );
    }

    public function testHelpHtmlIsTrue()
    {
        $form = $this->factory->createNamed('name', 'Symfony\Component\Form\Extension\Core\Type\TextType', null, [
            'help' => 'Help <b>text</b> test!',
            'help_html' => true,
        ]);

        $view = $form->createView();
        $html = $this->renderHelp($view);

        $this->assertMatchesXpath($html,
            '/div
    [@id="name_help"]
    [@class="help-text"]
    [.="[trans]Help <b>text</b> test![/trans]"]
', 0
        );

        $this->assertMatchesXpath($html,
            '/div
    [@id="name_help"]
    [@class="help-text"]
    /b
    [.="text"]
'
        );
    }

    public function testLabelHtmlDefaultIsFalse()
    {
        $form = $this->factory->createNamed('name', 'Symfony\Component\Form\Extension\Core\Type\TextType', null, [
            'label' => '<b>Bolded label</b>',
        ]);

        $html = $this->renderLabel($form->createView(), null, [
            'label_attr' => [
                'class' => 'my&class',
            ],
        ]);

        $this->assertMatchesXpath($html, '/label[@for="name"][@class="my&class required"][.="[trans]<b>Bolded label</b>[/trans]"]');
        $this->assertMatchesXpath($html, '/label[@for="name"][@class="my&class required"]/b[.="Bolded label"]', 0);
    }

    public function testLabelHtmlIsTrue()
    {
        $form = $this->factory->createNamed('name', 'Symfony\Component\Form\Extension\Core\Type\TextType', null, [
            'label' => '<b>Bolded label</b>',
            'label_html' => true,
        ]);

        $html = $this->renderLabel($form->createView(), null, [
            'label_attr' => [
                'class' => 'my&class',
            ],
        ]);

        $this->assertMatchesXpath($html, '/label[@for="name"][@class="my&class required"][.="[trans]<b>Bolded label</b>[/trans]"]', 0);
        $this->assertMatchesXpath($html, '/label[@for="name"][@class="my&class required"]/b[.="Bolded label"]');
    }

    public function testLabelWithLabelArgumentAndVariablesFromTemplateVariable()
    {
        $environment = new Environment(new ChainLoader([
            new ArrayLoader(['label.html.twig' => "{{ form_label(form, 'Label in argument', variables) }}"]),
            new FilesystemLoader(__DIR__.'/../../Resources/views/Form'),
        ]), ['strict_variables' => true]);
        $environment->addExtension(new TranslationExtension(new StubTranslator()));
        $environment->addExtension(new FormExtension());

        $rendererEngine = new TwigRendererEngine(['form_div_layout.html.twig'], $environment);
        $this->registerTwigRuntimeLoader($environment, new FormRenderer($rendererEngine, new CsrfTokenManager()));

        $view = $this->factory->createNamed('name', 'Symfony\Component\Form\Extension\Core\Type\TextType')->createView();

        $html = $environment->render('label.html.twig', [
            'form' => $view,
            'variables' => [
                'label' => 'Label in variables',
                'label_attr' => ['class' => 'my&class'],
            ],
        ]);

        $this->assertMatchesXpath($html, '/label[@for="name"][@class="my&class required"][.="[trans]Label in argument[/trans]"]');
    }

    public function testWidgetAttributesBlockData()
    {
        $form = $this->factory->createNamed('name', 'Symfony\Component\Form\Extension\Core\Type\TextType', null, [
            'disabled' => true,
            'attr' => ['placeholder' => 'Placeholder', 'readonly' => true, 'hidden' => false, 'data-empty' => null, 'class' => 'foo'],
        ]);

        $this->assertSame([
            'placeholder' => '[trans]Placeholder[/trans]',
            'readonly' => 'readonly',
            'data-empty' => '',
            'class' => 'foo',
            'id' => 'name',
            'name' => 'name',
            'disabled' => 'disabled',
            'required' => 'required',
        ], $this->renderBlockData($form->createView()));
    }

    public function testWidgetAttributesBlockDataTakePrecedenceOverAttr()
    {
        $form = $this->factory->createNamed('name', 'Symfony\Component\Form\Extension\Core\Type\TextType', null, [
            'disabled' => true,
            'attr' => ['id' => 'foo', 'name' => 'bar', 'disabled' => false, 'required' => false, 'class' => 'baz'],
        ]);

        $this->assertSame([
            'id' => 'name',
            'name' => 'name',
            'class' => 'baz',
            'disabled' => 'disabled',
            'required' => 'required',
        ], $this->renderBlockData($form->createView()));
    }

    public function testWidgetAttributesBlockDataTakePrecedenceOverNullAttr()
    {
        $form = $this->factory->createNamed('name', 'Symfony\Component\Form\Extension\Core\Type\TextType', null, [
            'disabled' => true,
            'attr' => ['disabled' => null, 'required' => null, 'class' => 'my&class'],
        ]);

        $this->assertSame([
            'disabled' => 'disabled',
            'required' => 'required',
            'class' => 'my&class',
            'id' => 'name',
            'name' => 'name',
        ], $this->renderBlockData($form->createView()));
    }

    public function testWidgetAttributesBlockDataWithNullAttr()
    {
        $form = $this->factory->createNamed('name', 'Symfony\Component\Form\Extension\Core\Type\TextType');

        $this->assertSame([
            'id' => 'name',
            'name' => 'name',
            'required' => 'required',
        ], $this->renderBlockData($form->createView(), ['attr' => null]));
    }

    public function testWidgetAttributesBlockDataWithoutTranslationDomain()
    {
        $form = $this->factory->createNamed('name', 'Symfony\Component\Form\Extension\Core\Type\TextType', null, [
            'required' => false,
            'translation_domain' => false,
            'attr' => ['title' => true, 'placeholder' => false],
        ]);

        $this->assertSame([
            'title' => '1',
            'placeholder' => '',
            'id' => 'name',
            'name' => 'name',
        ], $this->renderBlockData($form->createView()));
    }

    public function testWidgetAttributesBlockDataWithoutAttr()
    {
        $form = $this->factory->createNamed('name', 'Symfony\Component\Form\Extension\Core\Type\TextType');

        $this->assertSame([
            'id' => 'name',
            'name' => 'name',
            'required' => 'required',
        ], $this->renderBlockData($form->createView()));
    }

    #[DataProvider('provideThemesOverridingWidgetAttributes')]
    public function testWidgetAttributesBlockDataWithThemeCallingParent(string $theme, string $expectedClass)
    {
        $form = $this->factory->createNamed('name', 'Symfony\Component\Form\Extension\Core\Type\TextType', null, [
            'attr' => ['class' => 'foo'],
        ]);
        $form->submit('bar');
        $form->addError(new FormError('Error'));

        $this->assertSame([
            'class' => $expectedClass,
            'id' => 'name',
            'name' => 'name',
            'required' => 'required',
        ], $this->renderBlockData($form->createView(), [], [$theme]));
    }

    public static function provideThemesOverridingWidgetAttributes(): iterable
    {
        yield 'Bootstrap 4' => ['bootstrap_4_layout.html.twig', 'foo is-invalid'];
        yield 'Bootstrap 5' => ['bootstrap_5_layout.html.twig', 'foo is-invalid'];
        yield 'Tailwind 2' => ['tailwind_2_layout.html.twig', 'foo border-red-700'];
        yield 'daisyUI 5' => ['daisyui_5_layout.html.twig', 'foo input-error'];
    }

    public function testTranslatableAttributesWithTranslationParameters()
    {
        $view = $this->createTranslatableAttributesView();

        $this->assertMatchesXpath($this->renderWidget($view), '/input[@placeholder="[trans]Hello foo[/trans]"][@title="[trans]Title ACME[/trans]"]');
    }

    public function testWidgetAttributesBlockDataWithTranslatableAttributes()
    {
        $this->assertSame([
            'placeholder' => '[trans]Hello foo[/trans]',
            'title' => '[trans]Title ACME[/trans]',
            'id' => 'form_name',
            'name' => 'form[name]',
            'required' => 'required',
        ], $this->renderBlockData($this->createTranslatableAttributesView()));
    }

    public function testButtonAttributesBlockData()
    {
        $form = $this->factory->createNamed('name', 'Symfony\Component\Form\Extension\Core\Type\ButtonType', null, [
            'disabled' => true,
            'attr' => ['id' => 'foo', 'name' => 'bar', 'disabled' => null, 'class' => 'baz'],
        ]);

        $this->assertSame([
            'id' => 'name',
            'name' => 'name',
            'disabled' => 'disabled',
            'class' => 'baz',
        ], $this->renderBlockData($form->createView()));
    }

    public function testWidgetContainerAttributesBlockData()
    {
        $form = $this->factory->createNamed('name', 'Symfony\Component\Form\Extension\Core\Type\FormType', null, [
            'csrf_protection' => false,
            'attr' => ['id' => 'foo', 'class' => 'baz'],
        ]);

        $this->assertSame(['id' => 'name', 'class' => 'baz'], $this->renderBlockData($form->createView()));
    }

    public function testWidgetContainerAttributesBlockDataWithoutId()
    {
        $form = $this->factory->createNamed('', 'Symfony\Component\Form\Extension\Core\Type\FormType', null, [
            'csrf_protection' => false,
            'attr' => ['class' => 'baz'],
        ]);

        $this->assertSame(['class' => 'baz'], $this->renderBlockData($form->createView()));
    }

    protected function renderForm(FormView $view, array $vars = []): string
    {
        return $this->renderer->renderBlock($view, 'form', $vars);
    }

    protected function renderLabel(FormView $view, $label = null, array $vars = []): string
    {
        if (null !== $label) {
            $vars += ['label' => $label];
        }

        return $this->renderer->searchAndRenderBlock($view, 'label', $vars);
    }

    protected function renderHelp(FormView $view): string
    {
        return $this->renderer->searchAndRenderBlock($view, 'help');
    }

    protected function renderErrors(FormView $view): string
    {
        return $this->renderer->searchAndRenderBlock($view, 'errors');
    }

    protected function renderWidget(FormView $view, array $vars = []): string
    {
        return $this->renderer->searchAndRenderBlock($view, 'widget', $vars);
    }

    protected function renderRow(FormView $view, array $vars = []): string
    {
        return $this->renderer->searchAndRenderBlock($view, 'row', $vars);
    }

    protected function renderRest(FormView $view, array $vars = []): string
    {
        return $this->renderer->searchAndRenderBlock($view, 'rest', $vars);
    }

    protected function renderStart(FormView $view, array $vars = []): string
    {
        return $this->renderer->renderBlock($view, 'form_start', $vars);
    }

    protected function renderEnd(FormView $view, array $vars = []): string
    {
        return $this->renderer->renderBlock($view, 'form_end', $vars);
    }

    protected function setTheme(FormView $view, array $themes, $useDefaultThemes = true): void
    {
        $this->renderer->setTheme($view, $themes, $useDefaultThemes);
    }

    private function createTranslatableAttributesView(): FormView
    {
        return $this->factory->createNamedBuilder('form', 'Symfony\Component\Form\Extension\Core\Type\FormType', null, [
            'attr_translation_parameters' => ['%company%' => 'ACME'],
        ])
            ->add('name', 'Symfony\Component\Form\Extension\Core\Type\TextType', [
                'attr' => [
                    'placeholder' => new TranslatableMessage('Hello %name%', ['%name%' => 'foo']),
                    'title' => 'Title %company%',
                ],
            ])
            ->getForm()
            ->createView()['name'];
    }

    private function renderBlockData(FormView $view, array $vars = [], array $themes = []): array
    {
        if (!class_exists(HtmlExtension::class) || !\in_array('block_data', array_map(static fn ($function) => $function->getName(), (new HtmlExtension())->getFunctions()), true)) {
            $this->markTestSkipped('The "block_data" Twig function of twig/html-extra is not available.');
        }

        $this->setTheme($view, [...$themes, 'theme_block_data.html.twig']);

        return json_decode($this->renderWidget($view, $vars), true, flags: \JSON_THROW_ON_ERROR);
    }

    protected function getTemplatePaths(): array
    {
        return [
            __DIR__.'/../../Resources/views/Form',
            __DIR__.'/Fixtures/templates/form',
        ];
    }

    protected function getTwigExtensions(): array
    {
        $extensions = [
            new TranslationExtension(new StubTranslator()),
            new FormExtension(),
        ];

        if (class_exists(HtmlExtension::class)) {
            $extensions[] = new HtmlExtension();
        }

        return $extensions;
    }

    protected function getTwigGlobals(): array
    {
        return [
            'global' => '',
            // the value can be any template that exists
            'dynamic_template_name' => 'child_label',
        ];
    }

    protected function getThemes(): array
    {
        return [
            'form_div_layout.html.twig',
            'custom_widgets.html.twig',
        ];
    }
}
