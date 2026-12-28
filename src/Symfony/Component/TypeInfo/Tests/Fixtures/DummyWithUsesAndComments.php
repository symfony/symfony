<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\TypeInfo\Tests\Fixtures;

use Symfony\Component\TypeInfo\Type; // the type; used below
// use Symfony\Component\TypeInfo\TypeResolver\TypeResolver;
use Symfony\Component\TypeInfo\{
    // Exception\LogicException,
    TypeIdentifier as TI,
};
/*
use Symfony\Component\TypeInfo\TypeResolver\StringTypeResolver;
*/
use function array_map;
use \DateTimeInterface, \DateTimeImmutable as DateTime;

final class DummyWithUsesAndComments
{
    public Type $type;
    public TI $typeIdentifier;
    public DateTimeInterface $createdAt;
    public DateTime $updatedAt;
}
