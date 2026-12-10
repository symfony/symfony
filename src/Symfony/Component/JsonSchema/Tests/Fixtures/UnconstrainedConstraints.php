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

class UnconstrainedConstraints
{
    #[Assert\NotNull]
    public mixed $required = null;

    #[Assert\NotNull]
    public $untypedRequired;

    #[Assert\Choice(choices: ['a', 'b'])]
    public mixed $choice = null;

    #[Assert\Choice(choices: ['a', 'b'])]
    public $untypedChoice;

    #[Assert\NotNull]
    public mixed $requiredWithDefault = 'a';

    #[Assert\Choice(choices: ['a', 'b'])]
    public mixed $choiceWithDefault = 'a';

    #[Assert\NotNull]
    #[Assert\Choice(choices: ['a', 'b'])]
    public mixed $requiredChoice = null;
}
