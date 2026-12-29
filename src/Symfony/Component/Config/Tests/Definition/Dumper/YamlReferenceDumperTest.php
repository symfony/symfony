<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Config\Tests\Definition\Dumper;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\Builder\TreeBuilder;
use Symfony\Component\Config\Definition\Dumper\YamlReferenceDumper;
use Symfony\Component\Config\Tests\Fixtures\Configuration\ExampleConfiguration;
use Symfony\Component\Yaml\Yaml;

class YamlReferenceDumperTest extends TestCase
{
    public function testDumper()
    {
        $configuration = new ExampleConfiguration();

        $dumper = new YamlReferenceDumper();

        $this->assertEquals($this->getConfigurationAsString(), $dumper->dump($configuration));
    }

    public static function provideDumpAtPath(): array
    {
        return [
            'Regular node' => ['scalar_true', <<<EOL
                scalar_true:          true
                EOL
            ],
            'Array node' => ['array', <<<EOL
                # some info
                array:
                    child1:               ~
                    child2:               ~

                    # this is a long
                    # multi-line info text
                    # which should be indented
                    child3:               ~ # Example: 'example setting'
                EOL
            ],
            'Regular nested' => ['array.child2', <<<EOL
                child2:               ~
                EOL
            ],
            'Prototype' => ['cms_pages.page', <<<EOL
                # Prototype
                page:

                    # Prototype
                    locale:
                        title:                ~ # Required
                        path:                 ~ # Required
                EOL
            ],
            'Nested prototype' => ['cms_pages.page.locale', <<<EOL
                # Prototype
                locale:
                    title:                ~ # Required
                    path:                 ~ # Required
                EOL
            ],
        ];
    }

    #[DataProvider('provideDumpAtPath')]
    public function testDumpAtPath(string $path, string $expected)
    {
        $configuration = new ExampleConfiguration();

        $dumper = new YamlReferenceDumper();

        $this->assertSame(trim($expected), trim($dumper->dumpAtPath($configuration, $path)));
    }

    public function testDumpQuotesDefaultValuesOfArrays()
    {
        $treeBuilder = new TreeBuilder('acme_root');
        $treeBuilder->getRootNode()
            ->children()
                ->arrayNode('hosts')
                    ->prototype('scalar')->end()
                    ->defaultValue(['%env(HOSTS)%', '*.example.com'])
                ->end()
                ->arrayNode('options')
                    ->prototype('variable')->end()
                    ->defaultValue(['enabled' => true, 'path' => null, 'logger' => '@logger'])
                ->end()
            ->end()
        ;

        $dumper = new YamlReferenceDumper();
        $reference = $dumper->dumpNode($treeBuilder->buildTree());

        $this->assertSame(<<<'EOL'
            acme_root:
                hosts:

                    # Defaults:
                    - '%env(HOSTS)%'
                    - '*.example.com'
                options:

                    # Defaults:
                    enabled:             true
                    path:                null
                    logger:              '@logger'

            EOL, $reference);
        $this->assertSame([
            'acme_root' => [
                'hosts' => ['%env(HOSTS)%', '*.example.com'],
                'options' => ['enabled' => true, 'path' => null, 'logger' => '@logger'],
            ],
        ], Yaml::parse($reference));
    }

    public function testDumpQuotesKeysAndEmptyArraysOfDefaultValues()
    {
        $treeBuilder = new TreeBuilder('acme_root');
        $treeBuilder->getRootNode()
            ->children()
                ->arrayNode('options')
                    ->prototype('variable')->end()
                    ->defaultValue(['@logger' => true, '%kernel.debug%' => 1, '*.example.com' => [], 'a: b' => null])
                ->end()
            ->end()
        ;

        $dumper = new YamlReferenceDumper();
        $reference = $dumper->dumpNode($treeBuilder->buildTree());

        $this->assertSame(<<<'EOL'
            acme_root:
                options:

                    # Defaults:
                    '@logger':           true
                    '%kernel.debug%':    1
                    '*.example.com':     []
                    'a: b':              null

            EOL, $reference);
        $this->assertSame([
            'acme_root' => [
                'options' => ['@logger' => true, '%kernel.debug%' => 1, '*.example.com' => [], 'a: b' => null],
            ],
        ], Yaml::parse($reference));
    }

