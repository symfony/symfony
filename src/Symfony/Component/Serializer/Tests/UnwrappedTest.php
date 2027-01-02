<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Serializer\Tests;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\PropertyInfo\Extractor\ReflectionExtractor;
use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Serializer\Attribute\SerializedName;
use Symfony\Component\Serializer\Attribute\SerializedPath;
use Symfony\Component\Serializer\Attribute\Unwrapped;
use Symfony\Component\Serializer\Exception\ExtraAttributesException;
use Symfony\Component\Serializer\Exception\MappingException;
use Symfony\Component\Serializer\Exception\PartialDenormalizationException;
use Symfony\Component\Serializer\Mapping\ClassMetadata;
use Symfony\Component\Serializer\Mapping\Factory\ClassMetadataFactory;
use Symfony\Component\Serializer\Mapping\Loader\AttributeLoader;
use Symfony\Component\Serializer\Mapping\Loader\LoaderChain;
use Symfony\Component\Serializer\Mapping\Loader\XmlFileLoader;
use Symfony\Component\Serializer\Mapping\Loader\YamlFileLoader;
use Symfony\Component\Serializer\NameConverter\MetadataAwareNameConverter;
use Symfony\Component\Serializer\Normalizer\AbstractNormalizer;
use Symfony\Component\Serializer\Normalizer\AbstractObjectNormalizer;
use Symfony\Component\Serializer\Normalizer\ObjectNormalizer;
use Symfony\Component\Serializer\Serializer;

class UnwrappedTest extends TestCase
{
    public function testDenormalizesFlatFieldsIntoSeparateConstructorArguments()
    {
        $serializer = $this->createSerializer();
        $order = $serializer->denormalize([
            'order_reference' => 'A-1',
            'billing_city' => 'Paris',
            'billing_postcode' => '75001',
            'shipping_city' => 'Lyon',
            'shipping_postcode' => '69001',
        ], OrderWithFlatAddresses::class, null, [AbstractNormalizer::ALLOW_EXTRA_ATTRIBUTES => false]);

        $this->assertSame('A-1', $order->reference);
        $this->assertEquals(['order_reference' => 'A-1', 'billing_city' => 'Paris', 'billing_postcode' => '75001', 'shipping_city' => 'Lyon', 'shipping_postcode' => '69001'], $serializer->normalize($order));
        $this->assertEquals(new FlatAddress('Paris', '75001'), $order->billing);
        $this->assertEquals(new FlatAddress('Lyon', '69001'), $order->shipping);
    }

    public function testNestedInputIsAnUnknownField()
    {
        $serializer = $this->createSerializer();
        $data = ['option_color' => 'red', 'options' => ['color' => 'blue'], 'name' => 'Mug'];

        $this->assertSame('red', $serializer->denormalize($data, ProductWithOptions::class)->options->color);

        $this->expectException(ExtraAttributesException::class);
        $this->expectExceptionMessage('"options"');

        $serializer->denormalize($data, ProductWithOptions::class, null, [AbstractNormalizer::ALLOW_EXTRA_ATTRIBUTES => false]);
    }

    public function testNestedInputIsAnUnknownFieldWhenThePrefixMatchesThePropertyName()
    {
        $serializer = $this->createSerializer();
        $data = ['billing' => ['city' => 'Paris']];

        $this->assertNull($serializer->denormalize($data, OrderWithMatchingPrefix::class)->billing);

        $this->expectException(ExtraAttributesException::class);
        $this->expectExceptionMessage('"billing"');

        $serializer->denormalize($data, OrderWithMatchingPrefix::class, null, [AbstractNormalizer::ALLOW_EXTRA_ATTRIBUTES => false]);
    }

    public function testNestedInputDoesNotFillTheUnwrappedProperties()
    {
        $address = ['city' => 'Paris', 'postcode' => '75001'];

        $this->assertNull($this->createSerializer()->denormalize(['shipping' => $address, 'ship_to' => $address], OrderWithRenamedAddress::class)->shipping);

        try {
            $this->createSerializer()->denormalize(['order_reference' => 'A-1', 'billing' => $address, 'shipping' => $address], OrderWithFlatAddresses::class, null, [AbstractNormalizer::COLLECT_DENORMALIZATION_ERRORS => true]);
            $this->fail('Expected denormalization errors.');
        } catch (PartialDenormalizationException $e) {
            $this->assertSame(['billing', 'shipping'], \array_map(static fn ($error) => $error->getPath(), $e->getNotNormalizableValueErrors()));
        }
    }

