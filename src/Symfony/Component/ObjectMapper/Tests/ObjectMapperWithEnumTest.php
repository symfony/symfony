<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\ObjectMapper\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\ObjectMapper\Attribute\Map;
use Symfony\Component\ObjectMapper\Exception\MappingTransformException;
use Symfony\Component\ObjectMapper\Metadata\EnumMappingMetadataFactory;
use Symfony\Component\ObjectMapper\Metadata\ReflectionObjectMapperMetadataFactory;
use Symfony\Component\ObjectMapper\Metadata\ReverseClassObjectMapperMetadataFactory;
use Symfony\Component\ObjectMapper\ObjectMapper;
use Symfony\Component\ObjectMapper\Tests\Fixtures\EnumMapping\ComputedStatusSource;
use Symfony\Component\ObjectMapper\Tests\Fixtures\EnumMapping\EnumFormatter;
use Symfony\Component\ObjectMapper\Tests\Fixtures\EnumMapping\EnumSetterStatusTarget;
use Symfony\Component\ObjectMapper\Tests\Fixtures\EnumMapping\EnumSource;
use Symfony\Component\ObjectMapper\Tests\Fixtures\EnumMapping\EnumTarget;
use Symfony\Component\ObjectMapper\Tests\Fixtures\EnumMapping\EnumWithExplicitMapSource;
use Symfony\Component\ObjectMapper\Tests\Fixtures\EnumMapping\EnumWithExplicitMapTarget;
use Symfony\Component\ObjectMapper\Tests\Fixtures\EnumMapping\FormattedStatusTarget;
use Symfony\Component\ObjectMapper\Tests\Fixtures\EnumMapping\ImplicitEnum;
use Symfony\Component\ObjectMapper\Tests\Fixtures\EnumMapping\ImplicitScalar;
use Symfony\Component\ObjectMapper\Tests\Fixtures\EnumMapping\InheritedPrivateStatusChild;
use Symfony\Component\ObjectMapper\Tests\Fixtures\EnumMapping\IntLabelTarget;
use Symfony\Component\ObjectMapper\Tests\Fixtures\EnumMapping\IntPriority;
use Symfony\Component\ObjectMapper\Tests\Fixtures\EnumMapping\MixedGetterStatusSource;
use Symfony\Component\ObjectMapper\Tests\Fixtures\EnumMapping\PureColor;
use Symfony\Component\ObjectMapper\Tests\Fixtures\EnumMapping\ScalarGetterStatusSource;
use Symfony\Component\ObjectMapper\Tests\Fixtures\EnumMapping\ScalarSetterStatusTarget;
use Symfony\Component\ObjectMapper\Tests\Fixtures\EnumMapping\ScalarSource;
use Symfony\Component\ObjectMapper\Tests\Fixtures\EnumMapping\ScalarTarget;
use Symfony\Component\ObjectMapper\Tests\Fixtures\EnumMapping\StatusAndLabelTarget;
use Symfony\Component\ObjectMapper\Tests\Fixtures\EnumMapping\StatusLabelTarget;
use Symfony\Component\ObjectMapper\Tests\Fixtures\EnumMapping\StatusSource;
use Symfony\Component\ObjectMapper\Tests\Fixtures\EnumMapping\StatusTarget;
use Symfony\Component\ObjectMapper\Tests\Fixtures\EnumMapping\StringStatus;
use Symfony\Component\ObjectMapper\Tests\Fixtures\EnumMapping\UnionSetterStatusTarget;
use Symfony\Component\ObjectMapper\Tests\Fixtures\EnumMapping\UntypedEnumGetterStatusSource;
use Symfony\Component\ObjectMapper\Tests\Fixtures\EnumMapping\UntypedGetterStatusSource;
use Symfony\Component\ObjectMapper\Tests\Fixtures\EnumMapping\UntypedScalarGetterStatusSource;
use Symfony\Component\PropertyAccess\PropertyAccess;

