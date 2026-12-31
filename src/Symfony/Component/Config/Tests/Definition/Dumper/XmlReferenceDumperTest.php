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

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\Builder\TreeBuilder;
use Symfony\Component\Config\Definition\Dumper\XmlReferenceDumper;
use Symfony\Component\Config\Tests\Fixtures\Configuration\ExampleConfiguration;
use Symfony\Component\Config\Tests\Fixtures\StringBackedTestEnum;
use Symfony\Component\Config\Tests\Fixtures\TestEnum;
use Symfony\Component\Config\Util\XmlUtils;

class XmlReferenceDumperTest extends TestCase
{
    public function testDumper()
    {
        $configuration = new ExampleConfiguration();

        $dumper = new XmlReferenceDumper();
        $this->assertEquals($this->getConfigurationAsString(), $dumper->dump($configuration));
    }

    public function testNamespaceDumper()
    {
        $configuration = new ExampleConfiguration();

        $dumper = new XmlReferenceDumper();
        $this->assertEquals(str_replace('http://example.org/schema/dic/acme_root', 'http://symfony.com/schema/dic/symfony', $this->getConfigurationAsString()), $dumper->dump($configuration, 'http://symfony.com/schema/dic/symfony'));
    }

    public function testDumpDefaultValues()
    {
        $treeBuilder = new TreeBuilder('acme_root');
        $treeBuilder->getRootNode()
            ->children()
                ->enumNode('backed_enum')->enumFqcn(StringBackedTestEnum::class)->defaultValue(StringBackedTestEnum::Foo)->end()
                ->enumNode('unit_enum')->values(TestEnum::cases())->defaultValue(TestEnum::Bar)->end()
                ->variableNode('options')->defaultValue(['debug' => true, 'proxies' => ['a', 'b']])->example(['proxies' => ['c', 'd']])->end()
                ->arrayNode('features')
                    ->useAttributeAsKey('name')
                    ->booleanPrototype()->defaultTrue()->end()
                ->end()
            ->end()
        ;

        $reference = (new XmlReferenceDumper())->dumpNode($treeBuilder->buildTree());

        $this->assertStringContainsString(' backed-enum="foo"', $reference);
        $this->assertStringContainsString(' unit-enum="Symfony\Component\Config\Tests\Fixtures\TestEnum::Bar"', $reference);
        $this->assertStringContainsString(' options="true,a,b"', $reference);
        $this->assertStringContainsString('<!-- options: Example: c,d -->', $reference);
        $this->assertStringContainsString('<features name="features name">true</features>', $reference);
    }

    #[TestWith([['endpoint' => 'https://example.org/search?q=symfony&page=2']])]
    #[TestWith([['label' => '<a title="A &amp; B">', 'lines' => "one\ttwo\nthree\rfour"]])]
    public function testDumpEscapesAttributeValues(array $attributes)
    {
        $treeBuilder = new TreeBuilder('acme_root');
        $children = $treeBuilder->getRootNode()->children();
        foreach ($attributes as $name => $value) {
            $children->scalarNode($name)->defaultValue($value);
        }

        $reference = (new XmlReferenceDumper())->dumpNode($treeBuilder->buildTree());
        $root = XmlUtils::parse($reference)->documentElement;

        foreach ($attributes as $name => $value) {
            $this->assertSame($value, $root->getAttribute($name));
        }
    }

    public function testDumpEscapesPrototypeValues()
    {
        $treeBuilder = new TreeBuilder('acme_root');
        $treeBuilder->getRootNode()
            ->children()
                ->arrayNode('urls')->scalarPrototype()->defaultValue('https://example.org/?a=1&b=<b>')->end()->end()
                ->arrayNode('operators')->enumPrototype()->values(['<', '&'])->end()->end()
            ->end();

        $root = XmlUtils::parse((new XmlReferenceDumper())->dumpNode($treeBuilder->buildTree()))->documentElement;

        $this->assertSame('https://example.org/?a=1&b=<b>', $root->getElementsByTagName('urls')->item(0)->textContent);
        $this->assertSame('"<"|"&"', $root->getElementsByTagName('operators')->item(0)->textContent);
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

        $reference = (new XmlReferenceDumper())->dumpNode($treeBuilder->buildTree());

        $this->assertStringContainsString('<!-- zero: Example: 0 -->', $reference);
        $this->assertStringContainsString('<!-- empty: Example:  -->', $reference);
    }