    public function testFlatFieldNamedAsTheUnwrappedProperty()
    {
        $serializer = $this->createSerializer();
        $data = ['name' => 'Joe', 'contact' => 'phone', 'contact_name' => 'Jane', 'contact_info' => 'mobile'];

        $person = $serializer->denormalize($data, PersonWithContact::class, null, [AbstractNormalizer::ALLOW_EXTRA_ATTRIBUTES => false]);

        $this->assertSame('phone', $person->preference);
        $this->assertSame('mobile', $person->contact->info);
        $this->assertEquals($data, $serializer->normalize($person));
    }

    #[TestWith([OrderWithOverlappingPrefixes::class])]
    #[TestWith([OrderWithInheritedOverlappingPrefix::class])]
    public function testOverlappingPrefixesAreRejectedWhenLoadingMetadata(string $class)
    {
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage('shipping_alt_');

        (new ClassMetadataFactory(new AttributeLoader()))->getMetadataFor($class);
    }

    public function testPreservesNullInAFlatField()
    {
        $serializer = $this->createSerializer();
        $order = $serializer->denormalize(['shipping_city' => 'Lyon', 'shipping_postcode' => null], OrderWithWritableAddress::class);

        $this->assertEquals(new FlatAddress('Lyon', null), $order->shipping);
    }

    public function testReportsTheFlatInputKeyInCollectedErrors()
    {
        $serializer = $this->createSerializer();

        try {
            $serializer->denormalize([
                'order_reference' => 'A-1',
                'billing_city' => 'Paris',
                'billing_postcode' => ['invalid'],
                'shipping_city' => 'Lyon',
                'shipping_postcode' => '69001',
            ], OrderWithFlatAddresses::class, null, [AbstractNormalizer::COLLECT_DENORMALIZATION_ERRORS => true]);
            $this->fail('Expected a denormalization error.');
        } catch (PartialDenormalizationException $e) {
            $this->assertSame('billing_postcode', $e->getNotNormalizableValueErrors()[0]->getPath());
        }
    }

    public function testReportsTheFlatInputKeyWhenWritingAProperty()
    {
        try {
            $this->createSerializer()->denormalize(['billing_postcode' => ['invalid']], OrderWithGroupedAddress::class, null, [AbstractNormalizer::COLLECT_DENORMALIZATION_ERRORS => true]);
            $this->fail('Expected a denormalization error.');
        } catch (PartialDenormalizationException $e) {
            $this->assertSame('billing_postcode', $e->getNotNormalizableValueErrors()[0]->getPath());
        }
    }

    public function testUnwrapsTwoLevelsDeep()
    {
        $serializer = $this->createSerializer();
        $data = ['billing_city' => 'Paris', 'billing_geo_lat' => 48.86, 'billing_geo_lng' => 2.35];
        $order = $serializer->denormalize($data, OrderWithGeoAddress::class);

        $this->assertEquals(new GeoAddress('Paris', new Coordinates(48.86, 2.35)), $order->billing);
        $this->assertSame($data, $serializer->normalize($order));
    }

    public function testReportsTheFlatInputKeyTwoLevelsDeep()
    {
        try {
            $this->createSerializer()->denormalize([
                'billing_city' => 'Paris',
                'billing_geo_lat' => 'north',
                'billing_geo_lng' => 2.35,
            ], OrderWithGeoAddress::class, null, [AbstractNormalizer::COLLECT_DENORMALIZATION_ERRORS => true]);
            $this->fail('Expected a denormalization error.');
        } catch (PartialDenormalizationException $e) {
            $this->assertSame('billing_geo_lat', $e->getNotNormalizableValueErrors()[0]->getPath());
        }
    }

    public function testReportsTheFlatInputKeyOfAnExtraField()
    {
        try {
            $this->createSerializer()->denormalize([
                'order_reference' => 'A-1',
                'billing_city' => 'Paris',
                'billing_postcode' => '75001',
                'billing_country' => 'FR',
                'shipping_city' => 'Lyon',
                'shipping_postcode' => '69001',
            ], OrderWithFlatAddresses::class, null, [AbstractNormalizer::ALLOW_EXTRA_ATTRIBUTES => false]);
            $this->fail('Expected an extra attributes error.');
        } catch (ExtraAttributesException $e) {
            $this->assertSame(['billing_country'], $e->getExtraAttributes());
        }
    }

