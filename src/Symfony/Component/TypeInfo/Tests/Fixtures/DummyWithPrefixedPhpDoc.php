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

interface DummyWithPrefixedPhpDocInterface
{
    /** @return list<bool> */
    public function unsupportedInherited(): array;

    /** @return list<int> */
    public function inheritedWithAnotherNativeType(): array;

    /** @return list<int> */
    public function inheritedThatDoesNotFit(): array;
}

abstract class ParentDummyWithPrefixedPhpDoc
{
    /**
     * @phpstan-param list<int> $ids
     *
     * @phpstan-return list<int>
     */
    public function inherited(array $ids): array
    {
        return $ids;
    }

    /** @return list<string> */
    public function inheritedWhenUnsupported(): array
    {
        return [];
    }

    /** @phpstan-return properties-of<self> */
    public function unsupportedInherited(): array
    {
        return [];
    }

    /** @phpstan-return iterable<string> */
    public function inheritedWithAnotherNativeType(): iterable
    {
        return [];
    }

    /** @phpstan-return iterable<string> */
    public function inheritedThatDoesNotFit()
    {
        return [];
    }
}

/**
 * @phpstan-type Context = array<string, int>
 */
class DummyWithPrefixedPhpDoc extends ParentDummyWithPrefixedPhpDoc implements DummyWithPrefixedPhpDocInterface
{
    /** @phpstan-var Context */
    public array $phpstanVar;

    /** @psalm-var list<string> */
    public array $psalmVar;

    /**
     * @psalm-var list<int>
     *
     * @phpstan-var list<string>
     */
    public array $phpstanAndPsalmVar;

    /**
     * @phpstan-var list<int>
     *
     * @var string[]
     */
    public array $prefixedAndUnprefixedVar;

    /**
     * @phpstan-var int-mask<1, 2>
     *
     * @psalm-var positive-int
     */
    public int $unsupportedPhpstanVar;

    /** @phpstan-var int-mask<1, 2>|null */
    public ?int $unsupportedVar;

    /**
     * @var int-mask<1, 2>
     *
     * @phpstan-var int-mask<1, 2>
     */
    public int $unsupportedUnprefixedVar;

    /**
     * @phpstan-param Context|null $promoted
     * @phpstan-param list<string> $promotedWithVar
     */
    public function __construct(
        public ?array $promoted,
        /** @var list<int> */
        public array $promotedWithVar,
    ) {
    }

    /**
     * @phpstan-param list<string> $strings
     * @psalm-param list<int>      $ints
     *
     * @phpstan-return Context
     */
    public function method(array $strings, array $ints): array
    {
        return [];
    }

    public function inherited(array $ids): array
    {
        return $ids;
    }

    /** @phpstan-return properties-of<self> */
    public function inheritedWhenUnsupported(): array
    {
        return [];
    }

    public function unsupportedInherited(): array
    {
        return [];
    }

    public function inheritedWithAnotherNativeType(): array
    {
        return [];
    }

    public function inheritedThatDoesNotFit(): array
    {
        return [];
    }
}
