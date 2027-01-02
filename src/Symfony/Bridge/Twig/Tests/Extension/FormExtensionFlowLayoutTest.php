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
use Symfony\Bridge\Twig\Test\FormLayoutTestCase;
use Symfony\Bridge\Twig\Tests\Extension\Fixtures\FormFlow\Data\Register;
use Symfony\Bridge\Twig\Tests\Extension\Fixtures\FormFlow\RegisterType;
use Symfony\Bridge\Twig\Tests\Extension\Fixtures\StubTranslator;
use Symfony\Component\Form\Extension\Core\Type\FormType;
use Symfony\Component\Form\Extension\Core\Type\HiddenType;
use Symfony\Component\Form\Extension\Core\Type\SubmitType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\Flow\DataStorage\InMemoryDataStorage;
use Symfony\Component\Form\Flow\FormFlowBuilder;
use Symfony\Component\Form\Flow\Type\FormFlowType;
use Symfony\Component\Form\Flow\Type\NavigatorFlowType;
use Symfony\Component\Form\Flow\Type\ResetFlowType;
use Symfony\Component\Form\FormRenderer;
use Symfony\Component\Form\FormView;
use Twig\Environment;
use Twig\Loader\ArrayLoader;
use Twig\Loader\ChainLoader;
use Twig\Loader\FilesystemLoader;

class FormExtensionFlowLayoutTest extends FormLayoutTestCase
{
    #[DataProvider('provideThemes')]
    public function testNavigatorRendersTheButtonsInOneContainer(string $theme, array $expected)
    {
        $view = $this->createFlowView($theme, 'credentials');

        $html = $this->renderWidget($view['navigator']);

        $this->assertMatchesXpath($html, '/div[@id="flow_navigator"]'.self::classIs($expected['navigator']));
        $this->assertMatchesXpath($html, '/div/button[@type="submit"]', 4);
        $this->assertMatchesXpath($html, '//button[not(@hidden)]', 4);
        $this->assertMatchesXpath($html, '/div/button[1][@name="flow[navigator][previous]"]');
        $this->assertMatchesXpath($html, '/div/button[2][@name="flow[navigator][next]"]');
        $this->assertMatchesXpath($html, '/div/button[@name="flow[navigator][reset]"]');
        $this->assertMatchesXpath($html, '/div/button[@name="flow[navigator][skip]"]');
    }

    #[DataProvider('provideThemeNames')]
    public function testNavigatorRendersAChildThatIsNotAButtonAsARow(string $theme)
    {
        $html = $this->renderWidget($this->createFlowViewWithNavigatorFields($theme)['navigator']);

        $this->assertMatchesXpath($html, '/div[@id="flow_navigator"]/button[@name="flow[navigator][next]"]');
        $this->assertMatchesXpath($html, '/div[@id="flow_navigator"]//label[@for="flow_navigator_note"][.="[trans]Note[/trans]"]');
        $this->assertMatchesXpath($html, '/div[@id="flow_navigator"]//input[@name="flow[navigator][note]"]');
    }

    #[DataProvider('provideThemeNames')]
    public function testBrowsersKeepTheChildrenOfTheNavigatorInOrder(string $theme)
    {
        $html = $this->renderWidget($this->createFlowViewWithNavigatorFields($theme));

        // unlike an XML parser, an HTML parser moves the elements that are misplaced in a table
        $document = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><body>'.$html.'</body>', \LIBXML_NOERROR);

        $names = [];
        foreach ($document->querySelectorAll('#flow_navigator input, #flow_navigator button') as $element) {
            $names[] = $element->getAttribute('name');
        }

        $this->assertSame(['flow[navigator][next]', 'flow[navigator][note]', 'flow[navigator][token]', 'flow[navigator][save]'], $names);
    }

    #[DataProvider('provideThemes')]
    public function testButtonsHaveTheVariantOfTheLibrary(string $theme, array $expected)
    {
        $navigator = $this->createFlowView($theme, 'credentials')['navigator'];

        $this->assertMatchesXpath(
            $this->renderWidget($navigator['previous']),
            '/button[@type="submit"][@formnovalidate][.="[trans]Previous[/trans]"]'.self::classIs($expected['previous'])
        );
        $this->assertMatchesXpath(
            $this->renderWidget($navigator['next']),
            '/button[@type="submit"][not(@formnovalidate)][.="[trans]Next[/trans]"]'.self::classIs($expected['next'])
        );
        $this->assertMatchesXpath(
            $this->renderWidget($navigator['reset']),
            '/button[@type="submit"][@formnovalidate][.="[trans]Reset[/trans]"]'.self::classIs($expected['reset'])
        );

        $navigator = $this->createFlowView($theme, 'confirmation')['navigator'];

        $this->assertMatchesXpath(
            $this->renderWidget($navigator['finish']),
            '/button[@type="submit"][not(@formnovalidate)][.="[trans]Finish[/trans]"]'.self::classIs($expected['finish'])
        );
    }