final class ObjectMapperWithEnumTest extends TestCase
{
    public function testMapBackedEnumToScalar()
    {
        $withSourceMetadata = new EnumSource();
        $withSourceMetadata->status = StringStatus::Active;
        $withSourceMetadata->priority = IntPriority::High;
        $withTargetMetadata = new class {
            public StringStatus $status;
            public IntPriority $priority;
        };
        $withTargetMetadata->status = StringStatus::Active;
        $withTargetMetadata->priority = IntPriority::High;

        $viaSource = $this->createMapper()->map($withSourceMetadata);
        $viaTarget = $this->createMapper()->map($withTargetMetadata, ScalarTarget::class);

        $this->assertSame('active', $viaSource->status);
        $this->assertSame(2, $viaSource->priority);
        $this->assertSame('active', $viaTarget->status);
        $this->assertSame(2, $viaTarget->priority);
    }

    public function testMapScalarToBackedEnum()
    {
        $withSourceMetadata = new ScalarSource();
        $withSourceMetadata->status = 'active';
        $withSourceMetadata->priority = 1;
        $withTargetMetadata = new class {
            public string $status;
            public int $priority;
        };
        $withTargetMetadata->status = 'active';
        $withTargetMetadata->priority = 1;

        $viaSource = $this->createMapper()->map($withSourceMetadata);
        $viaTarget = $this->createMapper()->map($withTargetMetadata, EnumTarget::class);

        $this->assertSame(StringStatus::Active, $viaSource->status);
        $this->assertSame(IntPriority::Low, $viaSource->priority);
        $this->assertSame(StringStatus::Active, $viaTarget->status);
        $this->assertSame(IntPriority::Low, $viaTarget->priority);
    }

    public function testMapEnumToScalarWithExplicitMapAttribute()
    {
        $source = new EnumWithExplicitMapSource();
        $source->status = StringStatus::Inactive;

        $target = $this->createMapper()->map($source);

        $this->assertInstanceOf(EnumWithExplicitMapTarget::class, $target);
        $this->assertSame('inactive', $target->targetStatus);
    }

    public function testMapEnumToScalarWithoutPropertyMapAttribute()
    {
        $source = new ImplicitEnum();
        $source->status = StringStatus::Active;
        $source->priority = IntPriority::High;

        $target = $this->createMapper()->map($source, ImplicitScalar::class);

        $this->assertInstanceOf(ImplicitScalar::class, $target);
        $this->assertSame('active', $target->status);
        $this->assertSame(2, $target->priority);
    }

    public function testMapScalarToEnumWithoutPropertyMapAttribute()
    {
        $source = new ImplicitScalar();
        $source->status = 'active';
        $source->priority = 2;

        $target = $this->createMapper()->map($source, ImplicitEnum::class);

        $this->assertInstanceOf(ImplicitEnum::class, $target);
        $this->assertSame(StringStatus::Active, $target->status);
        $this->assertSame(IntPriority::High, $target->priority);
    }

    public function testMapEnumWhenMetadataIsReadFromTarget()
    {
        $source = new class {
            public string $status;
            public int $priority;
        };
        $source->status = 'active';
        $source->priority = 2;

        $target = $this->createMapper()->map($source, EnumTarget::class);

        $this->assertInstanceOf(EnumTarget::class, $target);
        $this->assertSame(StringStatus::Active, $target->status);
        $this->assertSame(IntPriority::High, $target->priority);
    }

    public function testExplicitMapEnumTransformerIsNotDuplicated()
    {
        $source = new EnumSource();
        $source->status = StringStatus::Active;
        $source->priority = IntPriority::Low;

        $target = $this->createMapper()->map($source, ScalarTarget::class);

        $this->assertInstanceOf(ScalarTarget::class, $target);
        $this->assertSame('active', $target->status);
    }

