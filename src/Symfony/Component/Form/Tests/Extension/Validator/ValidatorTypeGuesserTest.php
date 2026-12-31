<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Form\Tests\Extension\Validator;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\CollectionType;
use Symfony\Component\Form\Extension\Core\Type\DateTimeType;
use Symfony\Component\Form\Extension\Core\Type\DateType;
use Symfony\Component\Form\Extension\Core\Type\FileType;
use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\Form\Extension\Core\Type\NumberType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\Extension\Core\Type\TimeType;
use Symfony\Component\Form\Extension\Validator\ValidatorTypeGuesser;
use Symfony\Component\Form\Guess\Guess;
use Symfony\Component\Form\Guess\TypeGuess;
use Symfony\Component\Form\Guess\ValueGuess;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\Constraints\All;
use Symfony\Component\Validator\Constraints\Count;
use Symfony\Component\Validator\Constraints\Date;
use Symfony\Component\Validator\Constraints\DateTime;
use Symfony\Component\Validator\Constraints\Email;
use Symfony\Component\Validator\Constraints\File;
use Symfony\Component\Validator\Constraints\Image;
use Symfony\Component\Validator\Constraints\IsTrue;
use Symfony\Component\Validator\Constraints\Length;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\Constraints\NotNull;
use Symfony\Component\Validator\Constraints\Range;
use Symfony\Component\Validator\Constraints\Time;
use Symfony\Component\Validator\Constraints\Type;
use Symfony\Component\Validator\Mapping\ClassMetadata;
use Symfony\Component\Validator\Mapping\Factory\MetadataFactoryInterface;
use Symfony\Component\Validator\Tests\Fixtures\FakeMetadataFactory;

/**
 * @author franek <franek@chicour.net>
 * @author Bernhard Schussek <bschussek@gmail.com>
 */
class ValidatorTypeGuesserTest extends TestCase
{
    public const TEST_CLASS = 'Symfony\Component\Form\Tests\Extension\Validator\ValidatorTypeGuesserTest_TestClass';
    public const TEST_PROPERTY = 'property';

    private ValidatorTypeGuesser $guesser;
    private ClassMetadata $metadata;

    /**
     * @var MetadataFactoryInterface
     */
    private FakeMetadataFactory $metadataFactory;

    protected function setUp(): void
    {
        $this->metadata = new ClassMetadata(self::TEST_CLASS);
        $this->metadataFactory = new FakeMetadataFactory();
        $this->metadataFactory->addMetadata($this->metadata);
        $this->guesser = new ValidatorTypeGuesser($this->metadataFactory);
    }

    #[DataProvider('guessTypeProvider')]
    public function testGuessType(Constraint $constraint, TypeGuess $guess)
    {
        $this->metadata->addPropertyConstraint(self::TEST_PROPERTY, $constraint);

        $this->assertEquals($guess, $this->guesser->guessType(self::TEST_CLASS, self::TEST_PROPERTY));
    }

    public static function guessTypeProvider()
    {
        return [
            [new Type('array'), new TypeGuess(CollectionType::class, [], Guess::MEDIUM_CONFIDENCE)],
            [new Type('bool'), new TypeGuess(CheckboxType::class, [], Guess::MEDIUM_CONFIDENCE)],
            [new Type('boolean'), new TypeGuess(CheckboxType::class, [], Guess::MEDIUM_CONFIDENCE)],
            [new Type('double'), new TypeGuess(NumberType::class, [], Guess::MEDIUM_CONFIDENCE)],
            [new Type('float'), new TypeGuess(NumberType::class, [], Guess::MEDIUM_CONFIDENCE)],
            [new Type('numeric'), new TypeGuess(NumberType::class, [], Guess::MEDIUM_CONFIDENCE)],
            [new Type('real'), new TypeGuess(NumberType::class, [], Guess::MEDIUM_CONFIDENCE)],
            [new Type('int'), new TypeGuess(IntegerType::class, [], Guess::MEDIUM_CONFIDENCE)],
            [new Type('integer'), new TypeGuess(IntegerType::class, [], Guess::MEDIUM_CONFIDENCE)],
            [new Type('long'), new TypeGuess(IntegerType::class, [], Guess::MEDIUM_CONFIDENCE)],
            [new Type('string'), new TypeGuess(TextType::class, [], Guess::LOW_CONFIDENCE)],
            [new Date(), new TypeGuess(DateType::class, ['input' => 'string'], Guess::HIGH_CONFIDENCE)],
            [new DateTime(), new TypeGuess(DateTimeType::class, ['input' => 'string', 'input_format' => 'Y-m-d H:i:s'], Guess::HIGH_CONFIDENCE)],
            [new DateTime('Y-m-d\TH:i'), new TypeGuess(DateTimeType::class, ['input' => 'string', 'input_format' => 'Y-m-d\TH:i'], Guess::HIGH_CONFIDENCE)],
            [new Time(), new TypeGuess(TimeType::class, ['input' => 'string', 'input_format' => 'H:i:s'], Guess::HIGH_CONFIDENCE)],
            [new Time(withSeconds: false), new TypeGuess(TimeType::class, ['input' => 'string', 'input_format' => 'H:i'], Guess::HIGH_CONFIDENCE)],
            [new Type(\DateTime::class), new TypeGuess(DateType::class, [], Guess::MEDIUM_CONFIDENCE)],
            [new Type(\DateTimeImmutable::class), new TypeGuess(DateType::class, ['input' => 'datetime_immutable'], Guess::MEDIUM_CONFIDENCE)],
            [new Type('\DateTime'), new TypeGuess(DateType::class, [], Guess::MEDIUM_CONFIDENCE)],
        ];
    }

