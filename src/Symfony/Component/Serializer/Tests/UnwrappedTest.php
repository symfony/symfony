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
use Symfony\Component\Serializer\Attribute\SerializedName;
use Symfony\Component\Serializer\Attribute\Unwrapped;
use Symfony\Component\Serializer\Exception\PartialDenormalizationException;
use Symfony\Component\Serializer\Mapping\AttributeMetadata;
use Symfony\Component\Serializer\Mapping\Factory\ClassMetadataFactory;
use Symfony\Component\Serializer\Mapping\Loader\AttributeLoader;
use Symfony\Component\Serializer\Mapping\Loader\LoaderChain;
use Symfony\Component\Serializer\Mapping\Loader\XmlFileLoader;
use Symfony\Component\Serializer\Mapping\Loader\YamlFileLoader;
use Symfony\Component\Serializer\NameConverter\MetadataAwareNameConverter;
use Symfony\Component\Serializer\Normalizer\AbstractNormalizer;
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

    public function testAnExplicitNestedFieldTakesPrecedence()
    {
        $serializer = $this->createSerializer();
        $order = $serializer->denormalize([
            'order_reference' => 'A-1',
            'billing_address' => ['city' => 'Paris', 'postcode' => '75001'],
            'billing_city' => 'Lille',
            'shipping_city' => 'Lyon',
            'shipping_postcode' => '69001',
        ], OrderWithFlatAddresses::class);

        $this->assertEquals(new FlatAddress('Paris', '75001'), $order->billing);
        $this->assertEquals(new FlatAddress('Lyon', '69001'), $order->shipping);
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

    public function testUnserializeRejectsStringablePrefixWithoutCallingToString()
    {
        $metadata = new AttributeMetadata('address');
        $state = $metadata->__serialize();
        $state['unwrappedPrefix'] = new class implements \Stringable {
            public function __toString(): string
            {
                throw new \LogicException('The prefix must not be coerced to a string.');
            }
        };

        $this->expectException(\UnexpectedValueException::class);

        $metadata->__unserialize($state);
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

class OrderWithFileMappedAddress
{
    public FlatAddress $address;
}