    public function testMapSameEnumIsUnchanged()
    {
        $sameEnumTarget = new class {
            #[Map]
            public StringStatus $status;
        };
        $withSourceMetadata = new EnumSource();
        $withSourceMetadata->status = StringStatus::Active;
        $withSourceMetadata->priority = IntPriority::Low;
        $withTargetMetadata = new class {
            public StringStatus $status;
        };
        $withTargetMetadata->status = StringStatus::Active;

        $viaSource = $this->createMapper()->map($withSourceMetadata, $sameEnumTarget::class);
        $viaTarget = $this->createMapper()->map($withTargetMetadata, $sameEnumTarget::class);

        $this->assertSame(StringStatus::Active, $viaSource->status);
        $this->assertSame(StringStatus::Active, $viaTarget->status);
    }

    #[DataProvider('invalidEnumMappingProvider')]
    public function testInvalidEnumMappingThrows(string $exceptionClass, object $withSourceMetadata, ?string $targetForSource, object $withTargetMetadata, string $targetForTarget)
    {
        $this->assertMapThrows($exceptionClass, $withSourceMetadata, $targetForSource);
        $this->assertMapThrows($exceptionClass, $withTargetMetadata, $targetForTarget);
    }

    public static function invalidEnumMappingProvider(): iterable
    {
        yield from self::pureEnumCases();
        yield from self::backingTypeMismatchCases();
        yield from self::invalidValueCases();
        yield from self::enumToEnumCases();
    }

    private static function pureEnumCases(): iterable
    {
        $pureEnumSource = new class {
            #[Map]
            public PureColor $color;
        };
        $pureEnumSource->color = PureColor::Red;
        $pureEnumTarget = new class {
            #[Map]
            public string $color;
        };
        $plainPureEnum = new class {
            public PureColor $color;
        };
        $plainPureEnum->color = PureColor::Red;
        yield 'pure enum to scalar' => [MappingTransformException::class, $pureEnumSource, $pureEnumTarget::class, $plainPureEnum, $pureEnumTarget::class];

        $scalarToPureEnumSource = new class {
            #[Map]
            public string $color;
        };
        $scalarToPureEnumSource->color = 'red';
        $pureEnumTargetForScalar = new class {
            #[Map]
            public PureColor $color;
        };
        $plainScalarColor = new class {
            public string $color;
        };
        $plainScalarColor->color = 'red';
        yield 'scalar to pure enum' => [MappingTransformException::class, $scalarToPureEnumSource, $pureEnumTargetForScalar::class, $plainScalarColor, $pureEnumTargetForScalar::class];
    }

    private static function backingTypeMismatchCases(): iterable
    {
        $stringEnumToInt = new EnumSource();
        $stringEnumToInt->status = StringStatus::Active;
        $stringEnumToInt->priority = IntPriority::Low;
        $stringEnumToIntTarget = new class {
            #[Map]
            public int $status;
        };
        $plainStringEnum = new class {
            public StringStatus $status;
        };
        $plainStringEnum->status = StringStatus::Active;
        yield 'string-backed enum to int' => [MappingTransformException::class, $stringEnumToInt, $stringEnumToIntTarget::class, $plainStringEnum, $stringEnumToIntTarget::class];

        $stringToIntEnumSource = new class {
            #[Map]
            public string $priority;
        };
        $stringToIntEnumSource->priority = 'high';
        $intEnumTarget = new class {
            #[Map]
            public IntPriority $priority;
        };
        $plainStringPriority = new class {
            public string $priority;
        };
        $plainStringPriority->priority = 'high';
        yield 'string to int-backed enum' => [MappingTransformException::class, $stringToIntEnumSource, $intEnumTarget::class, $plainStringPriority, $intEnumTarget::class];

        $intToStringEnumSource = new class {
            #[Map]
            public int $status;
        };
        $intToStringEnumSource->status = 42;
        $stringEnumTarget = new class {
            #[Map]
            public StringStatus $status;
        };
        $plainInt = new class {
            public int $status;
        };
        $plainInt->status = 42;
        yield 'int to string-backed enum' => [MappingTransformException::class, $intToStringEnumSource, $stringEnumTarget::class, $plainInt, $stringEnumTarget::class];

        $intEnumToString = new EnumSource();
        $intEnumToString->status = StringStatus::Active;
        $intEnumToString->priority = IntPriority::High;
        $intEnumToStringTarget = new class {
            #[Map]
            public string $priority;
        };
        $plainIntEnum = new class {
            public IntPriority $priority;
        };
        $plainIntEnum->priority = IntPriority::High;
        yield 'int-backed enum to string' => [MappingTransformException::class, $intEnumToString, $intEnumToStringTarget::class, $plainIntEnum, $intEnumToStringTarget::class];
    }