    public static function guessRequiredProvider()
    {
        return [
            [new NotNull(), new ValueGuess(true, Guess::HIGH_CONFIDENCE)],
            [new NotBlank(), new ValueGuess(true, Guess::HIGH_CONFIDENCE)],
            [new IsTrue(), new ValueGuess(true, Guess::HIGH_CONFIDENCE)],
            [new Length(min: 10, max: 10), new ValueGuess(false, Guess::LOW_CONFIDENCE)],
            [new Range(min: 1, max: 20), new ValueGuess(false, Guess::LOW_CONFIDENCE)],
        ];
    }

    #[DataProvider('guessRequiredProvider')]
    public function testGuessRequired($constraint, $guess)
    {
        // add distracting constraint
        $this->metadata->addPropertyConstraint(self::TEST_PROPERTY, new Email());

        // add constraint under test
        $this->metadata->addPropertyConstraint(self::TEST_PROPERTY, $constraint);

        $this->assertEquals($guess, $this->guesser->guessRequired(self::TEST_CLASS, self::TEST_PROPERTY));
    }

    public function testGuessRequiredReturnsFalseForUnmappedProperties()
    {
        $this->assertEquals(new ValueGuess(false, Guess::LOW_CONFIDENCE), $this->guesser->guessRequired(self::TEST_CLASS, self::TEST_PROPERTY));
    }

    public function testGuessMinLengthFromLengthConstraint()
    {
        $constraint = new Length(min: 3);

        $this->assertEquals(new ValueGuess(3, Guess::HIGH_CONFIDENCE), $this->guesser->guessMinLengthForConstraint($constraint));
        $this->assertNull($this->guesser->guessMinLengthForConstraint(new Length(max: 10)));

        $this->metadata->addPropertyConstraint(self::TEST_PROPERTY, $constraint);
        $this->assertEquals(new ValueGuess(3, Guess::HIGH_CONFIDENCE), $this->guesser->guessMinLength(self::TEST_CLASS, self::TEST_PROPERTY));
    }

    public function testGuessMinLengthIgnoresByteCounting()
    {
        $constraint = new Length(min: 3, countUnit: Length::COUNT_BYTES);
        $this->metadata->addPropertyConstraint(self::TEST_PROPERTY, $constraint);

        $this->assertNull($this->guesser->guessMinLengthForConstraint($constraint));
        $this->assertNull($this->guesser->guessMinLength(self::TEST_CLASS, self::TEST_PROPERTY));
    }

    public function testGuessMinLengthIgnoresNonUtf8Charset()
    {
        $constraint = new Length(min: 3, charset: 'ISO-8859-1');
        $this->metadata->addPropertyConstraint(self::TEST_PROPERTY, $constraint);

        $this->assertNull($this->guesser->guessMinLengthForConstraint($constraint));
        $this->assertNull($this->guesser->guessMinLength(self::TEST_CLASS, self::TEST_PROPERTY));
    }

    public function testGuessMinLengthAcceptsCaseInsensitiveUtf8Charset()
    {
        $this->assertEquals(new ValueGuess(3, Guess::HIGH_CONFIDENCE), $this->guesser->guessMinLengthForConstraint(new Length(min: 3, charset: 'utf-8')));
        $this->assertEquals(new ValueGuess(3, Guess::HIGH_CONFIDENCE), $this->guesser->guessMinLengthForConstraint(new Length(min: 3, countUnit: Length::COUNT_GRAPHEMES)));
        $this->assertEquals(new ValueGuess(0, Guess::HIGH_CONFIDENCE), $this->guesser->guessMinLengthForConstraint(new Length(min: 0)));
    }

