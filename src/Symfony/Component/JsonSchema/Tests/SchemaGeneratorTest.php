<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\JsonSchema\Tests;

use PHPStan\PhpDocParser\ParserConfig;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhp;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\JsonSchema\Attribute\JsonSchemaConstraint;
use Symfony\Component\JsonSchema\ClassSchemaResolver\NativeClassSchemaResolver;
use Symfony\Component\JsonSchema\Configuration;
use Symfony\Component\JsonSchema\DefinitionParent;
use Symfony\Component\JsonSchema\DefinitionPolicy\ShortNameDefinitionPolicy;
use Symfony\Component\JsonSchema\Dialect;
use Symfony\Component\JsonSchema\Direction;
use Symfony\Component\JsonSchema\Exception\InvalidArgumentException;
use Symfony\Component\JsonSchema\Exception\LogicException;
use Symfony\Component\JsonSchema\NullSyntax;
use Symfony\Component\JsonSchema\ParameterSchemaEnricher\AttributeParameterSchemaEnricher;
use Symfony\Component\JsonSchema\PropertySchemaEnricher\AttributePropertySchemaEnricher;
use Symfony\Component\JsonSchema\Schema;
use Symfony\Component\JsonSchema\SchemaDocument;
use Symfony\Component\JsonSchema\SchemaGenerator;
use Symfony\Component\JsonSchema\Tests\Fixtures\AccountWithAccessors;
use Symfony\Component\JsonSchema\Tests\Fixtures\Author;
use Symfony\Component\JsonSchema\Tests\Fixtures\AuthorSpotlight;
use Symfony\Component\JsonSchema\Tests\Fixtures\AuthorWithBiography;
use Symfony\Component\JsonSchema\Tests\Fixtures\BookWithAuthors;
use Symfony\Component\JsonSchema\Tests\Fixtures\CamelCaseProperties;
use Symfony\Component\JsonSchema\Tests\Fixtures\Catalog;
use Symfony\Component\JsonSchema\Tests\Fixtures\ConstantNameDefinitionPolicy;
use Symfony\Component\JsonSchema\Tests\Fixtures\ConstrainedOrder;
use Symfony\Component\JsonSchema\Tests\Fixtures\ConstrainedQuerySearchTool;
use Symfony\Component\JsonSchema\Tests\Fixtures\ConstructorInitializedShipment;
use Symfony\Component\JsonSchema\Tests\Fixtures\ContactWithFormatConstraints;
use Symfony\Component\JsonSchema\Tests\Fixtures\CreditedArticle;
use Symfony\Component\JsonSchema\Tests\Fixtures\DatedEvent;
use Symfony\Component\JsonSchema\Tests\Fixtures\DocumentedArticle;
use Symfony\Component\JsonSchema\Tests\Fixtures\Drawing;
use Symfony\Component\JsonSchema\Tests\Fixtures\EnumCollectionDefaults;
use Symfony\Component\JsonSchema\Tests\Fixtures\FailingPropertySchemaProvider;
use Symfony\Component\JsonSchema\Tests\Fixtures\FallbackClassSchemaResolver;
use Symfony\Component\JsonSchema\Tests\Fixtures\FixedParameterSchemaEnricher;
use Symfony\Component\JsonSchema\Tests\Fixtures\FixedPropertySchemaProvider;
use Symfony\Component\JsonSchema\Tests\Fixtures\FixedSchemaPropertySchemaEnricher;
use Symfony\Component\JsonSchema\Tests\Fixtures\GroupedPathArticle;
use Symfony\Component\JsonSchema\Tests\Fixtures\GroupedProduct;
use Symfony\Component\JsonSchema\Tests\Fixtures\IdentifierDefinitionProcessor;
use Symfony\Component\JsonSchema\Tests\Fixtures\Inventory;
use Symfony\Component\JsonSchema\Tests\Fixtures\IriReferenceClassSchemaResolver;
use Symfony\Component\JsonSchema\Tests\Fixtures\Library;
use Symfony\Component\JsonSchema\Tests\Fixtures\ListOfClassSchemaResolver;
use Symfony\Component\JsonSchema\Tests\Fixtures\MarkingParameterSchemaEnricher;
use Symfony\Component\JsonSchema\Tests\Fixtures\MarkingPropertySchemaEnricher;
use Symfony\Component\JsonSchema\Tests\Fixtures\NativeObjectProperties;
use Symfony\Component\JsonSchema\Tests\Fixtures\NestedAttributesBook;
use Symfony\Component\JsonSchema\Tests\Fixtures\NestedCompoundItem;
use Symfony\Component\JsonSchema\Tests\Fixtures\NonSerializableProperties;
use Symfony\Component\JsonSchema\Tests\Fixtures\NormalizedNotBlank;
use Symfony\Component\JsonSchema\Tests\Fixtures\NullableConstraints;
use Symfony\Component\JsonSchema\Tests\Fixtures\NullableUnionChoice;
use Symfony\Component\JsonSchema\Tests\Fixtures\PrivatelyConstructedSnapshot;
use Symfony\Component\JsonSchema\Tests\Fixtures\ProductPair;
use Symfony\Component\JsonSchema\Tests\Fixtures\PublishedArticle;
use Symfony\Component\JsonSchema\Tests\Fixtures\RecordingClassSchemaResolver;
use Symfony\Component\JsonSchema\Tests\Fixtures\RecordingDefinitionPolicy;
use Symfony\Component\JsonSchema\Tests\Fixtures\RecordingDefinitionProcessor;
use Symfony\Component\JsonSchema\Tests\Fixtures\RecordingNameConverter;
use Symfony\Component\JsonSchema\Tests\Fixtures\RecordingPropertyListExtractor;
use Symfony\Component\JsonSchema\Tests\Fixtures\RecordingSchemaFragmentProvider;
use Symfony\Component\JsonSchema\Tests\Fixtures\RepeatedConstraints;
use Symfony\Component\JsonSchema\Tests\Fixtures\ScalarProperties;
use Symfony\Component\JsonSchema\Tests\Fixtures\SearchTool;
use Symfony\Component\JsonSchema\Tests\Fixtures\SelfReferencingCategory;
use Symfony\Component\JsonSchema\Tests\Fixtures\SequencedSignup;
use Symfony\Component\JsonSchema\Tests\Fixtures\SequentiallyValidatedItem;
use Symfony\Component\JsonSchema\Tests\Fixtures\SerializerMappedAccount;
use Symfony\Component\JsonSchema\Tests\Fixtures\ServiceDefaults;
use Symfony\Component\JsonSchema\Tests\Fixtures\Shape;
use Symfony\Component\JsonSchema\Tests\Fixtures\Shelf;
use Symfony\Component\JsonSchema\Tests\Fixtures\ShipmentWithSchemaAttributes;
use Symfony\Component\JsonSchema\Tests\Fixtures\StrictInput;
use Symfony\Component\JsonSchema\Tests\Fixtures\Ticket;
use Symfony\Component\JsonSchema\Tests\Fixtures\TicketTool;
use Symfony\Component\JsonSchema\Tests\Fixtures\TicketWithInvalidSchemaFiles;
use Symfony\Component\JsonSchema\Tests\Fixtures\TicketWithSchemaAttributes;
use Symfony\Component\JsonSchema\Tests\Fixtures\TypeRecordingParameterSchemaEnricher;
use Symfony\Component\JsonSchema\Tests\Fixtures\UnboundedDistance;
use Symfony\Component\JsonSchema\Tests\Fixtures\UnconstrainedConstraints;
use Symfony\Component\JsonSchema\Tests\Fixtures\UnionProperties;
use Symfony\Component\JsonSchema\Tests\Fixtures\ValidatedRegistration;
use Symfony\Component\JsonSchema\Tests\Fixtures\Vehicle;
use Symfony\Component\PropertyInfo\Extractor\PhpDocExtractor;
use Symfony\Component\PropertyInfo\Extractor\PhpStanExtractor;
use Symfony\Component\PropertyInfo\Extractor\ReflectionExtractor;
use Symfony\Component\PropertyInfo\PropertyInfoExtractor;
use Symfony\Component\Serializer\Attribute\SerializedPath;
use Symfony\Component\Serializer\NameConverter\CamelCaseToSnakeCaseNameConverter;
use Symfony\Component\TypeInfo\Type;
use Symfony\Component\TypeInfo\TypeIdentifier;
use Symfony\Component\Validator\Constraints\GroupSequence;
use Symfony\Component\Validator\Constraints\Sequentially;
use Symfony\Component\Validator\Constraints\Valid;
use Symfony\Component\Validator\Exception\ConstraintDefinitionException;

class SchemaGeneratorTest extends TestCase
{
    public function testGenericSpecializationDependsOnTypeInfoMappingSupport()
    {
        $generator = SchemaGenerator::create();
        $raw = Type::object(Fixtures\Generic\Envelope::class);
        $type = Type::generic($raw, Type::string());
        $document = new SchemaDocument();
        $schema = $generator->generate($type, new Configuration(), $document);
        $supported = method_exists(Type::class, 'map');
        $name = $supported ? 'Envelope-of.string' : 'Envelope';

        $this->assertSame(['$ref' => '#/$defs/'.$name], $schema->getRoot());
        $this->assertEquals($supported ? ['type' => 'string'] : new \ArrayObject(), $schema->getDefinitions()[$name]['properties']['data']);
        $this->assertEquals([$name => $supported ? $type : $raw], $document->getDefinitionTypes());

        $schema = $generator->generate(Type::object(Fixtures\Generic\Inbox::class));
        $properties = $schema->getDefinitions()['Inbox']['properties'];
        $this->assertSame(['$ref' => '#/$defs/'.($supported ? 'Envelope-of.string' : 'Envelope')], $properties['message']);
        $this->assertSame(['$ref' => '#/$defs/'.($supported ? 'Envelope-of.Customer' : 'Envelope')], $properties['customer']);
    }

    #[DataProvider('provideFixtureClasses')]
    public function testGeneratesTheExpectedSchema(string $class)
    {
        $schema = SchemaGenerator::create()->generate(Type::object($class));

        $expectedFile = __DIR__.'/Fixtures/schema/'.str_replace('\\', '/', substr($class, \strlen('Symfony\\Component\\JsonSchema\\Tests\\Fixtures\\'))).'.schema.json';
        $json = json_encode($schema, \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES | \JSON_PRESERVE_ZERO_FRACTION)."\n";

        if ($_ENV['TEST_GENERATE_FIXTURES'] ?? false) {
            if (!is_dir(\dirname($expectedFile))) {
                mkdir(\dirname($expectedFile), recursive: true);
            }
            file_put_contents($expectedFile, $json);
            $this->markTestIncomplete('TEST_GENERATE_FIXTURES is set');
        }

        $this->assertStringEqualsFile($expectedFile, $json);
    }

