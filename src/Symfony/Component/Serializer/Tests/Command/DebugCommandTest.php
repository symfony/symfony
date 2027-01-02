<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Serializer\Tests\Command;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Serializer\Command\DebugCommand;
use Symfony\Component\Serializer\Mapping\AttributeMetadata;
use Symfony\Component\Serializer\Mapping\ClassMetadata;
use Symfony\Component\Serializer\Mapping\Factory\ClassMetadataFactory;
use Symfony\Component\Serializer\Mapping\Factory\ClassMetadataFactoryInterface;
use Symfony\Component\Serializer\Mapping\Loader\AttributeLoader;
use Symfony\Component\Serializer\Tests\Dummy\DummyClassOne;
use Symfony\Component\Serializer\Tests\Dummy\DummyClassWithDiscriminatorMap;
use Symfony\Component\Serializer\Tests\Dummy\DummyClassWithUnwrapped;
use Symfony\Component\Serializer\Tests\Fixtures\Attributes\SerializedPerGroupWithContextDummy;

/**
 * @author Loïc Frémont <lc.fremont@gmail.com>
 */
class DebugCommandTest extends TestCase
{
    public function testFilterByGroup()
    {
        $tester = new CommandTester(new DebugCommand(new ClassMetadataFactory(new AttributeLoader())));
        $this->assertSame(0, $tester->execute(['class' => DummyClassOne::class, '--group' => ['other', 'book:read']]));
        $this->assertStringContainsString('identifier', $tester->getDisplay());
        $this->assertStringNotContainsString('[data][name]', $tester->getDisplay());

        $tester->execute(['class' => DummyClassOne::class, '--group' => ['other']]);
        $this->assertStringContainsString('No Serializer data were found for this class in the groups "other".', $tester->getDisplay());
    }

    public function testFilterByAllGroups()
    {
        $tester = new CommandTester(new DebugCommand(new ClassMetadataFactory(new AttributeLoader())));
        $tester->execute(['class' => SerializedPerGroupWithContextDummy::class]);
        $display = $tester->getDisplay();

        $tester->execute(['class' => SerializedPerGroupWithContextDummy::class, '--group' => ['*']]);
        $this->assertSame($display, $tester->getDisplay());
    }

    public function testFilterByGroupKeepsTheDiscriminatorMap()
    {
        $tester = new CommandTester(new DebugCommand(new ClassMetadataFactory(new AttributeLoader())));
        $tester->execute(['class' => DummyClassWithDiscriminatorMap::class, '--group' => ['read']]);

        $this->assertStringContainsString('"discriminatorMap" => [', $tester->getDisplay());
    }

    public function testGroupSpecificMetadata()
    {
        $tester = new CommandTester(new DebugCommand(new ClassMetadataFactory(new AttributeLoader())));
        $tester->execute(['class' => SerializedPerGroupWithContextDummy::class, '--group' => ['a']]);
        $this->assertStringContainsString('inA', $tester->getDisplay());
        $this->assertStringContainsString('[in][a]', $tester->getDisplay());
        $this->assertStringNotContainsString('inB', $tester->getDisplay());
        $this->assertStringNotContainsString('[in][b]', $tester->getDisplay());
    }

    public function testOutputWithClassArgument()
    {
        $command = new DebugCommand(new ClassMetadataFactory(new AttributeLoader()));

        $tester = new CommandTester($command);
        $tester->execute(['class' => DummyClassOne::class], ['decorated' => false]);

        $this->assertSame(<<<TXT

            Symfony\Component\Serializer\Tests\Dummy\DummyClassOne
            ------------------------------------------------------

            +----------+-----------------------------------+
            | Property | Options                           |
            +----------+-----------------------------------+
            | code     | [                                 |
            |          |   "groups" => [                   |
            |          |     "book:read",                  |
            |          |     "book:write"                  |
            |          |   ],                              |
            |          |   "maxDepth" => 1,                |
            |          |   "serializedNames" => [          |
            |          |     "*" => "identifier"           |
            |          |   ],                              |
            |          |   "serializedPaths" => [],        |
            |          |   "ignore" => true,               |
            |          |   "normalizationContexts" => [    |
            |          |     "*" => [                      |
            |          |       "groups" => [               |
            |          |         "book:read"               |
            |          |       ]                           |
            |          |     ]                             |
            |          |   ],                              |
            |          |   "denormalizationContexts" => [  |
            |          |     "*" => [                      |
            |          |       "groups" => [               |
            |          |         "book:write"              |
            |          |       ]                           |
            |          |     ]                             |
            |          |   ]                               |
            |          | ]                                 |
            | name     | [                                 |
            |          |   "groups" => [],                 |
            |          |   "maxDepth" => null,             |
            |          |   "serializedNames" => [],        |
            |          |   "serializedPaths" => [          |
            |          |     "*" => "[data][name]"         |
            |          |   ],                              |
            |          |   "ignore" => false,              |
            |          |   "normalizationContexts" => [],  |
            |          |   "denormalizationContexts" => [] |
            |          | ]                                 |
            +----------+-----------------------------------+

            TXT,
            $tester->getDisplay(true),
        );
    }

