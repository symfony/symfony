<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\PropertyInfo\Tests\Fixtures;

class PseudoTypeDummy
{
    /**
     * @var scalar
     */
    public $scalarPseudoType;

    /**
     * @var scalar|null
     */
    public $nullableScalarPseudoType;

    /**
     * @var scalar[]
     */
    public $scalarPseudoTypeCollection;

    /**
     * @var numeric|null
     */
    public $nullableNumericPseudoType;

    /**
     * @var int|numeric
     */
    public $intOrNumericPseudoType;

    /**
     * @var int|array{foo: string}
     */
    public $intOrArrayShape;

    /**
     * @var (int|string)|null
     */
    public $nullableGroup;

    /**
     * @var (int|null)|string
     */
    public $groupWithNull;

    /**
     * @var callable(int): string
     */
    public $callableWithSignature;

    /**
     * @var \Closure(int): string|null
     */
    public $nullableClosureWithSignature;

    /**
     * @var unknownpseudo
     */
    public $unknownPseudoType;
}
