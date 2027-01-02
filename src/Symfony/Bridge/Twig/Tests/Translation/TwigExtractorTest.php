<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Bridge\Twig\Tests\Translation;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Bridge\Twig\Extension\FormExtension;
use Symfony\Bridge\Twig\Extension\TranslationExtension;
use Symfony\Bridge\Twig\NodeVisitor\TranslationNodeVisitor;
use Symfony\Bridge\Twig\Translation\TwigExtractor;
use Symfony\Component\Translation\IdentityTranslator;
use Symfony\Component\Translation\MessageCatalogue;
use Twig\Environment;
use Twig\Loader\ArrayLoader;
use Twig\TwigFunction;

class TwigExtractorTest extends TestCase
{
    public const CUSTOM_DOMAIN = 'domain';

    #[DataProvider('getExtractData')]
    public function testExtract($template, $messages)
    {
        $twig = new Environment(new ArrayLoader(), [
            'strict_variables' => true,
            'debug' => true,
            'cache' => false,
            'autoescape' => false,
        ]);
        $twig->addExtension(new TranslationExtension(new IdentityTranslator()));
        $twig->addFunction(new TwigFunction('foo'));

        $extractor = new TwigExtractor($twig);
        $extractor->setPrefix('prefix');
        $catalogue = new MessageCatalogue('en');

        $m = new \ReflectionMethod($extractor, 'extractTemplate');
        $m->invoke($extractor, $template, $catalogue);

        if (!$messages) {
            $this->assertSame($catalogue->all(), $messages);
        }

        foreach ($messages as $key => $domain) {
            $this->assertTrue($catalogue->has($key, $domain));
            $this->assertEquals('prefix'.$key, $catalogue->get($key, $domain));
        }
    }

    public static function getExtractData()
    {
        return [
            ['{{ "new key" | trans() }}', ['new key' => 'messages']],
            ['{{ "new key" | trans() | upper }}', ['new key' => 'messages']],
            ['{{ "new key: " | trans }}{{ " new key" | trans({}, "domain") }}', ['new key: ' => 'messages', ' new key' => 'domain']],
            ['{{ "new key" | trans({}, "domain") }}', ['new key' => 'domain']],
            ['{% trans %}new key{% endtrans %}', ['new key' => 'messages']],
            ['{% trans %}  new key  {% endtrans %}', ['new key' => 'messages']],
            ['{% trans from "domain" %}new key{% endtrans %}', ['new key' => 'domain']],
            ['{% trans %}100%% new{% endtrans %}', ['100% new' => 'messages']],
            ['{% trans %}%value%%% new{% endtrans %}', ['%value%% new' => 'messages']],
            ['{% trans with {"%value%": 5} from "domain" %}%value%%% new{% endtrans %}', ['%value%% new' => 'domain']],
            ['{{ "100%% new" | trans }}', ['100%% new' => 'messages']],
            ['{% set foo = "new key" | trans %}', ['new key' => 'messages']],
            ['{{ 1 ? "new key" | trans : "another key" | trans }}', ['new key' => 'messages', 'another key' => 'messages']],
            ['{{ t("new key") | trans() }}', ['new key' => 'messages']],
            ['{% set foo = t("new key") %}', ['new key' => 'messages']],
            ['{{ t("new key: ") | trans() }}', ['new key: ' => 'messages']],
            ['{{ t("new key", {}, "domain") | trans() }}', ['new key' => 'domain']],
            ['{{ 1 ? t("new key") | trans : t("another key") | trans }}', ['new key' => 'messages', 'another key' => 'messages']],

            // make sure 'trans_default_domain' tag is supported
            ['{% trans_default_domain "domain" %}{{ "new key"|trans }}', ['new key' => 'domain']],
            ['{% trans_default_domain "domain" %}{% trans %}new key{% endtrans %}', ['new key' => 'domain']],

            // make sure this works with twig's named arguments
            ['{{ "new key" | trans(domain="domain") }}', ['new key' => 'domain']],

            // make sure this works with const domain
            ['{{ "new key" | trans({}, constant(\'Symfony\\\\Bridge\\\\Twig\\\\Tests\\\\Translation\\\\TwigExtractorTest::CUSTOM_DOMAIN\')) }}', ['new key' => self::CUSTOM_DOMAIN]],
            ['{% trans from constant(\'Symfony\\\\Bridge\\\\Twig\\\\Tests\\\\Translation\\\\TwigExtractorTest::CUSTOM_DOMAIN\') %}new key{% endtrans %}', ['new key' => self::CUSTOM_DOMAIN]],
            ['{{ t("new key", {}, constant(\'Symfony\\\\Bridge\\\\Twig\\\\Tests\\\\Translation\\\\TwigExtractorTest::CUSTOM_DOMAIN\')) | trans() }}', ['new key' => self::CUSTOM_DOMAIN]],

            // concat translations
            ['{{ ("new" ~ " key") | trans() }}', ['new key' => 'messages']],
            ['{{ ("another " ~ "new " ~ "key") | trans() }}', ['another new key' => 'messages']],
            ['{{ ("new" ~ " key") | trans(domain="domain") }}', ['new key' => 'domain']],
            ['{{ ("another " ~ "new " ~ "key") | trans(domain="domain") }}', ['another new key' => 'domain']],
            // if it has a variable or other expression, we cannot extract it
            ['{% set foo = "new" %} {{ ("new " ~ foo ~ "key") | trans() }}', []],
            ['{{ ("foo " ~ "new"|trans ~ "key") | trans() }}', ['new' => 'messages']],

            // conditional expressions
            ['{{ (foo ? "new key" : "another key") | trans }}', ['new key' => 'messages', 'another key' => 'messages']],
            ['{{ (foo ? "new key" : bar ? "another key" : "third key") | trans({}, "domain") }}', ['new key' => 'domain', 'another key' => 'domain', 'third key' => 'domain']],
            ['{{ (foo ?: "new key") | trans }}', ['new key' => 'messages']],
            ['{{ (foo ?? "new key") | trans }}', ['new key' => 'messages']],
            ['{{ (foo.bar ?? "new key") | trans }}', ['new key' => 'messages']],
            ['{{ foo | default("new key") | trans }}', ['new key' => 'messages']],
            ['{{ foo.bar | default("new key") | trans }}', ['new key' => 'messages']],
            ['{{ foo() | default(default="new key") | trans }}', ['new key' => 'messages']],
            ['{{ ("new " ~ (foo ? "key" : "message")) | trans }}', ['new key' => 'messages', 'new message' => 'messages']],
            ['{{ t(foo ? "new key" : "another key", {}, "domain") | trans }}', ['new key' => 'domain', 'another key' => 'domain']],
            ['{% trans_default_domain "domain" %}{{ (foo ? "new key" : "another key") | trans_html({}) }}', ['new key' => 'domain', 'another key' => 'domain']],
            // the branches that cannot be known or that are empty are skipped
            ['{{ (foo ? "new key" : bar) | trans }}', ['new key' => 'messages']],
            ['{{ (foo ?? "") | trans }}', []],
            ['{{ foo | default | trans }}', []],
            ['{{ (foo ? bar : null) | trans }}', []],
            // the messages are not extracted when there are too many combinations
            ['{{ ("new key"'.str_repeat(' ~ (foo ? 1 : 2)', 20).') | trans }}', []],

            // trans_html filter
            ['{{ "new key" | trans_html({}) }}', ['new key' => 'messages']],
            ['{{ "new key" | trans_html({}, {}, "domain") }}', ['new key' => 'domain']],
            ['{{ "new key" | trans_html(domain="domain", tags={b: {tag: "strong"}}) }}', ['new key' => 'domain']],
            ['{{ "new key" | trans_html(tags={b: {tag: "strong"}}) }}', ['new key' => 'messages']],
            ['{% trans_default_domain "domain" %}{{ "new key" | trans_html({b: {tag: "strong"}}) }}', ['new key' => 'domain']],
            ['{{ ("new" ~ " key") | trans_html({}, domain="domain") }}', ['new key' => 'domain']],
        ];
    }