    public function testFlatFieldNamedAfterAParentPropertyWithASerializedPath()
    {
        $serializer = $this->createSerializer();
        $order = new OrderWithNestedCity('Paris', new FlatAddress('Nice', '06000'));
        $data = $serializer->normalize($order);

        $this->assertSame(['other' => ['city' => 'Paris'], 'billing_city' => 'Nice', 'billing_postcode' => '06000'], $data);
        $this->assertEquals($order, $serializer->denormalize($data, OrderWithNestedCity::class, null, [AbstractNormalizer::ALLOW_EXTRA_ATTRIBUTES => false]));
    }

    public function testKeepsThePrefixedFieldsOfTheParent()
    {
        $serializer = $this->createSerializer();
        $data = ['billing_email' => 'jane@example.com', 'billing_city' => 'Paris', 'billing_postcode' => '75001'];
        $order = $serializer->denormalize($data, OrderWithBillingEmail::class, null, [AbstractNormalizer::ALLOW_EXTRA_ATTRIBUTES => false]);

        $this->assertSame('jane@example.com', $order->email);
        $this->assertEquals(new FlatAddress('Paris', '75001'), $order->billing);
        $this->assertSame($data, $serializer->normalize($order));
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function testParentFieldInAnotherGroupDoesNotHideAFlatField(bool $allowExtraAttributes)
    {
        $serializer = $this->createSerializer();
        $context = [AbstractNormalizer::GROUPS => ['address'], AbstractNormalizer::ALLOW_EXTRA_ATTRIBUTES => $allowExtraAttributes];
        $order = new OrderWithGroupedAddress();
        $order->billing = new WritableAddress();
        $order->billing->city = 'Paris';

        $data = $serializer->normalize($order, null, $context);

        $this->assertSame(['billing_city' => 'Paris'], $data);
        $this->assertEquals($order, $serializer->denormalize($data, OrderWithGroupedAddress::class, null, $context));
    }

    public function testFlatFieldsNamedAfterOtherUnwrappedProperties()
    {
        $serializer = $this->createSerializer();
        $data = ['billing_city' => 'Paris', 'shipping_city' => 'Lyon'];
        $order = $serializer->denormalize($data, OrderWithSwappedNames::class, null, [AbstractNormalizer::ALLOW_EXTRA_ATTRIBUTES => false]);

        $this->assertSame('Paris', $order->billing->city);
        $this->assertSame('Lyon', $order->shipping->city);
        $this->assertSame($data, $serializer->normalize($order));
    }

    public function testUnwrapsAnEmptyObjectWhenPreservingEmptyObjects()
    {
        $context = [AbstractObjectNormalizer::SKIP_NULL_VALUES => true, AbstractObjectNormalizer::PRESERVE_EMPTY_OBJECTS => true];

        $this->assertSame(['name' => 'Shirt'], $this->createSerializer()->normalize(new ProductWithOptions('Shirt', new ProductOptions()), null, $context));
    }

    public function testThrowsOnUnwrappedOnAMethodThatIsNotAnAccessor()
    {
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage(\sprintf('Unwrapped on "%s::badMethod()" cannot be added. Unwrapped can only be added on methods beginning with "get", "is", "has", "can" or "set".', BadMethodUnwrappedDummy::class));

        (new AttributeLoader())->loadClassMetadata(new ClassMetadata(BadMethodUnwrappedDummy::class));
    }

    public function testInheritsTheUnwrappedPrefix()
    {
        $order = $this->createSerializer()->denormalize(['shipping_city' => 'Lyon', 'shipping_postcode' => '69001'], ChildOrderWithWritableAddress::class);

        $this->assertEquals(new FlatAddress('Lyon', '69001'), $order->shipping);
    }

    #[TestWith([YamlFileLoader::class, 'unwrapped.yaml'])]
    #[TestWith([XmlFileLoader::class, 'unwrapped.xml'])]
    public function testFileMapping(string $loader, string $file)
    {
        $metadata = new ClassMetadataFactory(new LoaderChain([new $loader(__DIR__.'/Fixtures/'.$file), new AttributeLoader()]));
        $serializer = new Serializer([new ObjectNormalizer($metadata, new MetadataAwareNameConverter($metadata), null, new ReflectionExtractor())]);

        $data = ['address_city' => 'Paris', 'address_postcode' => '75001'];
        $order = $serializer->denormalize($data, OrderWithFileMappedAddress::class);

        $this->assertEquals(new FlatAddress('Paris', '75001'), $order->address);
        $this->assertSame($data, $serializer->normalize($order));
    }

    private function createSerializer(): Serializer
    {
        $metadata = new ClassMetadataFactory(new AttributeLoader());

        return new Serializer([new ObjectNormalizer($metadata, new MetadataAwareNameConverter($metadata), null, new ReflectionExtractor())]);
    }
}

class OrderWithFlatAddresses
{
    public function __construct(
        #[SerializedName('order_reference')]
        public string $reference,
        #[Unwrapped(prefix: 'billing_')]
        #[SerializedName('billing_address')]
        public FlatAddress $billing,
        #[Unwrapped(prefix: 'shipping_')]
        public FlatAddress $shipping,
    ) {
    }
}

class FlatAddress
{
    public function __construct(
        public string $city,
        #[SerializedName('postcode')]
        public ?string $postalCode,
    ) {
    }
}

class OrderWithWritableAddress
{
    #[Unwrapped(prefix: 'shipping_')]
    public FlatAddress $shipping;
}

class ChildOrderWithWritableAddress extends OrderWithWritableAddress
{
}

class WritableAddress
{
    #[Groups('address')]
    public ?string $city = null;