    public function testOutputWithDiscriminatorMapClass()
    {
        $command = new DebugCommand(new ClassMetadataFactory(new AttributeLoader()));

        $tester = new CommandTester($command);
        $tester->execute(['class' => DummyClassWithDiscriminatorMap::class], ['decorated' => false]);

        $this->assertSame(<<<TXT

            Symfony\Component\Serializer\Tests\Dummy\DummyClassWithDiscriminatorMap
            -----------------------------------------------------------------------

            +----------+------------------------------------------------------------------------+
            | Property | Options                                                                |
            +----------+------------------------------------------------------------------------+
            | type     | [                                                                      |
            |          |   "groups" => [],                                                      |
            |          |   "maxDepth" => null,                                                  |
            |          |   "serializedNames" => [],                                             |
            |          |   "serializedPaths" => [],                                             |
            |          |   "ignore" => false,                                                   |
            |          |   "normalizationContexts" => [],                                       |
            |          |   "denormalizationContexts" => [],                                     |
            |          |   "discriminatorMap" => [                                              |
            |          |     "one" => "Symfony\Component\Serializer\Tests\Dummy\DummyClassOne", |
            |          |     "two" => "Symfony\Component\Serializer\Tests\Dummy\DummyClassTwo"  |
            |          |   ]                                                                    |
            |          | ]                                                                      |
            +----------+------------------------------------------------------------------------+

            TXT,
            $tester->getDisplay(true),
        );
    }

    public function testOutputKeepsTextThatLooksLikeStyleTags()
    {
        $attributeMetadata = new AttributeMetadata('foo');
        $attributeMetadata->setSerializedName('<info>foo</info>');
        $classMetadata = new ClassMetadata(\stdClass::class);
        $classMetadata->addAttributeMetadata($attributeMetadata);

        $factory = $this->createStub(ClassMetadataFactoryInterface::class);
        $factory->method('getMetadataFor')->willReturn($classMetadata);

        $tester = new CommandTester(new DebugCommand($factory));
        $tester->execute(['class' => \stdClass::class], ['decorated' => false]);

        $this->assertStringContainsString('"<info>foo</info>"', $tester->getDisplay(true));
    }

    public function testOutputWithUnwrappedProperty()
    {
        $command = new DebugCommand(new ClassMetadataFactory(new AttributeLoader()));

        $tester = new CommandTester($command);
        $tester->execute(['class' => DummyClassWithUnwrapped::class], ['decorated' => false]);

        $this->assertSame(<<<TXT

            Symfony\Component\Serializer\Tests\Dummy\DummyClassWithUnwrapped
            ----------------------------------------------------------------

            +----------+------------------------------------+
            | Property | Options                            |
            +----------+------------------------------------+
            | child    | [                                  |
            |          |   "groups" => [],                  |
            |          |   "maxDepth" => null,              |
            |          |   "serializedNames" => [],         |
            |          |   "serializedPaths" => [],         |
            |          |   "ignore" => false,               |
            |          |   "normalizationContexts" => [],   |
            |          |   "denormalizationContexts" => [], |
            |          |   "unwrappedPrefix" => "child_"    |
            |          | ]                                  |
            +----------+------------------------------------+

            TXT,
            $tester->getDisplay(true),
        );
    }

    public function testOutputWithInvalidClassArgument()
    {
        $command = new DebugCommand(new ClassMetadataFactory(new AttributeLoader()));

        $tester = new CommandTester($command);
        $tester->execute(['class' => 'App\\NotFoundResource'], ['decorated' => false]);

        $this->assertStringContainsString('[ERROR] Class "App\NotFoundResource" was not found.', $tester->getDisplay(true)
        );
    }
}
