<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Validator\Tests\Command;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Validator\Command\DebugCommand;
use Symfony\Component\Validator\Constraints\Expression;
use Symfony\Component\Validator\Constraints\NotNull;
use Symfony\Component\Validator\Constraints\Valid;
use Symfony\Component\Validator\Mapping\ClassMetadata;
use Symfony\Component\Validator\Mapping\Factory\LazyLoadingMetadataFactory;
use Symfony\Component\Validator\Mapping\Factory\MetadataFactoryInterface;
use Symfony\Component\Validator\Mapping\Loader\AttributeLoader;
use Symfony\Component\Validator\Tests\Dummy\DummyClassOne;
use Symfony\Component\Validator\Tests\Fixtures\DebugCommand\DocumentedClass;

/**
 * @author Loïc Frémont <lc.fremont@gmail.com>
 */
class DebugCommandTest extends TestCase
{
    public function testFilterByGroup()
    {
        $metadata = new ClassMetadata(DummyClassOne::class);
        $metadata->addConstraint(new Expression('true', 'Class check', null, ['create']));
        $metadata->addPropertyConstraint('code', new NotNull(null, 'Code check', ['create', 'update']));
        $metadata->addPropertyConstraint('email', new NotNull(null, 'Email check', ['update']));
        $metadata->addPropertyConstraint('dummyClassTwo', new Valid(null, ['create'], null, null, false));
        $factory = $this->createStub(MetadataFactoryInterface::class);
        $factory->method('getMetadataFor')->willReturn($metadata);

        $tester = new CommandTester(new DebugCommand($factory));
        $tester->execute(['class' => DummyClassOne::class, '--group' => ['create']]);
        $output = $tester->getDisplay();
        $this->assertStringContainsString('Class check', $output);
        $this->assertStringContainsString('Code check', $output);
        $this->assertStringContainsString('dummyClassTwo', $output);
        $this->assertStringNotContainsString('email', $output);

        $tester->execute(['class' => DummyClassOne::class, '--group' => ['update']]);
        $output = $tester->getDisplay();
        $this->assertStringNotContainsString('Class check', $output);
        $this->assertStringContainsString('Email check', $output);
        $this->assertStringNotContainsString('dummyClassTwo', $output);

        $tester->execute(['class' => DummyClassOne::class, '--group' => ['create', 'update']]);
        $output = $tester->getDisplay();
        $this->assertStringContainsString('Class check', $output);
        $this->assertSame(1, substr_count($output, 'Code check'));
        $this->assertStringContainsString('Email check', $output);

        $tester->execute(['class' => DummyClassOne::class, '--group' => ['other', 'unknown'], '--show-all' => true]);
        $this->assertStringContainsString('No validators were found for this class in the groups "other", "unknown".', $tester->getDisplay());
    }

    public function testOutputWithClassArgument()
    {
        $command = new DebugCommand(new LazyLoadingMetadataFactory(new AttributeLoader()));

        $tester = new CommandTester($command);
        $tester->execute(['class' => DummyClassOne::class], ['decorated' => false]);

        $this->assertSame(<<<TXT

            Symfony\Component\Validator\Tests\Dummy\DummyClassOne
            -----------------------------------------------------

            +---------------+----------------------------------------------------+------------------------+------------------------------------------------------------+
            | Property      | Name                                               | Groups                 | Options                                                    |
            +---------------+----------------------------------------------------+------------------------+------------------------------------------------------------+
            | -             | Symfony\Component\Validator\Constraints\Expression | Default, DummyClassOne | [                                                          |
            |               |                                                    |                        |   "expression" => "1 + 1 = 2",                             |
            |               |                                                    |                        |   "message" => "This value is not valid.",                 |
            |               |                                                    |                        |   "negate" => true,                                        |
            |               |                                                    |                        |   "payload" => null,                                       |
            |               |                                                    |                        |   "values" => []                                           |
            |               |                                                    |                        | ]                                                          |
            | code          | property options                                   |                        | [                                                          |
            |               |                                                    |                        |   "cascadeStrategy" => "None",                             |
            |               |                                                    |                        |   "autoMappingStrategy" => "None",                         |
            |               |                                                    |                        |   "traversalStrategy" => "None"                            |
            |               |                                                    |                        | ]                                                          |
            | code          | Symfony\Component\Validator\Constraints\NotBlank   | Default, DummyClassOne | [                                                          |
            |               |                                                    |                        |   "allowNull" => false,                                    |
            |               |                                                    |                        |   "message" => "This value should not be blank.",          |
            |               |                                                    |                        |   "normalizer" => null,                                    |
            |               |                                                    |                        |   "payload" => null                                        |
            |               |                                                    |                        | ]                                                          |
            | email         | property options                                   |                        | [                                                          |
            |               |                                                    |                        |   "cascadeStrategy" => "None",                             |
            |               |                                                    |                        |   "autoMappingStrategy" => "None",                         |
            |               |                                                    |                        |   "traversalStrategy" => "None"                            |
            |               |                                                    |                        | ]                                                          |
            | email         | Symfony\Component\Validator\Constraints\Email      | Default, DummyClassOne | [                                                          |
            |               |                                                    |                        |   "message" => "This value is not a valid email address.", |
            |               |                                                    |                        |   "mode" => null,                                          |
            |               |                                                    |                        |   "normalizer" => null,                                    |
            |               |                                                    |                        |   "payload" => null                                        |
            |               |                                                    |                        | ]                                                          |
            | dummyClassTwo | property options                                   |                        | [                                                          |
            |               |                                                    |                        |   "cascadeStrategy" => "Cascade",                          |
            |               |                                                    |                        |   "autoMappingStrategy" => "None",                         |
            |               |                                                    |                        |   "traversalStrategy" => "Implicit"                        |
            |               |                                                    |                        | ]                                                          |
            +---------------+----------------------------------------------------+------------------------+------------------------------------------------------------+

            TXT,
            $tester->getDisplay(true)
        );
    }

