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
use Symfony\Component\Serializer\Attribute\XmlRootNodeName;
use Symfony\Component\Serializer\Encoder\JsonEncoder;
use Symfony\Component\Serializer\Encoder\XmlEncoder;
use Symfony\Component\Serializer\Normalizer\ObjectNormalizer;
use Symfony\Component\Serializer\Serializer;

class XmlRootNodeNameTest extends TestCase
{
    public function testSerializeXmlWithRootNodeNameAttribute()
    {
        $serializer = new Serializer([new ObjectNormalizer()], [new XmlEncoder([XmlEncoder::ROOT_NODE_NAME => 'default']), new JsonEncoder()]);
        $product = new ProductWithXmlRootNodeName();

        $this->assertStringContainsString('<product>', $serializer->serialize($product, 'xml'));
        $this->assertStringContainsString('<override>', $serializer->serialize($product, 'xml', [XmlEncoder::ROOT_NODE_NAME => 'override']));
        $this->assertStringContainsString('<default>', $serializer->serialize(['product' => $product], 'xml'));
        $this->assertSame('{"name":"Sample"}', $serializer->serialize($product, 'json'));
    }
}

#[XmlRootNodeName('product')]
class ProductWithXmlRootNodeName
{
    public string $name = 'Sample';
}