    #[SerializedName('postcode')]
    public ?string $postalCode;
}

class OrderWithGroupedAddress
{
    #[Groups('summary')]
    public ?string $billing_city = null;

    #[Groups('address')]
    #[Unwrapped('billing_')]
    public ?WritableAddress $billing = null;
}

class OrderWithMatchingPrefix
{
    #[Unwrapped('billing')]
    public ?WritableAddress $billing = null;
}

class OrderWithSwappedNames
{
    #[SerializedName('shipping_city')]
    #[Unwrapped('billing_')]
    public WritableAddress $billing;

    #[SerializedName('billing_city')]
    #[Unwrapped('shipping_')]
    public WritableAddress $shipping;
}

class OrderWithFileMappedAddress
{
    public FlatAddress $address;
}

class OrderWithGeoAddress
{
    public function __construct(
        #[Unwrapped(prefix: 'billing_')]
        public GeoAddress $billing,
    ) {
    }
}

class GeoAddress
{
    public function __construct(
        public string $city,
        #[Unwrapped(prefix: 'geo_')]
        public Coordinates $geo,
    ) {
    }
}

class Coordinates
{
    public function __construct(
        public float $lat,
        public float $lng,
    ) {
    }
}

class OrderWithNestedCity
{
    public function __construct(
        #[SerializedPath('[other][city]')]
        public string $billing_city,
        #[Unwrapped('billing_')]
        public FlatAddress $billing,
    ) {
    }
}

class OrderWithBillingEmail
{
    public function __construct(
        #[SerializedName('billing_email')]
        public string $email,
        #[Unwrapped(prefix: 'billing_')]
        public FlatAddress $billing,
    ) {
    }
}

class ProductWithOptions
{
    public function __construct(
        public string $name,
        #[Unwrapped(prefix: 'option_')]
        public ProductOptions $options,
    ) {
    }
}

class ProductOptions
{
    public ?string $color = null;
}

class PersonWithContact
{
    public function __construct(
        public string $name,
        #[SerializedName('contact')]
        public string $preference,
        #[SerializedName('contact_info')]
        #[Unwrapped(prefix: 'contact_')]
        public Contact $contact,
    ) {
    }
}

class Contact
{
    public function __construct(
        public string $name,
        public string $info,
    ) {
    }
}

class BadMethodUnwrappedDummy
{
    #[Unwrapped(prefix: 'bad_')]
    public function badMethod(): FlatAddress
    {
        return new FlatAddress('Paris', '75001');
    }
}

class OrderWithRenamedAddress
{
    #[SerializedName('ship_to')]
    #[Unwrapped(prefix: 'shipping_')]
    public ?FlatAddress $shipping = null;
}

class OrderWithOverlappingPrefixes
{
    #[Unwrapped(prefix: 'shipping_')]
    public FlatAddress $shipping;

    #[Unwrapped(prefix: 'shipping_alt_')]
    public FlatAddress $alternate;
}

class OrderWithInheritedOverlappingPrefix extends OrderWithWritableAddress
{
    #[Unwrapped(prefix: 'shipping_alt_')]
    public FlatAddress $alternate;
}