    public function testGuessMaxLengthForConstraintWithMaxValue()
    {
        $constraint = new Length(max: '2');

        $result = $this->guesser->guessMaxLengthForConstraint($constraint);
        $this->assertInstanceOf(ValueGuess::class, $result);
        $this->assertEquals(2, $result->getValue());
        $this->assertEquals(Guess::HIGH_CONFIDENCE, $result->getConfidence());
    }

    public function testGuessMaxLengthForConstraintWithMinValue()
    {
        $constraint = new Length(min: '2');

        $result = $this->guesser->guessMaxLengthForConstraint($constraint);
        $this->assertNull($result);
    }

    public function testGuessMaxLengthForConstraintCountingGraphemes()
    {
        $this->assertNull($this->guesser->guessMaxLengthForConstraint(new Length(max: 2, countUnit: Length::COUNT_GRAPHEMES)));
    }

    public function testGuessPatternForConstraintWithMinValue()
    {
        $this->assertEquals(new ValueGuess('.{3,}', Guess::LOW_CONFIDENCE), $this->guesser->guessPatternForConstraint(new Length(min: 3)));
        $this->assertEquals(new ValueGuess('.{3,}', Guess::LOW_CONFIDENCE), $this->guesser->guessPatternForConstraint(new Length(min: 3, countUnit: Length::COUNT_GRAPHEMES)));
    }

    public function testGuessPatternForConstraintWithMinValueNotCountedInCodePoints()
    {
        $this->assertNull($this->guesser->guessPatternForConstraint(new Length(min: 3, countUnit: Length::COUNT_BYTES)));
        $this->assertNull($this->guesser->guessPatternForConstraint(new Length(min: 3, charset: 'ISO-8859-1')));
    }

    public function testMaxLengthAndPatternAreNotGuessedFromRange()
    {
        $constraint = new Range(min: -90, max: 90);

        $this->assertNull($this->guesser->guessMaxLengthForConstraint($constraint));
        $this->assertNull($this->guesser->guessPatternForConstraint($constraint));
    }

    public function testGuessMimeTypesForConstraintWithMimeTypesValue()
    {
        $mimeTypes = ['image/png', 'image/jpeg'];
        $constraint = new File(mimeTypes: $mimeTypes);
        $typeGuess = $this->guesser->guessTypeForConstraint($constraint);
        $this->assertInstanceOf(TypeGuess::class, $typeGuess);
        $this->assertArrayHasKey('attr', $typeGuess->getOptions());
        $this->assertArrayHasKey('accept', $typeGuess->getOptions()['attr']);
        $this->assertEquals(implode(',', $mimeTypes), $typeGuess->getOptions()['attr']['accept']);
    }

    public function testGuessMimeTypesForConstraintWithoutMimeTypesValue()
    {
        $constraint = new File();
        $typeGuess = $this->guesser->guessTypeForConstraint($constraint);
        $this->assertInstanceOf(TypeGuess::class, $typeGuess);
        $this->assertArrayNotHasKey('attr', $typeGuess->getOptions());
    }

    public function testGuessMimeTypesForConstraintWithMimeTypesStringValue()
    {
        $constraint = new File(mimeTypes: 'image/*');
        $typeGuess = $this->guesser->guessTypeForConstraint($constraint);
        $this->assertInstanceOf(TypeGuess::class, $typeGuess);
        $this->assertArrayHasKey('attr', $typeGuess->getOptions());
        $this->assertArrayHasKey('accept', $typeGuess->getOptions()['attr']);
        $this->assertEquals('image/*', $typeGuess->getOptions()['attr']['accept']);
    }

    public function testGuessMimeTypesForConstraintWithMimeTypesEmptyStringValue()
    {
        $constraint = new File(mimeTypes: '');
        $typeGuess = $this->guesser->guessTypeForConstraint($constraint);
        $this->assertInstanceOf(TypeGuess::class, $typeGuess);
        $this->assertArrayNotHasKey('attr', $typeGuess->getOptions());
    }