    public function testOutputWithPathArgument()
    {
        $command = new DebugCommand(new LazyLoadingMetadataFactory(new AttributeLoader()));

        $tester = new CommandTester($command);
        $tester->execute(['class' => __DIR__.'/../Dummy'], ['decorated' => false]);

        $this->assertSame(<<<TXT

            Symfony\Component\Validator\Tests\Dummy\DummyClassOne
            -----------------------------------------------------

            +---------------+----------------------------------------------------+------------------------+------------------------------------------------------------+
            | Property      | Name                                               | Groups                 | Options                                                    |
            +---------------+----------------------------------------------------+------------------------+------------------------------------------------------------+
            | -             | Symfony\Component\Validator\Constraints\Expression | Default, DummyClassOne | [                                                          |
            |               |                                                    |                        |   "expression" => "1 + 1 = 2",                             |
            |               |                                                    |                        |   "message" => "This value is not valid.",                 |
            |               |                                                    |                        |   "negate" => true,                                        |
            |               |                                                    |                        |   "payload" => null,                                       |
            |               |                                                    |                        |   "values" => []                                           |
            |               |                                                    |                        | ]                                                          |
            | code          | property options                                   |                        | [                                                          |
            |               |                                                    |                        |   "cascadeStrategy" => "None",                             |
            |               |                                                    |                        |   "autoMappingStrategy" => "None",                         |
            |               |                                                    |                        |   "traversalStrategy" => "None"                            |
            |               |                                                    |                        | ]                                                          |
            | code          | Symfony\Component\Validator\Constraints\NotBlank   | Default, DummyClassOne | [                                                          |
            |               |                                                    |                        |   "allowNull" => false,                                    |
            |               |                                                    |                        |   "message" => "This value should not be blank.",          |
            |               |                                                    |                        |   "normalizer" => null,                                    |
            |               |                                                    |                        |   "payload" => null                                        |
            |               |                                                    |                        | ]                                                          |
            | email         | property options                                   |                        | [                                                          |
            |               |                                                    |                        |   "cascadeStrategy" => "None",                             |
            |               |                                                    |                        |   "autoMappingStrategy" => "None",                         |
            |               |                                                    |                        |   "traversalStrategy" => "None"                            |
            |               |                                                    |                        | ]                                                          |
            | email         | Symfony\Component\Validator\Constraints\Email      | Default, DummyClassOne | [                                                          |
            |               |                                                    |                        |   "message" => "This value is not a valid email address.", |
            |               |                                                    |                        |   "mode" => null,                                          |
            |               |                                                    |                        |   "normalizer" => null,                                    |
            |               |                                                    |                        |   "payload" => null                                        |
            |               |                                                    |                        | ]                                                          |
            | dummyClassTwo | property options                                   |                        | [                                                          |
            |               |                                                    |                        |   "cascadeStrategy" => "Cascade",                          |
            |               |                                                    |                        |   "autoMappingStrategy" => "None",                         |
            |               |                                                    |                        |   "traversalStrategy" => "Implicit"                        |
            |               |                                                    |                        | ]                                                          |
            +---------------+----------------------------------------------------+------------------------+------------------------------------------------------------+

            Symfony\Component\Validator\Tests\Dummy\DummyClassTwo
            -----------------------------------------------------

            +---------------+----------------------------------------------------+------------------------+------------------------------------------------------------+
            | Property      | Name                                               | Groups                 | Options                                                    |
            +---------------+----------------------------------------------------+------------------------+------------------------------------------------------------+
            | -             | Symfony\Component\Validator\Constraints\Expression | Default, DummyClassTwo | [                                                          |
            |               |                                                    |                        |   "expression" => "1 + 1 = 2",                             |
            |               |                                                    |                        |   "message" => "This value is not valid.",                 |
            |               |                                                    |                        |   "negate" => true,                                        |
            |               |                                                    |                        |   "payload" => null,                                       |
            |               |                                                    |                        |   "values" => []                                           |
            |               |                                                    |                        | ]                                                          |
            | code          | property options                                   |                        | [                                                          |
            |               |                                                    |                        |   "cascadeStrategy" => "None",                             |
            |               |                                                    |                        |   "autoMappingStrategy" => "None",                         |
            |               |                                                    |                        |   "traversalStrategy" => "None"                            |
            |               |                                                    |                        | ]                                                          |
            | code          | Symfony\Component\Validator\Constraints\NotBlank   | Default, DummyClassTwo | [                                                          |
            |               |                                                    |                        |   "allowNull" => false,                                    |
            |               |                                                    |                        |   "message" => "This value should not be blank.",          |
            |               |                                                    |                        |   "normalizer" => null,                                    |
            |               |                                                    |                        |   "payload" => null                                        |
            |               |                                                    |                        | ]                                                          |
            | email         | property options                                   |                        | [                                                          |
            |               |                                                    |                        |   "cascadeStrategy" => "None",                             |
            |               |                                                    |                        |   "autoMappingStrategy" => "None",                         |
            |               |                                                    |                        |   "traversalStrategy" => "None"                            |
            |               |                                                    |                        | ]                                                          |
            | email         | Symfony\Component\Validator\Constraints\Email      | Default, DummyClassTwo | [                                                          |
            |               |                                                    |                        |   "message" => "This value is not a valid email address.", |
            |               |                                                    |                        |   "mode" => null,                                          |
            |               |                                                    |                        |   "normalizer" => null,                                    |
            |               |                                                    |                        |   "payload" => null                                        |
            |               |                                                    |                        | ]                                                          |
            | dummyClassOne | property options                                   |                        | [                                                          |
            |               |                                                    |                        |   "cascadeStrategy" => "None",                             |
            |               |                                                    |                        |   "autoMappingStrategy" => "Disabled",                     |
            |               |                                                    |                        |   "traversalStrategy" => "None"                            |
            |               |                                                    |                        | ]                                                          |
            +---------------+----------------------------------------------------+------------------------+------------------------------------------------------------+

            TXT,
            $tester->getDisplay(true)
        );
    }