    public static function provideFixtureClasses(): iterable
    {
        foreach ([
            AccountWithAccessors::class,
            Author::class,
            AuthorSpotlight::class,
            AuthorWithBiography::class,
            BookWithAuthors::class,
            CamelCaseProperties::class,
            Catalog\Product::class,
            ConstrainedOrder::class,
            ConstructorInitializedShipment::class,
            ContactWithFormatConstraints::class,
            DocumentedArticle::class,
            Drawing::class,
            EnumCollectionDefaults::class,
            GroupedProduct::class,
            Inventory\Product::class,
            Library::class,
            NativeObjectProperties::class,
            NestedAttributesBook::class,
            NonSerializableProperties::class,
            NullableConstraints::class,
            NullableUnionChoice::class,
            PrivatelyConstructedSnapshot::class,
            ProductPair::class,
            PublishedArticle::class,
            RepeatedConstraints::class,
            ScalarProperties::class,
            SelfReferencingCategory::class,
            SequencedSignup::class,
            SerializerMappedAccount::class,
            Shelf::class,
            StrictInput::class,
            UnionProperties::class,
            ValidatedRegistration::class,
        ] as $class) {
            yield $class => [$class];
        }
    }

    #[RequiresPhpExtension('gmp')]
    public function testGmpIsAString()
    {
        $this->assertSame(['type' => 'string'], SchemaGenerator::create()->generate(Type::object(\GMP::class))->getRoot());
    }

    #[RequiresPhp('>=8.4.0')]
    #[RequiresPhpExtension('bcmath')]
    public function testBcMathNumberIsAString()
    {
        $this->assertSame(['type' => 'string'], SchemaGenerator::create()->generate(Type::object(\BcMath\Number::class))->getRoot());
    }

    public function testDifferentShapesNamedAlikeThrow()
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Definition "Shape" already describes class "'.BookWithAuthors::class.'" with a different type or configuration, it cannot also describe class "'.Author::class.'", "'.ConstantNameDefinitionPolicy::class.'" must return distinct names for distinct shapes.');