    #[DataProvider('provideThemes')]
    public function testButtonClassFromTheUserReplacesTheVariant(string $theme, array $expected)
    {
        $navigator = $this->createFlowView($theme, 'credentials')['navigator'];

        foreach (['previous', 'next', 'reset'] as $name) {
            $this->assertMatchesXpath(
                $this->renderWidget($navigator[$name], ['attr' => ['class' => 'my-variant']]),
                '/button'.self::classIs(trim('my-variant '.$expected['button']))
            );
        }
    }

    #[DataProvider('provideThemes')]
    public function testStepper(string $theme, array $expected)
    {
        $view = $this->createFlowView($theme, 'credentials');

        $html = $this->renderer->searchAndRenderBlock($view, 'stepper');

        $this->assertMatchesXpath($html, '/ol'.self::classIs($expected['stepper']));
        $this->assertMatchesXpath($html, '/ol/li', 3);
        $this->assertMatchesXpath($html, '/ol/li[@aria-current="step"]');
        $this->assertMatchesXpath($html, '/ol/li[1][not(@aria-current)]'.\sprintf($expected['completed'], 'Organization'));
        $this->assertMatchesXpath($html, '/ol/li[2][@aria-current="step"]'.\sprintf($expected['current'], 'Credentials'));
        $this->assertMatchesXpath($html, '/ol/li[3][not(@aria-current)]'.\sprintf($expected['upcoming'], 'Confirmation'));
    }

    #[DataProvider('provideThemes')]
    public function testStepperAtFirstAndLastStep(string $theme, array $expected)
    {
        $html = $this->renderer->searchAndRenderBlock($this->createFlowView($theme, 'organization'), 'stepper');

        $this->assertMatchesXpath($html, '/ol/li[1][@aria-current="step"]'.\sprintf($expected['current'], 'Organization'));
        $this->assertMatchesXpath($html, '/ol/li[2]'.\sprintf($expected['upcoming'], 'Credentials'));
        $this->assertMatchesXpath($html, '/ol/li[3]'.\sprintf($expected['upcoming'], 'Confirmation'));

        $html = $this->renderer->searchAndRenderBlock($this->createFlowView($theme, 'confirmation'), 'stepper');

        $this->assertMatchesXpath($html, '/ol/li[1]'.\sprintf($expected['completed'], 'Organization'));
        $this->assertMatchesXpath($html, '/ol/li[2]'.\sprintf($expected['completed'], 'Credentials'));
        $this->assertMatchesXpath($html, '/ol/li[3][@aria-current="step"]'.\sprintf($expected['current'], 'Confirmation'));
    }

    #[DataProvider('provideThemeNames')]
    public function testFlowWidgetDoesNotRenderTheStepper(string $theme)
    {
        $html = $this->renderWidget($this->createFlowView($theme, 'credentials'));

        $this->assertMatchesXpath($html, '//ol', 0);
        $this->assertMatchesXpath($html, '//input[@name="flow[credentials][email]"]');
        $this->assertMatchesXpath($html, '//div[@id="flow_navigator"]/button', 4);
    }

    #[DataProvider('provideThemeNames')]
    public function testStepperIsEmptyForAFormThatIsNotAFlow(string $theme)
    {
        $view = $this->factory->createNamed('name', FormType::class)->createView();
        $this->setTheme($view, [$theme], false);

        $this->assertSame('', $this->renderer->searchAndRenderBlock($view, 'stepper'));
    }

    public function testStepperAttr()
    {
        $view = $this->createFlowView('form_div_layout.html.twig', 'credentials');

        $html = $this->renderer->searchAndRenderBlock($view, 'stepper', ['stepper_attr' => ['class' => 'my-stepper', 'data-foo' => 'bar']]);

        $this->assertMatchesXpath($html, '/ol[@class="my-stepper"][@data-foo="bar"]/li', 3);
    }

    public function testStepperAttrClassIsMergedWithTheClassOfTheLibrary()
    {
        $view = $this->createFlowView('bootstrap_5_layout.html.twig', 'credentials');

        $html = $this->renderer->searchAndRenderBlock($view, 'stepper', ['stepper_attr' => ['class' => 'my-stepper']]);

        $this->assertMatchesXpath($html, '/ol[@class="my-stepper nav nav-pills mb-3"]/li', 3);
    }