    public function testDumpPrototypedArrayOfArraysWithoutKeyAttribute()
    {
        $treeBuilder = new TreeBuilder('acme_root');
        $treeBuilder->getRootNode()
            ->children()
                ->arrayNode('codes')
                    ->arrayPrototype()
                        ->scalarPrototype()->end()
                    ->end()
                ->end()
            ->end();

        $dumper = new XmlReferenceDumper();
        $this->assertEquals(str_replace("\n", \PHP_EOL, <<<'EOL'
            <!-- Namespace: http://example.org/schema/dic/acme_root -->
            <config>

                <!-- prototype -->
                <codes>

                    <!-- prototype -->
                    <>scalar value</>

                </codes>

            </config>

            EOL), $dumper->dumpNode($treeBuilder->buildTree()));
    }

    private function getConfigurationAsString()
    {
        return str_replace("\n", \PHP_EOL, <<<'EOL'
            <!-- Namespace: http://example.org/schema/dic/acme_root -->
            <!-- scalar-required: Required -->
            <!-- scalar-deprecated: Deprecated (Since vendor/package 1.1: The child node "scalar_deprecated" at path "acme_root" is deprecated.) -->
            <!-- scalar-deprecated-with-message: Deprecated (Since vendor/package 1.1: Deprecation custom message for "scalar_deprecated_with_message" at "acme_root") -->
            <!-- enum-with-default: One of "this"; "that" -->
            <!-- enum: One of "this"; "that"; Symfony\Component\Config\Tests\Fixtures\TestEnum::Ccc -->
            <!-- enum-with-class: One of "foo"; "bar baz" -->
            <!-- unit-enum-with-class: One of Symfony\Component\Config\Tests\Fixtures\TestEnum::Foo; Symfony\Component\Config\Tests\Fixtures\TestEnum::Bar; Symfony\Component\Config\Tests\Fixtures\TestEnum::Ccc -->
            <!-- variable: Example: foo, bar -->
            <config
                boolean="true"
                scalar-empty=""
                scalar-null="null"
                scalar-true="true"
                scalar-false="false"
                scalar-default="default"
                scalar-array-empty=""
                scalar-array-defaults="elem1,elem2"
                scalar-required=""
                scalar-deprecated=""
                scalar-deprecated-with-message=""
                node-with-a-looong-name=""
                enum-with-default="this"
                enum=""
                enum-with-class=""
                unit-enum-with-class=""
                variable=""
                custom-node="true"
            >

                <!-- some info -->
                <!--
                    child3: this is a long
                            multi-line info text
                            which should be indented;
                            Example: example setting
                -->
                <array
                    child1=""
                    child2=""
                    child3=""
                />

                <!-- prototype -->
                <scalar-prototyped>scalar value</scalar-prototyped>

                <!-- prototype -->
                <string-list-default-null>value</string-list-default-null>

                <!-- prototype: Parameter name -->
                <parameter name="parameter name">scalar value</parameter>

                <!-- prototype -->
                <connection
                    user=""
                    pass=""
                />

                <!-- prototype -->
                <cms-page page="cms page page">

                    <!-- prototype -->
                    <!-- title: Required -->
                    <!-- path: Required -->
                    <page
                        locale="page locale"
                        title=""
                        path=""
                    />

                </cms-page>

                <!-- prototype -->
                <pipou name="pipou name">

                    <!-- prototype -->
                    <name didou="" />

                </pipou>

                <array-with-array-example-and-no-default-value />

            </config>

            EOL
        );
    }
}
