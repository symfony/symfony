<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\JsonSchema\Tests\Fixtures;

use Symfony\Component\Validator\Constraints as Assert;

class ValueConstraints
{
    #[Assert\EqualTo('v1')]
    public string $version;

    #[Assert\EqualTo('v1')]
    public ?string $optionalVersion = null;

    #[Assert\IdenticalTo(3)]
    public int $answer;

    #[Assert\EqualTo(2.5)]
    public int|float $ratio;

    #[Assert\EqualTo('5')]
    public string $numericString;

    #[Assert\IdenticalTo('5')]
    public string $identicalNumericString;

    #[Assert\EqualTo('2020-01-01')]
    public \DateTimeImmutable $date;

    #[Assert\EqualTo(5)]
    public mixed $loose;

    #[Assert\EqualTo(propertyPath: 'version')]
    public string $comparedToAProperty;

    #[Assert\NotEqualTo('admin')]
    public ?string $username = null;

    #[Assert\NotEqualTo('5')]
    public string $notFive;

    #[Assert\NotIdenticalTo(0)]
    public int $divisor;

    #[Assert\NotIdenticalTo(0)]
    public float $floatDivisor;

    #[Assert\NotIdenticalTo(0)]
    public int|float $numberDivisor;

    #[Assert\NotIdenticalTo(1.0)]
    public int $notOne;

    #[Assert\IdenticalTo(3)]
    public float $floatAnswer;

    #[Assert\IsTrue]
    public bool $termsAccepted;

    #[Assert\IsFalse]
    public ?bool $locked = null;

    #[Assert\IsTrue]
    public mixed $confirmed;

    #[Assert\IsTrue]
    public int $enabled;

    #[Assert\IsFalse]
    public string $disabled;

    #[Assert\IsNull]
    public ?string $legacy = null;

    #[Assert\IsNull, Assert\NotNull]
    public ?string $contradiction = null;

    #[Assert\Blank]
    public ?string $honeypot = null;

    #[Assert\Blank]
    public ?int $unset = null;
}