    public function testStepperLabelIsTranslated()
    {
        $view = $this->createFlowView('form_div_layout.html.twig', 'credentials');

        $html = $this->renderer->searchAndRenderBlock($view, 'stepper', ['translation_domain' => false]);

        $this->assertMatchesXpath($html, '/ol/li[.="Credentials"]');

        $html = $this->renderer->searchAndRenderBlock($view, 'stepper', ['translation_domain' => 'steps']);

        $this->assertMatchesXpath($html, '/ol/li[.="[trans]Credentials[/trans]"]');
    }

    public function testStepperWithExplicitStepLabels()
    {
        $view = $this->createFlowView('form_div_layout.html.twig', 'credentials');

        $html = $this->renderer->searchAndRenderBlock($view, 'stepper', ['step_labels' => ['credentials' => 'register.step.credentials']]);

        $this->assertMatchesXpath($html, '/ol/li[1][.="[trans]Organization[/trans]"]');
        $this->assertMatchesXpath($html, '/ol/li[2]/strong[.="[trans]register.step.credentials[/trans]"]');
        $this->assertMatchesXpath($html, '/ol/li[3][.="[trans]Confirmation[/trans]"]');
    }

    #[DataProvider('provideThemeNames')]
    public function testButtonsUseTheBlockOfTheParentType(string $theme)
    {
        [, $renderer] = $this->createEnvironment([$theme, 'custom_flow_theme.html.twig'], [
            'custom_flow_theme.html.twig' => '{% block button_flow_widget %}<span class="custom">{{ form_widget(form) }}</span>{% endblock %}',
        ]);

        $navigator = $this->createFlowView(null, 'credentials')['navigator'];

        foreach (['previous', 'next', 'reset'] as $name) {
            $this->assertMatchesXpath(
                $renderer->searchAndRenderBlock($navigator[$name], 'widget'),
                '/span[@class="custom"]/button[@name="flow[navigator]['.$name.']"]'
            );
        }
    }

    public function testStepperWithStepsOfSymfonyFormBefore82()
    {
        $view = $this->createFlowView('form_div_layout.html.twig', 'credentials');
        $steps = [];
        foreach (['organization', 'credentials', 'confirmation'] as $index => $name) {
            $steps[$name] = [
                'name' => $name,
                'index' => $index,
                'position' => $index + 1,
                'is_current_step' => 'credentials' === $name,
                'can_be_skipped' => false,
                'is_skipped' => false,
            ];
        }

        $this->setTheme($view, ['bootstrap_5_layout.html.twig'], false);
        $html = $this->renderer->searchAndRenderBlock($view, 'stepper', ['steps' => $steps, 'visible_steps' => $steps]);

        $this->assertMatchesXpath($html, '/ol/li[1]/span[@class="nav-link"]');
        $this->assertMatchesXpath($html, '/ol/li[2][@aria-current="step"]/span[@class="nav-link active"]');
        $this->assertMatchesXpath($html, '/ol/li[3]/span[@class="nav-link disabled"]');
    }

    public function testStepGroupIsCurrentWhenOneOfItsStepsIsCurrent()
    {
        if (!method_exists(FormFlowBuilder::class, 'createStepGroup')) {
            $this->markTestSkipped('Step groups are not available in this version of symfony/form.');
        }

        $builder = $this->factory->createNamedBuilder('flow', FormFlowType::class, ['currentStep' => 'billing'], [
            'data_storage' => new InMemoryDataStorage('flow_layout_groups'),
            'step_property_path' => '[currentStep]',
        ]);
        $builder
            ->addStep('account', TextType::class)
            ->addStep(
                $builder->createStepGroup('payment')
                    ->addStep('billing', TextType::class)
                    ->addStep('card', TextType::class)
            )
            ->addStep('summary', TextType::class);

        $html = $this->renderer->searchAndRenderBlock($builder->getForm()->getStepForm()->createView(), 'stepper');

        $this->assertMatchesXpath($html, '/ol/li', 3);
        $this->assertMatchesXpath($html, '/ol/li[1][not(@aria-current)][.="[trans]Account[/trans]"]');
        $this->assertMatchesXpath($html, '/ol/li[2][@aria-current="step"][.="[trans]Payment[/trans]"]');
        $this->assertMatchesXpath($html, '/ol/li[3][not(@aria-current)][.="[trans]Summary[/trans]"]');
    }

