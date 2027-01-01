<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Serializer\Tests\Normalizer;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\PropertyInfo\Extractor\PhpStanExtractor;
use Symfony\Component\PropertyInfo\Extractor\ReflectionExtractor;
use Symfony\Component\PropertyInfo\PropertyInfoExtractor;
use Symfony\Component\Serializer\Encoder\XmlEncoder;
use Symfony\Component\Serializer\Exception\NotNormalizableValueException;
use Symfony\Component\Serializer\Exception\PartialDenormalizationException;
use Symfony\Component\Serializer\Mapping\Factory\ClassMetadataFactory;
use Symfony\Component\Serializer\Mapping\Loader\AttributeLoader;
use Symfony\Component\Serializer\Normalizer\AbstractNormalizer;
use Symfony\Component\Serializer\Normalizer\AbstractObjectNormalizer;
use Symfony\Component\Serializer\Normalizer\ArrayDenormalizer;
use Symfony\Component\Serializer\Normalizer\DateTimeNormalizer;
use Symfony\Component\Serializer\Normalizer\DenormalizerInterface;
use Symfony\Component\Serializer\Normalizer\ObjectNormalizer;
use Symfony\Component\Serializer\Serializer;

class DenormalizeArrayShapeTest extends TestCase
{
    private Serializer $serializer;

    protected function setUp(): void
    {
        $propertyTypeExtractor = new PropertyInfoExtractor(typeExtractors: [new PhpStanExtractor(), new ReflectionExtractor()]);

        $this->serializer = new Serializer([
            new DateTimeNormalizer(),
            new ArrayDenormalizer(),
            new ObjectNormalizer(new ClassMetadataFactory(new AttributeLoader()), null, null, $propertyTypeExtractor),
        ], [new XmlEncoder()]);
    }

    #[DataProvider('provideArrayShapes')]
    public function testDenormalizeArrayShape(string $property, array $data, array $expected)
    {
        $dummy = $this->serializer->denormalize([$property => $data], ArrayShapesDummy::class);

        $this->assertEquals($expected, $dummy->$property);
    }

    public static function provideArrayShapes(): iterable
    {
        $userData = ['name' => 'Jane'];
        $addressData = ['city' => 'Paris'];
        $user = new ArrayShapeUser('Jane');
        $address = new ArrayShapeAddress('Paris');

        yield 'objects' => ['objects', ['user' => $userData, 'address' => $addressData], ['user' => $user, 'address' => $address]];
        yield 'without the optional key' => ['objects', ['user' => $userData], ['user' => $user]];
        yield 'nullable' => ['nullable', ['user' => $userData, 'address' => null], ['user' => $user, 'address' => null]];
        yield 'positional' => ['positional', [$userData, $addressData], [$user, $address]];
        yield 'nested' => ['nested', ['user' => $userData, 'inner' => ['address' => $addressData, 'users' => [$userData]]], ['user' => $user, 'inner' => ['address' => $address, 'users' => [$user]]]];
        yield 'date and string' => ['date', ['at' => '2027-01-01T10:00:00+00:00', 'title' => '2027-01-02T10:00:00+00:00'], ['at' => new \DateTimeImmutable('2027-01-01T10:00:00+00:00'), 'title' => '2027-01-02T10:00:00+00:00']];
        yield 'object and array' => ['withArray', ['user' => $userData, 'meta' => ['name' => 'foo']], ['user' => $user, 'meta' => ['name' => 'foo']]];
        yield 'mixed value' => ['withMixed', ['user' => $userData, 'meta' => $addressData], ['user' => $user, 'meta' => $addressData]];
        yield 'only a nested shape' => ['onlyNested', ['inner' => ['user' => $userData, 'address' => $addressData]], ['inner' => ['user' => $user, 'address' => $address]]];
        yield 'list of shapes' => ['list', [['user' => $userData, 'address' => $addressData], ['user' => $userData]], [['user' => $user, 'address' => $address], ['user' => $user]]];
        yield 'nested collections of nullable shapes' => ['map', ['foo' => [['user' => $userData, 'page' => 3], null]], ['foo' => [['user' => $user, 'page' => 3], null]]];
        yield 'extra keys' => ['unsealed', ['user' => $userData, 'page' => 3, 'filter' => $addressData], ['user' => $user, 'page' => 3, 'filter' => $addressData]];
        yield 'extra keys next to a scalar' => ['unsealedScalar', ['id' => 1, 'name' => 'foo'], ['id' => 1, 'name' => 'foo']];
        yield 'numeric extra key' => ['unsealedScalars', ['id' => 1, '2026' => 2], ['id' => 1, 2026 => 2]];
        yield 'typed extra keys' => ['unsealedObjects', ['user' => $userData, 'home' => $addressData], ['user' => $user, 'home' => $address]];
        yield 'first shape of a union' => ['union', ['address' => $addressData], ['address' => $address]];
        yield 'second shape of a union' => ['union', ['user' => $userData], ['user' => $user]];
    }

