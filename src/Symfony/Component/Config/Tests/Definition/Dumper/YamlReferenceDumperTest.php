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

        $this->assertEquals($this->getConfigurationAsString(), "# \$schema: ExampleConfiguration.schema.json\n".$dumper->dump($configuration));
    }

    public function testDumpTellsWhichConfigurationANodeIsAnAliasOf()
    {
        $treeBuilder = new TreeBuilder('root');
        $treeBuilder->getRootNode()
            ->children()
                ->variableNode('cache')->aliasOf('cache')->end()
            ->end();

        $this->assertSame(<<<'EOL'
            root:
                cache:                ~ # Alias of the "cache" configuration

            EOL, (new YamlReferenceDumper())->dumpNode($treeBuilder->buildTree()));
    }

    public function testDumpTellsWhichNodesResolveTheirEnvVarsAtCompileTime()
    {
        $treeBuilder = new TreeBuilder('root');
        $treeBuilder->getRootNode()
            ->children()
                ->booleanNode('static')->defaultFalse()->resolvesAtCompileTime()->end()
                ->booleanNode('dynamic')->defaultFalse()->end()
            ->end();

        $this->assertSame(<<<'EOL'
            root:
                static:               false # Resolved at compile time
                dynamic:              false

            EOL, (new YamlReferenceDumper())->dumpNode($treeBuilder->buildTree()));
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
        return file_get_contents(__DIR__.'/../../Fixtures/Configuration/ExampleConfiguration.yaml');
    }
}