    public function testOutputWithPathArgumentAndClassInComment()
    {
        $command = new DebugCommand(new LazyLoadingMetadataFactory(new AttributeLoader()));

        $tester = new CommandTester($command);
        $tester->execute(['class' => __DIR__.'/../Fixtures/DebugCommand'], ['decorated' => false]);

        $tester->assertCommandIsSuccessful();
        $this->assertStringContainsString(DocumentedClass::class."\n", $tester->getDisplay(true));
        $this->assertStringContainsString('| name     | Symfony\Component\Validator\Constraints\NotBlank   | Default, DocumentedClass |', $tester->getDisplay(true));
    }

    public function testOutputKeepsTextThatLooksLikeStyleTags()
    {
        $metadata = new ClassMetadata(DummyClassOne::class);
        $metadata->addPropertyConstraint('code', new NotNull(null, '<info>foo</info>'));

        $factory = $this->createStub(MetadataFactoryInterface::class);
        $factory->method('getMetadataFor')->willReturn($metadata);

        $tester = new CommandTester(new DebugCommand($factory));
        $tester->execute(['class' => DummyClassOne::class], ['decorated' => false]);

        $this->assertStringContainsString('"message" => "<info>foo</info>"', $tester->getDisplay(true));
    }

    public function testOutputWithInvalidClassArgument()
    {
        $command = new DebugCommand(new LazyLoadingMetadataFactory());

        $tester = new CommandTester($command);
        $tester->execute(['class' => 'App\\NotFoundResource'], ['decorated' => false]);

        $this->assertStringContainsString(<<<TXT
            Neither class nor path were found with "App\NotFoundResource" argument.
            TXT,
            $tester->getDisplay(true)
        );
    }
}