    public function testDenormalizeArrayShapePopulatesTheObjectOfEachKey()
    {
        $dummy = new ArrayShapesDummy();
        $dummy->nested = ['user' => $user = new ArrayShapeUser('Jane'), 'inner' => ['address' => $address = new ArrayShapeAddress('Paris'), 'users' => []]];
        $user->email = 'jane@example.com';

        $this->serializer->denormalize(['nested' => ['user' => ['name' => 'Joan'], 'inner' => ['address' => ['city' => 'Lyon']]]], ArrayShapesDummy::class, null, [
            AbstractObjectNormalizer::OBJECT_TO_POPULATE => $dummy,
            AbstractObjectNormalizer::DEEP_OBJECT_TO_POPULATE => true,
        ]);

        $this->assertSame(['user' => $user, 'inner' => ['address' => $address]], $dummy->nested);
        $this->assertSame('Joan', $user->name);
        $this->assertSame('jane@example.com', $user->email);
        $this->assertSame('Lyon', $address->city);
    }

    public function testDenormalizeArrayShapeFromXml()
    {
        $dummy = $this->serializer->deserialize('<dummy><scalars><id>7</id><code>007</code></scalars></dummy>', ArrayShapesDummy::class, 'xml');

        $this->assertSame(['id' => 7, 'code' => '007'], $dummy->scalars);
    }

    #[DataProvider('provideInvalidArrayShapes')]
    public function testDenormalizeArrayShapeChecksTheTypeOfEachKey(array $data, string $expectedType, string $actualType)
    {
        $this->expectException(NotNormalizableValueException::class);
        $this->expectExceptionMessage(\sprintf('The type of the "objectAndString" attribute for class "%s" must be one of "%s" ("%s" given).', ArrayShapesDummy::class, $expectedType, $actualType));

        $this->serializer->denormalize(['objectAndString' => $data], ArrayShapesDummy::class);
    }

    public static function provideInvalidArrayShapes(): iterable
    {
        yield 'array instead of a string' => [['user' => ['name' => 'Jane'], 'title' => ['name' => 'Joan']], 'string', 'array'];
        yield 'string instead of an object' => [['user' => 'foo', 'title' => 'bar'], ArrayShapeUser::class, 'string'];
        yield 'null instead of a string' => [['user' => ['name' => 'Jane'], 'title' => null], 'string', 'null'];
    }

    public function testDenormalizeArrayShapeWithAllowedAttributes()
    {
        $dummy = $this->serializer->denormalize([
            'objects' => ['user' => ['name' => 'Jane', 'email' => 'jane@example.com'], 'address' => ['city' => 'Paris']],
            'unsealed' => ['user' => ['name' => 'Jane', 'email' => 'jane@example.com']],
        ], ArrayShapesDummy::class, null, [
            AbstractNormalizer::ATTRIBUTES => ['objects' => ['name'], 'unsealed' => ['name']],
        ]);

        $this->assertEquals(['user' => new ArrayShapeUser('Jane'), 'address' => new ArrayShapeAddress()], $dummy->objects);
        $this->assertEquals(['user' => new ArrayShapeUser('Jane')], $dummy->unsealed);
    }

    public function testDenormalizeArrayShapeChecksTheTypeOfExtraKeys()
    {
        $this->expectException(NotNormalizableValueException::class);
        $this->expectExceptionMessage('The type of the key "0" must be "string" ("int" given).');

        $this->serializer->denormalize(['unsealedObjects' => [['city' => 'Paris']]], ArrayShapesDummy::class);
    }

