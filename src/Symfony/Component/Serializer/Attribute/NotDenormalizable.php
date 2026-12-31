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
 * Prevents the object normalizers from creating or populating instances of the class from data.
 *
 * Use it on classes that point to resources of the server, like files or commands, so that data can't choose which resource they point to.
 * A denormalizer dedicated to the class can still create its instances.
 * The attribute applies only to the class that declares it. Child classes must declare the attribute too.
 *
 * @author Nicolas Grekas <p@tchwork.com>
 */
#[\Attribute(\Attribute::TARGET_CLASS)]
final class NotDenormalizable
{
}