    #[DataProvider('getExtractFormLabelsAndHelpData')]
    public function testExtractFormLabelsAndHelp(string $template, array $messages)
    {
        $twig = new Environment(new ArrayLoader(), [
            'strict_variables' => true,
            'debug' => true,
            'cache' => false,
            'autoescape' => false,
        ]);
        $twig->addExtension(new TranslationExtension(new IdentityTranslator()));
        $twig->addExtension(new FormExtension());

        $extractor = new TwigExtractor($twig);
        $catalogue = new MessageCatalogue('en');

        $m = new \ReflectionMethod($extractor, 'extractTemplate');
        $m->invoke($extractor, $template, $catalogue);

        $this->assertSame($messages, $catalogue->all());
    }

    public static function getExtractFormLabelsAndHelpData(): iterable
    {
        yield ['{{ form_label(form.name, "new key", {label_attr: {class: "form-label"}}) }}', ['messages' => ['new key' => 'new key']]];
        yield ['{{ form_label(form.name, "new key", {translation_domain: "domain"}) }}', ['domain' => ['new key' => 'new key']]];
        yield ['{{ form_label(form.name, "new key", {translation_domain: null}) }}', ['messages' => ['new key' => 'new key']]];
        yield ['{{ form_label(form.name, "new key", {translation_domain: domain}) }}', [TranslationNodeVisitor::UNDEFINED_DOMAIN => ['new key' => 'new key']]];
        yield ['{{ form_label(form.name, "new key", {translation_domain: false}) }}', []];
        yield ['{% trans_default_domain "domain" %}{{ form_label(form.name, "new key") }}', ['messages' => ['new key' => 'new key']]];
        yield ['{{ form_label(form.name, null, {label: "new key"}) }}', ['messages' => ['new key' => 'new key']]];
        yield ['{{ form_label(form.name, "", {label: "new key"}) }}', ['messages' => ['new key' => 'new key']]];
        yield ['{{ form_label(form.name, label, {label: "new key"}) }}', ['messages' => ['new key' => 'new key']]];
        yield ['{{ form_label(form.name, "new key", {label: "other key"}) }}', ['messages' => ['new key' => 'new key']]];
        yield ['{{ form_label(form.name, label) }}', []];
        yield ['{{ form_label(form.name, false) }}', []];
        yield ['{{ form_row(form.name, {label: "new key"}) }}', ['messages' => ['new key' => 'new key']]];
        yield ['{{ form_row(form.name, {label: "new key", translation_domain: "domain"}) }}', ['domain' => ['new key' => 'new key']]];
        yield ['{{ form_row(form.name, {label: false}) }}', []];
        yield ['{{ form_row(form.name, options|merge({label: "new key"})) }}', []];
        yield ['{{ form_widget(form.save, {label: "new key"}) }}', ['messages' => ['new key' => 'new key']]];
        yield ['{{ form_help(form.name, {label: "new key"}) }}', []];
        yield ['{{ form_help(form.name, {help: "new key"}) }}', ['messages' => ['new key' => 'new key']]];
        yield ['{{ form_help(form.name, {help: "new key", translation_domain: "domain"}) }}', ['domain' => ['new key' => 'new key']]];
        yield ['{{ form_help(form.name, {help: "new key", translation_domain: false}) }}', []];
        yield ['{% trans_default_domain "domain" %}{{ form_help(form.name, {help: "new key"}) }}', ['messages' => ['new key' => 'new key']]];
        yield ['{{ form_help(form.name, {help: help}) }}', []];
        yield ['{{ form_row(form.name, {label: "new key", help: "another key"}) }}', ['messages' => ['new key' => 'new key', 'another key' => 'another key']]];
        yield ['{{ form_row(form.name, {label: "new key", help: "another key", translation_domain: "domain"}) }}', ['domain' => ['new key' => 'new key', 'another key' => 'another key']]];
        yield ['{{ form_row(form.name, {help: "new key", translation_domain: false}) }}', []];
        yield ['{{ form_label(form.name, null, {help: "new key"}) }}', []];
        yield ['{{ form_widget(form.name, {help: "new key"}) }}', []];
        yield ['{{ form_errors(form.name, {label: "new key", help: "another key"}) }}', []];
        yield ['{{ form_label(form.name, foo ? "new key" : "another key") }}', ['messages' => ['new key' => 'new key', 'another key' => 'another key']]];
        yield ['{{ form_label(form.name, foo ? "new key" : null, {label: "another key"}) }}', ['messages' => ['new key' => 'new key', 'another key' => 'another key']]];
        yield ['{{ form_row(form.name, {label: foo ? "new key" : false, help: foo ?? "another key", translation_domain: "domain"}) }}', ['domain' => ['new key' => 'new key', 'another key' => 'another key']]];
        yield ['{{ form_widget(form.save, {label: foo|default("new key")}) }}', ['messages' => ['new key' => 'new key']]];
    }