    private static function invalidValueCases(): iterable
    {
        $invalidScalar = new ScalarSource();
        $invalidScalar->status = 'nonexistent';
        $invalidScalar->priority = 1;
        $plainInvalidScalar = new class {
            public string $status;
            public int $priority;
        };
        $plainInvalidScalar->status = 'nonexistent';
        $plainInvalidScalar->priority = 1;
        yield 'invalid string to string-backed enum' => [MappingTransformException::class, $invalidScalar, null, $plainInvalidScalar, EnumTarget::class];

        $invalidInt = new ScalarSource();
        $invalidInt->status = 'active';
        $invalidInt->priority = 999;
        $plainInvalidInt = new class {
            public string $status;
            public int $priority;
        };
        $plainInvalidInt->status = 'active';
        $plainInvalidInt->priority = 999;
        yield 'invalid int to int-backed enum' => [MappingTransformException::class, $invalidInt, null, $plainInvalidInt, EnumTarget::class];
    }

    private static function enumToEnumCases(): iterable
    {
        $enumToOther = new EnumSource();
        $enumToOther->status = StringStatus::Active;
        $enumToOther->priority = IntPriority::Low;
        $otherEnumTarget = new class {
            #[Map]
            public IntPriority $status;
        };
        $plainEnumToOther = new class {
            public StringStatus $status;
        };
        $plainEnumToOther->status = StringStatus::Active;
        yield 'enum to other enum' => [\TypeError::class, $enumToOther, $otherEnumTarget::class, $plainEnumToOther, $otherEnumTarget::class];
    }

    public function testMapEnumToScalarWithExplicitTarget()
    {
        $source = new class {
            public StringStatus $status;
        };
        $source->status = StringStatus::Active;

        $plainTarget = new class {
            public string $status;
        };

        $target = $this->createMapper()->map($source, $plainTarget::class);

        $this->assertSame('active', $target->status);
    }

    #[DataProvider('userTransformProvider')]
    public function testUserTransformReceivesTheEnum(object $target, array $expected)
    {
        $source = new class {
            public StringStatus $status = StringStatus::Active;
            public PureColor $color = PureColor::Red;
        };

        $this->assertSame($expected, get_object_vars($this->createMapper()->map($source, $target::class)));
    }

    public static function userTransformProvider(): iterable
    {
        yield 'backed enum to string' => [new class {
            #[Map(source: 'status', transform: EnumFormatter::class.'::label')]
            public string $label;
        }, ['label' => 'Active']];

        yield 'backed enum to string with an array callable' => [new class {
            #[Map(source: 'status', transform: [EnumFormatter::class, 'label'])]
            public string $label;
        }, ['label' => 'Active']];

        yield 'string-backed enum to int' => [new class {
            #[Map(source: 'status', transform: [EnumFormatter::class, 'length'])]
            public int $length;
        }, ['length' => 6]];

        yield 'pure enum to string' => [new class {
            #[Map(source: 'color', transform: [EnumFormatter::class, 'name'])]
            public string $color;
        }, ['color' => 'Red']];
    }

    public function testDisabledMappingOfAPureEnumIsSkipped()
    {
        $source = new class {
            public PureColor $color = PureColor::Red;
        };
        $target = new class {
            #[Map(if: false)]
            public string $color = 'none';
        };

        $this->assertSame('none', $this->createMapper()->map($source, $target::class)->color);
    }