    public function testDumpEmptyArrayDefaultValueWithArrayExample()
    {
        $treeBuilder = new TreeBuilder('acme_root');
        $treeBuilder->getRootNode()
            ->children()
                ->variableNode('options')
                    ->defaultValue([])
                    ->example(['timeout' => 10, 'headers' => ['X-Foo' => 'bar']])
                ->end()
            ->end()
        ;

        $dumper = new YamlReferenceDumper();
        $reference = $dumper->dumpNode($treeBuilder->buildTree());

        $this->assertSame(<<<'EOL'
            acme_root:
                options:              []

                    # Examples:
                    # timeout:             10
                    # headers:             { X-Foo: bar }

            EOL, $reference);
        $this->assertSame(['acme_root' => ['options' => []]], Yaml::parse($reference));
    }

    public function testDumpExamplesThatAreFalsy()
    {
        $treeBuilder = new TreeBuilder('acme_root');
        $treeBuilder->getRootNode()
            ->children()
                ->scalarNode('zero')->example('0')->end()
                ->scalarNode('empty')->example('')->end()
            ->end()
        ;

        $reference = (new YamlReferenceDumper())->dumpNode($treeBuilder->buildTree());

        $this->assertStringContainsString("zero:                 ~ # Example: '0'\n", $reference);
        $this->assertStringContainsString("empty:                ~ # Example: ''\n", $reference);
    }

    private function getConfigurationAsString(): string
    {
        return <<<'EOL'
            acme_root:
                boolean:              true
                scalar_empty:         ~
                scalar_null:          null
                scalar_true:          true
                scalar_false:         false
                scalar_default:       default
                scalar_array_empty:   []
                scalar_array_defaults:

                    # Defaults:
                    - elem1
                    - elem2
                scalar_required:      ~ # Required
                scalar_deprecated:    ~ # Deprecated (Since vendor/package 1.1: The child node "scalar_deprecated" at path "acme_root" is deprecated.)
                scalar_deprecated_with_message: ~ # Deprecated (Since vendor/package 1.1: Deprecation custom message for "scalar_deprecated_with_message" at "acme_root")
                node_with_a_looong_name: ~
                enum_with_default:    this # One of "this"; "that"
                enum:                 ~ # One of "this"; "that"; Symfony\Component\Config\Tests\Fixtures\TestEnum::Ccc
                enum_with_class:      ~ # One of "foo"; "bar baz"
                unit_enum_with_class: ~ # One of Symfony\Component\Config\Tests\Fixtures\TestEnum::Foo; Symfony\Component\Config\Tests\Fixtures\TestEnum::Bar; Symfony\Component\Config\Tests\Fixtures\TestEnum::Ccc

                # some info
                array:
                    child1:               ~
                    child2:               ~

                    # this is a long
                    # multi-line info text
                    # which should be indented
                    child3:               ~ # Example: 'example setting'
                scalar_prototyped:    []
                string_list_default_null: ~
                variable:             ~

                    # Examples:
                    # - foo
                    # - bar
                parameters:

                    # Prototype: Parameter name
                    name:                 ~
                connections:

                    # Prototype
                    -
                        user:                 ~
                        pass:                 ~
                cms_pages:

                    # Prototype
                    page:

                        # Prototype
                        locale:
                            title:                ~ # Required
                            path:                 ~ # Required
                pipou:

                    # Prototype
                    name:                 []
                array_with_array_example_and_no_default_value: []

                    # Examples:
                    # - foo
                    # - bar
                custom_node:          true

            EOL;
    }
}
