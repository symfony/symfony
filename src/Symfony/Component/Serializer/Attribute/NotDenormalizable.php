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
 * Prevents the serializer from creating or populating instances of the class from data.
 *
 * Use it on classes that point to resources of the server, like files or commands, so that data can't choose which resource they point to.
 * It also applies to child classes, and to classes that implement an interface that has the attribute.
 *
 * @author Nicolas Grekas <p@tchwork.com>
 */
#[\Attribute(\Attribute::TARGET_CLASS)]
class NotDenormalizable
{
}
