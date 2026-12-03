<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Serializer\Attribute;

/**
 * Sets the root element name when an object is serialized as XML.
 */
#[\Attribute(\Attribute::TARGET_CLASS)]
final class XmlRootNodeName
{
    public function __construct(
        public readonly string $name,
    ) {
    }
}