    public function testStepperTwigFunction()
    {
        [$environment, $renderer] = $this->createEnvironment($this->getThemes(), [
            'flow' => '{{ form_flow_stepper(form) }}',
            'flow_with_vars' => '{{ form_flow_stepper(form, {stepper_attr: {class: "my-stepper"}}) }}',
        ]);

        $view = $this->createFlowView(null, 'credentials');

        $this->assertSame(
            '<ol><li>[trans]Organization[/trans]</li><li aria-current="step"><strong>[trans]Credentials[/trans]</strong></li><li>[trans]Confirmation[/trans]</li></ol>',
            $environment->render('flow', ['form' => $view])
        );
        $this->assertSame($renderer->searchAndRenderBlock($view, 'stepper'), $environment->render('flow', ['form' => $view]));
        $this->assertMatchesXpath($environment->render('flow_with_vars', ['form' => $view]), '/ol[@class="my-stepper"]/li', 3);

        $view = $this->factory->createNamed('name', FormType::class)->createView();

        $this->assertSame('', $environment->render('flow', ['form' => $view]));
    }

    public static function provideThemeNames(): iterable
    {
        foreach (self::provideThemes() as $name => [$theme]) {
            yield $name => [$theme];
        }
    }

    public static function provideThemes(): iterable
    {
        $plain = [
            'navigator' => null,
            'button' => '',
            'previous' => null,
            'next' => null,
            'finish' => null,
            'reset' => null,
            'stepper' => null,
            'completed' => '[not(@class)][not(strong)][.="[trans]%s[/trans]"]',
            'current' => '[not(@class)]/strong[.="[trans]%s[/trans]"]',
            'upcoming' => '[not(@class)][not(strong)][.="[trans]%s[/trans]"]',
        ];

        yield 'form_div_layout' => ['form_div_layout.html.twig', $plain];
        yield 'form_table_layout' => ['form_table_layout.html.twig', $plain];

        $bootstrap3 = [
            'navigator' => 'btn-toolbar',
            'button' => 'btn',
            'previous' => 'btn-default btn',
            'next' => 'btn-primary btn',
            'finish' => 'btn-primary btn',
            'reset' => 'btn-link btn',
            'stepper' => 'nav nav-pills',
            'completed' => '[not(@class)]/a[.="[trans]%s[/trans]"]',
            'current' => '[@class="active"]/a[.="[trans]%s[/trans]"]',
            'upcoming' => '[@class="disabled"]/a[.="[trans]%s[/trans]"]',
        ];

        yield 'bootstrap_3_layout' => ['bootstrap_3_layout.html.twig', $bootstrap3];
        yield 'bootstrap_3_horizontal_layout' => ['bootstrap_3_horizontal_layout.html.twig', $bootstrap3];

        $bootstrap4 = [
            'navigator' => null,
            'button' => 'btn',
            'previous' => 'btn-secondary btn',
            'next' => 'btn-primary btn',
            'finish' => 'btn-primary btn',
            'reset' => 'btn-link btn',
            'stepper' => 'nav nav-pills mb-3',
            'completed' => '[@class="nav-item"]/span[@class="nav-link"][.="[trans]%s[/trans]"]',
            'current' => '[@class="nav-item"]/span[@class="nav-link active"][.="[trans]%s[/trans]"]',
            'upcoming' => '[@class="nav-item"]/span[@class="nav-link disabled"][.="[trans]%s[/trans]"]',
        ];

        yield 'bootstrap_4_layout' => ['bootstrap_4_layout.html.twig', $bootstrap4];
        yield 'bootstrap_4_horizontal_layout' => ['bootstrap_4_horizontal_layout.html.twig', $bootstrap4];

        $bootstrap5 = ['navigator' => 'd-flex gap-2'] + $bootstrap4;

        yield 'bootstrap_5_layout' => ['bootstrap_5_layout.html.twig', $bootstrap5];
        yield 'bootstrap_5_horizontal_layout' => ['bootstrap_5_horizontal_layout.html.twig', $bootstrap5];

        yield 'foundation_5_layout' => ['foundation_5_layout.html.twig', [
            'navigator' => null,
            'button' => 'button',
            'previous' => 'secondary button',
            'next' => 'button',
            'finish' => 'button',
            'reset' => 'secondary button',
            'stepper' => 'breadcrumbs',
            'completed' => '[not(@class)][.="[trans]%s[/trans]"]',
            'current' => '[@class="current"][.="[trans]%s[/trans]"]',
            'upcoming' => '[@class="unavailable"][.="[trans]%s[/trans]"]',
        ]];

        yield 'foundation_6_layout' => ['foundation_6_layout.html.twig', [
            'navigator' => 'button-group',
            'button' => 'button',
            'previous' => 'secondary button',
            'next' => 'button',
            'finish' => 'button',
            'reset' => 'secondary button',
            'stepper' => 'breadcrumbs',
            'completed' => '[not(@class)]/a[.="[trans]%s[/trans]"]',
            'current' => '[not(@class)][not(a)][.="[trans]%s[/trans]"]',
            'upcoming' => '[@class="disabled"][not(a)][.="[trans]%s[/trans]"]',
        ]];

        yield 'tailwind_2_layout' => ['tailwind_2_layout.html.twig', [
            'navigator' => 'flex gap-2',
            'button' => '',
            'previous' => 'px-4 py-2 rounded border border-gray-300 text-gray-800',
            'next' => 'px-4 py-2 rounded border border-gray-800 bg-gray-800 text-white',
            'finish' => 'px-4 py-2 rounded border border-gray-800 bg-gray-800 text-white',
            'reset' => 'px-4 py-2 rounded border border-gray-300 text-gray-800',
            'stepper' => 'flex gap-4 mb-6',
            'completed' => '[@class="text-gray-800"][.="[trans]%s[/trans]"]',
            'current' => '[@class="font-bold text-gray-800"][.="[trans]%s[/trans]"]',
            'upcoming' => '[@class="text-gray-500"][.="[trans]%s[/trans]"]',
        ]];

        yield 'daisyui_5_layout' => ['daisyui_5_layout.html.twig', [
            'navigator' => 'flex gap-2',
            'button' => 'btn',
            'previous' => 'btn-neutral btn',
            'next' => 'btn-primary btn',
            'finish' => 'btn-primary btn',
            'reset' => 'btn-ghost btn',
            'stepper' => 'steps mb-6',
            'completed' => '[@class="step step-primary"][.="[trans]%s[/trans]"]',
            'current' => '[@class="step step-primary"][.="[trans]%s[/trans]"]',
            'upcoming' => '[@class="step"][.="[trans]%s[/trans]"]',
        ]];
    }