    #[DataProvider('classMapWithSeveralTargetsProvider')]
    public function testClassMapWithSeveralTargetsAppliesOnlyTheMappingsOfEachTarget(array $targets, string $targetClass, array $expected)
    {
        $mapper = new ObjectMapper(new EnumMappingMetadataFactory(new ReverseClassObjectMapperMetadataFactory(new ReflectionObjectMapperMetadataFactory(), [StatusSource::class => $targets])));

        $this->assertSame($expected, get_object_vars($mapper->map(new StatusSource(), $targetClass)));
    }

    public static function classMapWithSeveralTargetsProvider(): iterable
    {
        yield 'own transform' => [[FormattedStatusTarget::class, StatusTarget::class], FormattedStatusTarget::class, ['status' => 'Active']];
        yield 'transform of another target' => [[FormattedStatusTarget::class, StatusTarget::class], StatusTarget::class, ['status' => 'active']];
        yield 'own property' => [[StatusLabelTarget::class, IntLabelTarget::class], StatusLabelTarget::class, ['label' => 'active']];
        yield 'property of another target' => [[StatusLabelTarget::class, IntLabelTarget::class], IntLabelTarget::class, ['label' => 0]];
        yield 'implicit conversion next to the mapping of another target' => [[StatusLabelTarget::class, StatusTarget::class], StatusTarget::class, ['status' => 'active']];
        yield 'implicit conversion next to another property mapped from the same source property' => [[StatusAndLabelTarget::class, StatusTarget::class], StatusAndLabelTarget::class, ['status' => 'active', 'label' => 'active']];
    }

    public function testDefaultMapperConvertsBetweenBackedEnumAndScalar()
    {
        $source = new ImplicitEnum();
        $source->status = StringStatus::Active;
        $source->priority = IntPriority::High;

        $scalar = (new ObjectMapper())->map($source, ImplicitScalar::class);
        $enum = (new ObjectMapper())->map($scalar, ImplicitEnum::class);

        $this->assertSame('active', $scalar->status);
        $this->assertSame(2, $scalar->priority);
        $this->assertSame(StringStatus::Active, $enum->status);
        $this->assertSame(IntPriority::High, $enum->priority);
    }

    public function testConvertsInheritedPrivateBackedEnumProperties()
    {
        $mapper = new ObjectMapper(new EnumMappingMetadataFactory(new ReflectionObjectMapperMetadataFactory()), PropertyAccess::createPropertyAccessor());

        $target = $mapper->map(new InheritedPrivateStatusChild(), StatusTarget::class);
        $this->assertSame('active', $target->status);

        $source = new class {
            #[Map(target: 'status')]
            public string $status = 'inactive';
        };
        $child = $mapper->map($source, InheritedPrivateStatusChild::class);
        $this->assertSame(StringStatus::Inactive, $child->getStatus());
    }

    public function testConvertsBackedEnumReturnedByAGetterWithoutProperty()
    {
        $propertyAccessor = PropertyAccess::createPropertyAccessor();
        $mappers = [
            new ObjectMapper(propertyAccessor: $propertyAccessor),
            new ObjectMapper(new EnumMappingMetadataFactory(new ReflectionObjectMapperMetadataFactory(), $propertyAccessor), $propertyAccessor),
        ];

        foreach ($mappers as $mapper) {
            $this->assertSame('active', $mapper->map(new ComputedStatusSource(), StatusTarget::class)->status);
            $this->assertSame('inactive', $mapper->map(new ComputedStatusSource(false), StatusTarget::class)->status);
        }
    }

    public function testKeepsTheScalarAGetterReturnsForABackedEnumProperty()
    {
        $propertyAccessor = PropertyAccess::createPropertyAccessor();
        $mappers = [
            new ObjectMapper(propertyAccessor: $propertyAccessor),
            new ObjectMapper(new EnumMappingMetadataFactory(new ReflectionObjectMapperMetadataFactory(), $propertyAccessor), $propertyAccessor),
        ];

        foreach ($mappers as $mapper) {
            $this->assertSame('active', $mapper->map(new ScalarGetterStatusSource(), StatusTarget::class)->status);
        }
    }