        (new SchemaGenerator(self::createReflectionPropertyInfo(), new ConstantNameDefinitionPolicy('Shape')))->generate(Type::object(BookWithAuthors::class));
    }

    public function testSameClassWithDifferentIgnoredAttributesDoesNotClash()
    {
        $generator = SchemaGenerator::create();

        $narrowed = $generator->generate(Type::object(Author::class), new Configuration(ignoredAttributes: ['name']));
        $full = $generator->generate(Type::object(Author::class));

        $this->assertSame(['Author-ignored.name'], array_keys($narrowed->getDefinitions()));
        $this->assertSame(['Author'], array_keys($full->getDefinitions()));
        $this->assertArrayNotHasKey('name', $narrowed->getDefinitions()['Author-ignored.name']['properties'] ?? []);
        $this->assertArrayHasKey('name', $full->getDefinitions()['Author']['properties']);
    }

    public function testDocumentCollectsTheDefinitionsOfEveryCall()
    {
        $generator = SchemaGenerator::create();
        $document = new SchemaDocument();

        $book = $generator->generate(Type::object(BookWithAuthors::class), new Configuration(), $document);
        $category = $generator->generate(Type::object(SelfReferencingCategory::class), new Configuration(), $document);

        $this->assertSame(['BookWithAuthors', 'Author'], array_keys($book->getDefinitions()));
        $this->assertSame(['SelfReferencingCategory'], array_keys($category->getDefinitions()));
        $this->assertSame(['BookWithAuthors', 'Author', 'SelfReferencingCategory'], array_keys($document->getDefinitions()));
    }

    public function testDocumentKnowsTheClassOfEveryDefinition()
    {
        $generator = SchemaGenerator::create();
        $document = new SchemaDocument();

        $generator->generate(Type::object(BookWithAuthors::class), new Configuration(), $document);
        $generator->generate(Type::object(Catalog\Product::class), new Configuration(), $document);
        $generator->generate(Type::object(Inventory\Product::class), new Configuration(), $document);

        $this->assertSame([
            'BookWithAuthors' => BookWithAuthors::class,
            'Author' => Author::class,
            'Product' => Catalog\Product::class,
            'Inventory.Product' => Inventory\Product::class,
        ], $document->getDefinitionClasses());
    }

    public function testGeneratorKeepsNoStateBetweenDocuments()
    {
        $generator = SchemaGenerator::create();

        $generator->generate(Type::object(Catalog\Product::class));
        $this->assertSameSchema(['$ref' => '#/$defs/Product'], $generator->generate(Type::object(Inventory\Product::class))->getRoot());

        $document = new SchemaDocument();
        $generator->generate(Type::object(Catalog\Product::class), new Configuration(), $document);
        $this->assertSameSchema(['$ref' => '#/$defs/Inventory.Product'], $generator->generate(Type::object(Inventory\Product::class), new Configuration(), $document)->getRoot());
    }

    public function testDifferentShapesNamedAlikeThrowAcrossTheCallsOfADocument()
    {
        $generator = SchemaGenerator::create();
        $document = new SchemaDocument();
        $generator->generate(Type::object(Author::class), new Configuration(attributes: ['first_name']), $document);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Definition "Author-first_name" already describes class "'.Author::class.'" with a different type or configuration');

        $generator->generate(Type::object(Author::class), new Configuration(attributes: ['first', 'name']), $document);
    }

    public function testShapesNamedAlikeDoNotClashInSeparateDocuments()
    {
        $generator = SchemaGenerator::create();
        $generator->generate(Type::object(Author::class), new Configuration(attributes: ['first_name']));

        $schema = $generator->generate(Type::object(Author::class), new Configuration(attributes: ['first', 'name']));

        $this->assertSame(['Author-first_name'], array_keys($schema->getDefinitions()));
    }

    public function testDocumentRejectsAnotherReferencePath()
    {
        $document = new SchemaDocument();
        SchemaGenerator::create()->generate(Type::object(Author::class), new Configuration(), $document);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('The definitions of this document are referenced as "#/$defs/", they cannot also be referenced as "#/components/schemas/".');

        SchemaGenerator::create()->generate(Type::object(Author::class), new Configuration(Dialect::openApi31()), $document);
    }

    public function testExtensionsDescribeOtherTypesInTheDocument()
    {
        $generator = new SchemaGenerator(self::createReflectionPropertyInfo(), new ShortNameDefinitionPolicy(), [new ListOfClassSchemaResolver(Shelf::class, Author::class)]);

        $schema = $generator->generate(Type::object(Library::class));

        $this->assertSame(['Library', 'Author'], array_keys($schema->getDefinitions()));
        $this->assertSameSchema(['type' => 'array', 'items' => ['$ref' => '#/$defs/Author']], $schema->getDefinitions()['Library']['properties']['shelf']);
    }

    public function testDocumentDescribesTypesOnlyWhileASchemaIsGenerated()
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Types can only be described while a schema is generated in this document.');

        (new SchemaDocument())->describe(Type::int(), new Configuration());
    }

    public function testFailedGenerationLeavesTheDocumentAsItWas()
    {
        $generator = SchemaGenerator::create();
        $document = new SchemaDocument();
        $generator->generate(Type::object(SelfReferencingCategory::class), new Configuration(), $document);

        try {
            SchemaGenerator::create(null, [], [new FailingPropertySchemaProvider(Author::class)])->generate(Type::object(BookWithAuthors::class), new Configuration(), $document);
            $this->fail('The generation should have failed.');
        } catch (InvalidArgumentException) {
        }

        $this->assertSame(['SelfReferencingCategory' => SelfReferencingCategory::class], $document->getDefinitionClasses());
        $this->assertSame(['SelfReferencingCategory'], array_keys($document->getDefinitions()));
        $this->assertEquals($generator->generate(Type::object(BookWithAuthors::class)), $generator->generate(Type::object(BookWithAuthors::class), new Configuration(), $document));
    }

    public function testFailedGenerationDoesNotSetTheReferencePathOfTheDocument()
    {
        $document = new SchemaDocument();

        try {
            SchemaGenerator::create(null, [], [new FailingPropertySchemaProvider(Author::class)])->generate(Type::object(Author::class), new Configuration(Dialect::openApi31()), $document);
            $this->fail('The generation should have failed.');
        } catch (InvalidArgumentException) {
        }

        $this->assertSameSchema(['$ref' => '#/$defs/Author'], SchemaGenerator::create()->generate(Type::object(Author::class), new Configuration(), $document)->getRoot());
    }

    public function testFailedDescriptionLeavesNoDefinitionBehind()
    {
        $generator = new SchemaGenerator(self::createReflectionPropertyInfo(), new ShortNameDefinitionPolicy(), [new FallbackClassSchemaResolver(Shelf::class, Author::class)], [new FailingPropertySchemaProvider(Author::class)]);
        $document = new SchemaDocument();

        $schema = $generator->generate(Type::object(Library::class), new Configuration(), $document);

        $this->assertSameSchema(['type' => 'object'], $schema->getDefinitions()['Library']['properties']['shelf']);
        $this->assertSame(['Library' => Library::class], $document->getDefinitionClasses());
    }

    public function testUnionWithAnUnconstrainedMemberLeavesNoDefinitionBehind()
    {
        $document = new SchemaDocument();

        $schema = SchemaGenerator::create()->generate(Type::union(Type::object(Author::class), Type::template('T')), new Configuration(), $document);

        $this->assertSame(array_keys($document->getDefinitions()), array_keys($schema->getDefinitions()));
    }

    public function testCreateAddsTheGivenExtensions()
    {
        $generator = SchemaGenerator::create(new ConstantNameDefinitionPolicy('Shape'), [new IriReferenceClassSchemaResolver(Author::class)], [new FixedPropertySchemaProvider(BookWithAuthors::class, 'title', ['type' => 'string', 'format' => 'isbn'])], [new MarkingPropertySchemaEnricher()], [new RecordingDefinitionProcessor('custom')]);

        $schema = $generator->generate(Type::object(BookWithAuthors::class));
        $definition = $schema->getDefinitions()['Shape'];

        $this->assertSameSchema(['$ref' => '#/$defs/Shape'], $schema->getRoot());
        $this->assertSameSchema(['type' => 'string', 'format' => 'isbn', 'x-enriched' => true], $definition['properties']['title']);
        $this->assertSameSchema(['type' => 'string', 'format' => 'iri-reference', 'x-enriched' => true], $definition['properties']['author']);
        $this->assertSame(['custom'], $definition['x-processors']);
    }

    public function testCreateRunsTheGivenEnrichersAfterTheBuiltInOnes()
    {
        $generator = SchemaGenerator::create(null, [], [], [new FixedSchemaPropertySchemaEnricher(['type' => 'string'])]);

        $definition = $generator->generate(Type::object(DocumentedArticle::class))->getDefinitions()['DocumentedArticle'];

        $this->assertSameSchema(['type' => 'string'], $definition['properties']['slug']);
    }

    public function testCreateRunsTheGivenResolversBeforeTheBuiltInOnes()
    {
        $generator = SchemaGenerator::create(null, [new IriReferenceClassSchemaResolver(\DateTimeImmutable::class)]);

        $properties = $generator->generate(Type::object(NativeObjectProperties::class))->getDefinitions()['NativeObjectProperties']['properties'];

        $this->assertSameSchema(['type' => 'string', 'format' => 'iri-reference'], $properties['createdAt']);
    }

    public function testBothDirectionsAreDescribedByDefault()
    {
        $definition = SchemaGenerator::create()->generate(Type::object(Ticket::class))->getDefinitions()['Ticket'];

        $this->assertEqualsCanonicalizing(['id', 'title', 'note', 'secret', 'status'], array_keys($definition['properties']));
        $this->assertTrue($definition['properties']['status']['readOnly']);
        $this->assertTrue($definition['properties']['secret']['writeOnly']);
        $this->assertSame(['id'], $definition['required']);
    }

    public function testInputDirectionDescribesTheWritableProperties()
    {
        $schema = SchemaGenerator::create()->generate(Type::object(Ticket::class), new Configuration(direction: Direction::Input));
        $definition = $schema->getDefinitions()['Ticket-input'];

        $this->assertEqualsCanonicalizing(['id', 'title', 'note', 'secret'], array_keys($definition['properties']));
        $this->assertArrayNotHasKey('writeOnly', $definition['properties']['secret']);
        $this->assertSame(['id'], $definition['required']);
    }

    public function testOutputDirectionDescribesTheReadablePropertiesAndRequiresTheInitializedOnes()
    {
        $schema = SchemaGenerator::create()->generate(Type::object(Ticket::class), new Configuration(direction: Direction::Output));
        $definition = $schema->getDefinitions()['Ticket-output'];

        $this->assertEqualsCanonicalizing(['id', 'title', 'note', 'status'], array_keys($definition['properties']));
        $this->assertArrayNotHasKey('readOnly', $definition['properties']['status']);
        $this->assertEqualsCanonicalizing(['id', 'title', 'status'], $definition['required']);
    }

    public function testOutputDirectionRequiresTheTypePropertyOfADiscriminatorMap()
    {
        $schema = SchemaGenerator::create()->generate(Type::object(Vehicle::class), new Configuration(direction: Direction::Output));

        $this->assertSameSchema(['$ref' => '#/$defs/Car-output', 'required' => ['type']], $schema->getRoot()['anyOf'][0]);
        $this->assertContains('type', $schema->getDefinitions()['Car-output']['required']);
    }

    public function testSerializerContextOfAPropertySelectsTheDateFormat()
    {
        $generator = SchemaGenerator::create();

        $properties = $generator->generate(Type::object(DatedEvent::class))->getDefinitions()['DatedEvent']['properties'];
        $this->assertSameSchema(['type' => 'string', 'format' => 'date'], $properties['day']);
        $this->assertSameSchema(['type' => 'string', 'format' => 'date'], $properties['deadline']);
        $this->assertSameSchema(['type' => 'string', 'format' => 'date-time'], $properties['createdAt']);

        $properties = $generator->generate(Type::object(DatedEvent::class), new Configuration(direction: Direction::Input))->getDefinitions()['DatedEvent-input']['properties'];
        $this->assertSameSchema(['type' => 'string'], $properties['deadline']);
    }

    public function testParametersBecomeTheProperties()
    {
        $schema = SchemaGenerator::create()->generateForParameters((new \ReflectionMethod(SearchTool::class, '__invoke'))->getParameters());

        $expected = [
            'type' => 'object',
            'properties' => [
                'query' => ['type' => 'string', 'description' => 'The text to search for'],
                'author' => ['anyOf' => [['$ref' => '#/$defs/Author'], ['type' => 'null']]],
                'limit' => ['type' => 'integer', 'default' => 10, 'minimum' => 1, 'maximum' => 100],
                'tags' => ['type' => 'array', 'items' => ['type' => 'string'], 'default' => [], 'description' => 'Only the products with these tags'],
                'suit' => ['type' => 'string', 'enum' => ['hearts', 'spades'], 'default' => 'hearts'],
                'extra' => ['type' => 'array', 'items' => ['type' => 'string']],
            ],
            'required' => ['query', 'author'],
        ];

        // descriptions are read with phpstan/phpdoc-parser 2
        if (!class_exists(ParserConfig::class)) {
            unset($expected['properties']['query']['description'], $expected['properties']['tags']['description']);
        }

        $this->assertSameSchema($expected, $schema->getRoot());
        $this->assertSame(['Author'], array_keys($schema->getDefinitions()));
    }

    public function testParametersCanBeClosed()
    {
        $schema = SchemaGenerator::create()->generateForParameters([], new Configuration(allowExtraAttributes: false));

        $this->assertSameSchema(['type' => 'object', 'additionalProperties' => false], $schema->getRoot());
    }

    public function testParameterSchemaEnrichersRefineTheParameters()
    {
        $generator = new SchemaGenerator(self::createReflectionPropertyInfo(), new ShortNameDefinitionPolicy(), [], [], [], [], null, null, null, null, [
            new FixedParameterSchemaEnricher('query', ['type' => 'string', 'minLength' => 3], false),
            new FixedParameterSchemaEnricher('limit', ['type' => 'integer', 'maximum' => 50], true),
            new MarkingParameterSchemaEnricher(),
        ]);

        $schema = $generator->generateForParameters((new \ReflectionMethod(SearchTool::class, '__invoke'))->getParameters());

        $this->assertSameSchema(['type' => 'string', 'minLength' => 3, 'x-enriched' => true], $schema->getRoot()['properties']['query']);
        $this->assertSameSchema(['type' => 'integer', 'maximum' => 50, 'x-enriched' => true], $schema->getRoot()['properties']['limit']);
        $this->assertSame(['author', 'limit'], $schema->getRoot()['required']);
    }

    public function testParameterSchemaEnrichersReceiveTheListTypeOfAVariadicParameter()
    {
        $enricher = new TypeRecordingParameterSchemaEnricher();
        $parameters = (new \ReflectionFunction(static function (string $query, int ...$ids) {}))->getParameters();

        (new SchemaGenerator(self::createReflectionPropertyInfo(), new ShortNameDefinitionPolicy(), [], [], [], [], null, null, null, null, [$enricher]))->generateForParameters($parameters);

        $this->assertEquals(Type::string(), $enricher->types['query']);
        $this->assertEquals(Type::list(Type::int()), $enricher->types['ids']);
    }

    public function testParametersAreNotEnrichedByThePropertyOfTheSameName()
    {
        $schema = SchemaGenerator::create(null, [], [], [new MarkingPropertySchemaEnricher()])->generateForParameters((new \ReflectionMethod(ConstrainedQuerySearchTool::class, '__invoke'))->getParameters());

        $this->assertSameSchema(['type' => 'object', 'properties' => ['query' => ['type' => 'string']], 'required' => ['query']], $schema->getRoot());
    }

    public function testParameterConstraintsCanChangeWhetherAParameterIsRequired()
    {
        $parameters = (new \ReflectionFunction(static function (#[JsonSchemaConstraint(required: false)] string $query, #[JsonSchemaConstraint(minimum: 1, required: true)] int $page = 1) {}))->getParameters();

        $schema = SchemaGenerator::create()->generateForParameters($parameters);

        $this->assertSameSchema(['type' => 'integer', 'default' => 1, 'minimum' => 1], $schema->getRoot()['properties']['page']);
        $this->assertSame(['page'], $schema->getRoot()['required']);
    }

    public function testConstructedGeneratorAppliesParameterConstraintsByDefault()
    {
        $parameters = (new \ReflectionFunction(static function (#[JsonSchemaConstraint(minimum: 1)] int $page) {}))->getParameters();

        $schema = (new SchemaGenerator(self::createReflectionPropertyInfo()))->generateForParameters($parameters);

        $this->assertSameSchema(['type' => 'integer', 'minimum' => 1], $schema->getRoot()['properties']['page']);
    }

    public function testCreateRunsTheGivenParameterEnrichersAfterTheBuiltInOnes()
    {
        $generator = SchemaGenerator::create(null, [], [], [], [], [new FixedParameterSchemaEnricher('limit', ['type' => 'string'], false)]);

        $schema = $generator->generateForParameters((new \ReflectionMethod(SearchTool::class, '__invoke'))->getParameters());

        $this->assertSameSchema(['type' => 'string'], $schema->getRoot()['properties']['limit']);
    }

    public function testSameShapeReachedTwiceSharesOneDefinition()
    {
        $schema = SchemaGenerator::create()->generate(Type::object(BookWithAuthors::class), new Configuration(attributes: ['author' => ['name'], 'coAuthor' => ['name']]));

        $this->assertSame(['BookWithAuthors-author.name_coAuthor.name', 'Author-name'], array_keys($schema->getDefinitions()));
    }

    public function testReferenceSiblingsAreWrappedInAllOfForOpenApi30()
    {
        $definition = SchemaGenerator::create()->generate(Type::object(AuthorSpotlight::class), new Configuration(Dialect::openApi30()))->getDefinitions()['AuthorSpotlight'];

        $this->assertSameSchema([
            'allOf' => [['$ref' => '#/components/schemas/Author']],
            'readOnly' => true,
            'description' => 'The highlighted author.',
        ], $definition['properties']['author']);
    }

    public function testReferenceSiblingsAreKeptForOpenApi31()
    {
        $definition = SchemaGenerator::create()->generate(Type::object(AuthorSpotlight::class), new Configuration(Dialect::openApi31()))->getDefinitions()['AuthorSpotlight'];

        $this->assertSameSchema([
            '$ref' => '#/components/schemas/Author',
            'readOnly' => true,
            'description' => 'The highlighted author.',
        ], $definition['properties']['author']);
    }

    public function testListRootTypeBecomesAnArrayOfReferences()
    {
        $schema = SchemaGenerator::create()->generate(Type::list(Type::object(Author::class)));

        $this->assertSameSchema(['type' => 'array', 'items' => ['$ref' => '#/$defs/Author']], $schema->getRoot());
        $this->assertSame(['Author'], array_keys($schema->getDefinitions()));
    }

    public function testBuiltinRootTypeHasNoDefinition()
    {
        $schema = SchemaGenerator::create()->generate(Type::nullable(Type::int()));

        $this->assertSameSchema(['type' => ['integer', 'null']], $schema->getRoot());
        $this->assertSame([], $schema->getDefinitions());
    }

    public function testArrayShapeBecomesAnInlineObject()
    {
        $schema = SchemaGenerator::create()->generate(Type::arrayShape(['name' => Type::string(), 'age' => ['type' => Type::int(), 'optional' => true]]));

        $this->assertSameSchema([
            'type' => 'object',
            'properties' => ['age' => ['type' => 'integer'], 'name' => ['type' => 'string']],
            'required' => ['name'],
            'additionalProperties' => false,
        ], $schema->getRoot());
    }

    public function testListShapedArrayShapeBecomesAnArray()
    {
        $schema = SchemaGenerator::create()->generate(Type::arrayShape([Type::int(), ['type' => Type::string(), 'optional' => true]]));

        $this->assertSameSchema([
            'type' => 'array',
            'items' => ['anyOf' => [['type' => 'integer'], ['type' => 'string']]],
            'minItems' => 1,
            'maxItems' => 2,
        ], $schema->getRoot());
    }

    public function testUnsealedListShapedArrayShapeAcceptsExtraItems()
    {
        $schema = SchemaGenerator::create()->generate(Type::arrayShape([Type::int()], false, Type::int(), Type::bool()));

        $this->assertSameSchema([
            'type' => 'array',
            'items' => ['anyOf' => [['type' => 'boolean'], ['type' => 'integer']]],
            'minItems' => 1,
        ], $schema->getRoot());
    }

    #[DataProvider('provideListShapedArrayShapesWithDistinctSerializedTypes')]
    public function testListShapedArrayShapePreservesSerializedItemTypes(Type $type, array $items, int $minItems, ?int $maxItems)
    {
        $schema = SchemaGenerator::create()->generate($type);
        $expected = ['type' => 'array', 'items' => $items];

        if ($minItems) {
            $expected['minItems'] = $minItems;
        }

        if (null !== $maxItems) {
            $expected['maxItems'] = $maxItems;
        }

        $this->assertSameSchema($expected, $schema->getRoot());
    }

    public static function provideListShapedArrayShapesWithDistinctSerializedTypes(): iterable
    {
        $collection = Type::collection(Type::object(\ArrayIterator::class), Type::int());
        $items = ['anyOf' => [['type' => 'array', 'items' => ['type' => 'integer']], ['type' => 'object']]];

        yield 'collection and object' => [Type::arrayShape([Type::object(), $collection]), $items, 2, 2];
        yield 'optional collection and object' => [Type::arrayShape([['type' => $collection, 'optional' => true], Type::object()]), $items, 1, 2];
        yield 'extra collection' => [Type::arrayShape([Type::object()], false, Type::int(), $collection), $items, 1, null];
        yield 'extra object' => [Type::arrayShape([$collection], false, Type::int(), Type::object()), $items, 1, null];
        yield 'date and object' => [Type::arrayShape([Type::object(), Type::object(\DateTimeImmutable::class)]), ['anyOf' => [['type' => 'string', 'format' => 'date-time'], ['type' => 'object']]], 2, 2];
        yield 'object and collection with the same string representation' => [Type::arrayShape([Type::object(\ArrayIterator::class), Type::collection(Type::object(\ArrayIterator::class))]), ['anyOf' => [['$ref' => '#/$defs/ArrayIterator'], ['type' => 'array', 'items' => new \ArrayObject()]]], 2, 2];
        yield 'only extra items' => [Type::arrayShape([], false, Type::int(), Type::string()), ['type' => 'string'], 0, null];
    }

    #[DataProvider('provideListShapedArrayShapeItemUnions')]
    public function testListShapedArrayShapeCombinesItemSchemas(array $types, array $items)
    {
        $schema = SchemaGenerator::create()->generate(Type::arrayShape($types));

        $this->assertSameSchema(['type' => 'array', 'items' => $items ?: new \ArrayObject(), 'minItems' => \count($types), 'maxItems' => \count($types)], $schema->getRoot());
    }

    public static function provideListShapedArrayShapeItemUnions(): iterable
    {
        yield 'duplicate types' => [[Type::int(), Type::int()], ['type' => 'integer']];
        yield 'classes with the same schema' => [[Type::object(\DateTime::class), Type::object(\DateTimeImmutable::class)], ['type' => 'string', 'format' => 'date-time']];
        yield 'mixed' => [[Type::int(), Type::mixed()], []];
        yield 'mixed and unrepresentable type' => [[Type::mixed(), Type::builtin(TypeIdentifier::CALLABLE)], []];
        yield 'unrepresentable type' => [[Type::int(), Type::builtin(TypeIdentifier::CALLABLE)], ['type' => 'integer']];
        yield 'null only' => [[Type::null()], ['type' => 'null']];
        yield 'nullable scalar' => [[Type::int(), Type::null()], ['type' => ['integer', 'null']]];
    }

    #[DataProvider('provideNullableListShapedArrayShapeDialects')]
    public function testListShapedArrayShapePreservesNullableCollectionItems(Dialect $dialect, array $items)
    {
        $type = Type::arrayShape([Type::object(), Type::collection(Type::object(\ArrayIterator::class), Type::int()), Type::null()]);
        $schema = SchemaGenerator::create()->generate($type, new Configuration($dialect));

        $this->assertSameSchema($items, $schema->getRoot()['items']);
    }

    public static function provideNullableListShapedArrayShapeDialects(): iterable
    {
        $schemas = [['type' => 'array', 'items' => ['type' => 'integer']], ['type' => 'object']];

        yield 'JSON Schema' => [Dialect::jsonSchema202012(), ['anyOf' => [...$schemas, ['type' => 'null']]]];
        yield 'OpenAPI 3.0' => [Dialect::openApi30(), ['anyOf' => $schemas, 'nullable' => true]];
        yield 'OpenAPI 3.1' => [Dialect::openApi31(), ['anyOf' => [...$schemas, ['type' => 'null']]]];
    }

    #[DataProvider('provideListShapedArrayShapeNullableUnionItems')]
    public function testListShapedArrayShapePreservesNullableUnionItems(Type $type, Dialect $dialect, array $items)
    {
        $schema = SchemaGenerator::create()->generate($type, new Configuration($dialect));

        $this->assertSameSchema($items, $schema->getRoot()['items']);
    }

    public static function provideListShapedArrayShapeNullableUnionItems(): iterable
    {
        foreach (['callable' => TypeIdentifier::CALLABLE, 'resource' => TypeIdentifier::RESOURCE] as $unsupported => $identifier) {
            $type = Type::builtin($identifier);

            foreach (['JSON Schema' => Dialect::jsonSchema202012(), 'OpenAPI 3.0' => Dialect::openApi30(), 'OpenAPI 3.1' => Dialect::openApi31()] as $name => $dialect) {
                $items = NullSyntax::NullableFlag === $dialect->nullSyntax ? ['type' => 'integer', 'nullable' => true] : ['type' => ['integer', 'null']];

                yield "$name nullable $unsupported entry" => [Type::arrayShape([Type::nullable($type), Type::int()]), $dialect, $items];
                yield "$name nullable integer entry and $unsupported" => [Type::arrayShape([Type::nullable(Type::int()), $type]), $dialect, $items];
                yield "$name nullable $unsupported extra items" => [Type::arrayShape([Type::int()], false, Type::int(), Type::nullable($type)), $dialect, $items];
                yield "$name nullable integer entry and extra $unsupported" => [Type::arrayShape([Type::nullable(Type::int())], false, Type::int(), $type), $dialect, $items];
            }
        }
    }

    public function testEmptyArrayShapeBecomesAnEmptyArray()
    {
        $schema = SchemaGenerator::create()->generate(Type::arrayShape([]));

        $this->assertSameSchema(['type' => 'array', 'items' => new \ArrayObject(), 'maxItems' => 0], $schema->getRoot());
    }

    public function testClassThatDoesNotExistIsAnObject()
    {
        $schema = SchemaGenerator::create()->generate(Type::object('Symfony\\Component\\JsonSchema\\Tests\\Fixtures\\NotInstalled'));

        $this->assertSameSchema(['NotInstalled' => ['type' => 'object']], $schema->getDefinitions());
    }

    public function testUnsupportedRootTypeThrows()
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('"callable"');

        SchemaGenerator::create()->generate(Type::builtin(TypeIdentifier::CALLABLE));
    }

    public function testFlattenProducesNoReferencesWhenAcyclic()
    {
        $schema = SchemaGenerator::create()->generate(Type::object(BookWithAuthors::class))->flatten();

        $author = ['type' => 'object', 'properties' => ['name' => ['type' => 'string']]];

        $this->assertSame([], $schema->getDefinitions());
        $this->assertStringNotContainsString('$ref', json_encode($schema));
        $this->assertSameSchema([
            'type' => 'object',
            'properties' => [
                'title' => ['type' => 'string'],
                'author' => $author,
                'coAuthor' => ['anyOf' => [$author, ['type' => 'null']]],
                'reviewers' => ['type' => 'array', 'items' => $author, 'default' => []],
                'authorsByRole' => ['type' => 'object', 'additionalProperties' => $author, 'default' => new \ArrayObject()],
                'tags' => ['type' => 'array', 'items' => ['type' => 'string'], 'default' => []],
            ],
        ], $schema->getRoot());
    }

    public function testFlattenKeepsTheCyclicDefinitions()
    {
        $schema = SchemaGenerator::create()->generate(Type::object(SelfReferencingCategory::class))->flatten();

        $this->assertSameSchema([
            'type' => 'object',
            'properties' => [
                'name' => ['type' => 'string'],
                'parent' => ['anyOf' => [['$ref' => '#/$defs/SelfReferencingCategory'], ['type' => 'null']]],
            ],
        ], $schema->getRoot());
        $this->assertSame(['SelfReferencingCategory'], array_keys($schema->getDefinitions()));
    }

    public function testFlattenKeepsThePropertiesOfAReferencedClassWhenASerializedPathAddsOneToIt()
    {
        $schema = SchemaGenerator::create()->generate(Type::object(CreditedArticle::class))->flatten();

        $this->assertSameSchema([
            'type' => 'object',
            'properties' => ['name' => ['type' => 'string'], 'role' => ['type' => 'string', 'default' => '']],
        ], $schema->getRoot()['properties']['author']);
    }

    public function testOpenApi30UsesNullableFlag()
    {
        $config = new Configuration(dialect: Dialect::openApi30());

        $scalars = SchemaGenerator::create()->generate(Type::object(ScalarProperties::class), $config)->getDefinitions()['ScalarProperties']['properties'];
        $book = SchemaGenerator::create()->generate(Type::object(BookWithAuthors::class), $config)->getDefinitions()['BookWithAuthors']['properties'];

        $this->assertSameSchema(['type' => 'string', 'nullable' => true], $scalars['nickname']);
        $this->assertSameSchema(['type' => 'boolean', 'enum' => [true], 'default' => true], $scalars['enabled']);
        $this->assertSameSchema(['allOf' => [['$ref' => '#/components/schemas/Author']], 'nullable' => true], $book['coAuthor']);
    }

    public function testNotBlankBooleanRejectsFalseWithTheDialectSyntax()
    {
        $properties = SchemaGenerator::create()->generate(Type::object(ConstrainedOrder::class), new Configuration(Dialect::openApi30()))->getDefinitions()['ConstrainedOrder']['properties'];

        $this->assertSameSchema(['type' => 'boolean', 'not' => ['enum' => [false]]], $properties['termsAccepted']);
        $this->assertSameSchema(['type' => 'boolean', 'nullable' => true, 'not' => ['enum' => [false]]], $properties['giftWrapped']);
    }

    #[DataProvider('provideNotBlankNormalizerDialects')]
    public function testNotBlankNormalizersDoNotRestrictTheRawStringLength(Dialect $dialect, array $nullableString)
    {
        $definition = SchemaGenerator::create()->generate(Type::object(NormalizedNotBlank::class), new Configuration($dialect))->getDefinitions()['NormalizedNotBlank'];

        $this->assertSameSchema([
            'label' => ['type' => 'string'],
            'requiredLabel' => ['type' => 'string'],
            'optionalLabel' => $nullableString,
            'confirmed' => ['type' => 'boolean', 'not' => $dialect->const(false)],
            'tags' => ['type' => 'array', 'items' => ['type' => 'string'], 'minItems' => 1],
            'reference' => ['type' => 'string', 'minLength' => 1],
            'code' => ['type' => 'string', 'minLength' => 2],
            'contact' => ['type' => 'string', 'anyOf' => [['format' => 'email'], $dialect->const('')]],
        ], $definition['properties']);
        $this->assertSame(['label', 'requiredLabel', 'confirmed', 'tags', 'reference', 'code', 'contact'], $definition['required']);
    }

    public static function provideNotBlankNormalizerDialects(): iterable
    {
        yield 'JSON Schema 2020-12' => [Dialect::jsonSchema202012(), ['type' => ['string', 'null']]];
        yield 'OpenAPI 3.1' => [Dialect::openApi31(), ['type' => ['string', 'null']]];
        yield 'OpenAPI 3.0' => [Dialect::openApi30(), ['type' => 'string', 'nullable' => true]];
    }

    public function testRepeatedBoundsKeepTheTightestWithTheDialectSyntax()
    {
        $properties = SchemaGenerator::create()->generate(Type::object(RepeatedConstraints::class), new Configuration(Dialect::openApi30()))->getDefinitions()['RepeatedConstraints']['properties'];

        $this->assertSameSchema(['type' => 'integer', 'default' => 5, 'minimum' => 5, 'maximum' => 20], $properties['quantity']);
        $this->assertSameSchema(['type' => 'number', 'default' => 50.0, 'minimum' => 10, 'exclusiveMinimum' => true, 'maximum' => 100, 'exclusiveMaximum' => true], $properties['price']);
        $this->assertSameSchema(['type' => 'integer', 'default' => 1, 'minimum' => 1, 'maximum' => 5, 'exclusiveMaximum' => true], $properties['stars']);
    }

    #[DataProvider('provideUnconstrainedConstraintDialects')]
    public function testUnconstrainedPropertiesKeepTheirNullConstraints(Dialect $dialect)
    {
        $definition = SchemaGenerator::create()->generate(Type::object(UnconstrainedConstraints::class), new Configuration($dialect))->getDefinitions()['UnconstrainedConstraints'];

        $this->assertSameSchema([
            'required' => ['not' => ['enum' => [null]]],
            'untypedRequired' => ['not' => ['enum' => [null]]],
            'choice' => ['enum' => ['a', 'b', null]],
            'untypedChoice' => ['enum' => ['a', 'b', null]],
            'requiredWithDefault' => ['default' => 'a', 'not' => ['enum' => [null]]],
            'choiceWithDefault' => ['default' => 'a', 'enum' => ['a', 'b', null]],
            'requiredChoice' => ['not' => ['enum' => [null]], 'enum' => ['a', 'b']],
        ], $definition['properties']);
        $this->assertSame(['required', 'untypedRequired', 'requiredWithDefault', 'requiredChoice'], $definition['required']);
    }

    public static function provideUnconstrainedConstraintDialects(): iterable
    {
        yield 'JSON Schema 2020-12' => [Dialect::jsonSchema202012()];
        yield 'OpenAPI 3.1' => [Dialect::openApi31()];
        yield 'OpenAPI 3.0' => [Dialect::openApi30()];
    }

    public function testProvidedSchemasWithKeywordsForOtherTypesKeepTheirNullConstraints()
    {
        $generator = SchemaGenerator::create(null, [], [new FixedPropertySchemaProvider(UnconstrainedConstraints::class, 'required', ['format' => 'uuid']), new FixedPropertySchemaProvider(UnconstrainedConstraints::class, 'choice', ['x-kind' => 'code'])]);

        $properties = $generator->generate(Type::object(UnconstrainedConstraints::class))->getDefinitions()['UnconstrainedConstraints']['properties'];

        $this->assertSameSchema(['format' => 'uuid', 'not' => ['enum' => [null]]], $properties['required']);
        $this->assertSameSchema(['x-kind' => 'code', 'enum' => ['a', 'b', null]], $properties['choice']);
    }

    public function testRepeatedConstraintsKeepThePatternsOfTheProvidedSchema()
    {
        $generator = SchemaGenerator::create(null, [], [new FixedPropertySchemaProvider(RepeatedConstraints::class, 'openingTime', ['type' => 'string', 'pattern' => '^[0-2]', 'allOf' => [['maxLength' => 8]]])]);

        $definition = $generator->generate(Type::object(RepeatedConstraints::class))->getDefinitions()['RepeatedConstraints'];

        $this->assertSameSchema(['type' => 'string', 'pattern' => '^[0-2]', 'allOf' => [['maxLength' => 8], ['pattern' => '^(([01]\\d|2[0-3]):[0-5]\\d:[0-5]\\d)?$'], ['pattern' => '^(0.*)?$']], 'default' => ''], $definition['properties']['openingTime']);
    }

    public function testUnsupportedNullSyntaxDropsNullability()
    {
        $schema = SchemaGenerator::create()->generate(Type::object(BookWithAuthors::class), new Configuration(new Dialect('#/definitions/', NullSyntax::Unsupported, false, false, false, false)));

        $this->assertSameSchema(['$ref' => '#/definitions/Author'], $schema->getDefinitions()['BookWithAuthors']['properties']['coAuthor']);
    }

    public function testIntersectionTypesBecomeAllOfAndKeepMemberDefinitions()
    {
        $schema = SchemaGenerator::create()->generate(Type::intersection(Type::object(Author::class), Type::object(SelfReferencingCategory::class)));

        $this->assertSameSchema(['allOf' => [['$ref' => '#/$defs/Author'], ['$ref' => '#/$defs/SelfReferencingCategory']]], $schema->getRoot());
        $this->assertSame(['Author', 'SelfReferencingCategory'], array_keys($schema->getDefinitions()));
    }

    public function testGroupsFilterPropertiesAndSuffixTheDefinitionName()
    {
        $schema = SchemaGenerator::create()->generate(Type::object(GroupedProduct::class), new Configuration(groups: ['product:read']));

        $this->assertSameSchema(['$ref' => '#/$defs/GroupedProduct-product.read'], $schema->getRoot());
        $this->assertSame(['id', 'name'], array_keys($schema->getDefinitions()['GroupedProduct-product.read']['properties']));
    }

    public function testGroupsInAnotherOrderShareTheDefinition()
    {
        $generator = SchemaGenerator::create();

        $first = $generator->generate(Type::object(GroupedProduct::class), new Configuration(groups: ['product:write', 'product:read'], ignoredAttributes: ['secret', 'id']));
        $second = $generator->generate(Type::object(GroupedProduct::class), new Configuration(groups: ['product:read', 'product:write'], ignoredAttributes: ['id', 'secret']));

        $this->assertSame(['GroupedProduct-product.read_product.write_ignored.id_secret'], array_keys($first->getDefinitions()));
        $this->assertSame(['GroupedProduct-product.read_product.write_ignored.id_secret'], array_keys($second->getDefinitions()));
    }

    public function testIgnoredAttributesAreRemoved()
    {
        $schema = SchemaGenerator::create()->generate(Type::object(GroupedProduct::class), new Configuration(groups: ['product:read'], ignoredAttributes: ['name']));

        $this->assertSame(['id'], array_keys($schema->getDefinitions()['GroupedProduct-product.read_ignored.name']['properties']));
    }

    public function testAttributesAreNarrowedIntoNestedDefinitions()
    {
        $schema = SchemaGenerator::create()->generate(Type::object(NestedAttributesBook::class), new Configuration(attributes: ['title', 'author' => ['name']]));

        $this->assertSameSchema(['$ref' => '#/$defs/NestedAttributesBook-title_author.name'], $schema->getRoot());
        $this->assertSame(['title', 'author'], array_keys($schema->getDefinitions()['NestedAttributesBook-title_author.name']['properties']));
        $this->assertSameSchema(['$ref' => '#/$defs/AuthorWithBiography-name'], $schema->getDefinitions()['NestedAttributesBook-title_author.name']['properties']['author']);
        $this->assertSame(['name'], array_keys($schema->getDefinitions()['AuthorWithBiography-name']['properties']));
    }

    public function testDefinitionPrefixAppliesToTheRootOnly()
    {
        $schema = SchemaGenerator::create()->generate(Type::object(BookWithAuthors::class), new Configuration(definitionPrefix: 'Book'));

        $this->assertSameSchema(['$ref' => '#/$defs/Book'], $schema->getRoot());
        $this->assertSame(['Book', 'Author'], array_keys($schema->getDefinitions()));
    }

    public function testDefinitionPrefixOnSelfReferencingClassKeepsTheNestedDefinitionSeparate()
    {
        $schema = SchemaGenerator::create()->generate(Type::object(SelfReferencingCategory::class), new Configuration(definitionPrefix: 'Category'));

        $this->assertSameSchema(['$ref' => '#/$defs/Category'], $schema->getRoot());
        $this->assertSame(['Category', 'SelfReferencingCategory'], array_keys($schema->getDefinitions()));
        $this->assertSameSchema(
            ['anyOf' => [['$ref' => '#/$defs/SelfReferencingCategory'], ['type' => 'null']]],
            $schema->getDefinitions()['Category']['properties']['parent'],
        );
    }

    public function testDefinitionPolicyReceivesTheOwningPropertyOfNestedDefinitions()
    {
        $policy = new RecordingDefinitionPolicy();

        (new SchemaGenerator(self::createReflectionPropertyInfo(), $policy))->generate(Type::object(BookWithAuthors::class));

        $this->assertEquals([
            [Type::object(BookWithAuthors::class), null],
            [Type::object(Author::class), new DefinitionParent(BookWithAuthors::class, 'author', new Configuration())],
            [Type::object(Author::class), new DefinitionParent(BookWithAuthors::class, 'coAuthor', new Configuration())],
        ], $policy->calls);
    }

    public function testDefinitionParentChainsUpToTheRoot()
    {
        $policy = new RecordingDefinitionPolicy();

        (new SchemaGenerator(self::createReflectionPropertyInfo(), $policy))->generate(Type::object(Library::class));

        [$authorClass, $authorParent] = $policy->calls[2];

        $this->assertEquals(Type::object(Author::class), $authorClass);
        $this->assertSame(Shelf::class, $authorParent->class);
        $this->assertSame('topAuthor', $authorParent->property);
        $this->assertSame(Library::class, $authorParent->parent->class);
        $this->assertSame('shelf', $authorParent->parent->property);
        $this->assertNull($authorParent->parent->parent);
    }

    public function testDefinitionProcessorsProcessRootAndNestedDefinitions()
    {
        $generator = new SchemaGenerator(self::createReflectionPropertyInfo(), definitionProcessors: [new IdentifierDefinitionProcessor()]);

        $schema = $generator->generate(Type::object(Library::class));

        $this->assertSameSchema([
            'Library' => ['type' => 'object', 'properties' => ['@id' => ['type' => 'string'], 'shelf' => ['$ref' => '#/$defs/Shelf']]],
            'Shelf' => ['type' => 'object', 'properties' => ['@id' => ['type' => 'string'], 'topAuthor' => ['$ref' => '#/$defs/Author']]],
            'Author' => ['type' => 'object', 'properties' => ['@id' => ['type' => 'string'], 'name' => ['type' => 'string']]],
        ], $schema->getDefinitions());
    }

    public function testDefinitionProcessorsReceiveTheDefinitionParent()
    {
        $processor = new RecordingDefinitionProcessor();

        (new SchemaGenerator(self::createReflectionPropertyInfo(), definitionProcessors: [$processor]))->generate(Type::object(Library::class));

        $this->assertEquals([
            [Type::object(Author::class), new DefinitionParent(Shelf::class, 'topAuthor', new Configuration(), new DefinitionParent(Library::class, 'shelf', new Configuration()))],
            [Type::object(Shelf::class), new DefinitionParent(Library::class, 'shelf', new Configuration())],
            [Type::object(Library::class), null],
        ], $processor->calls);
    }

    public function testDefinitionProcessorsRunBeforeFlatteningInlinesTheDefinitions()
    {
        $generator = new SchemaGenerator(self::createReflectionPropertyInfo(), definitionProcessors: [new IdentifierDefinitionProcessor()]);

        $schema = $generator->generate(Type::object(Shelf::class))->flatten();

        $this->assertSameSchema([
            'type' => 'object',
            'properties' => [
                '@id' => ['type' => 'string'],
                'topAuthor' => ['type' => 'object', 'properties' => ['@id' => ['type' => 'string'], 'name' => ['type' => 'string']]],
            ],
        ], $schema->getRoot());
    }

    public function testDefinitionProcessorsRunInRegistrationOrder()
    {
        $generator = new SchemaGenerator(self::createReflectionPropertyInfo(), definitionProcessors: [new RecordingDefinitionProcessor('first'), new RecordingDefinitionProcessor('second')]);

        $definition = $generator->generate(Type::object(Author::class))->getDefinitions()['Author'];

        $this->assertSame(['first', 'second'], $definition['x-processors']);
    }

    public function testDefinitionProcessorsDoNotRunOnResolvedClasses()
    {
        $processor = new RecordingDefinitionProcessor();

        (new SchemaGenerator(self::createReflectionPropertyInfo(), classSchemaResolvers: [new NativeClassSchemaResolver()], definitionProcessors: [$processor]))->generate(Type::object(\DateTimeImmutable::class));

        $this->assertSame([], $processor->calls);
    }

    public function testClassSchemaResolversReceiveTheDefinitionParent()
    {
        $resolver = new RecordingClassSchemaResolver();

        (new SchemaGenerator(self::createPhpDocPropertyInfo(), classSchemaResolvers: [$resolver]))->generate(Type::object(BookWithAuthors::class));

        $this->assertEquals([
            [Type::object(BookWithAuthors::class), null],
            [Type::object(Author::class), new DefinitionParent(BookWithAuthors::class, 'author', new Configuration())],
            [Type::object(Author::class), new DefinitionParent(BookWithAuthors::class, 'coAuthor', new Configuration())],
            [Type::object(Author::class), new DefinitionParent(BookWithAuthors::class, 'reviewers', new Configuration())],
            [Type::object(Author::class), new DefinitionParent(BookWithAuthors::class, 'authorsByRole', new Configuration())],
        ], $resolver->calls);
    }

    public function testClassSchemaResolversReceiveTheOwnerConfigurationOnTheDefinitionParent()
    {
        $resolver = new RecordingClassSchemaResolver();
        $config = new Configuration(attributes: ['title', 'author' => ['name']]);

        (new SchemaGenerator(self::createPhpDocPropertyInfo(), classSchemaResolvers: [$resolver]))->generate(Type::object(BookWithAuthors::class), $config);

        [$authorClass, $authorParent] = $resolver->calls[1];

        $this->assertEquals(Type::object(Author::class), $authorClass);
        $this->assertSame(['name'], $resolver->configs[1]->attributes);
        $this->assertSame($config, $authorParent->config);
    }

    public function testDefinitionParentChainCarriesTheRootConfiguration()
    {
        $resolver = new RecordingClassSchemaResolver();
        $config = new Configuration(attributes: ['shelf' => ['topAuthor' => ['name']]]);

        (new SchemaGenerator(self::createReflectionPropertyInfo(), classSchemaResolvers: [$resolver]))->generate(Type::object(Library::class), $config);

        [$authorClass, $authorParent] = $resolver->calls[2];

        $this->assertEquals(Type::object(Author::class), $authorClass);
        $this->assertSame(['name'], $resolver->configs[2]->attributes);
        $this->assertSame(['topAuthor' => ['name']], $authorParent->config->attributes);
        $this->assertSame($config, $authorParent->parent->config);
    }

    public function testContextIsKeptInNestedConfigurations()
    {
        $resolver = new RecordingClassSchemaResolver();
        $config = new Configuration(attributes: ['shelf' => ['topAuthor']], context: ['operation' => 'get_library']);

        (new SchemaGenerator(self::createReflectionPropertyInfo(), new ShortNameDefinitionPolicy(), [$resolver]))->generate(Type::object(Library::class), $config);

        $this->assertEquals(Type::object(Author::class), $resolver->calls[2][0]);
        $this->assertNotSame($config, $resolver->configs[2]);
        $this->assertSame(['operation' => 'get_library'], $resolver->configs[2]->context);
    }

    public function testContextIsPassedToThePropertyInfoExtractor()
    {
        $extractor = new RecordingPropertyListExtractor();
        $reflectionExtractor = new ReflectionExtractor();
        $config = new Configuration(groups: ['author:read'], context: ['operation' => 'get_author', 'serializer_groups' => ['ignored']]);

        (new SchemaGenerator(new PropertyInfoExtractor([$extractor], [$reflectionExtractor], [], [$reflectionExtractor], [$reflectionExtractor])))->generate(Type::object(Author::class), $config);

        $this->assertSame([['operation' => 'get_author', 'serializer_groups' => ['author:read']]], $extractor->contexts);
    }

    public function testClassSchemaResolverCanReplaceNestedRelationsByAnIriReferenceWithoutDefinition()
    {
        $generator = new SchemaGenerator(self::createPhpDocPropertyInfo(), classSchemaResolvers: [new IriReferenceClassSchemaResolver(Author::class)]);

        $schema = $generator->generate(Type::object(BookWithAuthors::class));

        $this->assertSame(['BookWithAuthors'], array_keys($schema->getDefinitions()));
        $this->assertSameSchema(['type' => ['string', 'null'], 'format' => 'iri-reference'], $schema->getDefinitions()['BookWithAuthors']['properties']['coAuthor']);
        $this->assertSameSchema(['type' => 'array', 'items' => ['type' => 'string', 'format' => 'iri-reference'], 'default' => []], $schema->getDefinitions()['BookWithAuthors']['properties']['reviewers']);
    }

    public function testPropertySchemaProviderReplacesTheGeneratedSchema()
    {
        $generator = new SchemaGenerator(self::createReflectionPropertyInfo(), propertySchemaProviders: [new FixedPropertySchemaProvider(BookWithAuthors::class, 'coAuthor', ['type' => 'string', 'format' => 'iri-reference'])]);

        $definition = $generator->generate(Type::object(BookWithAuthors::class))->getDefinitions()['BookWithAuthors'];

        $this->assertSameSchema(['type' => 'string', 'format' => 'iri-reference'], $definition['properties']['coAuthor']);
    }

    public function testRelatedClassReferencedOnlyByAProvidedPropertyHasNoDefinition()
    {
        $resolver = new RecordingClassSchemaResolver();
        $generator = new SchemaGenerator(
            self::createReflectionPropertyInfo(),
            classSchemaResolvers: [$resolver],
            propertySchemaProviders: [new FixedPropertySchemaProvider(Library::class, 'shelf', ['type' => 'string'])],
        );

        $schema = $generator->generate(Type::object(Library::class));

        $this->assertSame(['Library'], array_keys($schema->getDefinitions()));
        $this->assertEquals([[Type::object(Library::class), null]], $resolver->calls);
    }

    public function testEnrichersRunOnTheProvidedPropertySchema()
    {
        $generator = new SchemaGenerator(
            self::createReflectionPropertyInfo(),
            propertySchemaProviders: [new FixedPropertySchemaProvider(Library::class, 'shelf', ['type' => 'string'])],
            propertySchemaEnrichers: [new MarkingPropertySchemaEnricher()],
        );

        $definition = $generator->generate(Type::object(Library::class))->getDefinitions()['Library'];

        $this->assertSameSchema(['type' => 'string', 'x-enriched' => true], $definition['properties']['shelf']);
    }

    public function testFirstPropertySchemaProviderReturningASchemaWins()
    {
        $generator = new SchemaGenerator(self::createReflectionPropertyInfo(), propertySchemaProviders: [
            new FixedPropertySchemaProvider(Library::class, 'unknown', ['type' => 'boolean']),
            new FixedPropertySchemaProvider(Library::class, 'shelf', ['type' => 'string']),
            new FixedPropertySchemaProvider(Library::class, 'shelf', ['type' => 'integer']),
        ]);

        $definition = $generator->generate(Type::object(Library::class))->getDefinitions()['Library'];

        $this->assertSameSchema(['type' => 'string'], $definition['properties']['shelf']);
    }

    #[DataProvider('provideBooleanItemsSchemas')]
    public function testChoiceOfManyRestrictsBooleanItemsSchemas(bool $items, array|bool $expectedItems)
    {
        $generator = SchemaGenerator::create(null, [], [new FixedPropertySchemaProvider(ContactWithFormatConstraints::class, 'channels', ['type' => 'array', 'items' => $items])]);

        $definition = $generator->generate(Type::object(ContactWithFormatConstraints::class))->getDefinitions()['ContactWithFormatConstraints'];

        $this->assertSame($expectedItems, $definition['properties']['channels']['items']);
    }

    public static function provideBooleanItemsSchemas(): iterable
    {
        yield 'any item' => [true, ['enum' => ['email', 'sms', 'push']]];
        yield 'no item' => [false, false];
    }

    public function testDefinitionNameReplacesTheGroupsSuffix()
    {
        $schema = SchemaGenerator::create()->generate(Type::object(GroupedProduct::class), new Configuration(groups: ['product:read'], definitionName: 'Custom'));

        $this->assertSameSchema(['$ref' => '#/$defs/GroupedProduct-Custom'], $schema->getRoot());
    }

    public function testDisallowingExtraAttributesClosesTheObject()
    {
        $schema = SchemaGenerator::create()->generate(Type::object(StrictInput::class), new Configuration(allowExtraAttributes: false));

        $this->assertFalse($schema->getDefinitions()['StrictInput-closed']['additionalProperties']);
    }

    public function testListedPropertyWithoutAnyAccessIsKeptWithoutFlags()
    {
        $properties = SchemaGenerator::create()->generate(Type::object(AccountWithAccessors::class), new Configuration(groups: ['account:internal']))->getDefinitions()['AccountWithAccessors-account.internal']['properties'];

        $this->assertSameSchema([
            'email' => ['type' => 'string'],
            'auditTrail' => ['type' => 'string'],
        ], $properties);
    }

    public function testValidationGroupsSelectConstraintsAndSuffixTheDefinitionName()
    {
        $schema = SchemaGenerator::create()->generate(Type::object(ValidatedRegistration::class), new Configuration(validationGroups: ['registration:create']));
        $definition = $schema->getDefinitions()['ValidatedRegistration-validation.registration.create'];

        $this->assertSameSchema(['type' => 'string', 'minLength' => 1, 'maxLength' => 10], $definition['properties']['invitationCode']);
        $this->assertSameSchema(['type' => 'string', 'default' => ''], $definition['properties']['username']);
        $this->assertSame(['invitationCode'], $definition['required']);
    }

    public function testGroupSequenceValidationGroupsAreFlattened()
    {
        $schema = SchemaGenerator::create()->generate(Type::object(ValidatedRegistration::class), new Configuration(validationGroups: new GroupSequence(['registration:create'])));

        $this->assertSame(['invitationCode'], $schema->getDefinitions()['ValidatedRegistration-validation.registration.create']['required']);
    }

    public function testNestedCompoundConstraintsInsideSequentially()
    {
        $defaultDefinition = SchemaGenerator::create()->generate(Type::object(NestedCompoundItem::class))->getDefinitions()['NestedCompoundItem'];

        $this->assertSame(['code'], $defaultDefinition['required']);
        $this->assertSameSchema(['type' => 'string', 'default' => '', 'minLength' => 3, 'maxLength' => 12], $defaultDefinition['properties']['code']);

        $strictDefinition = SchemaGenerator::create()->generate(Type::object(NestedCompoundItem::class), new Configuration(validationGroups: ['strict']))->getDefinitions()['NestedCompoundItem-validation.strict'];

        $this->assertArrayNotHasKey('required', $strictDefinition);
        $this->assertSameSchema(['type' => 'string', 'default' => '', 'pattern' => '^([a-z]+)?$'], $strictDefinition['properties']['code']);
    }

    public function testSequentiallyWithValidConstraint()
    {
        try {
            new Sequentially([new Valid()]);
        } catch (ConstraintDefinitionException) {
            $this->markTestSkipped('Nesting Valid inside Sequentially requires symfony/validator >= 8.2.');
        }

        $defaultDefinition = SchemaGenerator::create()->generate(Type::object(SequentiallyValidatedItem::class))->getDefinitions()['SequentiallyValidatedItem'];

        $this->assertSame(['author'], $defaultDefinition['required']);

        $strictDefinition = SchemaGenerator::create()->generate(Type::object(SequentiallyValidatedItem::class), new Configuration(validationGroups: ['strict']))->getDefinitions()['SequentiallyValidatedItem-validation.strict'];

        $this->assertSame(['reviewer'], $strictDefinition['required']);
    }

    public function testJsonSchemaConstraintAttributeFollowsTheDialect()
    {
        $properties = SchemaGenerator::create()->generate(Type::object(DocumentedArticle::class), new Configuration(dialect: Dialect::openApi30()))->getDefinitions()['DocumentedArticle']['properties'];

        $this->assertSameSchema(['type' => 'integer', 'minimum' => 0, 'exclusiveMinimum' => true], $properties['views']);
        $this->assertSameSchema(['type' => 'string', 'enum' => ['article']], $properties['kind']);
        $this->assertSame('hello-world', $properties['slug']['example']);
        $this->assertArrayNotHasKey('examples', $properties['slug']);
    }

    public function testSchemaFilesAndFragmentProvidersRefineProperties()
    {
        $provider = new RecordingSchemaFragmentProvider(['enum' => ['open', 'closed']]);
        $definition = SchemaGenerator::create(schemaFragmentProviders: ['status' => $provider])->generate(Type::object(TicketWithSchemaAttributes::class))->getDefinitions()['TicketWithSchemaAttributes'];

        $this->assertSameSchema(['type' => 'string', 'enum' => ['low', 'normal'], 'x-ui' => ['widget' => 'select']], $definition['properties']['priority']);
        $this->assertSameSchema(['type' => 'string', 'enum' => ['open', 'closed']], $definition['properties']['status']);
        // the constraint comes first, then the file and finally the provider; lists are replaced as a whole
        $this->assertSameSchema(['type' => 'string', 'description' => 'The severity.', 'enum' => ['open', 'closed'], 'x-ui' => ['widget' => 'select']], $definition['properties']['severity']);
        $this->assertSame(['severity'], $definition['required']);
        $this->assertSame([['scope' => 'ticket'], []], $provider->contexts);
    }

    public function testSchemaFilesAndFragmentProvidersRefineParameters()
    {
        $provider = new RecordingSchemaFragmentProvider(['enum' => ['open', 'closed'], 'x-ui' => ['widget' => 'radio']]);
        $generator = new SchemaGenerator(self::createReflectionPropertyInfo(), parameterSchemaEnrichers: [new AttributeParameterSchemaEnricher(['status' => $provider])]);

        $properties = $generator->generateForParameters((new \ReflectionMethod(TicketTool::class, '__invoke'))->getParameters())->getRoot()['properties'];

        $this->assertSameSchema(['type' => 'string', 'enum' => ['low', 'normal'], 'x-ui' => ['widget' => 'select']], $properties['priority']);
        $this->assertSameSchema(['type' => ['string', 'null'], 'enum' => ['open', 'closed', null], 'x-ui' => ['widget' => 'radio']], $properties['status']);
        $this->assertSame([['scope' => 'tool']], $provider->contexts);
    }

    public function testFragmentsReplaceKeywordsAsAWhole()
    {
        $base = ['type' => 'array', 'items' => ['type' => 'string', 'minLength' => 1], 'default' => ['a'], 'x-ui' => ['widget' => 'select', 'label' => 'State']];
        $generator = SchemaGenerator::create(
            propertySchemaProviders: [new FixedPropertySchemaProvider(TicketWithSchemaAttributes::class, 'status', $base)],
            schemaFragmentProviders: ['status' => new RecordingSchemaFragmentProvider(['items' => ['enum' => ['open']], 'x-ui' => ['label' => 'Status']])],
        );

        $properties = $generator->generate(Type::object(TicketWithSchemaAttributes::class))->getDefinitions()['TicketWithSchemaAttributes']['properties'];

        $this->assertSameSchema(['type' => 'array', 'items' => ['enum' => ['open']], 'default' => ['a'], 'x-ui' => ['label' => 'Status']], $properties['status']);
    }

    public function testFragmentsOfClassTypedAndNullableTargetsKeepReferencesAndNull()
    {
        $generator = SchemaGenerator::create(schemaFragmentProviders: ['carrier' => new RecordingSchemaFragmentProvider(['enum' => ['dhl', 'ups']])]);
        $address = ['description' => 'Where to ship.', 'enum' => [['street' => 'Main Street']]];

        $properties = $generator->generate(Type::object(ShipmentWithSchemaAttributes::class))->getDefinitions()['ShipmentWithSchemaAttributes']['properties'];
        $this->assertSameSchema(['$ref' => '#/$defs/Author', ...$address], $properties['sender']);
        $this->assertSameSchema(['anyOf' => [['$ref' => '#/$defs/Author'], ['type' => 'null']], 'description' => 'Where to ship.', 'enum' => [['street' => 'Main Street'], null]], $properties['recipient']);
        $this->assertSameSchema(['type' => ['string', 'null'], 'enum' => ['dhl', 'ups', null]], $properties['carrier']);

        $properties = $generator->generate(Type::object(ShipmentWithSchemaAttributes::class), new Configuration(dialect: Dialect::openApi30()))->getDefinitions()['ShipmentWithSchemaAttributes']['properties'];
        $this->assertSameSchema(['allOf' => [['$ref' => '#/components/schemas/Author']], ...$address], $properties['sender']);

        $properties = $generator->generateForParameters((new \ReflectionMethod(ShipmentWithSchemaAttributes::class, 'ship'))->getParameters())->getRoot()['properties'];
        $this->assertSameSchema(['anyOf' => [['$ref' => '#/$defs/Author'], ['type' => 'null']], 'description' => 'Where to ship.', 'enum' => [['street' => 'Main Street'], null]], $properties['recipient']);
        $this->assertSameSchema(['type' => ['string', 'null'], 'enum' => ['dhl', 'ups', null]], $properties['carrier']);
    }

    public function testFragmentEnumsOnlyKeepNullWhenTheTargetAllowsIt()
    {
        $providers = (static fn () => yield 'status' => new RecordingSchemaFragmentProvider(['enum' => ['open']]))();
        $generator = SchemaGenerator::create(
            propertySchemaProviders: [new FixedPropertySchemaProvider(TicketWithSchemaAttributes::class, 'status', ['enum' => ['a', 'b']])],
            schemaFragmentProviders: $providers,
        );

        $properties = $generator->generate(Type::object(TicketWithSchemaAttributes::class))->getDefinitions()['TicketWithSchemaAttributes']['properties'];
        $this->assertSameSchema(['enum' => ['open']], $properties['status']);

        $properties = $generator->generateForParameters((new \ReflectionMethod(TicketTool::class, '__invoke'))->getParameters(), new Configuration(dialect: Dialect::openApi30()))->getRoot()['properties'];
        $this->assertSameSchema(['type' => 'string', 'nullable' => true, 'enum' => ['open', null]], $properties['status']);
    }

    public function testUnregisteredFragmentProviderOfAPropertyIsRejected()
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('The schema fragment provider "status" used on "'.TicketWithSchemaAttributes::class.'::$status" is not registered');

        SchemaGenerator::create()->generate(Type::object(TicketWithSchemaAttributes::class));
    }

    public function testUnregisteredFragmentProviderOfAParameterIsRejected()
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('The schema fragment provider "status" used on "'.TicketTool::class.'::__invoke($status)" is not registered');

        SchemaGenerator::create()->generateForParameters((new \ReflectionMethod(TicketTool::class, '__invoke'))->getParameters());
    }

    #[TestWith(['relative', 'The schema file "schema/priority.fragment.json" used on "'.TicketWithInvalidSchemaFiles::class.'::relative($priority)" must be an absolute path'])]
    #[TestWith(['missing', 'missing.json" used on "'.TicketWithInvalidSchemaFiles::class.'::missing($priority)" is not readable.'])]
    #[TestWith(['notJson', 'TicketWithInvalidSchemaFiles.php" used on "'.TicketWithInvalidSchemaFiles::class.'::notJson($priority)" does not contain valid JSON: Syntax error'])]
    #[TestWith(['notAnObject', 'list.fragment.json" used on "'.TicketWithInvalidSchemaFiles::class.'::notAnObject($priority)" must contain a JSON object.'])]
    public function testInvalidSchemaFilesAreRejected(string $method, string $message)
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        SchemaGenerator::create()->generateForParameters((new \ReflectionMethod(TicketWithInvalidSchemaFiles::class, $method))->getParameters());
    }

    public function testShortDescriptionIsEmittedWithoutAnyEnricher()
    {
        $reflectionExtractor = new ReflectionExtractor();
        $propertyInfo = new PropertyInfoExtractor([$reflectionExtractor], [$reflectionExtractor], [new PhpDocExtractor()], [$reflectionExtractor], [$reflectionExtractor]);

        $properties = (new SchemaGenerator($propertyInfo))->generate(Type::object(DocumentedArticle::class))->getDefinitions()['DocumentedArticle']['properties'];

        $this->assertSame('The article headline.', $properties['headline']['description']);
        $this->assertArrayNotHasKey('description', $properties['slug']);
    }

    public function testNameConverterRenamesProperties()
    {
        $generator = new SchemaGenerator(self::createReflectionPropertyInfo(), new ShortNameDefinitionPolicy(), propertySchemaEnrichers: [new AttributePropertySchemaEnricher()], nameConverter: new CamelCaseToSnakeCaseNameConverter());

        $definition = $generator->generate(Type::object(CamelCaseProperties::class))->getDefinitions()['CamelCaseProperties'];

        $this->assertSameSchema(['type' => 'object', 'properties' => ['first_name' => ['type' => 'string']], 'required' => ['first_name']], $definition);
    }

    public function testSerializerFormatIsForwardedToTheNameConverter()
    {
        $nameConverter = new RecordingNameConverter();

        (new SchemaGenerator(self::createReflectionPropertyInfo(), nameConverter: $nameConverter))->generate(Type::object(CamelCaseProperties::class), new Configuration(groups: ['read'], format: 'jsonld'));

        $this->assertSame([['firstName', CamelCaseProperties::class, 'jsonld', ['groups' => ['read']]]], $nameConverter->calls);
    }

    public function testDiscriminatorMapBecomesOneOfTheMappedClasses()
    {
        $schema = SchemaGenerator::create()->generate(Type::object(Shape::class));

        $this->assertSameSchema(['anyOf' => [
            ['$ref' => '#/$defs/Circle', 'required' => ['kind']],
            ['$ref' => '#/$defs/Square', 'required' => ['kind']],
        ]], $schema->getRoot());
        $this->assertSameSchema(['type' => 'string', 'const' => 'circle'], $schema->getDefinitions()['Circle']['properties']['kind']);
        $this->assertSameSchema(['type' => 'string', 'const' => 'square'], $schema->getDefinitions()['Square']['properties']['kind']);
    }

    public function testDefaultTypeOfADiscriminatorMapIsNotRequired()
    {
        $schema = SchemaGenerator::create()->generate(Type::object(Vehicle::class));

        $this->assertSameSchema(['anyOf' => [
            ['$ref' => '#/$defs/Car'],
            ['$ref' => '#/$defs/Truck', 'required' => ['type']],
        ]], $schema->getRoot());
    }

    public function testTypePropertyDeclaredByAMappedClassKeepsItsSchema()
    {
        $properties = SchemaGenerator::create()->generate(Type::object(Vehicle::class))->getDefinitions()['Truck']['properties'];

        $this->assertSame(['axles', 'type'], array_keys($properties));
        $this->assertSameSchema(['type' => 'string', 'default' => 'truck', 'description' => 'The kind of vehicle.', 'const' => 'truck'], $properties['type']);
    }

    public function testDiscriminatorBranchesWrapTheReferenceForOpenApi30()
    {
        $schema = SchemaGenerator::create()->generate(Type::object(Shape::class), new Configuration(Dialect::openApi30()));

        $this->assertSameSchema(['allOf' => [['$ref' => '#/components/schemas/Circle']], 'required' => ['kind']], $schema->getRoot()['anyOf'][0]);
        $this->assertSameSchema(['type' => 'string', 'enum' => ['circle']], $schema->getDefinitions()['Circle']['properties']['kind']);
    }

    public function testSerializedPathNestsThePropertyInObjects()
    {
        $definition = SchemaGenerator::create()->generate(Type::object(PublishedArticle::class))->getDefinitions()['PublishedArticle'];

        $this->assertSame(['body', 'meta'], array_keys($definition['properties']));
        $this->assertSame(['meta'], $definition['required']);
        $this->assertSameSchema([
            'type' => 'object',
            'properties' => [
                'author' => ['type' => 'object', 'properties' => ['name' => ['type' => 'string', 'default' => '']]],
                'title' => ['type' => 'string'],
            ],
            'required' => ['title'],
        ], $definition['properties']['meta']);
    }

    public function testDisallowingExtraAttributesClosesTheObjectsOfASerializedPath()
    {
        $definition = SchemaGenerator::create()->generate(Type::object(PublishedArticle::class), new Configuration(allowExtraAttributes: false))->getDefinitions()['PublishedArticle-closed'];

        $this->assertFalse($definition['additionalProperties']);
        $this->assertFalse($definition['properties']['meta']['additionalProperties'] ?? null);
        $this->assertFalse($definition['properties']['meta']['properties']['author']['additionalProperties'] ?? null);
    }

    public function testSerializedPathLimitedToGroupsFollowsTheConfiguredGroups()
    {
        if (!property_exists(SerializedPath::class, 'groups')) {
            $this->markTestSkipped('Serialized paths limited to some groups need symfony/serializer 8.2 or higher.');
        }

        $generator = SchemaGenerator::create();
        $read = $generator->generate(Type::object(GroupedPathArticle::class), new Configuration(groups: ['article:read']))->getDefinitions()['GroupedPathArticle-article.read'];
        $list = $generator->generate(Type::object(GroupedPathArticle::class), new Configuration(groups: ['article:list']))->getDefinitions()['GroupedPathArticle-article.list'];

        $this->assertSameSchema(['type' => 'object', 'properties' => ['title' => ['type' => 'string', 'default' => '']]], $read['properties']['meta'] ?? []);
        $this->assertSame(['title'], array_keys($list['properties']));
    }

    public function testEmptyArrayDefaultsFollowTheType()
    {
        $properties = SchemaGenerator::create()->generate(Type::object(BookWithAuthors::class))->getDefinitions()['BookWithAuthors']['properties'];

        $this->assertSame('[]', json_encode($properties['reviewers']['default']));
        $this->assertSame('{}', json_encode($properties['authorsByRole']['default']));
    }

    public function testDefaultValuesThatCannotBeEncodedAreSkipped()
    {
        $generator = SchemaGenerator::create();
        $parameters = $generator->generateForParameters((new \ReflectionMethod(UnboundedDistance::class, 'search'))->getParameters())->getRoot()['properties'];
        $properties = $generator->generate(Type::object(UnboundedDistance::class))->getDefinitions()['UnboundedDistance']['properties'];
        $binary = $generator->generateForParameters((new \ReflectionFunction(static function (string $signature = "\x89PNG") {}))->getParameters())->getRoot()['properties'];

        $this->assertSameSchema(['type' => 'number'], $parameters['maxDistance']);
        $this->assertSameSchema(['type' => 'number'], $properties['max']);
        $this->assertSameSchema(['type' => 'number'], $properties['ratio']);
        $this->assertSameSchema(['type' => 'number'], $properties['min']);
        $this->assertSameSchema(['type' => 'string'], $binary['signature']);
    }

    public function testInfiniteBoundsOfConstraintsAreSkipped()
    {
        $properties = SchemaGenerator::create()->generate(Type::object(UnboundedDistance::class))->getDefinitions()['UnboundedDistance']['properties'];

        $this->assertSameSchema(['type' => 'number', 'default' => 1.0, 'minimum' => 0], $properties['radius']);
        $this->assertSameSchema(['type' => 'number', 'default' => 1.0], $properties['offset']);
    }

    public function testObjectDefaultValuesOfConstructorArgumentsAreNotInstantiated()
    {
        $properties = SchemaGenerator::create()->generate(Type::object(ServiceDefaults::class))->getDefinitions()['ServiceDefaults']['properties'];

        $this->assertArrayNotHasKey('default', $properties['service']);
        $this->assertSame('hearts', $properties['suit']['default']);
        $this->assertSame('default', $properties['name']['default']);
    }

    private static function createReflectionPropertyInfo(): PropertyInfoExtractor
    {
        $reflectionExtractor = new ReflectionExtractor();

        return new PropertyInfoExtractor([$reflectionExtractor], [$reflectionExtractor], [], [$reflectionExtractor], [$reflectionExtractor]);
    }

    private static function createPhpDocPropertyInfo(): PropertyInfoExtractor
    {
        $reflectionExtractor = new ReflectionExtractor();

        return new PropertyInfoExtractor([$reflectionExtractor], [new PhpStanExtractor(), $reflectionExtractor], [], [$reflectionExtractor], [$reflectionExtractor]);
    }

    private function assertSameSchema(array $expected, array|Schema $actual): void
    {
        $this->assertSame(
            json_encode($expected, \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES),
            json_encode($actual, \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES),
        );
    }
}
