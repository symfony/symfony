<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Workflow\Tests;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Workflow\DefinitionBuilder;
use Symfony\Component\Workflow\Metadata\InMemoryMetadataStore;
use Symfony\Component\Workflow\Transition;

class DefinitionBuilderTest extends TestCase
{
    public function testSetInitialPlaces()
    {
        $builder = new DefinitionBuilder(['a', 'b']);
        $builder->setInitialPlaces('b');
        $definition = $builder->build();

        $this->assertEquals(['b'], $definition->getInitialPlaces());
    }

    #[TestWith(['draft'])]
    #[TestWith([['draft', 'copyedit']])]
    public function testSetInitialPlacesBeforeAddingPlaces(string|array $initialPlaces)
    {
        $builder = new DefinitionBuilder();
        $builder->setInitialPlaces($initialPlaces);
        $builder->addPlaces(['review', 'draft', 'copyedit']);

        $this->assertSame((array) $initialPlaces, $builder->build()->getInitialPlaces());
    }

    public function testClearResetsPlacesAndInitialPlaces()
    {
        $builder = new DefinitionBuilder(['a', 'b']);
        $builder->setInitialPlaces('b');

        $definition = $builder->clear()->addPlace('c')->build();

        $this->assertSame(['c' => 'c'], $definition->getPlaces());
        $this->assertSame(['c'], $definition->getInitialPlaces());
    }

    public function testClearRemovesTransitions()
    {
        $builder = new DefinitionBuilder(['a', 'b'], [new Transition('publish', 'a', 'b')]);
        $builder->clear()->addPlaces(['a', 'b']);

        $this->assertSame([], $builder->build()->getTransitions());
    }

    public function testClearResetsMetadataStore()
    {
        $store = new InMemoryMetadataStore();
        $builder = new DefinitionBuilder(['a']);
        $builder->setMetadataStore($store);

        $this->assertNotSame($store, $builder->clear()->addPlace('a')->build()->getMetadataStore());
    }

    public function testAddTransition()
    {
        $places = range('a', 'b');

        $transition0 = new Transition('name0', $places[0], $places[1]);
        $transition1 = new Transition('name1', $places[0], $places[1]);
        $builder = new DefinitionBuilder($places, [$transition0]);
        $builder->addTransition($transition1);

        $definition = $builder->build();

        $this->assertCount(2, $definition->getTransitions());
        $this->assertSame($transition0, $definition->getTransitions()[0]);
        $this->assertSame($transition1, $definition->getTransitions()[1]);
    }

    public function testAddPlace()
    {
        $builder = new DefinitionBuilder(['a'], []);
        $builder->addPlace('b');

        $definition = $builder->build();

        $this->assertCount(2, $definition->getPlaces());
        $this->assertEquals('a', $definition->getPlaces()['a']);
        $this->assertEquals('b', $definition->getPlaces()['b']);
    }

    public function testSetMetadataStore()
    {
        $builder = new DefinitionBuilder(['a']);
        $metadataStore = new InMemoryMetadataStore();
        $builder->setMetadataStore($metadataStore);
        $definition = $builder->build();

        $this->assertSame($metadataStore, $definition->getMetadataStore());
    }
}