    public function testDenormalizeArrayShapeCollectsTheErrorsOfEachKey()
    {
        try {
            $this->serializer->denormalize(['nested' => ['user' => ['name' => 1], 'inner' => ['address' => ['city' => 2], 'users' => 'foo']]], ArrayShapesDummy::class, null, [
                DenormalizerInterface::COLLECT_DENORMALIZATION_ERRORS => true,
            ]);
            $this->fail(\sprintf('A "%s" should have been thrown.', PartialDenormalizationException::class));
        } catch (PartialDenormalizationException $e) {
            $this->assertSame(['nested[user].name', 'nested[inner][address].city', 'nested[inner][users]'], \array_map(static fn (NotNormalizableValueException $e) => $e->getPath(), $e->getNotNormalizableValueErrors()));
        }
    }

    public function testDenormalizeListOfArrayShapesCollectsTheErrorsOfEachShape()
    {
        try {
            $this->serializer->denormalize(['list' => [['user' => ['name' => 1]], 'foo', ['address' => ['city' => 2]]]], ArrayShapesDummy::class, null, [
                DenormalizerInterface::COLLECT_DENORMALIZATION_ERRORS => true,
            ]);
            $this->fail(\sprintf('A "%s" should have been thrown.', PartialDenormalizationException::class));
        } catch (PartialDenormalizationException $e) {
            $this->assertSame(['list[0][user].name', 'list[1]', 'list[2][address].city'], \array_map(static fn (NotNormalizableValueException $e) => $e->getPath(), $e->getNotNormalizableValueErrors()));
        }
    }

    public function testDenormalizeUnionOfArrayShapesTriesTheNextShapeWhenCollectingErrors()
    {
        $dummy = $this->serializer->denormalize(['unionWithSameKeys' => ['id' => 'foo', 'owner' => ['name' => 'Jane']]], ArrayShapesDummy::class, null, [
            DenormalizerInterface::COLLECT_DENORMALIZATION_ERRORS => true,
        ]);

        $this->assertEquals(['id' => 'foo', 'owner' => new ArrayShapeUser('Jane')], $dummy->unionWithSameKeys);
    }
}

class ArrayShapesDummy
{
    /** @var array{user: ArrayShapeUser, address?: ArrayShapeAddress} */
    public array $objects;

    /** @var array{user: ?ArrayShapeUser, address: ?ArrayShapeAddress}|null */
    public ?array $nullable;

    /** @var array{ArrayShapeUser, ArrayShapeAddress} */
    public array $positional;

    /** @var array{user: ArrayShapeUser, inner: array{address: ArrayShapeAddress, users: list<ArrayShapeUser>}} */
    public array $nested;

    /** @var array{at: \DateTimeImmutable, title: ?string} */
    public array $date;

    /** @var array{user: ArrayShapeUser, meta: array<string, mixed>} */
    public array $withArray;

    /** @var array{user: ArrayShapeUser, title: string} */
    public array $objectAndString;

    /** @var array{id: int, code: string} */
    public array $scalars;

    /** @var array{user: ArrayShapeUser, ...} */
    public array $unsealed;

    /** @var array{id: int, ...} */
    public array $unsealedScalar;

    /** @var array{id: int, ...<string, int>} */
    public array $unsealedScalars;

    /** @var array{user: ArrayShapeUser, ...<string, ArrayShapeAddress>} */
    public array $unsealedObjects;

    /** @var array{user: ArrayShapeUser, meta: mixed} */
    public array $withMixed;

    /** @var array{inner: array{user: ArrayShapeUser, address: ArrayShapeAddress}} */
    public array $onlyNested;

    /** @var list<array{user: ArrayShapeUser, address?: ArrayShapeAddress}> */
    public array $list;

    /** @var array<string, list<array{user: ArrayShapeUser, ...}|null>> */
    public array $map;

    /** @var array{address: ArrayShapeAddress}|array{user: ArrayShapeUser} */
    public array $union;

    /** @var array{id: int, owner: ArrayShapeAddress}|array{id: string, owner: ArrayShapeUser} */
    public array $unionWithSameKeys;
}

class ArrayShapeUser
{
    public ?string $email = null;

    public function __construct(
        public string $name = '',
    ) {
    }
}

class ArrayShapeAddress
{
    public function __construct(
        public string $city = '',
    ) {
    }
}
