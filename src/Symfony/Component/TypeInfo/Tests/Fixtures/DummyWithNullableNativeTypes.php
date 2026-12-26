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

final class DummyWithNullableNativeTypes
{
    /**
     * @var list<int>
     */
    public ?array $list = null;

    /**
     * @var int
     */
    public int|string|null $union = null;

    /**
     * @var list<int>|null
     */
    public ?array $nullable = null;

    /**
     * @var int
     */
    public mixed $mixed;

    /**
     * @var int
     */
    public $untyped;

    /**
     * @var list<int>
     */
    public array $nonNullable = [];

    /**
     * @param list<int> $promoted
     */
    public function __construct(
        public ?array $promoted = null,
        /**
         * @var list<int>
         */
        public ?array $promotedVar = null,
    ) {
    }

    /**
     * @param list<int> $list
     *
     * @return list<int>
     */
    public function getList(?array $list): ?array
    {
        return $list;
    }

    /**
     * @return never
     */
    public function getNever(): ?int
    {
        throw new \BadMethodCallException();
    }

    /**
     * @return void
     */
    public function getVoid(): ?int
    {
        return null;
    }
}