    protected function getTemplatePaths(): array
    {
        return [__DIR__.'/../../Resources/views/Form'];
    }

    protected function getTwigExtensions(): array
    {
        return [new FormExtension(), new TranslationExtension(new StubTranslator())];
    }

    protected function getThemes(): array
    {
        return ['form_div_layout.html.twig'];
    }

    /**
     * @return array{Environment, FormRenderer}
     */
    private function createEnvironment(array $themes, array $templates): array
    {
        $loader = new ChainLoader([new FilesystemLoader($this->getTemplatePaths()), new ArrayLoader($templates)]);
        $environment = new Environment($loader, ['strict_variables' => true]);
        $environment->setExtensions($this->getTwigExtensions());
        $renderer = new FormRenderer(new TwigRendererEngine($themes, $environment));
        $this->registerTwigRuntimeLoader($environment, $renderer);

        return [$environment, $renderer];
    }

    private function createFlowView(?string $theme, string $currentStep): FormView
    {
        $data = new Register();
        $data->currentStep = $currentStep;

        $builder = $this->factory->createNamedBuilder('flow', RegisterType::class, $data);

        // the "with_reset" option of the navigator does not exist in symfony/form < 8.1
        if (!$builder->get('navigator')->has('reset')) {
            $builder->get('navigator')->add('reset', ResetFlowType::class);
        }

        $view = $builder->getForm()->getStepForm()->createView();

        if (null !== $theme) {
            $this->setTheme($view, [$theme], false);
        }

        return $view;
    }

    private function createFlowViewWithNavigatorFields(string $theme): FormView
    {
        $builder = $this->factory->createNamedBuilder('flow', FormFlowType::class, ['currentStep' => 'account'], [
            'data_storage' => new InMemoryDataStorage('flow_layout_navigator'),
            'step_property_path' => '[currentStep]',
        ]);
        $builder
            ->addStep('account', TextType::class)
            ->addStep('summary', TextType::class)
            ->add('navigator', NavigatorFlowType::class);
        $builder->get('navigator')
            ->add('note', TextType::class, ['label' => 'Note'])
            ->add('token', HiddenType::class)
            ->add('save', SubmitType::class);

        $view = $builder->getForm()->getStepForm()->createView();
        $this->setTheme($view, [$theme], false);

        return $view;
    }

    private static function classIs(?string $class): string
    {
        return null === $class || '' === $class ? '[not(@class)]' : '[@class="'.$class.'"]';
    }
}