    public function testConvertsBackedEnumPropertyReadThroughAGetterWithoutReturnType()
    {
        $mapper = new ObjectMapper(propertyAccessor: PropertyAccess::createPropertyAccessor());

        $this->assertSame('active', $mapper->map(new UntypedGetterStatusSource(), StatusTarget::class)->status);
        $this->assertSame('active', $mapper->map(new MixedGetterStatusSource(), StatusTarget::class)->status);
    }

    public function testKeepsTheScalarAnUntypedGetterReturnsForABackedEnumProperty()
    {
        $propertyAccessor = PropertyAccess::createPropertyAccessor();
        $mappers = [
            new ObjectMapper(propertyAccessor: $propertyAccessor),
            new ObjectMapper(new EnumMappingMetadataFactory(new ReflectionObjectMapperMetadataFactory(), $propertyAccessor), $propertyAccessor),
        ];

        foreach ($mappers as $mapper) {
            $this->assertSame('active', $mapper->map(new UntypedScalarGetterStatusSource(), StatusTarget::class)->status);
        }
    }

    public function testKeepsTheBackedEnumAnUntypedGetterReturnsForAScalarProperty()
    {
        $propertyAccessor = PropertyAccess::createPropertyAccessor();
        $mappers = [
            new ObjectMapper(propertyAccessor: $propertyAccessor),
            new ObjectMapper(new EnumMappingMetadataFactory(new ReflectionObjectMapperMetadataFactory(), $propertyAccessor), $propertyAccessor),
        ];

        foreach ($mappers as $mapper) {
            $this->assertSame(StringStatus::Active, $mapper->map(new UntypedEnumGetterStatusSource(), ImplicitEnum::class)->status);
        }
    }

    public function testKeepsTheBackedEnumThatTheSetterOfAScalarPropertyExpects()
    {
        $mapper = new ObjectMapper(propertyAccessor: PropertyAccess::createPropertyAccessor());

        $this->assertSame(StringStatus::Active, $mapper->map(new ComputedStatusSource(), EnumSetterStatusTarget::class)->getStatus());
    }

    public function testKeepsTheScalarThatTheSetterOfABackedEnumPropertyExpects()
    {
        $mapper = new ObjectMapper(propertyAccessor: PropertyAccess::createPropertyAccessor());

        $this->assertSame(StringStatus::Active, $mapper->map(new ScalarGetterStatusSource(), ScalarSetterStatusTarget::class)->getStatus());
    }

    public function testConvertsToTheTypeThatTheSetterExpects()
    {
        $mapper = new ObjectMapper(propertyAccessor: PropertyAccess::createPropertyAccessor());

        $this->assertSame(StringStatus::Active, $mapper->map(new ScalarGetterStatusSource(), EnumSetterStatusTarget::class)->getStatus());
        $this->assertSame(StringStatus::Active, $mapper->map(new ComputedStatusSource(), ScalarSetterStatusTarget::class)->getStatus());
    }

    public function testDoesNotConvertTheValueOfASetterThatAcceptsSeveralTypes()
    {
        $source = new class {
            public string $status = 'unknown';
        };

        $target = (new ObjectMapper(propertyAccessor: PropertyAccess::createPropertyAccessor()))->map($source, UnionSetterStatusTarget::class);

        $this->assertSame(StringStatus::Inactive, $target->getStatus());
    }

    private function createMapper(): ObjectMapper
    {
        return new ObjectMapper(new EnumMappingMetadataFactory(new ReflectionObjectMapperMetadataFactory()));
    }

    private function assertMapThrows(string $exceptionClass, object $source, ?string $targetClass = null): void
    {
        try {
            $this->createMapper()->map($source, $targetClass);
            $this->fail(\sprintf('Expected %s to be thrown.', $exceptionClass));
        } catch (\Throwable $e) {
            $this->assertInstanceOf($exceptionClass, $e);
        }
    }
}