    #[DataProvider('guessAcceptProvider')]
    public function testGuessAcceptForConstraint(File $constraint, string $accept)
    {
        $typeGuess = $this->guesser->guessTypeForConstraint($constraint);

        $this->assertInstanceOf(TypeGuess::class, $typeGuess);
        $this->assertSame(FileType::class, $typeGuess->getType());
        $this->assertSame(['attr' => ['accept' => $accept]], $typeGuess->getOptions());
        $this->assertSame(Guess::HIGH_CONFIDENCE, $typeGuess->getConfidence());
    }

    public static function guessAcceptProvider(): iterable
    {
        yield 'extensions' => [new File(extensions: ['pdf', 'docx']), '.pdf,.docx'];
        yield 'extension as a string' => [new File(extensions: 'pdf'), '.pdf'];
        yield 'extensions with their media types' => [new File(extensions: ['csv' => ['text/csv', 'text/plain'], 'txt' => 'text/plain', 'pdf']), '.csv,.txt,.pdf'];
        yield 'extensions and media types' => [new File(extensions: ['pdf'], mimeTypes: ['application/pdf', 'application/x-pdf']), '.pdf,application/pdf,application/x-pdf'];
        yield 'extensions and media type as a string' => [new File(extensions: ['pdf'], mimeTypes: 'application/pdf'), '.pdf,application/pdf'];
        yield 'image' => [new Image(), 'image/*'];
        yield 'image with extensions' => [new Image(extensions: ['jpg', 'png']), '.jpg,.png'];
        yield 'image with media types' => [new Image(mimeTypes: ['image/png']), 'image/png'];
    }

    public function testGuessAcceptForConstraintWithEmptyExtensions()
    {
        $this->assertSame([], $this->guesser->guessTypeForConstraint(new File(extensions: ''))->getOptions());
        $this->assertSame([], $this->guesser->guessTypeForConstraint(new File(extensions: []))->getOptions());
    }

    #[DataProvider('guessMultipleFileTypeProvider')]
    public function testGuessMultipleFileTypeForAllConstraint(All $constraint, array $options)
    {
        $this->assertEquals(new TypeGuess(FileType::class, $options, Guess::HIGH_CONFIDENCE), $this->guesser->guessTypeForConstraint($constraint));
    }

    public static function guessMultipleFileTypeProvider(): iterable
    {
        yield 'file' => [new All([new File()]), ['multiple' => true]];
        yield 'file with extensions' => [new All([new File(extensions: ['pdf'])]), ['multiple' => true, 'attr' => ['accept' => '.pdf']]];
        yield 'file with media types' => [new All([new File(mimeTypes: ['application/pdf'])]), ['multiple' => true, 'attr' => ['accept' => 'application/pdf']]];
        yield 'image' => [new All([new Image()]), ['multiple' => true, 'attr' => ['accept' => 'image/*']]];
        yield 'file after another constraint' => [new All([new NotNull(), new File(extensions: ['pdf'])]), ['multiple' => true, 'attr' => ['accept' => '.pdf']]];
        yield 'single constraint' => [new All(new File(extensions: ['pdf'])), ['multiple' => true, 'attr' => ['accept' => '.pdf']]];
    }

    public function testGuessTypeForAllConstraintWithoutFile()
    {
        $this->assertNull($this->guesser->guessTypeForConstraint(new All([new NotBlank(), new Length(max: 10)])));
    }

    public function testGuessMultipleFileTypeOverCollectionType()
    {
        $this->metadata->addPropertyConstraint(self::TEST_PROPERTY, new Count(max: 3));
        $this->metadata->addPropertyConstraint(self::TEST_PROPERTY, new All([new File(extensions: ['pdf'])]));

        $this->assertEquals(new TypeGuess(FileType::class, ['multiple' => true, 'attr' => ['accept' => '.pdf']], Guess::HIGH_CONFIDENCE), $this->guesser->guessType(self::TEST_CLASS, self::TEST_PROPERTY));
    }

    public static function maxLengthTypeProvider()
    {
        return [
            ['double'],
            ['float'],
            ['numeric'],
            ['real'],
        ];
    }

    #[DataProvider('maxLengthTypeProvider')]
    public function testGuessMaxLengthForConstraintWithType($type)
    {
        $constraint = new Type($type);

        $result = $this->guesser->guessMaxLengthForConstraint($constraint);
        $this->assertInstanceOf(ValueGuess::class, $result);
        $this->assertNull($result->getValue());
        $this->assertEquals(Guess::MEDIUM_CONFIDENCE, $result->getConfidence());
    }
}

class ValidatorTypeGuesserTest_TestClass
{
    private $property;
}