    #[DataProvider('resourcesWithSyntaxErrorsProvider')]
    public function testExtractSyntaxError($resources, array $messages)
    {
        $twig = new Environment(new ArrayLoader());
        $twig->addExtension(new TranslationExtension(new IdentityTranslator()));

        $extractor = new TwigExtractor($twig);
        $catalogue = new MessageCatalogue('en');
        $extractor->extract($resources, $catalogue);
        $this->assertSame($messages, $catalogue->all());
    }

    public static function resourcesWithSyntaxErrorsProvider(): array
    {
        return [
            [__DIR__.'/../Fixtures', ['messages' => ['Hi!' => 'Hi!']]],
            [__DIR__.'/../Fixtures/extractor/syntax_error.twig', []],
            [new \SplFileInfo(__DIR__.'/../Fixtures/extractor/syntax_error.twig'), []],
        ];
    }

    #[DataProvider('resourceProvider')]
    public function testExtractWithFiles($resource)
    {
        $loader = new ArrayLoader([]);
        $twig = new Environment($loader, [
            'strict_variables' => true,
            'debug' => true,
            'cache' => false,
            'autoescape' => false,
        ]);
        $twig->addExtension(new TranslationExtension(new IdentityTranslator()));

        $extractor = new TwigExtractor($twig);
        $catalogue = new MessageCatalogue('en');
        $extractor->extract($resource, $catalogue);

        $this->assertTrue($catalogue->has('Hi!', 'messages'));
        $this->assertEquals('Hi!', $catalogue->get('Hi!', 'messages'));
    }

    public static function resourceProvider(): array
    {
        $directory = __DIR__.'/../Fixtures/extractor/';

        return [
            [$directory.'with_translations.html.twig'],
            [[$directory.'with_translations.html.twig']],
            [[new \SplFileInfo($directory.'with_translations.html.twig')]],
            [new \ArrayObject([$directory.'with_translations.html.twig'])],
            [new \ArrayObject([new \SplFileInfo($directory.'with_translations.html.twig')])],
        ];
    }
}
