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

use PHPUnit\Framework\TestCase;
use Symfony\Component\PropertyInfo\Extractor\ReflectionExtractor;
use Symfony\Component\Serializer\Attribute\Context;
use Symfony\Component\Serializer\Attribute\SerializedName;
use Symfony\Component\Serializer\Mapping\Factory\ClassMetadataFactory;
use Symfony\Component\Serializer\Mapping\Loader\AttributeLoader;
use Symfony\Component\Serializer\NameConverter\MetadataAwareNameConverter;
use Symfony\Component\Serializer\Normalizer\AbstractNormalizer;
use Symfony\Component\Serializer\Normalizer\AbstractObjectNormalizer;
use Symfony\Component\Serializer\Normalizer\ObjectNormalizer;
use Symfony\Component\Serializer\Serializer;

class FlatFieldMapTest extends TestCase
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
        #[Context(denormalizationContext: [AbstractObjectNormalizer::FLAT_FIELD_MAP => ['city' => 'billing_city', 'postcode' => 'billing_postcode']])]
        #[SerializedName('billing_address')]
        public FlatAddress $billing,
        #[Context(denormalizationContext: [AbstractObjectNormalizer::FLAT_FIELD_MAP => ['city' => 'shipping_city', 'postcode' => 'shipping_postcode']])]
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
    #[Context(denormalizationContext: [AbstractObjectNormalizer::FLAT_FIELD_MAP => ['city' => 'shipping_city', 'postcode' => 'shipping_postcode']])]
    public FlatAddress $shipping;
}
